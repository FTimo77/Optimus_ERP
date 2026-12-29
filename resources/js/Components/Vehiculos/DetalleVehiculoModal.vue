<script setup>
import DetalleCustodiaDocumentos from '@/Components/Vehiculos/DetalleCustodiaDocumentos.vue';
import DetalleCustodiaHerramientas from '@/Components/Vehiculos/DetalleCustodiaHerramientas.vue';
import DetalleExpedienteDocumental from '@/Components/Vehiculos/DetalleExpedienteDocumental.vue';
import SeccionTramitesAdministrativos from '@/Components/Vehiculos/SeccionTramitesAdministrativos.vue';
import DetalleGestionLlaves from '@/Components/Vehiculos/DetalleGestionLlaves.vue';
import DetalleInformacionGeneral from '@/Components/Vehiculos/DetalleInformacionGeneral.vue';
import DetalleMultasVehiculo from '@/Components/Vehiculos/DetalleMultasVehiculo.vue';
import DetallePagosVehiculo from '@/Components/Vehiculos/DetallePagosVehiculo.vue';
import DetallePrecioVenta from '@/Components/Vehiculos/DetallePrecioVenta.vue';
import DetalleRecepcionDocumentacionVenta from '@/Components/Vehiculos/DetalleRecepcionDocumentacionVenta.vue';
import DetalleTransferenciaPatio from '@/Components/Vehiculos/DetalleTransferenciaPatio.vue';
import {
    estadoCaducidadRtv,
    formatearFecha,
    formatearMoneda,
    infoMetodoIngreso,
} from '@/Composables/useInventarioVehiculos';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    patios: {
        type: Array,
        default: () => [],
    },
    usuarios: {
        type: Array,
        default: () => [],
    },
    usuarioActual: {
        type: Object,
        default: () => ({}),
    },
    seccionInicial: {
        type: String,
        default: null,
    },
    success: {
        type: String,
        default: null,
    },
});

const emit = defineEmits(['close', 'placa-actualizada']);
const page = usePage();

const rtvInfo = computed(() => estadoCaducidadRtv(props.vehiculo.fecha_caducidad_revision));
const metodoIngresoInfo = computed(() => infoMetodoIngreso(props.vehiculo.metodo_ingreso));
const puedeVerDatosFinancieros = computed(() =>
    Boolean(props.usuarioActual?.puede_ver_datos_financieros),
);
const puedeSubirContrato = computed(() =>
    Boolean(props.usuarioActual?.puede_subir_contrato),
);
const puedeTransferirPatio = computed(() => {
    if (props.usuarioActual?.puede_transferir_patio) {
        return true;
    }
    const roles = page.props.auth?.roles || [];
    const permisos = page.props.auth?.permissions || [];
    return roles.includes('Jefe de Patio') || roles.includes('Administrador') || permisos.includes('cambiar ubicacion patio');
});

const puedeGestionarCustodiaPatio = computed(() => {
    return Boolean(
        props.usuarioActual?.es_admin
        || props.usuarioActual?.es_administrativo
        || props.usuarioActual?.es_jefe_patio
        || props.usuarioActual?.puede_gestionar_patio,
    );
});

const esMetodoEmpresaONuevo = computed(() =>
    ['nuevos', 'empresa'].includes(String(props.vehiculo.metodo_ingreso || '').trim().toLowerCase()),
);

// La sección C. Entrega - Recepción de Documentos y Llaves es siempre visible para todos los roles
const mostrarCustodiaDocumentos = computed(() => true);

const mostrarRecepcionDocumentacionVenta = computed(() =>
    (props.usuarioActual?.es_admin || props.usuarioActual?.es_administrativo)
    && Boolean(props.vehiculo.venta_documentacion_fisica),
);

const iniciandoVenta = ref(false);
const mostrarConfirmacionVenta = ref(false);
const errorVenta = ref('');

const ESTADOS_HABILITADOS_PARA_VENTA = ['en inventario', 'disponible'];

const puedeUsarVentas = computed(() => {
    const roles = page.props.auth?.roles || [];
    const permisos = page.props.auth?.permissions || [];

    return Boolean(props.usuarioActual?.es_admin)
        || roles.includes('Vendedor')
        || roles.includes('Jefe de Patio')
        || roles.includes('Administrador')
        || roles.includes('Administracion')
        || permisos.includes('vender vehiculo')
        || permisos.includes('reservar vehiculo');
});

const estadoVehiculoNormalizado = computed(() =>
    String(props.vehiculo.estado?.nombre || '').trim().toLowerCase(),
);

const solicitudAnulacionActiva = computed(() => props.vehiculo.solicitud_anulacion_activa || null);
const esContabilidad = computed(() => {
    const roles = page.props.auth?.roles || [];
    return Boolean(props.usuarioActual?.es_contabilidad) || roles.includes('Contabilidad');
});
const esAdminAnulacion = computed(() => {
    const roles = page.props.auth?.roles || [];
    return Boolean(props.usuarioActual?.es_admin) || roles.includes('Administrador');
});
const puedeSolicitarAnulacion = computed(() =>
    !solicitudAnulacionActiva.value
    && !['vendido', 'entregado', 'inactivo'].includes(estadoVehiculoNormalizado.value),
);
const puedeAprobarORechazarAnulacion = computed(() => {
    if (!solicitudAnulacionActiva.value) return false;
    if (solicitudAnulacionActiva.value.estado === 'pendiente_contabilidad') {
        return esContabilidad.value;
    }
    if (solicitudAnulacionActiva.value.estado === 'pendiente_admin') {
        return esAdminAnulacion.value;
    }
    return false;
});

