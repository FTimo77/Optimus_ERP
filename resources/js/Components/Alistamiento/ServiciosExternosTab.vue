<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import LectorFacturaIA from '@/Components/Contabilidad/LectorFacturaIA.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    servicios: {
        type: Array,
        default: () => [],
    },
    proveedoresGenerales: {
        type: Array,
        default: () => [],
    },
    proveedoresAlistamientoCatalogo: {
        type: Array,
        default: () => [],
    },
    responsablesTraslado: {
        type: Array,
        default: () => [],
    },
    patios: {
        type: Array,
        default: () => [],
    },
    resumen: {
        type: Object,
        default: () => ({ pendientes: 0, completados: 0, total: 0, monto_total: 0 }),
    },
});

const filtro = ref('pendiente');
const filtroTipoServicio = ref('');
const busqueda = ref('');
const servicioActivoId = ref(null);
const selectorProveedorUnificado = ref('');

const servicioActivo = computed(() =>
    servicioActivoId.value === null
        ? null
        : props.servicios.find((s) => Number(s.id) === Number(servicioActivoId.value)) || null,
);

const catalogoFallosElectricos = [
    'Luces',
    'Batería',
    'Elevavidrios',
    'Alertas tablero',
    'Aire acondicionado',
    'Sistema de arranque',
];

const electricoForm = useForm({
    todo_electrico_ok: true,
    fallos_electricos: [],
    fallos_electricos_detalle: '',
});

const toggleFalloElectrico = (nombreFallo) => {
    const idx = electricoForm.fallos_electricos.indexOf(nombreFallo);
    if (idx === -1) {
        electricoForm.fallos_electricos.push(nombreFallo);
    } else {
        electricoForm.fallos_electricos.splice(idx, 1);
    }
};

const onChangeTodoElectrico = () => {
    if (electricoForm.todo_electrico_ok) {
        electricoForm.fallos_electricos = [];
        electricoForm.fallos_electricos_detalle = '';
    }
};

const guardarVerificacionElectrica = () => {
    if (!servicioActivo.value || electricoForm.processing) return;

    electricoForm.post(route('alistamiento.servicios.checklist-electrico', servicioActivo.value.id), {
        preserveScroll: true,
    });
};

const liquidarForm = useForm({
    proveedor_id: '',
    proveedor_alistamiento_id: '',
    valor_servicio: '',
    numero_factura: '',
    archivo_factura: null,
    archivo_comprobante: null,
    fecha_comprobante: '',
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    observaciones: '',
});

const tiposServicioDisponibles = computed(() => {
    const mapa = new Set();
    for (const s of props.servicios) {
        if (s.categoria_item) {
            mapa.add(s.categoria_item);
        }
    }
    return Array.from(mapa).sort((a, b) => a.localeCompare(b));
});

const estiloEspecialidad = (srv) => {
    const texto = `${srv.tipo_orden || ''} ${srv.categoria_item || ''} ${srv.servicio_titulo || ''}`.toLowerCase();

    if (texto.includes('lavander') || texto.includes('limpieza') || texto.includes('pulid') || texto.includes('detail')) {
        return {
            icono: '✨',
            badge: 'border-sky-300 bg-sky-100 text-sky-900',
            bordeIzq: 'border-l-sky-500',
            etiqueta: srv.categoria_item || 'Lavandería / Detailing',
        };
    }
    if (texto.includes('pintur') || texto.includes('latoner') || texto.includes('endereza')) {
        return {
            icono: '🎨',
            badge: 'border-orange-300 bg-orange-100 text-orange-900',
            bordeIzq: 'border-l-orange-500',
            etiqueta: srv.categoria_item || 'Pintura / Latonería',
        };
    }
    if (texto.includes('tapicer') || texto.includes('volante') || texto.includes('plástic') || texto.includes('plastic')) {
        return {
            icono: '🪡',
            badge: 'border-indigo-300 bg-indigo-100 text-indigo-900',
            bordeIzq: 'border-l-indigo-500',
            etiqueta: srv.categoria_item || 'Tapicería / Estética',
        };
    }
    if (texto.includes('placa')) {
        return {
            icono: '🪪',
            badge: 'border-violet-300 bg-violet-100 text-violet-900',
            bordeIzq: 'border-l-violet-500',
            etiqueta: srv.categoria_item || 'Placas',
        };
    }
    if (texto.includes('eléctric') || texto.includes('electric')) {
        return {
            icono: '⚡',
            badge: 'border-amber-300 bg-amber-100 text-amber-900',
            bordeIzq: 'border-l-amber-500',
            etiqueta: srv.categoria_item || 'Sistema Eléctrico',
        };
    }
    return {
        icono: '⚙️',
        badge: 'border-emerald-300 bg-emerald-100 text-emerald-900',
        bordeIzq: 'border-l-emerald-600',
        etiqueta: srv.categoria_item || 'Mecánica / Taller',
    };
};

const serviciosFiltrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.servicios.filter((s) => {
        if (filtro.value === 'pendiente' && s.completado) return false;
        if (filtro.value === 'completado' && !s.completado) return false;
        if (filtroTipoServicio.value && s.categoria_item !== filtroTipoServicio.value) return false;

        if (!q) return true;

        return [
            s.placa,
            s.marca,
            s.modelo,
            s.servicio_titulo,
            s.servicio_detalle,
            s.categoria_item,
            s.origen,
            s.proveedor_nombre,
        ]
            .filter(Boolean)
            .some((campo) => String(campo).toLowerCase().includes(q));
    });
});

const abrirModalLiquidar = (srv) => {
    servicioActivoId.value = srv.id;
    liquidarForm.reset();
    liquidarForm.clearErrors();

    const datosElec = srv.checklist_electrico_datos || {};
    electricoForm.clearErrors();
    electricoForm.todo_electrico_ok = datosElec.todo_electrico_ok ?? true;
    electricoForm.fallos_electricos = Array.isArray(datosElec.fallos_electricos)
        ? [...datosElec.fallos_electricos]
        : [];
    electricoForm.fallos_electricos_detalle = datosElec.fallos_electricos_detalle || '';

    if (srv.proveedor_alistamiento_id) {
        selectorProveedorUnificado.value = `alist:${srv.proveedor_alistamiento_id}`;
        liquidarForm.proveedor_alistamiento_id = srv.proveedor_alistamiento_id;
    } else if (srv.proveedor_id) {
        selectorProveedorUnificado.value = `gen:${srv.proveedor_id}`;
        liquidarForm.proveedor_id = srv.proveedor_id;
    } else {
        selectorProveedorUnificado.value = '';
    }

    if (srv.monto_estimado !== null && srv.monto_estimado !== undefined) {
        liquidarForm.valor_servicio = Number(srv.monto_estimado).toFixed(2);
    }
    liquidarForm.observaciones = srv.observaciones || '';
};

const cerrarModalLiquidar = () => {
    if (liquidarForm.processing || electricoForm.processing) return;
    servicioActivoId.value = null;
};

const alCambiarProveedor = () => {
    const val = selectorProveedorUnificado.value || '';
    if (val.startsWith('alist:')) {
        liquidarForm.proveedor_alistamiento_id = val.replace('alist:', '');
        liquidarForm.proveedor_id = '';
    } else if (val.startsWith('gen:')) {
        liquidarForm.proveedor_id = val.replace('gen:', '');
        liquidarForm.proveedor_alistamiento_id = '';
    } else {
        liquidarForm.proveedor_id = '';
        liquidarForm.proveedor_alistamiento_id = '';
    }
};

const alSeleccionarFactura = (e) => {
    const file = e.target.files?.[0] || null;
    liquidarForm.archivo_factura = file;
};

const enviarLiquidacion = () => {
    if (!servicioActivo.value || !servicioActivo.value.checklist_electrico_completado || liquidarForm.processing) return;

    liquidarForm.post(route('alistamiento.servicios.completar', servicioActivo.value.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            servicioActivoId.value = null;
        },
    });
};

