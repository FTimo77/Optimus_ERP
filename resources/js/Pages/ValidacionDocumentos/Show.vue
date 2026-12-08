<script setup>
import EscanerAuditoriaMatricula from '@/Components/EscanerAuditoriaMatricula.vue';
import AuditoriaIntegralPanel from '@/Components/ValidacionDocumentos/AuditoriaIntegralPanel.vue';
import ControlFirmasContratoCard from '@/Components/ValidacionDocumentos/ControlFirmasContratoCard.vue';
import DatosExtraidosPanel from '@/Components/ValidacionDocumentos/DatosExtraidosPanel.vue';
import DecisionHumanaCard from '@/Components/ValidacionDocumentos/DecisionHumanaCard.vue';
import GenerarConstanciaModal from '@/Components/ValidacionDocumentos/GenerarConstanciaModal.vue';
import GestionPagosCard from '@/Components/ValidacionDocumentos/GestionPagosCard.vue';
import ResumenExpedienteCard from '@/Components/ValidacionDocumentos/ResumenExpedienteCard.vue';
import SolicitudIngresoCard from '@/Components/ValidacionDocumentos/SolicitudIngresoCard.vue';
import TablaDocumentacionCard from '@/Components/ValidacionDocumentos/TablaDocumentacionCard.vue';
import TramitesOpcionalesCard from '@/Components/ValidacionDocumentos/TramitesOpcionalesCard.vue';
import { estadoClases, estadoTexto, fechaTexto } from '@/Composables/useValidacionDocumentoHelpers';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    validacion: {
        type: Object,
        required: true,
    },
    tiposContrato: {
        type: Array,
        default: () => [],
    },
    success: {
        type: String,
        default: null,
    },
});

const cuvUrlActual = ref(props.validacion.cuv_url || null);
const cedulaUrlActual = ref(props.validacion.cedula_url || null);
const contratoUrlActual = ref(props.validacion.contrato_url || null);
const mostrarModalConstancia = ref(false);
const mensajeConstancia = ref('');
const mensajeAuditoriaEmpresa = ref('');

const esEmpresa = computed(() => props.validacion.categoria_ingreso === 'empresa');
const esEmpresaONuevo = computed(() =>
    ['empresa', 'nuevos'].includes(props.validacion.categoria_ingreso),
);
const etiquetaCategoria = computed(() => {
    if (props.validacion.categoria_ingreso === 'empresa') {
        return 'Empresa';
    }
    if (props.validacion.categoria_ingreso === 'nuevos') {
        return 'Nuevos';
    }

    return 'Particular';
});
const expedienteAprobado = computed(() => props.validacion.estado_revision === 'aprobada');
const pagoRegistrado = computed(
    () =>
        Boolean(props.validacion.comprobante_url) ||
        (Array.isArray(props.validacion.pagos) && props.validacion.pagos.length > 0) ||
        Boolean(props.validacion.credito),
);
const firmasCompletas = computed(() => {
    const cf = props.validacion.control_firmas || {};

    return Boolean(cf.firma_nosotros && cf.firma_proveedor && cf.contrato_en_oficina);
});
const tramitesOpcionalesCompletos = computed(() => {
    const t = props.validacion.tramites_opcionales || {};
    const pendienteTd = Boolean(t.requiere_transferencia_dominio) && !Boolean(t.transferencia_dominio_saldada);
    const pendienteMat = Boolean(t.requiere_generar_matricula) && !Boolean(t.generar_matricula_saldada);

    return !pendienteTd && !pendienteMat;
});
const puedeEnviarListoParaRetirar = computed(
    () =>
        expedienteAprobado.value &&
        pagoRegistrado.value &&
        !props.validacion.listo_para_retirar_enviado,
);
const listoRetiroForm = useForm({});

const marcarListoParaRetirar = () => {
    if (listoRetiroForm.processing || !puedeEnviarListoParaRetirar.value) {
        return;
    }

    listoRetiroForm.post(route('validacion-documentos.listo-para-retirar', props.validacion.id), {
        preserveScroll: true,
    });
};
const placaDiscrepancia = computed(() => props.validacion.placa_discrepancia || { hay_discrepancia: false });

const estadoVisual = computed(() => {
    if (!esEmpresa.value && props.validacion.estado_revision === 'aprobada' && !contratoUrlActual.value) {
        return 'pendiente_constancia';
    }

    return props.validacion.estado_revision;
});