const modalSolicitarAnulacion = ref(false);
const modalRechazarAnulacion = ref(false);
const procesandoAnulacion = ref(false);

const anulacionForm = useForm({
    motivo: '',
});
const rechazoAnulacionForm = useForm({
    observacion_rechazo: '',
});

const enviarSolicitudAnulacion = () => {
    anulacionForm.post(route('vehiculos.anulacion.solicitar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            modalSolicitarAnulacion.value = false;
            anulacionForm.reset();
        },
    });
};

const aprobarAnulacionEtapaActual = () => {
    if (!solicitudAnulacionActiva.value || procesandoAnulacion.value) return;
    const esEtapaAdmin = solicitudAnulacionActiva.value.estado === 'pendiente_admin';
    const ruta = esEtapaAdmin
        ? route('vehiculos.anulacion.aprobar-admin', solicitudAnulacionActiva.value.id)
        : route('vehiculos.anulacion.aprobar-contabilidad', solicitudAnulacionActiva.value.id);
    const confirmMsg = esEtapaAdmin
        ? `¿Confirmar aprobación final? El vehículo ${props.vehiculo.id_vehiculo} pasará a estado Inactivo y saldrá del inventario activo.`
        : `¿Aprobar en 1.ª instancia (Contabilidad) la solicitud de anulación de ${props.vehiculo.id_vehiculo}? Quedará pendiente de Administrador.`;
    if (!window.confirm(confirmMsg)) return;

    procesandoAnulacion.value = true;
    router.post(ruta, {}, {
        preserveScroll: true,
        onSuccess: () => {
            if (esEtapaAdmin) {
                emit('close');
            }
        },
        onFinish: () => {
            procesandoAnulacion.value = false;
        },
    });
};

const enviarRechazoAnulacion = () => {
    if (!solicitudAnulacionActiva.value) return;
    rechazoAnulacionForm.post(route('vehiculos.anulacion.rechazar', solicitudAnulacionActiva.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            modalRechazarAnulacion.value = false;
            rechazoAnulacionForm.reset();
        },
    });
};

const pendienteValidacionDocumentos = computed(() =>
    Boolean(props.vehiculo.pendiente_validacion_documentos),
);

const matriculaCaducada = computed(() => Boolean(props.vehiculo.matricula_caducada));
const matriculaAlertaInfo = computed(() => props.vehiculo.matricula_alerta_info || {});
const formMatriculaPagada = useForm({
    costo_matricula: '',
    observacion: '',
});

const marcarMatriculaPagada = () => {
    if (formMatriculaPagada.processing) return;

    formMatriculaPagada.post(route('vehiculos.matricula.pagada', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            formMatriculaPagada.reset();
        },
    });
};

const puedeIniciarVenta = computed(() =>
    puedeUsarVentas.value
    && !pendienteValidacionDocumentos.value
    && ESTADOS_HABILITADOS_PARA_VENTA.includes(estadoVehiculoNormalizado.value)
    && !iniciandoVenta.value,
);

const tienePrecioLista = computed(() => Number(props.vehiculo.precio_venta || 0) > 0);
const tienePrecioFinal = computed(() => Number(props.vehiculo.precio_final || 0) > 0);
const tienePreciosConfigurados = computed(() => tienePrecioLista.value && tienePrecioFinal.value);

watch(
    () => [props.vehiculo.id_vehiculo, props.vehiculo.precio_venta, props.vehiculo.precio_final],
    () => {
        errorVenta.value = '';
    },
);

const solicitarConfirmacionVenta = () => {
    if (!puedeIniciarVenta.value) {
        return;
    }

    if (!tienePreciosConfigurados.value) {
        const faltantes = [];
        if (!tienePrecioLista.value) faltantes.push('Precio de Lista');
        if (!tienePrecioFinal.value) faltantes.push('Precio Final (mínimo)');

        errorVenta.value = `No se puede iniciar la venta: falta configurar ${faltantes.join(' y ')} del vehículo por parte del Administrador.`;
        mostrarConfirmacionVenta.value = false;
        return;
    }

    errorVenta.value = '';
    mostrarConfirmacionVenta.value = true;
};

const iniciarProcesoVenta = () => {
    if (!puedeIniciarVenta.value || !tienePreciosConfigurados.value) {
        return;
    }

    iniciandoVenta.value = true;
    errorVenta.value = '';
    router.post(
        route('mis-ventas.iniciar', props.vehiculo.id_vehiculo),
        {},
        {
            onError: (errors) => {
                const mensajes = Object.values(errors || {}).flat();
                errorVenta.value = mensajes[0] || 'No se pudo iniciar la venta del vehículo.';
            },
            onFinish: () => {
                iniciandoVenta.value = false;
                mostrarConfirmacionVenta.value = false;
            },
        },
    );
};

// =========================================================================
// NAVEGACIÓN LATERAL (ESCRITORIO) Y HORIZONTAL (MÓVIL) + INTERSECTIONOBSERVER
// =========================================================================
const scrollContainer = ref(null);
const mobileNavContainer = ref(null);
const seccionActiva = ref('sec-info');
let observer = null;