const formatearMoneda = (valor) => {
    const n = Number(valor || 0);
    return `$${n.toLocaleString('es-EC', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
};

// ==========================================
// CONTROL DE EXCLUSIVIDAD Y TRASLADO FÍSICO
// ==========================================
const servicioEnProcesoPorPlaca = computed(() => {
    const mapa = {};
    for (const s of props.servicios || []) {
        const estadoSrv = s.estado_servicio || (s.completado ? 'completado' : 'solicitado');
        if (estadoSrv === 'en_proceso' && s.placa) {
            mapa[s.placa] = s;
        }
    }
    return mapa;
});

const otroServicioEnProceso = (srv) => {
    const activo = servicioEnProcesoPorPlaca.value[srv.placa];
    if (!activo || Number(activo.id) === Number(srv.id)) {
        return null;
    }
    return activo;
};

const estadoServicioEfectivo = (srv) =>
    srv.estado_servicio || (srv.completado ? 'completado' : 'solicitado');

const etiquetaEstadoTraslado = (estado) =>
    ({
        pendiente_aprobacion: 'Pendiente aprobación',
        autorizado_en_traslado: 'En traslado',
        completado: 'Entregado',
        rechazado: 'Rechazado',
    })[estado] || estado;

// Modal Iniciar / Marcar en proceso
const servicioIniciar = ref(null);
const iniciarForm = useForm({
    proveedor_id: '',
    responsable_traslado_id: '',
    observaciones: '',
});

const proveedorNombreIniciar = computed(() => {
    if (iniciarForm.proveedor_id) {
        const found = props.proveedoresGenerales.find(
            (p) => Number(p.id_proveedor) === Number(iniciarForm.proveedor_id),
        );
        if (found) return found.nombre;
    }
    return servicioIniciar.value?.proveedor_nombre || '';
});

const destinoDinamicoIniciar = computed(() => {
    const prov = proveedorNombreIniciar.value;
    const srvNombre = servicioIniciar.value?.categoria_item || servicioIniciar.value?.servicio_titulo || 'Servicio';
    if (!prov) return 'Selecciona un proveedor para generar el destino';
    return `${prov} - ${srvNombre}`;
});

const abrirModalIniciar = (srv) => {
    if (otroServicioEnProceso(srv)) return;
    servicioIniciar.value = srv;
    iniciarForm.reset();
    iniciarForm.clearErrors();
    iniciarForm.proveedor_id = srv.proveedor_id ? Number(srv.proveedor_id) : '';
    iniciarForm.observaciones = srv.observaciones || '';
};

const enviarIniciarProceso = () => {
    if (!servicioIniciar.value || iniciarForm.processing) return;
    iniciarForm.post(route('alistamiento.servicios.iniciar-proceso', servicioIniciar.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            servicioIniciar.value = null;
        },
    });
};

// Modal Finalizar Servicio (con retorno opcional)
const servicioFinalizar = ref(null);
const finalizarForm = useForm({
    generar_movimiento_retorno: false,
    destino_retorno_id: '',
    responsable_traslado_id: '',
    observaciones: '',
});

const abrirModalFinalizar = (srv) => {
    servicioFinalizar.value = srv;
    finalizarForm.reset();
    finalizarForm.clearErrors();
    const patioAlist = (props.patios || []).find(
        (p) => String(p.nombre || '').toLowerCase() === 'alistamiento',
    );
    finalizarForm.destino_retorno_id = patioAlist ? Number(patioAlist.id_patio) : '';
};

const enviarFinalizarProceso = () => {
    if (!servicioFinalizar.value || finalizarForm.processing) return;
    finalizarForm.post(route('alistamiento.servicios.finalizar-proceso', servicioFinalizar.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            servicioFinalizar.value = null;
        },
    });
};
</script>

<template>
    <div class="space-y-4">
        <!-- Cabecera compacta con contadores interactivos y filtros rápidos -->
        <div class="rounded-2xl border border-gray-200 bg-white p-4 shadow-xs">
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        @click="filtro = 'pendiente'"
                        class="inline-flex items-center gap-2 rounded-xl border px-3.5 py-2 text-xs font-extrabold transition"
                        :class="
                            filtro === 'pendiente'
                                ? 'border-amber-500 bg-amber-50 text-amber-950 ring-2 ring-amber-200'
                                : 'border-gray-200 bg-gray-50 text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>⏳ Pendientes</span>
                        <span class="rounded-full bg-amber-500 px-2 py-0.5 text-[11px] font-black text-white">
                            {{ resumen.pendientes }}
                        </span>
                    </button>

                    <button
                        type="button"
                        @click="filtro = 'completado'"
                        class="inline-flex items-center gap-2 rounded-xl border px-3.5 py-2 text-xs font-extrabold transition"
                        :class="
                            filtro === 'completado'
                                ? 'border-emerald-500 bg-emerald-50 text-emerald-950 ring-2 ring-emerald-200'
                                : 'border-gray-200 bg-gray-50 text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>✓ Completados</span>
                        <span class="rounded-full bg-emerald-600 px-2 py-0.5 text-[11px] font-black text-white">
                            {{ resumen.completados }}
                        </span>
                    </button>

                    <button
                        type="button"
                        @click="filtro = 'todos'"
                        class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-xs font-bold transition"
                        :class="
                            filtro === 'todos'
                                ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'
                        "
                    >
                        <span>Todos ({{ resumen.total }})</span>
                    </button>

                    <span class="hidden rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-xs font-bold text-gray-700 xl:inline-flex">
                        💰 Invertido: <strong class="ml-1 text-gray-950">{{ formatearMoneda(resumen.monto_total) }}</strong>
                    </span>
                </div>

                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <input
                        v-model="busqueda"
                        type="search"
                        placeholder="Buscar placa, vehículo o detalle..."
                        class="w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500 sm:w-56"
                    />
                    <select
                        v-model="filtroTipoServicio"
                        class="w-full rounded-lg border-gray-300 text-xs font-semibold text-gray-700 shadow-xs focus:border-yellow-500 focus:ring-yellow-500 sm:w-48"
                    >
                        <option value="">Todos los tipos de servicio</option>
                        <option v-for="tipo in tiposServicioDisponibles" :key="tipo" :value="tipo">
                            {{ tipo }}
                        </option>
                    </select>
                </div>
            </div>
        </div>

        <!-- Estado vacío -->
        <div
            v-if="serviciosFiltrados.length === 0"
            class="rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center"
        >
            <p class="text-sm font-bold text-gray-700">
                No hay servicios externos en este filtro.
            </p>
            <p class="mt-1 text-xs text-gray-500">
                Al marcar servicios en la Etapa 1 o en la recepción del Conductor (tapicería, pintura, volantes, placas, eléctricos o mecánicos), aparecerán aquí listos para asignar proveedor y liquidar.
            </p>
        </div>

        <!-- Tarjetas Visuales Escaneables por Servicio -->
        <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <article
                v-for="srv in serviciosFiltrados"
                :key="srv.id"
                class="flex flex-col justify-between overflow-hidden rounded-2xl border border-gray-200 border-l-4 bg-white p-4 shadow-xs transition hover:shadow-md"
                :class="estiloEspecialidad(srv).bordeIzq"
            >
                <div class="space-y-3">
                    <!-- Fila 1: Identificación del vehículo + Estado visual -->
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded-md bg-gray-900 px-2.5 py-1 font-mono text-xs font-extrabold tracking-wide text-white shadow-2xs">
                                {{ srv.placa }}
                            </span>
                            <div>
                                <p class="text-sm font-extrabold leading-tight text-gray-900">
                                    {{ srv.marca }} {{ srv.modelo }}<span v-if="srv.anio" class="font-semibold text-gray-500"> ({{ srv.anio }})</span>
                                </p>
                                <p class="text-[11px] text-gray-500">
                                    <span v-if="srv.color">{{ srv.color }} · </span>
                                    <span>{{ srv.clase_vehiculo || 'Vehículo' }}</span>
                                </p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                v-if="estadoServicioEfectivo(srv) === 'completado'"
                                class="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-extrabold text-emerald-800"
                            >
                                ✓ {{ srv.completado ? `Completado · ${formatearMoneda(srv.valor_servicio)}` : 'Completado (por liquidar)' }}
                            </span>
                            <span
                                v-else-if="estadoServicioEfectivo(srv) === 'en_proceso'"
                                class="inline-flex items-center gap-1 rounded-full border border-sky-400 bg-sky-100 px-2.5 py-1 text-[11px] font-extrabold text-sky-950"
                            >
                                ⚙ En proceso
                            </span>
                            <span
                                v-else
                                class="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2.5 py-1 text-[11px] font-extrabold text-amber-900"
                            >
                                ⏳ Solicitado
                            </span>
                        </div>
                    </div>

                    <!-- Fila 2: Badge destacado del Servicio a Ejecutar + Detalle específico -->
                    <div class="rounded-xl border border-gray-100 bg-gray-50/90 p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-extrabold shadow-2xs"
                                :class="estiloEspecialidad(srv).badge"
                            >
                                <span class="text-sm leading-none">{{ estiloEspecialidad(srv).icono }}</span>
                                <span>{{ estiloEspecialidad(srv).etiqueta }}</span>
                            </span>
                            <span
                                v-if="srv.monto_estimado !== null && !srv.completado"
                                class="rounded-full border border-amber-200 bg-white px-2.5 py-0.5 text-[11px] font-bold text-amber-800"
                            >
                                Est. {{ formatearMoneda(srv.monto_estimado) }}
                            </span>
                        </div>

                        <h4 class="mt-2 text-sm font-black text-gray-950">
                            {{ srv.servicio_titulo }}
                        </h4>

                        <p
                            v-if="srv.servicio_detalle"
                            class="mt-1 rounded-lg border border-gray-200/80 bg-white px-2.5 py-1.5 text-xs leading-relaxed text-gray-700"
                        >
                            {{ srv.servicio_detalle }}
                        </p>

                        <!-- Badges extra de desglose (tapicería/esponja o placas) -->
                        <div
                            v-if="(srv.piezas_esponja > 0) || srv.tipo_trabajo_placa_etiqueta"
                            class="mt-2 flex flex-wrap gap-1.5"
                        >
                            <span
                                v-if="srv.cantidad_piezas > 0 && srv.piezas_esponja > 0"
                                class="rounded-md bg-indigo-50 px-2 py-0.5 text-[11px] font-bold text-indigo-800"
                            >
                                {{ srv.cantidad_piezas }} pza(s) tapicería + {{ srv.piezas_esponja }} pza(s) esponja
                            </span>
                            <span
                                v-if="srv.tipo_trabajo_placa_etiqueta"
                                class="rounded-md bg-violet-50 px-2 py-0.5 text-[11px] font-bold text-violet-800"
                            >
                                {{ srv.cantidad_placas }} placa(s) · {{ srv.tipo_trabajo_placa_etiqueta }}
                            </span>
                        </div>
                    </div>

                    <!-- Fila 3: Metadatos de origen, fecha y proveedor -->
                    <div class="grid grid-cols-1 gap-2 text-[11px] text-gray-600 sm:grid-cols-2">
                        <div class="flex items-center gap-1.5">
                            <span class="rounded bg-gray-100 px-2 py-0.5 font-bold text-gray-700">
                                📌 {{ srv.origen }}
                            </span>
                            <span class="text-gray-400">·</span>
                            <span>{{ srv.fecha_solicitud }}</span>
                        </div>
                        <div class="sm:text-right">
                            <span class="font-semibold text-gray-500">Proveedor:</span>
                            <strong class="ml-1 text-gray-900">{{ srv.proveedor_nombre || 'Sin asignar' }}</strong>
                            <span v-if="srv.numero_factura" class="ml-1.5 text-gray-500">
                                · Fact. <strong>{{ srv.numero_factura }}</strong>
                            </span>
                        </div>
                    </div>

                    <!-- Estado del traslado físico si tiene ubicacion_movimiento_id -->
                    <div
                        v-if="srv.ubicacion_movimiento_id"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-sky-200 bg-sky-50/70 px-3 py-2 text-[11px] text-sky-950"
                    >
                        <div>
                            <span class="font-extrabold">🚚 Traslado #{{ srv.ubicacion_movimiento_id }}:</span>
                            <span class="ml-1 font-semibold">{{ etiquetaEstadoTraslado(srv.ubicacion_movimiento_estado) }}</span>
                            <span v-if="srv.ubicacion_movimiento_destino" class="ml-1 text-sky-800">
                                · {{ srv.ubicacion_movimiento_destino }}
                            </span>
                        </div>
                        <Link
                            :href="route('ubicaciones.index')"
                            class="font-extrabold text-sky-800 underline hover:text-sky-950"
                        >
                            Ver en Ubicaciones →
                        </Link>
                    </div>

                    <!-- Alerta visual de exclusividad simultánea -->
                    <div
                        v-if="estadoServicioEfectivo(srv) === 'solicitado' && otroServicioEnProceso(srv)"
                        class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-bold text-amber-950"
                    >
                        🔒 Vehículo actualmente en servicio:
                        <strong>{{ otroServicioEnProceso(srv).servicio_titulo }}</strong> —
                        <strong>{{ otroServicioEnProceso(srv).proveedor_nombre || 'Proveedor asignado' }}</strong>
                    </div>
                </div>

                <!-- Pie de tarjeta: Acción directa -->
                <div class="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3">
                    <span class="text-[11px] text-gray-500">
                        <template v-if="srv.completado">
                            Liquidado por <strong>{{ srv.completado_por }}</strong> el {{ srv.completado_at }}
                        </template>
                        <template v-else>
                            Solicitado por <strong>{{ srv.solicitante_nombre }}</strong>
                        </template>
                    </span>

                    <div v-if="srv.completado" class="flex flex-wrap items-center gap-2">
                        <a
                            v-if="srv.factura_url"
                            :href="srv.factura_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-800 transition hover:bg-indigo-100"
                        >
                            📄 Ver Factura
                        </a>
                        <a
                            v-if="srv.comprobante_url"
                            :href="srv.comprobante_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-800 transition hover:bg-emerald-100"
                        >
                            🧾 Ver Comprobante
                        </a>
                    </div>

                    <div v-else class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-if="estadoServicioEfectivo(srv) === 'solicitado'"
                            type="button"
                            :disabled="Boolean(otroServicioEnProceso(srv))"
                            :title="
                                otroServicioEnProceso(srv)
                                    ? `Vehículo actualmente en servicio: ${otroServicioEnProceso(srv).servicio_titulo} — ${otroServicioEnProceso(srv).proveedor_nombre || 'Proveedor'}`
                                    : 'Iniciar servicio y generar movimiento físico al proveedor'
                            "
                            class="inline-flex items-center gap-1 rounded-lg bg-sky-700 px-3 py-2 text-xs font-extrabold text-white shadow-xs transition hover:bg-sky-800 disabled:cursor-not-allowed disabled:opacity-45"
                            @click="abrirModalIniciar(srv)"
                        >
                            ▶ Iniciar / Marcar en proceso
                        </button>

                        <button
                            v-if="estadoServicioEfectivo(srv) === 'en_proceso'"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-2 text-xs font-extrabold text-white shadow-xs transition hover:bg-emerald-700"
                            @click="abrirModalFinalizar(srv)"
                        >
                            ✅ Finalizar servicio
                        </button>

                        <button
                            type="button"
                            @click="abrirModalLiquidar(srv)"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                        >
                            <span>Liquidar</span>
                            <span>→</span>
                        </button>
                    </div>
                </div>
            </article>
        </div>

        <!-- Modal Iniciar Servicio y Movimiento Físico -->
        <div
            v-if="servicioIniciar"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 backdrop-blur-sm"
            @click.self="servicioIniciar = null"
        >
            <form
                class="w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-2xl"
                @submit.prevent="enviarIniciarProceso"
            >
                <div class="flex items-start justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                            {{ servicioIniciar.placa }}
                        </span>
                        <h3 class="mt-1 text-base font-extrabold">
                            ▶ Iniciar Servicio y Traslado Físico
                        </h3>
                        <p class="text-xs text-gray-300">
                            {{ servicioIniciar.servicio_titulo }} · {{ servicioIniciar.marca }} {{ servicioIniciar.modelo }}
                        </p>
                    </div>
                    <button
                        type="button"
                        class="text-gray-400 hover:text-white"
                        @click="servicioIniciar = null"
                    >
                        ✕
                    </button>
                </div>

                <div class="space-y-3.5 p-5 text-xs">
                    <div
                        v-if="Object.keys(iniciarForm.errors).length > 0"
                        class="rounded-lg border border-red-300 bg-red-50 p-3 font-semibold text-red-800"
                    >
                        <p v-for="(err, k) in iniciarForm.errors" :key="k">{{ err }}</p>
                    </div>

                    <div>
                        <label class="block font-extrabold text-gray-700">Proveedor asignado *</label>
                        <select
                            v-model="iniciarForm.proveedor_id"
                            :required="!servicioIniciar.proveedor_nombre"
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                        >
                            <option value="">
                                {{ servicioIniciar.proveedor_nombre ? `Mantener: ${servicioIniciar.proveedor_nombre}` : 'Seleccione proveedor...' }}
                            </option>
                            <option
                                v-for="prov in proveedoresGenerales"
                                :key="prov.id_proveedor"
                                :value="prov.id_proveedor"
                            >
                                {{ prov.nombre }}
                            </option>
                        </select>
                    </div>

                    <div class="rounded-xl border border-indigo-200 bg-indigo-50/70 p-3">
                        <span class="block text-[10px] font-extrabold uppercase text-indigo-900">
                            Ubicación destino generada dinámicamente
                        </span>
                        <p class="mt-0.5 text-sm font-black text-indigo-950">
                            🔧 {{ destinoDinamicoIniciar }}
                        </p>
                    </div>

                    <div>
                        <label class="block font-extrabold text-gray-700">Responsable del traslado (Conductor o Vendedor) *</label>
                        <select
                            v-model="iniciarForm.responsable_traslado_id"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                        >
                            <option value="" disabled>Seleccione Conductor o Vendedor...</option>
                            <option
                                v-for="resp in responsablesTraslado"
                                :key="resp.id"
                                :value="resp.id"
                            >
                                {{ resp.name }} ({{ (resp.roles || []).join(', ') }})
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="block font-extrabold text-gray-700">Observaciones (opcional)</label>
                        <textarea
                            v-model="iniciarForm.observaciones"
                            rows="2"
                            placeholder="Notas para el traslado o el taller..."
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs"
                        />
                    </div>
                </div>

                <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                    <button
                        type="button"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        @click="servicioIniciar = null"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        :disabled="iniciarForm.processing || !iniciarForm.responsable_traslado_id"
                        class="rounded-lg bg-sky-700 px-4 py-2 text-xs font-extrabold text-white shadow-xs hover:bg-sky-800 disabled:opacity-50"
                    >
                        {{ iniciarForm.processing ? 'Iniciando...' : '▶ Confirmar En proceso y Solicitar Traslado' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Modal Finalizar Servicio (con retorno opcional) -->
        <div
            v-if="servicioFinalizar"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 backdrop-blur-sm"
            @click.self="servicioFinalizar = null"
        >
            <form
                class="w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-2xl"
                @submit.prevent="enviarFinalizarProceso"
            >
                <div class="flex items-start justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <span class="rounded bg-emerald-500 px-2 py-0.5 font-mono text-xs font-extrabold text-white">
                            {{ servicioFinalizar.placa }}
                        </span>
                        <h3 class="mt-1 text-base font-extrabold">
                            ✅ Finalizar Servicio: {{ servicioFinalizar.servicio_titulo }}
                        </h3>
                        <p class="text-xs text-gray-300">
                            Proveedor: {{ servicioFinalizar.proveedor_nombre || '—' }}
                        </p>
                    </div>
                    <button
                        type="button"
                        class="text-gray-400 hover:text-white"
                        @click="servicioFinalizar = null"
                    >
                        ✕
                    </button>
                </div>

                <div class="space-y-3.5 p-5 text-xs">
                    <div
                        v-if="Object.keys(finalizarForm.errors).length > 0"
                        class="rounded-lg border border-red-300 bg-red-50 p-3 font-semibold text-red-800"
                    >
                        <p v-for="(err, k) in finalizarForm.errors" :key="k">{{ err }}</p>
                    </div>

                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-amber-200 bg-amber-50/70 p-3 font-bold text-amber-950">
                        <input
                            v-model="finalizarForm.generar_movimiento_retorno"
                            type="checkbox"
                            class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                        />
                        <span>Generar movimiento físico de regreso al patio / bodega / Alistamiento</span>
                    </label>

                    <div v-if="finalizarForm.generar_movimiento_retorno" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="block font-extrabold text-gray-700">Patio / Bodega destino *</label>
                            <select
                                v-model="finalizarForm.destino_retorno_id"
                                required
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                            >
                                <option value="" disabled>Seleccione destino...</option>
                                <option
                                    v-for="patio in patios"
                                    :key="patio.id_patio"
                                    :value="patio.id_patio"
                                >
                                    {{ patio.nombre }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <label class="block font-extrabold text-gray-700">Conductor / Vendedor *</label>
                            <select
                                v-model="finalizarForm.responsable_traslado_id"
                                required
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                            >
                                <option value="" disabled>Seleccione responsable...</option>
                                <option
                                    v-for="resp in responsablesTraslado"
                                    :key="resp.id"
                                    :value="resp.id"
                                >
                                    {{ resp.name }} ({{ (resp.roles || []).join(', ') }})
                                </option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block font-extrabold text-gray-700">Observaciones de cierre (opcional)</label>
                        <textarea
                            v-model="finalizarForm.observaciones"
                            rows="2"
                            placeholder="Notas al finalizar el servicio..."
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs"
                        />
                    </div>
                </div>

                <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                    <button
                        type="button"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        @click="servicioFinalizar = null"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        :disabled="finalizarForm.processing"
                        class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-extrabold text-white shadow-xs hover:bg-emerald-700 disabled:opacity-50"
                    >
                        {{ finalizarForm.processing ? 'Finalizando...' : '✅ Confirmar Servicio Completado' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Modal Liquidar Servicio Externo -->
        <div
            v-if="servicioActivo"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 backdrop-blur-sm sm:p-4"
            @click.self="cerrarModalLiquidar"
        >
            <div class="flex max-h-[92vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-start justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                            {{ servicioActivo.placa }}
                        </span>
                        <h3 class="mt-1 text-base font-extrabold">
                            Liquidar Servicio: {{ servicioActivo.servicio_titulo }}
                        </h3>
                        <p class="text-xs text-gray-300">
                            {{ servicioActivo.marca }} {{ servicioActivo.modelo }} · {{ servicioActivo.origen }}
                        </p>
                    </div>
                    <button
                        type="button"
                        @click="cerrarModalLiquidar"
                        class="rounded-md p-1 text-gray-400 hover:bg-gray-800 hover:text-white"
                    >
                        ✕
                    </button>
                </div>

                <div class="flex-1 space-y-5 overflow-y-auto p-5 text-xs">
                    <!-- PASO 1 OBLIGATORIO: VERIFICACIÓN DEL SISTEMA ELÉCTRICO (RECICLADO DEL CHECKLIST DEL CONDUCTOR) -->
                    <section
                        class="rounded-xl border p-4"
                        :class="
                            servicioActivo.checklist_electrico_completado
                                ? 'border-emerald-300 bg-emerald-50/40'
                                : 'border-amber-300 bg-amber-50/40'
                        "
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200/80 pb-2.5">
                            <div>
                                <span class="text-[10px] font-extrabold uppercase tracking-wider text-gray-500">
                                    Paso 1 (Obligatorio)
                                </span>
                                <h4 class="text-sm font-extrabold text-gray-900">
                                    ⚡ Verificación del Sistema Eléctrico
                                </h4>
                            </div>
                            <span
                                v-if="servicioActivo.checklist_electrico_completado"
                                class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-100 px-2.5 py-0.5 text-[11px] font-extrabold text-emerald-800"
                            >
                                ✓ Sistema Eléctrico Verificado
                            </span>
                            <span
                                v-else
                                class="inline-flex items-center rounded-full border border-amber-300 bg-amber-100 px-2.5 py-0.5 text-[11px] font-extrabold text-amber-900"
                            >
                                ⏳ Requerido antes de liquidar
                            </span>
                        </div>

                        <p
                            v-if="servicioActivo.checklist_electrico_completado"
                            class="mt-2 text-[11px] text-emerald-800"
                        >
                            Verificado por <strong>{{ servicioActivo.checklist_electrico_por || 'Alistamiento' }}</strong>
                            <span v-if="servicioActivo.checklist_electrico_at"> el {{ servicioActivo.checklist_electrico_at }}</span>.
                            Puedes actualizar la verificación o continuar al Paso 2 para liquidar.
                        </p>

                        <div class="mt-3 space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-bold text-gray-700">Estado general eléctrico del vehículo:</span>
                                <label
                                    class="inline-flex cursor-pointer items-center gap-2 rounded-full border px-3 py-1 text-xs font-bold transition"
                                    :class="
                                        electricoForm.todo_electrico_ok
                                            ? 'border-emerald-400 bg-emerald-50 text-emerald-900'
                                            : 'border-red-300 bg-red-50 text-red-900'
                                    "
                                >
                                    <input
                                        v-model="electricoForm.todo_electrico_ok"
                                        type="checkbox"
                                        class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                                        @change="onChangeTodoElectrico"
                                    />
                                    <span>{{ electricoForm.todo_electrico_ok ? '✅ Todo está bien' : '⚠️ Presenta fallos eléctricos' }}</span>
                                </label>
                            </div>

                            <div
                                v-if="!electricoForm.todo_electrico_ok"
                                class="space-y-2.5 rounded-lg border border-red-200 bg-red-50/50 p-3"
                            >
                                <p class="text-[11px] font-bold text-red-800">
                                    Selecciona los ítems eléctricos con novedad:
                                </p>
                                <div class="flex flex-wrap gap-1.5">
                                    <button
                                        v-for="fallo in catalogoFallosElectricos"
                                        :key="fallo"
                                        type="button"
                                        class="rounded-full border px-2.5 py-1 text-xs font-bold transition"
                                        :class="
                                            electricoForm.fallos_electricos.includes(fallo)
                                                ? 'border-red-500 bg-red-600 text-white'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-red-50'
                                        "
                                        @click="toggleFalloElectrico(fallo)"
                                    >
                                        {{ fallo }}
                                    </button>
                                </div>
                                <textarea
                                    v-model="electricoForm.fallos_electricos_detalle"
                                    rows="2"
                                    maxlength="500"
                                    placeholder="Describe el fallo eléctrico detectado..."
                                    class="w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-red-500 focus:ring-red-500"
                                />
                            </div>

                            <div class="flex justify-end">
                                <button
                                    type="button"
                                    :disabled="electricoForm.processing"
                                    class="rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800 disabled:opacity-50"
                                    @click="guardarVerificacionElectrica"
                                >
                                    {{
                                        electricoForm.processing
                                            ? 'Guardando verificación...'
                                            : servicioActivo.checklist_electrico_completado
                                              ? '↻ Actualizar Verificación Eléctrica'
                                              : '⚡ Guardar Verificación Eléctrica'
                                    }}
                                </button>
                            </div>
                        </div>
                    </section>

                    <!-- AVISO BLOQUEANTE SI FALTA PASO 1 -->
                    <div
                        v-if="!servicioActivo.checklist_electrico_completado"
                        role="alert"
                        class="rounded-xl border-2 border-amber-400 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-950"
                    >
                        ⚡ Complete primero la verificación del Sistema Eléctrico para habilitar el cierre y liquidación del servicio.
                    </div>

                    <!-- PASO 2: LIQUIDACIÓN Y CIERRE DEL SERVICIO -->
                    <form
                        class="space-y-4 rounded-xl border border-gray-200 p-4 transition"
                        :class="!servicioActivo.checklist_electrico_completado ? 'pointer-events-none opacity-50' : 'bg-white'"
                        @submit.prevent="enviarLiquidacion"
                    >
                        <div class="border-b border-gray-100 pb-2">
                            <span class="text-[10px] font-extrabold uppercase tracking-wider text-gray-500">
                                Paso 2
                            </span>
                            <h4 class="text-sm font-extrabold text-gray-900">
                                🧾 Liquidación y Cierre del Servicio (Proveedor, Factura y Comprobante)
                            </h4>
                        </div>

                        <div
                            v-if="liquidarForm.errors.solicitud || liquidarForm.errors.checklist_electrico"
                            class="rounded-lg border border-red-300 bg-red-50 px-3 py-2 font-semibold text-red-700"
                        >
                            {{ liquidarForm.errors.checklist_electrico || liquidarForm.errors.solicitud }}
                        </div>

                        <div>
                            <label class="block font-bold text-gray-700">Proveedor del servicio *</label>
                            <select
                                v-model="selectorProveedorUnificado"
                                required
                                :disabled="!servicioActivo.checklist_electrico_completado"
                                class="mt-1 block w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                                @change="alCambiarProveedor"
                            >
                                <option value="" disabled>Seleccione el proveedor o taller...</option>
                                <optgroup v-if="proveedoresAlistamientoCatalogo.length > 0" label="Proveedores de Alistamiento (Tarifario)">
                                    <option
                                        v-for="p in proveedoresAlistamientoCatalogo"
                                        :key="`alist-${p.id}`"
                                        :value="`alist:${p.id}`"
                                    >
                                        {{ p.nombre }} ({{ p.rubro_etiqueta }})
                                    </option>
                                </optgroup>
                                <optgroup label="Proveedores Generales">
                                    <option
                                        v-for="pg in proveedoresGenerales"
                                        :key="`gen-${pg.id_proveedor}`"
                                        :value="`gen:${pg.id_proveedor}`"
                                    >
                                        {{ pg.nombre }}{{ pg.tipo ? ` (${pg.tipo})` : '' }}
                                    </option>
                                </optgroup>
                            </select>
                            <p v-if="liquidarForm.errors.proveedor_id || liquidarForm.errors.proveedor_alistamiento_id" class="mt-1 text-red-600">
                                {{ liquidarForm.errors.proveedor_id || liquidarForm.errors.proveedor_alistamiento_id }}
                            </p>
                        </div>

                        <!-- Lector Inteligente OCR de Factura Electrónica -->
                        <LectorFacturaIA
                            :form="liquidarForm"
                            modulo="alistamiento_servicios"
                            campo-total="valor_servicio"
                        />
                        <p v-if="liquidarForm.errors.archivo_factura" class="text-xs text-red-600">
                            {{ liquidarForm.errors.archivo_factura }}
                        </p>

                        <LectorComprobanteForm
                            :form="liquidarForm"
                            modulo="alistamiento_servicios"
                            campo-monto="valor_servicio"
                            campo-archivo="archivo_comprobante"
                        />

                        <div>
                            <label class="block font-bold text-gray-700">Observaciones (opcional)</label>
                            <textarea
                                v-model="liquidarForm.observaciones"
                                rows="2"
                                maxlength="2000"
                                :disabled="!servicioActivo.checklist_electrico_completado"
                                placeholder="Notas del trabajo ejecutado o detalle del servicio..."
                                class="mt-1 block w-full rounded-lg border-gray-300 text-xs shadow-xs"
                            />
                        </div>

                        <div class="flex items-center justify-end gap-2 border-t border-gray-200 pt-3">
                            <button
                                type="button"
                                :disabled="liquidarForm.processing"
                                @click="cerrarModalLiquidar"
                                class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                            >
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                :disabled="liquidarForm.processing || !servicioActivo.checklist_electrico_completado"
                                class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-xs hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {{ liquidarForm.processing ? 'Registrando pago...' : '✓ Completar Servicio y Cargar a Costos' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</template>