// Índice lateral dinámico según los módulos visibles para la categoría
const seccionesIndice = computed(() => {
    const lista = [];

    if (esEmpresa.value) {
        lista.push(
            {
                id: 'sec-datos-solicitud',
                numero: '1',
                label: 'Datos de Solicitud',
                estado: 'ok',
            },
            {
                id: 'sec-auditoria-ia',
                numero: '2',
                label: 'Auditoría IA',
                estado:
                    placaDiscrepancia.value.hay_discrepancia || Number(props.validacion.alertas_criticas || 0) > 0
                        ? 'alerta'
                        : props.validacion.documento_url
                          ? 'ok'
                          : 'pendiente',
            },
            {
                id: 'sec-pagos',
                numero: '3',
                label: 'Gestión de Pagos',
                estado: pagoRegistrado.value ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-documentacion',
                numero: '4',
                label: 'Documentación (RTV)',
                estado:
                    props.validacion.documento_url &&
                    (props.validacion.revision_url || props.validacion.fecha_ultima_revision_manual)
                        ? 'ok'
                        : 'pendiente',
            },
            {
                id: 'sec-llaves',
                numero: '5',
                label: 'Llaves Proveedor',
                estado: Number(props.validacion.cantidad_llaves_confirmadas || 0) > 0 ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-control-firmas',
                numero: '6',
                label: 'Firmas y Contrato',
                estado: firmasCompletas.value ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-tramites-opcionales',
                numero: '7',
                label: 'Trámites Opcionales',
                estado: tramitesOpcionalesCompletos.value ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-aprobacion',
                numero: '8',
                label: 'Aprobación',
                estado:
                    props.validacion.estado_revision === 'rechazada'
                        ? 'alerta'
                        : expedienteAprobado.value
                          ? 'ok'
                          : 'pendiente',
            },
        );
    } else {
        lista.push(
            {
                id: 'sec-resumen',
                numero: '1',
                label: 'Resumen',
                estado: 'ok',
            },
            {
                id: 'sec-documentacion',
                numero: '2',
                label: 'Documentación',
                estado:
                    props.validacion.documento_url &&
                    (Boolean(contratoUrlActual.value) || props.validacion.categoria_ingreso === 'nuevos')
                        ? 'ok'
                        : 'pendiente',
            },
            {
                id: 'sec-pagos',
                numero: '3',
                label: 'Gestión de Pagos',
                estado: pagoRegistrado.value ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-datos-extraidos',
                numero: '4',
                label: 'Matrícula vs Axis',
                estado: placaDiscrepancia.value.hay_discrepancia
                    ? 'alerta'
                    : props.validacion.datos_documento
                      ? 'ok'
                      : 'pendiente',
            },
            {
                id: 'sec-auditoria-integral',
                numero: '5',
                label: 'Auditoría Integral',
                estado: Number(props.validacion.alertas_criticas || 0) > 0 ? 'alerta' : 'ok',
            },
            {
                id: 'sec-solicitud-ingreso',
                numero: '6',
                label: 'Datos de Ingreso',
                estado: 'ok',
            },
            {
                id: 'sec-control-firmas',
                numero: '7',
                label: 'Firmas y Contrato',
                estado: firmasCompletas.value ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-tramites-opcionales',
                numero: '8',
                label: 'Trámites Opcionales',
                estado: tramitesOpcionalesCompletos.value ? 'ok' : 'pendiente',
            },
            {
                id: 'sec-aprobacion',
                numero: '9',
                label: 'Aprobación',
                estado:
                    props.validacion.estado_revision === 'rechazada'
                        ? 'alerta'
                        : expedienteAprobado.value
                          ? 'ok'
                          : 'pendiente',
            },
        );
    }

    if (esEmpresaONuevo.value && props.validacion.puede_marcar_listo_retiro) {
        lista.push({
            id: 'sec-listo-retirar',
            numero: String(lista.length + 1),
            label: 'Listo para Retirar',
            estado: props.validacion.listo_para_retirar_enviado ? 'ok' : 'pendiente',
        });
    }

    return lista;
});

const seccionActiva = ref('');
let observerSecciones = null;

const clasePuntoEstado = (estado) => {
    if (estado === 'ok') {
        return 'bg-emerald-500';
    }
    if (estado === 'alerta') {
        return 'bg-red-500';
    }

    return 'bg-amber-400';
};

const tituloPuntoEstado = (estado) => {
    if (estado === 'ok') {
        return 'Completado / Aprobado';
    }
    if (estado === 'alerta') {
        return 'Alerta crítica';
    }

    return 'Pendiente';
};

const irASeccion = (id) => {
    seccionActiva.value = id;
    const el = document.getElementById(id);
    if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
};

const configurarObserverSecciones = async () => {
    if (observerSecciones) {
        observerSecciones.disconnect();
        observerSecciones = null;
    }

    await nextTick();

    if (!seccionesIndice.value.length) {
        return;
    }

    if (!seccionActiva.value || !seccionesIndice.value.some((s) => s.id === seccionActiva.value)) {
        seccionActiva.value = seccionesIndice.value[0].id;
    }

    if (typeof window === 'undefined' || !('IntersectionObserver' in window)) {
        return;
    }

    observerSecciones = new IntersectionObserver(
        (entries) => {
            const visibles = entries
                .filter((entry) => entry.isIntersecting)
                .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);

            if (visibles.length > 0) {
                seccionActiva.value = visibles[0].target.id;
            }
        },
        {
            rootMargin: '-12% 0px -68% 0px',
            threshold: 0,
        },
    );

    seccionesIndice.value.forEach((sec) => {
        const el = document.getElementById(sec.id);
        if (el) {
            observerSecciones.observe(el);
        }
    });
};

onMounted(() => {
    configurarObserverSecciones();
});

onBeforeUnmount(() => {
    if (observerSecciones) {
        observerSecciones.disconnect();
        observerSecciones = null;
    }
});

watch(
    () => seccionesIndice.value.map((s) => s.id).join(','),
    () => {
        configurarObserverSecciones();
    },
);

// Formularios específicos para Categoría Empresa
const formCorregirPlaca = useForm({
    placa: props.validacion.placa_discrepancia?.placa_matricula || props.validacion.placa || '',
});

const formRevision = useForm({
    documento_revision: null,
    fecha_ultima_revision_manual: props.validacion.fecha_ultima_revision_manual || '',
});

const formLlaves = useForm({
    cantidad_llaves_confirmadas: props.validacion.cantidad_llaves_confirmadas ?? 0,
});

watch(
    () => props.validacion,
    (v) => {
        formCorregirPlaca.placa = v.placa_discrepancia?.placa_matricula || v.placa || '';
        formRevision.fecha_ultima_revision_manual = v.fecha_ultima_revision_manual || '';
        formLlaves.cantidad_llaves_confirmadas = v.cantidad_llaves_confirmadas ?? 0;
    },
    { deep: true },
);