const seccionesNavegacion = computed(() => {
    const lista = [];

    if (props.vehiculo.imagen_url) {
        lista.push({
            id: 'sec-foto',
            titulo: 'Fotografía',
            icono: '📷',
            estado: 'ok',
        });
    }

    lista.push({
        id: 'sec-info',
        titulo: 'Ficha Técnica',
        icono: '📋',
        estado: pendienteValidacionDocumentos.value || matriculaCaducada.value ? 'alerta' : 'ok',
    });

    if (puedeVerDatosFinancieros.value && props.vehiculo.cliente_vendedor) {
        lista.push({
            id: 'sec-vendedor',
            titulo: 'Cliente Vendedor',
            icono: '👤',
            estado: 'ok',
        });
    }

    lista.push({
        id: 'sec-documentos',
        titulo: 'Documentación',
        icono: '📄',
        estado: pendienteValidacionDocumentos.value
            ? 'alerta'
            : props.vehiculo.contrato_pendiente
              ? 'pendiente'
              : 'ok',
    });

    if (esMetodoEmpresaONuevo.value) {
        lista.push({
            id: 'sec-llaves',
            titulo: 'Gestión de Llaves',
            icono: '🔑',
            estado: props.vehiculo.llaves_en_posesion ? 'ok' : 'pendiente',
        });
    }

    lista.push({
        id: 'sec-precio',
        titulo: 'Precio de Venta',
        icono: '💵',
        estado: tienePreciosConfigurados.value ? 'ok' : 'pendiente',
    });

    if (puedeVerDatosFinancieros.value) {
        lista.push({
            id: 'sec-multas',
            titulo: 'Multas / Tránsito',
            icono: '🚦',
            estado: Number(props.vehiculo.multas_pendientes_count || 0) > 0 ? 'alerta' : 'ok',
        });
    }

    if (props.usuarioActual?.es_admin || props.usuarioActual?.es_administrativo) {
        const tr = props.vehiculo.tramites_administrativos || {};
        const tieneAlertaTramite = Boolean(tr.alerta_verificar_propietario_empresa)
            || (Boolean(tr.solicitar_matricula) && !Boolean(tr.matricula_saldada))
            || (Boolean(tr.solicitar_transferencia) && !Boolean(tr.transferencia_saldada));
        lista.push({
            id: 'sec-tramites-admin',
            titulo: 'Matrícula / Traspaso',
            icono: '📋',
            estado: tieneAlertaTramite ? 'pendiente' : (tr.transferencia_empresa_verificada ? 'ok' : 'neutro'),
        });
    }

    if (mostrarCustodiaDocumentos.value) {
        const hayPendDocs = (props.vehiculo.custodia_actual || []).some((c) => c.estado === 'pendiente_recepcion');
        lista.push({
            id: 'sec-custodia-docs',
            titulo: 'Entrega Docs/Llaves',
            icono: '📑',
            estado: hayPendDocs ? 'pendiente' : 'ok',
        });
    }

    if (puedeGestionarCustodiaPatio.value) {
        const estadoHerr = props.vehiculo.herramientas_bodega?.estado_resumen;
        lista.push({
            id: 'sec-custodia-herramientas',
            titulo: 'Herramientas',
            icono: '🧰',
            estado:
                estadoHerr === 'pendiente_recepcion'
                    ? 'pendiente'
                    : estadoHerr === 'recibido'
                      ? 'ok'
                      : 'neutro',
        });
    }

    if (mostrarRecepcionDocumentacionVenta.value) {
        const estVentaDoc = props.vehiculo.venta_documentacion_fisica?.estado;
        lista.push({
            id: 'sec-recepcion-venta',
            titulo: 'Recepción Venta',
            icono: '📂',
            estado: estVentaDoc === 'recibido_administracion' ? 'ok' : 'pendiente',
        });
    }

    if (puedeTransferirPatio.value) {
        lista.push({
            id: 'sec-transferencia',
            titulo: 'Transferencia Patio',
            icono: '🏢',
            estado: 'neutro',
        });
    }

    if (puedeVerDatosFinancieros.value) {
        const saldoPendVal =
            props.vehiculo.saldo_pendiente_lote !== null && props.vehiculo.saldo_pendiente_lote !== undefined
                ? Number(props.vehiculo.saldo_pendiente_lote)
                : Number(props.vehiculo.saldo_pendiente_pago || 0);
        const saldoPend = saldoPendVal > 0.009;
        lista.push({
            id: 'sec-pagos',
            titulo: 'Pagos y Cuotas',
            icono: '💳',
            estado: props.vehiculo.credito_vencido ? 'alerta' : saldoPend ? 'pendiente' : 'ok',
        });
    }

    return lista;
});

const colorPuntoEstado = (estado) => ({
    ok: 'bg-emerald-500',
    pendiente: 'bg-amber-500',
    alerta: 'bg-red-500',
    neutro: 'bg-gray-400',
}[estado] || 'bg-gray-400');

const centrarPillMovil = (idSeccion) => {
    const contenedor = mobileNavContainer.value;
    if (!contenedor) return;
    const boton = contenedor.querySelector(`[data-nav-id="${idSeccion}"]`);
    if (boton && typeof boton.scrollIntoView === 'function') {
        boton.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
    }
};

const irASeccion = (idSeccion) => {
    seccionActiva.value = idSeccion;
    const contenedor = scrollContainer.value;
    if (!contenedor) return;
    const objetivo = contenedor.querySelector(`#${idSeccion}`);
    if (objetivo) {
        objetivo.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    centrarPillMovil(idSeccion);
};

const iniciarObserver = () => {
    if (observer) {
        observer.disconnect();
        observer = null;
    }

    const root = scrollContainer.value;
    if (!root || typeof IntersectionObserver === 'undefined') {
        return;
    }

    observer = new IntersectionObserver(
        (entries) => {
            const visibles = entries
                .filter((e) => e.isIntersecting)
                .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
            if (visibles.length > 0 && visibles[0].target?.id) {
                seccionActiva.value = visibles[0].target.id;
                centrarPillMovil(visibles[0].target.id);
            }
        },
        {
            root,
            rootMargin: '-10% 0px -65% 0px',
            threshold: 0.05,
        },
    );

    for (const sec of seccionesNavegacion.value) {
        const el = root.querySelector(`#${sec.id}`);
        if (el) {
            observer.observe(el);
        }
    }
};

watch(
    () => [props.vehiculo.id_vehiculo, seccionesNavegacion.value.map((s) => s.id).join(',')],
    async () => {
        if (seccionesNavegacion.value.length > 0) {
            seccionActiva.value = seccionesNavegacion.value[0].id;
        }
        await nextTick();
        iniciarObserver();
    },
);

const manejarTecla = (e) => {
    if (e.key === 'Escape') {
        if (mostrarConfirmacionVenta.value) {
            mostrarConfirmacionVenta.value = false;
            return;
        }
        emit('close');
    }
};

onMounted(async () => {
    window.addEventListener('keydown', manejarTecla);
    if (seccionesNavegacion.value.length > 0) {
        seccionActiva.value = seccionesNavegacion.value[0].id;
    }
    await nextTick();
    iniciarObserver();
    if (props.seccionInicial && seccionesNavegacion.value.some((s) => s.id === props.seccionInicial)) {
        irASeccion(props.seccionInicial);
    }
});

onUnmounted(() => {
    window.removeEventListener('keydown', manejarTecla);
    if (observer) {
        observer.disconnect();
        observer = null;
    }
});
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-2 backdrop-blur-sm sm:p-4 lg:p-5"
        @click.self="emit('close')"
    >
        <div class="flex h-[94vh] max-h-[94vh] w-full max-w-full flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl sm:max-w-3xl lg:h-[90vh] lg:max-h-[90vh] lg:max-w-6xl">
            <!-- Cabecera fija -->
            <div class="flex shrink-0 items-start justify-between gap-3 border-b-4 border-yellow-500 bg-gray-900 px-4 py-3.5 text-white sm:px-6 sm:py-4">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
                        <span class="rounded bg-yellow-500 px-2.5 py-0.5 font-mono text-xs font-extrabold uppercase text-black">
                            Placa {{ vehiculo.id_vehiculo }}
                        </span>
                        <span class="rounded-full bg-gray-700 px-2.5 py-0.5 text-xs font-semibold text-yellow-300">
                            Estado: {{ vehiculo.estado?.nombre }}
                        </span>
                        <span
                            v-if="vehiculo.metodo_ingreso"
                            :class="metodoIngresoInfo.clasesHeader"
                            class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
                        >
                            Ingreso: {{ metodoIngresoInfo.etiqueta }}
                        </span>
                        <template v-if="puedeVerDatosFinancieros">
                            <span
                                v-if="vehiculo.multas_pendientes_count > 0 && vehiculo.multas_requieren_revision_manual && Number(vehiculo.multas_pendientes_total || 0) <= 0"
                                class="rounded-full bg-amber-500 px-2.5 py-0.5 text-xs font-bold text-gray-900"
                            >
                                ⚠️ {{ vehiculo.multas_pendientes_count }} multa(s) · Rev. manual ($0.00)
                            </span>
                            <span
                                v-else-if="vehiculo.multas_pendientes_count > 0"
                                class="rounded-full bg-red-600 px-2.5 py-0.5 text-xs font-bold text-white"
                            >
                                ⚠️ {{ vehiculo.multas_pendientes_count }} multa(s) · {{ formatearMoneda(vehiculo.multas_pendientes_total) }}
                            </span>
                            <span
                                v-else
                                class="rounded-full bg-emerald-700 px-2.5 py-0.5 text-xs font-semibold text-emerald-100"
                            >
                                ✅ Sin multas
                            </span>
                        </template>
                        <span
                            :class="rtvInfo.clasesHeader"
                            class="rounded-full px-2.5 py-0.5 text-xs font-bold"
                        >
                            {{ rtvInfo.etiqueta }}
                        </span>
                        <span
                            v-if="vehiculo.tipo_contrato_nombre"
                            class="rounded-full bg-indigo-700 px-2.5 py-0.5 text-xs font-semibold text-indigo-100"
                        >
                            Contrato: {{ vehiculo.tipo_contrato_nombre }}
                        </span>
                        <span
                            v-if="vehiculo.contrato_pendiente"
                            class="rounded-full bg-amber-500 px-2.5 py-0.5 text-xs font-bold text-gray-900"
                        >
                            📄 Contrato pendiente
                        </span>
                    </div>
                    <h3 class="mt-1.5 truncate text-lg font-extrabold sm:text-2xl">
                        {{ vehiculo.marca?.nombre }} {{ vehiculo.modelo }}
                        <span class="font-normal text-yellow-400">({{ vehiculo.anio }})</span>
                    </h3>
                    <p class="mt-0.5 text-[11px] text-gray-400">
                        Ingresado al sistema: {{ formatearFecha(vehiculo.created_at) }}
                    </p>
                </div>
                <div class="flex shrink-0 items-center gap-2">
                    <button
                        v-if="puedeSolicitarAnulacion"
                        type="button"
                        class="rounded-lg border border-red-400/70 bg-red-600/90 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-red-700"
                        @click="modalSolicitarAnulacion = true"
                    >
                        Anular vehículo
                    </button>
                    <button
                        type="button"
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-gray-800 text-xl font-bold text-gray-300 transition hover:bg-gray-700 hover:text-white"
                        title="Cerrar (Esc)"
                        @click="emit('close')"
                    >
                        &times;
                    </button>
                </div>
            </div>

            <!-- Banner de solicitud de anulación en curso -->
            <div
                v-if="solicitudAnulacionActiva"
                class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b px-4 py-2.5 text-xs sm:px-6"
                :class="solicitudAnulacionActiva.estado === 'pendiente_admin'
                    ? 'border-red-200 bg-red-50 text-red-950'
                    : 'border-amber-200 bg-amber-50 text-amber-950'"
            >
                <div class="min-w-0 space-y-0.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold uppercase"
                            :class="solicitudAnulacionActiva.estado === 'pendiente_admin'
                                ? 'border-red-400 bg-red-100 text-red-900'
                                : 'border-amber-400 bg-amber-100 text-amber-900'"
                        >
                            {{
                                solicitudAnulacionActiva.estado === 'pendiente_admin'
                                    ? 'Anulación pendiente: Administrador'
                                    : 'Anulación pendiente: Contabilidad'
                            }}
                        </span>
                        <span class="text-[11px]">
                            Solicitado por <strong>{{ solicitudAnulacionActiva.solicitante_nombre }}</strong>
                            ({{ solicitudAnulacionActiva.solicitado_en }})
                        </span>
                        <span v-if="solicitudAnulacionActiva.aprobado_contabilidad_nombre" class="text-[11px] text-emerald-800">
                            · ✓ Aprobado por Contabilidad: <strong>{{ solicitudAnulacionActiva.aprobado_contabilidad_nombre }}</strong>
                        </span>
                    </div>
                    <p class="text-[11px]">
                        <strong>Motivo:</strong> {{ solicitudAnulacionActiva.motivo }}
                    </p>
                </div>

                <div v-if="puedeAprobarORechazarAnulacion" class="flex shrink-0 items-center gap-2">
                    <button
                        type="button"
                        :disabled="procesandoAnulacion"
                        class="rounded-md bg-emerald-700 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        @click="aprobarAnulacionEtapaActual"
                    >
                        {{
                            solicitudAnulacionActiva.estado === 'pendiente_admin'
                                ? 'Aprobar e inactivar'
                                : 'Aprobar (Contabilidad)'
                        }}
                    </button>
                    <button
                        type="button"
                        :disabled="procesandoAnulacion"
                        class="rounded-md border border-red-300 bg-white px-3 py-1.5 text-[11px] font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                        @click="modalRechazarAnulacion = true"
                    >
                        Rechazar
                    </button>
                </div>
            </div>

            <!-- Barra horizontal móvil / tablet (< lg) -->
            <nav
                ref="mobileNavContainer"
                aria-label="Secciones del expediente"
                class="flex shrink-0 items-center gap-1.5 overflow-x-auto border-b border-gray-200 bg-gray-50 px-3 py-2 lg:hidden"
            >
                <button
                    v-for="sec in seccionesNavegacion"
                    :key="sec.id"
                    type="button"
                    :data-nav-id="sec.id"
                    class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full border px-3 py-1.5 text-xs font-semibold transition"
                    :class="
                        seccionActiva === sec.id
                            ? 'border-yellow-500 bg-gray-900 text-yellow-400 shadow-xs'
                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                    "
                    @click="irASeccion(sec.id)"
                >
                    <span class="h-2 w-2 shrink-0 rounded-full" :class="colorPuntoEstado(sec.estado)" />
                    <span>{{ sec.icono }} {{ sec.titulo }}</span>
                </button>
            </nav>

            <!-- Cuerpo 2 columnas en escritorio (lg+) -->
            <div class="flex flex-1 flex-col overflow-hidden lg:flex-row">
                <!-- Barra lateral fija de navegación (solo escritorio >= lg) -->
                <aside
                    aria-label="Índice del expediente"
                    class="hidden w-64 shrink-0 flex-col overflow-y-auto border-r border-gray-200 bg-gray-50/95 p-3 lg:flex"
                >
                    <p class="px-2 pb-2 text-[10px] font-extrabold uppercase tracking-wider text-gray-500">
                        Secciones del Expediente
                    </p>
                    <ul class="space-y-1">
                        <li v-for="(sec, index) in seccionesNavegacion" :key="sec.id">
                            <button
                                type="button"
                                class="flex w-full items-center justify-between gap-2 rounded-r-lg border-l-4 px-2.5 py-2 text-left text-xs transition"
                                :class="
                                    seccionActiva === sec.id
                                        ? 'border-yellow-500 bg-yellow-50/90 font-bold text-gray-900 shadow-xs'
                                        : 'border-transparent text-gray-600 hover:bg-gray-100 hover:text-gray-900'
                                "
                                @click="irASeccion(sec.id)"
                            >
                                <span class="flex min-w-0 items-center gap-2 truncate">
                                    <span class="text-[11px] text-gray-400">{{ index + 1 }}.</span>
                                    <span class="truncate">{{ sec.icono }} {{ sec.titulo }}</span>
                                </span>
                                <span
                                    class="h-2 w-2 shrink-0 rounded-full"
                                    :class="colorPuntoEstado(sec.estado)"
                                />
                            </button>
                        </li>
                    </ul>
                </aside>

                <!-- Panel principal scrolleable -->
                <div
                    ref="scrollContainer"
                    class="flex-1 space-y-5 overflow-y-auto scroll-smooth p-4 sm:p-6"
                >
                    <div
                        v-if="success"
                        role="status"
                        class="rounded-md border border-green-200 bg-green-50 p-3 text-xs font-semibold text-green-800"
                    >
                        {{ success }}
                    </div>

                    <!-- Alerta crítica: Validación de Documentos pendiente -->
                    <div
                        v-if="pendienteValidacionDocumentos"
                        role="alert"
                        class="rounded-lg border-2 border-red-400 bg-red-50 px-4 py-3 text-xs text-red-900 shadow-sm"
                    >
                        <p class="font-extrabold text-red-800">
                            ⚠️ Pendiente aprobar filtros en Validación de Documentos — No habilitado para venta
                        </p>
                        <p class="mt-0.5 text-red-700">
                            Este vehículo aún no ha aprobado todos los filtros documentales y legales. Debe aprobarse primero en el módulo de Validación de Documentos para habilitar su venta o reserva.
                        </p>
                    </div>

                    <!-- Alerta crítica: Matrícula anual caducada según último dígito de placa -->
                    <div
                        v-if="matriculaCaducada"
                        role="alert"
                        class="rounded-lg border-2 border-red-400 bg-red-50 px-4 py-3 text-xs text-red-900 shadow-sm"
                    >
                        <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                            <div>
                                <p class="font-extrabold text-red-800">
                                    🚨 Matrícula caducada — Hay que pagar
                                </p>
                                <p class="mt-0.5 text-red-700">
                                    {{ matriculaAlertaInfo.mensaje || `La matrícula del año ${matriculaAlertaInfo.anio_actual || ''} venció según el calendario oficial por último dígito de placa.` }}
                                </p>
                            </div>

                            <form
                                v-if="puedeVerDatosFinancieros"
                                class="flex shrink-0 flex-wrap items-center gap-2"
                                @submit.prevent="marcarMatriculaPagada"
                            >
                                <input
                                    v-model="formMatriculaPagada.costo_matricula"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    placeholder="Costo $ (opc.)"
                                    class="w-32 rounded-md border-red-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-gray-900 shadow-sm focus:border-emerald-500 focus:ring-emerald-500"
                                />
                                <button
                                    type="submit"
                                    :disabled="formMatriculaPagada.processing"
                                    class="rounded-md bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white shadow-sm hover:bg-emerald-800 disabled:opacity-50"
                                >
                                    {{ formMatriculaPagada.processing ? 'Guardando...' : '✓ Marcar matrícula pagada' }}
                                </button>
                            </form>
                        </div>
                    </div>

                    <div
                        v-if="vehiculo.imagen_url"
                        id="sec-foto"
                        class="scroll-mt-4 overflow-hidden rounded-lg border border-gray-200 bg-gray-50"
                    >
                        <img
                            :src="vehiculo.imagen_url"
                            :alt="`Imagen de ${vehiculo.marca?.nombre ?? ''} ${vehiculo.modelo}`"
                            class="max-h-64 w-full object-contain"
                        />
                    </div>

                    <div id="sec-info" class="scroll-mt-4">
                        <DetalleInformacionGeneral
                            :vehiculo="vehiculo"
                            :puede-ver-datos-financieros="puedeVerDatosFinancieros"
                            :puede-subir-contrato="puedeSubirContrato"
                        />
                    </div>

                    <!-- DATOS DEL CLIENTE VENDEDOR -->
                    <section
                        v-if="puedeVerDatosFinancieros && vehiculo.cliente_vendedor"
                        id="sec-vendedor"
                        class="scroll-mt-4 overflow-hidden rounded-lg border border-indigo-200 bg-white"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-200 bg-indigo-50 px-4 py-3">
                            <h4 class="text-sm font-bold uppercase tracking-wide text-indigo-950">
                                Cliente Vendedor (Origen de Adquisición)
                            </h4>
                            <span class="rounded-full bg-indigo-100 px-2.5 py-0.5 text-xs font-bold text-indigo-800">
                                Tipo: {{ vehiculo.cliente_vendedor.tipo_cliente?.nombre || vehiculo.cliente_vendedor.tipo_cliente || 'Vendedor' }}
                            </span>
                        </div>
                        <div class="grid grid-cols-1 gap-4 p-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <span class="block text-xs font-semibold uppercase text-gray-500">Nombre completo</span>
                                <span class="font-bold text-gray-900">{{ vehiculo.cliente_vendedor.nombre_completo }}</span>
                            </div>
                            <div>
                                <span class="block text-xs font-semibold uppercase text-gray-500">Cédula / RUC</span>
                                <span class="font-mono font-bold text-gray-900">{{ vehiculo.cliente_vendedor.cedula }}</span>
                            </div>
                            <div>
                                <span class="block text-xs font-semibold uppercase text-gray-500">Teléfono</span>
                                <span class="text-gray-800">{{ vehiculo.cliente_vendedor.telefono || 'No registrado' }}</span>
                            </div>
                            <div>
                                <span class="block text-xs font-semibold uppercase text-gray-500">Dirección</span>
                                <span class="text-gray-800">{{ vehiculo.cliente_vendedor.direccion || 'No registrada' }}</span>
                            </div>
                        </div>
                    </section>

                    <div id="sec-documentos" class="scroll-mt-4">
                        <DetalleExpedienteDocumental
                            :vehiculo="vehiculo"
                            @placa-actualizada="(nuevaPlaca) => emit('placa-actualizada', nuevaPlaca)"
                        />
                    </div>

                    <div
                        v-if="usuarioActual?.es_admin || usuarioActual?.es_administrativo"
                        id="sec-tramites-admin"
                        class="scroll-mt-4"
                    >
                        <SeccionTramitesAdministrativos :vehiculo="vehiculo" />
                    </div>

                    <div v-if="esMetodoEmpresaONuevo" id="sec-llaves" class="scroll-mt-4">
                        <DetalleGestionLlaves :vehiculo="vehiculo" />
                    </div>

                    <div id="sec-precio" class="scroll-mt-4">
                        <DetallePrecioVenta
                            :vehiculo="vehiculo"
                            :es-admin="Boolean(usuarioActual?.es_admin)"
                        />
                    </div>

                    <div v-if="puedeVerDatosFinancieros" id="sec-multas" class="scroll-mt-4">
                        <DetalleMultasVehiculo :vehiculo="vehiculo" />
                    </div>

                    <div v-if="mostrarCustodiaDocumentos" id="sec-custodia-docs" class="scroll-mt-4">
                        <DetalleCustodiaDocumentos
                            :vehiculo="vehiculo"
                            :patios="patios"
                            :usuarios="usuarios"
                            :usuario-actual="usuarioActual"
                        />
                    </div>

                    <div v-if="puedeGestionarCustodiaPatio" id="sec-custodia-herramientas" class="scroll-mt-4">
                        <DetalleCustodiaHerramientas
                            :vehiculo="vehiculo"
                            :patios="patios"
                            :usuarios="usuarios"
                            :usuario-actual="usuarioActual"
                        />
                    </div>

                    <div v-if="mostrarRecepcionDocumentacionVenta" id="sec-recepcion-venta" class="scroll-mt-4">
                        <DetalleRecepcionDocumentacionVenta :vehiculo="vehiculo" />
                    </div>

                    <div v-if="puedeTransferirPatio" id="sec-transferencia" class="scroll-mt-4">
                        <DetalleTransferenciaPatio
                            :vehiculo="vehiculo"
                            :patios="patios"
                            :usuarios="usuarios"
                        />
                    </div>

                    <div v-if="puedeVerDatosFinancieros" id="sec-pagos" class="scroll-mt-4">
                        <DetallePagosVehiculo :vehiculo="vehiculo" />
                    </div>
                </div>
            </div>

            <!-- Pie fijo -->
            <div class="shrink-0 space-y-2.5 border-t border-gray-200 bg-gray-50 px-4 py-3 sm:px-6 sm:py-4">
                <div
                    v-if="errorVenta"
                    role="alert"
                    class="flex items-start justify-between gap-2 rounded-md border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs font-semibold text-red-800"
                >
                    <span>⚠️ {{ errorVenta }}</span>
                    <button
                        type="button"
                        class="shrink-0 text-red-600 hover:text-red-900"
                        @click="errorVenta = ''"
                    >
                        ✕
                    </button>
                </div>
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <button
                        v-if="puedeUsarVentas"
                        type="button"
                        :disabled="!puedeIniciarVenta"
                        :title="pendienteValidacionDocumentos
                            ? 'Debe aprobar primero los filtros en Validación de Documentos'
                            : puedeIniciarVenta
                                ? 'Iniciar proceso de venta o reserva'
                                : `Solo disponible cuando el estado del vehículo es «Disponible» o «En Inventario» (actual: ${vehiculo.estado?.nombre || 'N/D'})`"
                        class="rounded-md bg-yellow-500 px-5 py-2 text-sm font-bold text-black shadow-xs transition hover:bg-yellow-400 disabled:cursor-not-allowed disabled:opacity-40"
                        @click="solicitarConfirmacionVenta"
                    >
                        {{ pendienteValidacionDocumentos ? '🔒 Venta bloqueada (Validación pendiente)' : 'Vender' }}
                    </button>
                    <button
                        type="button"
                        class="rounded-md bg-gray-800 px-5 py-2 text-sm font-semibold text-white transition hover:bg-gray-900"
                        @click="emit('close')"
                    >
                        Cerrar Expediente
                    </button>
                </div>
            </div>
        </div>

        <!-- Cuadro emergente de confirmación de venta -->
        <div
            v-if="mostrarConfirmacionVenta"
            class="fixed inset-0 z-60 flex items-center justify-center bg-black/60 p-4"
            @click.self="mostrarConfirmacionVenta = false"
        >
            <div
                role="dialog"
                aria-modal="true"
                class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl"
            >
                <div class="border-b-4 border-yellow-500 bg-gray-900 px-5 py-4 text-white">
                    <h4 class="text-base font-extrabold">Confirmar inicio de venta</h4>
                    <p class="mt-0.5 text-xs text-gray-300">
                        {{ vehiculo.marca?.nombre }} {{ vehiculo.modelo }} ({{ vehiculo.anio }}) · Placa {{ vehiculo.id_vehiculo }}
                    </p>
                </div>
                <div class="space-y-2 p-5 text-sm text-gray-700">
                    <p class="font-semibold text-gray-900">
                        ¿Deseas abrir el proceso de venta o reserva para este vehículo?
                    </p>
                    <p class="text-xs text-gray-600">
                        Se creará un registro asignado a tu usuario en <strong>Mis Ventas</strong> donde podrás registrar al cliente comprador, definir si es Reserva o Venta, solicitar descuentos y subir los comprobantes de pago.
                    </p>
                </div>
                <div class="flex items-center justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3">
                    <button
                        type="button"
                        :disabled="iniciandoVenta"
                        class="rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                        @click="mostrarConfirmacionVenta = false"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        :disabled="iniciandoVenta"
                        class="rounded-md bg-yellow-500 px-4 py-2 text-xs font-bold text-black hover:bg-yellow-400 disabled:opacity-50"
                        @click="iniciarProcesoVenta"
                    >
                        {{ iniciandoVenta ? 'Iniciando...' : 'Sí, iniciar venta' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Modal Solicitar Anulación de Vehículo -->
        <div
            v-if="modalSolicitarAnulacion"
            class="fixed inset-0 z-[60] flex items-center justify-center bg-black/70 p-4"
            @click.self="modalSolicitarAnulacion = false"
        >
            <div class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-red-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h4 class="text-sm font-extrabold text-red-300">
                            Solicitar anulación — {{ vehiculo.id_vehiculo }}
                        </h4>
                        <p class="text-[11px] text-gray-300">
                            Requiere doble aprobación: 1.º Contabilidad y 2.º Administrador.
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="modalSolicitarAnulacion = false">
                        &times;
                    </button>
                </div>
                <form class="space-y-4 p-5" @submit.prevent="enviarSolicitudAnulacion">
                    <div>
                        <label for="anulacion-motivo" class="block text-xs font-bold text-gray-700">
                            Motivo de anulación *
                        </label>
                        <textarea
                            id="anulacion-motivo"
                            v-model="anulacionForm.motivo"
                            rows="3"
                            required
                            minlength="5"
                            maxlength="2000"
                            placeholder="Explica por qué debe anularse este vehículo del inventario..."
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-red-500 focus:ring-red-500"
                        />
                        <p v-if="anulacionForm.errors.motivo" class="mt-1 text-xs font-bold text-red-600">
                            {{ anulacionForm.errors.motivo }}
                        </p>
                        <p v-if="anulacionForm.errors.vehiculo" class="mt-1 text-xs font-bold text-red-600">
                            {{ anulacionForm.errors.vehiculo }}
                        </p>
                    </div>
                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="modalSolicitarAnulacion = false"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="anulacionForm.processing"
                            class="rounded-md bg-red-600 px-4 py-1.5 text-xs font-bold text-white hover:bg-red-700 disabled:opacity-50"
                        >
                            {{ anulacionForm.processing ? 'Enviando...' : 'Enviar solicitud' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Rechazar Solicitud de Anulación -->
        <div
            v-if="modalRechazarAnulacion"
            class="fixed inset-0 z-[60] flex items-center justify-center bg-black/70 p-4"
            @click.self="modalRechazarAnulacion = false"
        >
            <div class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-gray-500 bg-gray-900 px-5 py-3.5 text-white">
                    <h4 class="text-sm font-extrabold text-yellow-400">
                        Rechazar solicitud de anulación — {{ vehiculo.id_vehiculo }}
                    </h4>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="modalRechazarAnulacion = false">
                        &times;
                    </button>
                </div>
                <form class="space-y-4 p-5" @submit.prevent="enviarRechazoAnulacion">
                    <div>
                        <label for="anulacion-rechazo-obs" class="block text-xs font-bold text-gray-700">
                            Observación del rechazo (opcional)
                        </label>
                        <textarea
                            id="anulacion-rechazo-obs"
                            v-model="rechazoAnulacionForm.observacion_rechazo"
                            rows="3"
                            maxlength="1000"
                            placeholder="Indica por qué el vehículo debe permanecer activo..."
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="modalRechazarAnulacion = false"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="rechazoAnulacionForm.processing"
                            class="rounded-md bg-gray-900 px-4 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                        >
                            {{ rechazoAnulacionForm.processing ? 'Rechazando...' : 'Confirmar rechazo' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