const seleccionarArchivoRevision = (event) => {
    formRevision.documento_revision = event.target.files[0] || null;
};

const guardarRevisionRtv = () => {
    formRevision.post(route('validacion-documentos.revision.store', props.validacion.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            formRevision.documento_revision = null;
        },
    });
};

const guardarLlavesProveedor = () => {
    formLlaves.patch(route('validacion-documentos.llaves.update', props.validacion.id), {
        preserveScroll: true,
    });
};

const corregirPlacaExpediente = () => {
    formCorregirPlaca.patch(route('validacion-documentos.placa.update', props.validacion.id), {
        preserveScroll: true,
    });
};

const onAuditoriaEmpresaExitosa = () => {
    mensajeAuditoriaEmpresa.value = 'Matrícula escaneada y comparada correctamente. Los datos del expediente fueron actualizados.';
    router.reload({
        only: ['validacion'],
        preserveScroll: true,
    });
};

const onConstanciaGenerada = (contratoUrl) => {
    contratoUrlActual.value = contratoUrl;
    mensajeConstancia.value = 'Constancia generada correctamente. El estado ahora es Aprobado.';
};
</script>

<template>
    <div>
        <Head :title="`Expediente ${validacion.placa}`" />

        <AuthenticatedLayout>
            <template #header>
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <Link
                            :href="route('validacion-documentos.index')"
                            class="text-sm font-medium text-indigo-700 hover:text-indigo-900"
                        >
                            ← Volver a la bandeja
                        </Link>
                        <h2 class="mt-2 text-xl font-semibold leading-tight text-gray-800">
                            Revisión de matrícula: {{ validacion.placa }}
                        </h2>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="w-fit rounded-full px-3 py-1 text-xs font-semibold uppercase tracking-wide"
                            :class="esEmpresa
                                ? 'bg-slate-800 text-yellow-400'
                                : validacion.categoria_ingreso === 'nuevos'
                                  ? 'bg-indigo-900 text-yellow-300'
                                  : 'bg-gray-100 text-gray-700'"
                        >
                            {{ etiquetaCategoria }}
                        </span>
                        <span :class="estadoClases(estadoVisual)" class="w-fit rounded-full px-3 py-1 text-sm font-semibold">
                            {{ estadoTexto(estadoVisual) }}
                        </span>
                    </div>
                </div>
            </template>

            <div class="py-8">
                <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                    <!-- MENSAJES FLASH -->
                    <div v-if="success" role="status" class="rounded-md border border-green-200 bg-green-50 p-4 text-sm text-green-800">
                        {{ success }}
                    </div>
                    <div v-if="mensajeConstancia" role="status" class="rounded-md border border-green-200 bg-green-50 p-4 text-sm text-green-800">
                        {{ mensajeConstancia }}
                    </div>
                    <div v-if="mensajeAuditoriaEmpresa" role="status" class="rounded-md border border-green-200 bg-green-50 p-4 text-sm text-green-800">
                        {{ mensajeAuditoriaEmpresa }}
                    </div>

                    <!-- BARRA HORIZONTAL COMPACTA PARA MÓVILES / TABLETS (< lg) -->
                    <nav
                        aria-label="Índice rápido del expediente"
                        class="sticky top-2 z-20 -mx-1 rounded-xl border border-gray-200 bg-white/95 p-2 shadow-sm backdrop-blur lg:hidden"
                    >
                        <div class="flex items-center gap-2 overflow-x-auto pb-0.5">
                            <button
                                v-for="sec in seccionesIndice"
                                :key="sec.id"
                                type="button"
                                class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs transition"
                                :class="
                                    seccionActiva === sec.id
                                        ? 'border-yellow-500 bg-yellow-50 font-bold text-gray-900 shadow-sm'
                                        : 'border-gray-200 bg-white font-medium text-gray-700 hover:bg-gray-50'
                                "
                                @click="irASeccion(sec.id)"
                            >
                                <span
                                    class="h-2 w-2 shrink-0 rounded-full"
                                    :class="clasePuntoEstado(sec.estado)"
                                    :title="tituloPuntoEstado(sec.estado)"
                                />
                                <span>{{ sec.numero }}. {{ sec.label }}</span>
                            </button>
                        </div>
                    </nav>

                    <!-- LAYOUT PRINCIPAL EN 2 COLUMNAS (DESKTOP: ÍNDICE STICKY + CONTENIDO) -->
                    <div class="lg:grid lg:grid-cols-12 lg:items-start lg:gap-6">
                        <!-- COLUMNA IZQUIERDA: ÍNDICE LATERAL STICKY -->
                        <aside class="hidden lg:col-span-3 lg:block">
                            <nav
                                aria-label="Índice de secciones del expediente"
                                class="sticky top-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm"
                            >
                                <div class="flex items-center justify-between bg-gray-900 px-4 py-3 text-white">
                                    <div>
                                        <p class="text-xs font-extrabold uppercase tracking-wider text-yellow-400">
                                            Índice del Expediente
                                        </p>
                                        <p class="mt-0.5 font-mono text-[11px] text-gray-300">
                                            {{ validacion.placa }} · #{{ validacion.id }}
                                        </p>
                                    </div>
                                </div>

                                <ul class="divide-y divide-gray-100 py-1">
                                    <li v-for="sec in seccionesIndice" :key="sec.id">
                                        <button
                                            type="button"
                                            class="flex w-full items-center justify-between gap-2 px-3.5 py-2.5 text-left text-xs transition"
                                            :class="
                                                seccionActiva === sec.id
                                                    ? 'border-l-4 border-yellow-500 bg-yellow-50 font-bold text-gray-900'
                                                    : 'border-l-4 border-transparent font-medium text-gray-700 hover:bg-gray-50 hover:text-gray-900'
                                            "
                                            @click="irASeccion(sec.id)"
                                        >
                                            <span class="flex min-w-0 items-center gap-2">
                                                <span
                                                    class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold"
                                                    :class="
                                                        seccionActiva === sec.id
                                                            ? 'bg-gray-900 text-yellow-400'
                                                            : 'bg-gray-100 text-gray-600'
                                                    "
                                                >
                                                    {{ sec.numero }}
                                                </span>
                                                <span class="truncate">{{ sec.label }}</span>
                                            </span>
                                            <span
                                                class="h-2.5 w-2.5 shrink-0 rounded-full ring-2 ring-white"
                                                :class="clasePuntoEstado(sec.estado)"
                                                :title="tituloPuntoEstado(sec.estado)"
                                            />
                                        </button>
                                    </li>
                                </ul>

                                <div class="flex flex-wrap items-center gap-3 border-t border-gray-100 bg-gray-50 px-3.5 py-2.5 text-[10px] font-medium text-gray-500">
                                    <span class="inline-flex items-center gap-1">
                                        <span class="h-2 w-2 rounded-full bg-emerald-500" /> Listo
                                    </span>
                                    <span class="inline-flex items-center gap-1">
                                        <span class="h-2 w-2 rounded-full bg-amber-400" /> Pendiente
                                    </span>
                                    <span class="inline-flex items-center gap-1">
                                        <span class="h-2 w-2 rounded-full bg-red-500" /> Alerta
                                    </span>
                                </div>
                            </nav>
                        </aside>

                        <!-- COLUMNA DERECHA: CONTENIDO DEL EXPEDIENTE -->
                        <div class="min-w-0 space-y-6 lg:col-span-9">
                            <!-- ================================================================== -->
                            <!-- FLUJO REDISEÑADO PARA CATEGORÍA EMPRESA                            -->
                            <!-- ================================================================== -->
                            <template v-if="esEmpresa">
                                <!-- BANNER DE CIERRE COMPLETADO (EN HISTORIAL DE APROBACIONES) -->
                                <div
                                    v-if="estadoVisual === 'aprobada' || estadoVisual === 'registrada'"
                                    role="status"
                                    class="flex flex-col justify-between gap-2 rounded-xl border border-emerald-300 bg-emerald-50 px-5 py-4 text-emerald-900 shadow-sm sm:flex-row sm:items-center"
                                >
                                    <div>
                                        <p class="text-sm font-extrabold text-emerald-950">
                                            ✅ Expediente Empresa Aprobado · En Historial de Aprobaciones
                                        </p>
                                        <p class="mt-0.5 text-xs text-emerald-800">
                                            El vehículo fue ingresado al inventario y cuenta con respaldo de pago registrado. No requiere generación de constancia.
                                        </p>
                                    </div>
                                    <span class="w-fit rounded-full bg-emerald-600 px-3 py-1 text-xs font-bold text-white">
                                        Finalizado
                                    </span>
                                </div>

                                <!-- BLOQUE 1: DATOS INFORMATIVOS DE LA SOLICITUD (CABECERA COMPACTA) -->
                                <section id="sec-datos-solicitud" class="scroll-mt-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                                    <div class="flex flex-wrap items-center justify-between gap-2 bg-gray-900 px-5 py-3 text-white">
                                        <div class="flex items-center gap-2">
                                            <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-yellow-500 text-xs font-extrabold text-gray-900">1</span>
                                            <h3 class="text-sm font-bold tracking-wide">Datos Informativos de la Solicitud</h3>
                                        </div>
                                        <span class="font-mono text-xs text-yellow-400">
                                            Expediente #{{ validacion.id }}
                                        </span>
                                    </div>

                                    <div class="grid grid-cols-1 gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
                                        <div>
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Usuario que subió</p>
                                            <p class="mt-1 text-sm font-bold text-gray-900">{{ validacion.subido_por }}</p>
                                            <p v-if="validacion.subido_por_email" class="text-xs text-gray-500">
                                                {{ validacion.subido_por_email }}
                                            </p>
                                        </div>

                                        <div>
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Fecha y hora de subida</p>
                                            <p class="mt-1 text-sm font-semibold text-gray-900">
                                                {{ fechaTexto(validacion.created_at) }}
                                            </p>
                                        </div>

                                        <div>
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Proveedor / Retiro</p>
                                            <p class="mt-1 text-sm font-bold text-gray-900">
                                                {{ validacion.proveedor_nombre || 'Proveedor no registrado' }}
                                            </p>
                                            <p v-if="validacion.lugar_retiro" class="text-xs text-gray-500">
                                                Retiro: {{ validacion.lugar_retiro }}
                                            </p>
                                        </div>

                                        <div>
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Placa ingresada inicialmente</p>
                                            <p class="mt-1 font-mono text-base font-extrabold text-gray-900">
                                                {{ validacion.placa }}
                                            </p>
                                            <p class="text-xs text-gray-500">
                                                {{ validacion.datos_ingreso?.id_marca || '' }} {{ validacion.datos_ingreso?.modelo || '' }}
                                                <span v-if="validacion.datos_ingreso?.anio">({{ validacion.datos_ingreso.anio }})</span>
                                            </p>
                                        </div>
                                    </div>
                                </section>

                                <!-- BLOQUE 2: MÓDULO DE AUDITORÍA IA (SUBIDA DE MATRÍCULA Y VALIDACIÓN CRUZADA) -->
                                <section id="sec-auditoria-ia" class="scroll-mt-6 space-y-4">
                                    <div class="flex items-center gap-2">
                                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">2</span>
                                        <h3 class="text-base font-bold text-gray-900">
                                            Módulo de Auditoría IA (Matrícula y Validación Cruzada)
                                        </h3>
                                    </div>

                                    <!-- BANNER CRÍTICO ANTI-ERROR DE TIPEO DE PLACA -->
                                    <div
                                        v-if="placaDiscrepancia.hay_discrepancia"
                                        role="alert"
                                        class="rounded-xl border-2 border-red-500 bg-red-50 p-5 shadow-sm"
                                    >
                                        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                                            <div>
                                                <p class="text-sm font-extrabold text-red-900">
                                                    🚨 Error de tipeo detectado: discrepancia de placa
                                                </p>
                                                <p class="mt-1 text-sm text-red-800">
                                                    La placa ingresada inicialmente
                                                    (<strong class="font-mono">{{ placaDiscrepancia.placa_ingresada }}</strong>)
                                                    no coincide con la placa leída en la matrícula / fuente oficial
                                                    (<strong class="font-mono">{{ placaDiscrepancia.placa_matricula || placaDiscrepancia.placa_oficial }}</strong>).
                                                </p>
                                                <p class="mt-1 text-xs text-red-700">
                                                    La aprobación e ingreso a inventario permanecerán bloqueados hasta corregir la placa tipeada o subir la matrícula correcta.
                                                </p>
                                            </div>

                                            <form
                                                v-if="validacion.estado_revision === 'pendiente'"
                                                class="flex shrink-0 flex-wrap items-center gap-2"
                                                @submit.prevent="corregirPlacaExpediente"
                                            >
                                                <input
                                                    v-model="formCorregirPlaca.placa"
                                                    type="text"
                                                    maxlength="12"
                                                    placeholder="Ej. PBA1234"
                                                    class="w-36 rounded-md border-red-300 bg-white px-3 py-1.5 font-mono text-sm font-bold uppercase text-gray-900 shadow-sm focus:border-red-500 focus:ring-red-500"
                                                    required
                                                />
                                                <button
                                                    type="submit"
                                                    :disabled="formCorregirPlaca.processing"
                                                    class="rounded-md bg-red-700 px-3.5 py-1.5 text-xs font-bold text-white shadow-sm hover:bg-red-800 disabled:opacity-50"
                                                >
                                                    {{ formCorregirPlaca.processing ? 'Corrigiendo...' : 'Corregir placa' }}
                                                </button>
                                            </form>
                                        </div>
                                        <p v-if="formCorregirPlaca.errors.placa" class="mt-2 text-xs font-semibold text-red-700">
                                            {{ formCorregirPlaca.errors.placa }}
                                        </p>
                                    </div>

                                    <!-- ESCÁNER IA DE MATRÍCULA -->
                                    <EscanerAuditoriaMatricula
                                        v-if="validacion.estado_revision === 'pendiente'"
                                        :endpoint-url="route('validacion-documentos.escanear.matricula', validacion.id)"
                                        input-id-prefix="show-empresa-matricula"
                                        titulo="Escáner IA de Matrícula + Auditoría Oficial (Categoría Empresa)"
                                        subtitulo="Sube la matrícula de este vehículo de Empresa para extraer sus datos con Gemini y compararlos contra AxisCloud, SRI, Autority, Fiscalía, SUPA y SATJE."
                                        @success="onAuditoriaEmpresaExitosa"
                                    />

                                    <AuditoriaIntegralPanel :validacion="validacion" />
                                </section>

                                <!-- BLOQUE 3: MÓDULO DE GESTIÓN DE PAGOS E INGRESO A INVENTARIO -->
                                <section id="sec-pagos" class="scroll-mt-6 space-y-4">
                                    <div class="flex items-center gap-2">
                                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">3</span>
                                        <h3 class="text-base font-bold text-gray-900">
                                            Gestión de Pagos e Ingreso a Inventario
                                        </h3>
                                    </div>

                                    <GestionPagosCard :validacion="validacion" />
                                </section>

                                <!-- BLOQUE 4: MÓDULO DE DOCUMENTACIÓN (SIN CUV, CON REVISIÓN VEHICULAR OPCIONAL) -->
                                <section id="sec-documentacion" class="scroll-mt-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                                    <div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-5 py-3">
                                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">4</span>
                                        <div>
                                            <h3 class="text-sm font-bold text-gray-900">Documentación del Expediente (Empresa)</h3>
                                            <p class="text-xs text-gray-500">
                                                Almacenamiento privado seguro · Para categoría Empresa no se requiere CUV ni cédula de vendedor.
                                            </p>
                                        </div>
                                    </div>

                                    <div class="divide-y divide-gray-200">
                                        <!-- Matrícula vehicular -->
                                        <div class="flex flex-col justify-between gap-3 px-5 py-4 sm:flex-row sm:items-center">
                                            <div>
                                                <p class="text-sm font-semibold text-gray-900">Matrícula vehicular</p>
                                                <p class="text-xs text-gray-500">
                                                    Documento base auditado con IA y comparado contra AxisCloud.
                                                </p>
                                            </div>
                                            <div class="flex items-center gap-3">
                                                <span
                                                    v-if="validacion.documento_url"
                                                    class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800"
                                                >
                                                    Cargada
                                                </span>
                                                <span
                                                    v-else
                                                    class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800"
                                                >
                                                    Pendiente de escaneo
                                                </span>
                                                <a
                                                    v-if="validacion.documento_url"
                                                    :href="validacion.documento_url"
                                                    class="rounded-md bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                                                >
                                                    Descargar matrícula
                                                </a>
                                            </div>
                                        </div>

                                        <!-- Revisión Vehicular (RTV - Opcional) -->
                                        <div class="space-y-4 px-5 py-4">
                                            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                                                <div>
                                                    <p class="text-sm font-semibold text-gray-900">
                                                        Revisión Técnica Vehicular (RTV) <span class="text-xs font-normal text-gray-500">(Opcional)</span>
                                                    </p>
                                                    <p class="text-xs text-gray-500">
                                                        Sube el certificado RTV en PDF/imagen o, si no dispones del archivo, ingresa manualmente la fecha de la última revisión para compararla contra AxisCloud.
                                                    </p>
                                                </div>
                                                <div class="flex items-center gap-3">
                                                    <span
                                                        v-if="validacion.revision_url"
                                                        class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800"
                                                    >
                                                        Archivo cargado
                                                    </span>
                                                    <span
                                                        v-else-if="validacion.fecha_ultima_revision_manual"
                                                        class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-800"
                                                    >
                                                        Fecha manual: {{ validacion.fecha_ultima_revision_manual }}
                                                    </span>
                                                    <span
                                                        v-else
                                                        class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-gray-600"
                                                    >
                                                        Sin registrar
                                                    </span>
                                                    <a
                                                        v-if="validacion.revision_url"
                                                        :href="validacion.revision_url"
                                                        class="rounded-md bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                                                    >
                                                        Descargar RTV
                                                    </a>
                                                </div>
                                            </div>

                                            <form
                                                class="grid grid-cols-1 gap-4 rounded-lg border border-gray-200 bg-gray-50 p-4 md:grid-cols-12 md:items-end"
                                                @submit.prevent="guardarRevisionRtv"
                                            >
                                                <div :class="validacion.revision_url ? 'md:col-span-9' : 'md:col-span-5'">
                                                    <label for="empresa-doc-rtv" class="block text-xs font-semibold text-gray-700">
                                                        {{ validacion.revision_url ? 'Reemplazar archivo RTV (PDF / Imagen)' : 'Subir certificado RTV (PDF / Imagen)' }}
                                                    </label>
                                                    <input
                                                        id="empresa-doc-rtv"
                                                        type="file"
                                                        accept="image/jpeg,image/png,image/webp,.pdf"
                                                        class="mt-1 block w-full text-xs text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-gray-800"
                                                        @input="seleccionarArchivoRevision"
                                                    />
                                                </div>

                                                <!-- Si el usuario NO ha subido el documento RTV, habilitar selector manual de fecha -->
                                                <div v-if="!validacion.revision_url" class="md:col-span-4">
                                                    <label for="empresa-fecha-rtv" class="block text-xs font-semibold text-gray-700">
                                                        O ingresa fecha de última revisión (sin archivo)
                                                    </label>
                                                    <input
                                                        id="empresa-fecha-rtv"
                                                        v-model="formRevision.fecha_ultima_revision_manual"
                                                        type="date"
                                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                                    />
                                                </div>

                                                <div class="md:col-span-3">
                                                    <button
                                                        type="submit"
                                                        :disabled="formRevision.processing || (!formRevision.documento_revision && !formRevision.fecha_ultima_revision_manual)"
                                                        class="w-full rounded-md bg-yellow-500 px-4 py-2 text-xs font-bold text-gray-900 shadow-sm hover:bg-yellow-400 disabled:cursor-not-allowed disabled:opacity-50"
                                                    >
                                                        {{ formRevision.processing ? 'Guardando...' : 'Guardar Revisión (RTV)' }}
                                                    </button>
                                                </div>
                                            </form>

                                            <p v-if="formRevision.errors.documento_revision" class="text-xs font-medium text-red-600">
                                                {{ formRevision.errors.documento_revision }}
                                            </p>
                                            <p v-if="formRevision.errors.fecha_ultima_revision_manual" class="text-xs font-medium text-red-600">
                                                {{ formRevision.errors.fecha_ultima_revision_manual }}
                                            </p>
                                        </div>
                                    </div>
                                </section>

                                <!-- BLOQUE 5: MÓDULO DE LLAVES CONFIRMADAS POR EL PROVEEDOR -->
                                <section id="sec-llaves" class="scroll-mt-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                                    <div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-5 py-3">
                                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">5</span>
                                        <div>
                                            <h3 class="text-sm font-bold text-gray-900">Llaves Confirmadas por el Proveedor</h3>
                                            <p class="text-xs text-gray-500">
                                                Registra cuántas llaves confirma entregar el proveedor. Al ingresar al inventario quedarán pendientes de recepción física.
                                            </p>
                                        </div>
                                    </div>

                                    <form
                                        class="flex flex-col gap-4 p-5 sm:flex-row sm:items-end sm:justify-between"
                                        @submit.prevent="guardarLlavesProveedor"
                                    >
                                        <div class="flex flex-wrap items-center gap-4">
                                            <div>
                                                <label for="empresa-llaves" class="block text-xs font-semibold text-gray-700">
                                                    Cantidad de llaves confirmadas
                                                </label>
                                                <input
                                                    id="empresa-llaves"
                                                    v-model.number="formLlaves.cantidad_llaves_confirmadas"
                                                    type="number"
                                                    min="0"
                                                    max="10"
                                                    required
                                                    class="mt-1 w-28 rounded-md border-gray-300 text-center text-sm font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                                />
                                            </div>
                                            <div class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                                <strong>Estado al aprobar:</strong> {{ formLlaves.cantidad_llaves_confirmadas }} llave(s) confirmada(s) por proveedor · <em>Pendiente de posesión física en inventario</em>.
                                            </div>
                                        </div>

                                        <button
                                            type="submit"
                                            :disabled="formLlaves.processing"
                                            class="shrink-0 rounded-md bg-gray-900 px-5 py-2 text-xs font-bold text-white shadow-sm hover:bg-gray-800 disabled:opacity-50"
                                        >
                                            {{ formLlaves.processing ? 'Guardando...' : 'Guardar llaves confirmadas' }}
                                        </button>
                                    </form>
                                    <p v-if="formLlaves.errors.cantidad_llaves_confirmadas" class="px-5 pb-4 text-xs font-medium text-red-600">
                                        {{ formLlaves.errors.cantidad_llaves_confirmadas }}
                                    </p>
                                </section>

                                <!-- BLOQUE 6: CONTROL DE FIRMAS Y POSESIÓN FÍSICA DEL CONTRATO -->
                                <div id="sec-control-firmas" class="scroll-mt-6">
                                    <ControlFirmasContratoCard
                                        :validacion="validacion"
                                        :numero-bloque="6"
                                    />
                                </div>

                                <!-- BLOQUE 7: TRÁMITES OPCIONALES (TRANSFERENCIA DE DOMINIO Y MATRICULACIÓN) -->
                                <div id="sec-tramites-opcionales" class="scroll-mt-6">
                                    <TramitesOpcionalesCard
                                        :validacion="validacion"
                                        :numero-bloque="7"
                                    />
                                </div>

                                <!-- BLOQUE 8: MÓDULO DE APROBACIÓN / DECISIÓN HUMANA (STICKY BOTTOM INTELIGENTE) -->
                                <DecisionHumanaCard
                                    :validacion="validacion"
                                    :tipos-contrato="tiposContrato"
                                    :numero-bloque="8"
                                />
                            </template>

                            <!-- ================================================================== -->
                            <!-- FLUJO ESTÁNDAR PARA CATEGORÍA PARTICULAR Y NUEVOS                  -->
                            <!-- ================================================================== -->
                            <template v-else>
                                <!-- BANNER PENDIENTE GENERAR CONSTANCIA -->
                                <section
                                    v-if="estadoVisual === 'pendiente_constancia'"
                                    class="flex flex-col justify-between gap-4 rounded-lg border border-indigo-300 bg-indigo-50 p-5 shadow-sm sm:flex-row sm:items-center"
                                >
                                    <div>
                                        <p class="text-sm font-bold text-indigo-950">
                                            Comprobante cargado · Falta generar la constancia de compra-venta
                                        </p>
                                        <p class="mt-1 text-xs text-indigo-800">
                                            El vehículo ya fue registrado en el inventario. Sube la cédula del vendedor, verifica los datos extraídos con Gemini y descarga el contrato `.docx` para completar el proceso como <strong>Aprobado</strong>.
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        class="shrink-0 rounded-md bg-yellow-500 px-5 py-2.5 text-sm font-bold text-gray-900 shadow-sm hover:bg-yellow-400"
                                        @click="mostrarModalConstancia = true"
                                    >
                                        Generar Constancia
                                    </button>
                                </section>

                                <!-- 1. RESUMEN DEL EXPEDIENTE Y DESCARGAS -->
                                <div id="sec-resumen" class="scroll-mt-6">
                                    <ResumenExpedienteCard
                                        :validacion="validacion"
                                        :cuv-url-actual="cuvUrlActual"
                                        :cedula-url-actual="cedulaUrlActual"
                                        :contrato-url-actual="contratoUrlActual"
                                    />
                                </div>

                                <!-- 2. TABLA DE DOCUMENTACIÓN -->
                                <div id="sec-documentacion" class="scroll-mt-6">
                                    <TablaDocumentacionCard
                                        :validacion="validacion"
                                        :estado-visual="estadoVisual"
                                        :cuv-url-actual="cuvUrlActual"
                                        :cedula-url-actual="cedulaUrlActual"
                                        :contrato-url-actual="contratoUrlActual"
                                        @abrir-constancia="mostrarModalConstancia = true"
                                    />
                                </div>

                                <!-- 3. GESTIÓN DE PAGOS E INGRESO A INVENTARIO -->
                                <div id="sec-pagos" class="scroll-mt-6">
                                    <GestionPagosCard :validacion="validacion" />
                                </div>

                                <!-- 4. DATOS LEÍDOS DE LA MATRÍCULA VS AXISCLOUD -->
                                <div id="sec-datos-extraidos" class="scroll-mt-6">
                                    <DatosExtraidosPanel
                                        :datos-documento="validacion.datos_documento"
                                        :datos-oficiales="validacion.datos_oficiales"
                                    />
                                </div>

                                <!-- 5. AUDITORÍA INTEGRAL Y COMPARACIÓN AUTOMÁTICA -->
                                <div id="sec-auditoria-integral" class="scroll-mt-6">
                                    <AuditoriaIntegralPanel :validacion="validacion" />
                                </div>

                                <!-- 6. SOLICITUD DE INGRESO AL INVENTARIO -->
                                <div id="sec-solicitud-ingreso" class="scroll-mt-6">
                                    <SolicitudIngresoCard :validacion="validacion" />
                                </div>

                                <!-- 7. CONTROL DE FIRMAS Y POSESIÓN FÍSICA DEL CONTRATO -->
                                <div id="sec-control-firmas" class="scroll-mt-6">
                                    <ControlFirmasContratoCard :validacion="validacion" />
                                </div>

                                <!-- 8. TRÁMITES OPCIONALES (TRANSFERENCIA DE DOMINIO Y MATRICULACIÓN) -->
                                <div id="sec-tramites-opcionales" class="scroll-mt-6">
                                    <TramitesOpcionalesCard :validacion="validacion" />
                                </div>

                                <!-- 9. DECISIÓN HUMANA (APROBACIÓN/RECHAZO — STICKY BOTTOM INTELIGENTE) -->
                                <DecisionHumanaCard
                                    :validacion="validacion"
                                    :tipos-contrato="tiposContrato"
                                    @cuv-actualizado="(url) => (cuvUrlActual = url)"
                                />
                            </template>

                            <!-- BLOQUE FINAL DE LOGÍSTICA: CONFIRMAR LISTO PARA RETIRAR (EMPRESA / NUEVOS — SOLO ADMINISTRACIÓN) -->
                            <section
                                v-if="esEmpresaONuevo && validacion.puede_marcar_listo_retiro"
                                id="sec-listo-retirar"
                                class="scroll-mt-6 rounded-xl border p-5 shadow-sm"
                                :class="
                                    validacion.listo_para_retirar_enviado
                                        ? 'border-emerald-300 bg-emerald-50/80'
                                        : puedeEnviarListoParaRetirar
                                          ? 'border-violet-300 bg-violet-50/70'
                                          : 'border-gray-200 bg-gray-50'
                                "
                            >
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="space-y-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="text-sm font-extrabold text-gray-900">
                                                🚚 Confirmación Manual de Retiro (Alistamiento → Conductor)
                                            </h3>
                                        </div>

                                        <template v-if="validacion.listo_para_retirar_enviado">
                                            <div
                                                role="status"
                                                class="inline-flex flex-wrap items-center gap-2 rounded-lg border border-emerald-300 bg-emerald-100 px-3 py-1.5 text-xs font-bold text-emerald-900"
                                            >
                                                <span>✓ Confirmado como Listo para Retirar — Enviado a Alistamiento</span>
                                            </div>
                                            <p class="text-xs text-emerald-900">
                                                <template v-if="validacion.listo_retiro_confirmado_por || validacion.listo_retiro_confirmado_en">
                                                    Confirmado
                                                    <span v-if="validacion.listo_retiro_confirmado_por">
                                                        por <strong>{{ validacion.listo_retiro_confirmado_por }}</strong>
                                                    </span>
                                                    <span v-if="validacion.listo_retiro_confirmado_en">
                                                        el <strong>{{ fechaTexto(validacion.listo_retiro_confirmado_en) }}</strong>
                                                    </span>.
                                                </template>
                                                <template v-if="validacion.conductor_asignado_nombre">
                                                    Conductor asignado: <strong>{{ validacion.conductor_asignado_nombre }}</strong>.
                                                </template>
                                                <template v-else>
                                                    Ya disponible en <strong>Alistamiento</strong> para asignar Conductor.
                                                </template>
                                            </p>
                                        </template>

                                        <template v-else-if="puedeEnviarListoParaRetirar">
                                            <p class="text-xs text-gray-700">
                                                El expediente está aprobado y tiene su comprobante de pago registrado. Haz clic en <strong>Confirmar Listo para Retirar</strong> cuando desees enviarlo manualmente a <strong>Alistamiento</strong> para asignar Conductor.
                                            </p>
                                        </template>

                                        <template v-else>
                                            <p class="text-xs font-semibold text-amber-800">
                                                🔒 Disponible después de aprobar el expediente y registrar el comprobante de pago.
                                            </p>
                                        </template>

                                        <p v-if="validacion.lugar_retiro" class="text-xs font-semibold text-violet-900">
                                            📍 Lugar de retiro: {{ validacion.lugar_retiro }}
                                        </p>
                                        <p v-if="listoRetiroForm.errors.listo_para_retirar" class="text-xs font-bold text-red-600">
                                            ⚠️ {{ listoRetiroForm.errors.listo_para_retirar }}
                                        </p>
                                    </div>

                                    <button
                                        v-if="!validacion.listo_para_retirar_enviado"
                                        type="button"
                                        :disabled="listoRetiroForm.processing || !puedeEnviarListoParaRetirar"
                                        :title="puedeEnviarListoParaRetirar ? 'Confirmar manualmente y enviar a Alistamiento para asignar Conductor' : 'Disponible después de aprobar el expediente y registrar el comprobante de pago'"
                                        @click="marcarListoParaRetirar"
                                        class="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-violet-700 px-4 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-violet-800 disabled:cursor-not-allowed disabled:bg-gray-400 disabled:opacity-60"
                                    >
                                        {{ listoRetiroForm.processing ? 'Confirmando...' : '✓ Confirmar Listo para Retirar' }}
                                    </button>
                                </div>
                            </section>
                        </div>
                    </div>
                </div>
            </div>

            <!-- MODAL DE GENERACIÓN DE CONSTANCIA / CONTRATO (NO APLICA PARA EMPRESA) -->
            <GenerarConstanciaModal
                v-if="!esEmpresa"
                :show="mostrarModalConstancia"
                :validacion="validacion"
                :cedula-url-actual="cedulaUrlActual"
                @close="mostrarModalConstancia = false"
                @cedula-actualizada="(url) => (cedulaUrlActual = url)"
                @constancia-generada="onConstanciaGenerada"
            />
        </AuthenticatedLayout>
    </div>
</template>
