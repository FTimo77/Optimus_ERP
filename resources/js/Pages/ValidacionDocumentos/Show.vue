<script setup>
import EscanerAuditoriaMatricula from '@/Components/EscanerAuditoriaMatricula.vue';
import AuditoriaIntegralPanel from '@/Components/ValidacionDocumentos/AuditoriaIntegralPanel.vue';
import ChecklistRecepcionVendedorCard from '@/Components/ValidacionDocumentos/ChecklistRecepcionVendedorCard.vue';
import ControlFirmasContratoCard from '@/Components/ValidacionDocumentos/ControlFirmasContratoCard.vue';
import DatosExtraidosPanel from '@/Components/ValidacionDocumentos/DatosExtraidosPanel.vue';
import DecisionHumanaCard from '@/Components/ValidacionDocumentos/DecisionHumanaCard.vue';
import GenerarConstanciaModal from '@/Components/ValidacionDocumentos/GenerarConstanciaModal.vue';
import GestionPagosCard from '@/Components/ValidacionDocumentos/GestionPagosCard.vue';
import ResumenExpedienteCard from '@/Components/ValidacionDocumentos/ResumenExpedienteCard.vue';
import SolicitudIngresoCard from '@/Components/ValidacionDocumentos/SolicitudIngresoCard.vue';
import TablaDocumentacionCard from '@/Components/ValidacionDocumentos/TablaDocumentacionCard.vue';
import { estadoClases, estadoTexto, fechaTexto } from '@/Composables/useValidacionDocumentoHelpers';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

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
const esNuevo = computed(() => props.validacion.categoria_ingreso === 'nuevos');
const esEmpresaONuevo = computed(() => esEmpresa.value || esNuevo.value);

const etiquetaCategoria = computed(() => {
    if (esEmpresa.value) return 'Empresa';
    if (esNuevo.value) return 'Nuevos';
    return 'Particular';
});

const expedienteAprobado = computed(() => props.validacion.estado_revision === 'aprobada');
const expedienteRechazado = computed(() => props.validacion.estado_revision === 'rechazada');
const placaDiscrepancia = computed(() => props.validacion.placa_discrepancia || { hay_discrepancia: false });

const pagoRegistrado = computed(
    () =>
        Boolean(props.validacion.comprobante_url) ||
        (Array.isArray(props.validacion.pagos) && props.validacion.pagos.length > 0) ||
        Boolean(props.validacion.credito),
);

const tipoContratoNormalizado = computed(() =>
    String(props.validacion.tipo_contrato_nombre || props.validacion.tipo_contrato || '')
        .trim()
        .toLowerCase(),
);
const esContratoSinDocumentoFisico = computed(() =>
    ['firma directa', 'propio'].includes(tipoContratoNormalizado.value),
);

const firmasCompletas = computed(() => {
    if (esContratoSinDocumentoFisico.value) return true;
    const cf = props.validacion.control_firmas || {};
    return Boolean(cf.generacion_actas && cf.firma_nosotros && cf.firma_proveedor && cf.contrato_en_oficina);
});

const puedeEnviarListoParaRetirar = computed(
    () =>
        expedienteAprobado.value &&
        pagoRegistrado.value &&
        !props.validacion.listo_para_retirar_enviado,
);

const estadoVisual = computed(() => {
    if (!esEmpresa.value && props.validacion.estado_revision === 'aprobada' && !contratoUrlActual.value) {
        return 'pendiente_constancia';
    }
    return props.validacion.estado_revision;
});

// =========================================================================
// ESTADOS DE LOS 3 PASOS DEL FLUJO PRINCIPAL (GRUPO A)
// =========================================================================
const estadoPaso1 = computed(() => {
    if (placaDiscrepancia.value.hay_discrepancia) return 'alerta';
    if (props.validacion.documento_url || esNuevo.value) return 'ok';
    return 'pendiente';
});

const estadoPaso2 = computed(() => {
    if (expedienteRechazado.value) return 'alerta';
    if (expedienteAprobado.value) return 'ok';
    return 'pendiente';
});

const estadoPaso3 = computed(() => {
    if (pagoRegistrado.value) return 'ok';
    return 'pendiente';
});

const pasoActual = computed(() => {
    if (estadoPaso1.value !== 'ok') return 1;
    if (estadoPaso2.value !== 'ok') return 2;
    if (estadoPaso3.value !== 'ok') return 3;
    return 0; // Flujo principal completado 3/3
});

const resumenPaso1 = computed(() => {
    if (placaDiscrepancia.value.hay_discrepancia) {
        return 'Discrepancia crítica de placa detectada — requiere corrección';
    }
    if (esNuevo.value && !props.validacion.documento_url) {
        return 'Vehículo Nuevo (matrícula definitiva se completará en Inventario)';
    }
    if (props.validacion.documento_url) {
        const alertas = Number(props.validacion.alertas_criticas || 0);
        return alertas > 0
            ? `Matrícula cargada · ${alertas} alerta(s) en auditoría oficial`
            : 'Matrícula cargada y validada sin discrepancias críticas';
    }
    return 'Pendiente subir matrícula y ejecutar auditoría';
});

const resumenPaso2 = computed(() => {
    if (expedienteAprobado.value) {
        const contrato = props.validacion.tipo_contrato_nombre || props.validacion.tipo_contrato;
        return contrato ? `Aprobado · Contrato: ${contrato}` : 'Expediente aprobado';
    }
    if (expedienteRechazado.value) return 'Expediente rechazado — requiere subsanación';
    if (!esEmpresaONuevo.value && !cuvUrlActual.value) {
        return '⚠️ Falta subir el CUV obligatorio (categoría Particular) antes de aprobar o rechazar';
    }
    return 'Pendiente decisión administrativa (Aprobar / Rechazar)';
});

const resumenPaso3 = computed(() => {
    if (pagoRegistrado.value) {
        if (props.validacion.credito) return 'Acuerdo de crédito registrado';
        const cant = Array.isArray(props.validacion.pagos) ? props.validacion.pagos.length : 0;
        return cant > 0 ? `${cant} comprobante(s) de pago registrado(s)` : 'Comprobante de pago registrado';
    }
    if (!expedienteAprobado.value) return 'Se habilita al aprobar el Paso 2';
    return 'Pendiente registrar forma de pago y comprobante';
});

// Control de expansión progresiva: pasos completados inician colapsados para no saturar
const pasosExpandidos = reactive({
    1: estadoPaso1.value !== 'ok',
    2: estadoPaso2.value !== 'ok',
    3: estadoPaso3.value !== 'ok' || (expedienteAprobado.value && !pagoRegistrado.value),
});

watch(pasoActual, (nuevoPaso, pasoPrevio) => {
    if (nuevoPaso !== pasoPrevio && nuevoPaso >= 1 && nuevoPaso <= 3) {
        pasosExpandidos[nuevoPaso] = true;
    }
});

const togglePaso = (num) => {
    pasosExpandidos[num] = !pasosExpandidos[num];
};

const pasosStepper = computed(() => [
    {
        numero: 1,
        id: 'sec-paso-1',
        titulo: 'Documentación y Análisis',
        subtitulo: esEmpresa.value ? 'Matrícula, Auditoría IA y RTV' : 'Matrícula, Respaldos y Axis/SRI',
        estado: estadoPaso1.value,
    },
    {
        numero: 2,
        id: 'sec-paso-2',
        titulo: 'Aprobación / Rechazo',
        subtitulo: 'Tipo de contrato y decisión',
        estado: estadoPaso2.value,
    },
    {
        numero: 3,
        id: 'sec-paso-3',
        titulo: 'Pagos y Comprobantes',
        subtitulo: 'Contado, cuotas o crédito',
        estado: estadoPaso3.value,
    },
]);

// =========================================================================
// BARRA LATERAL EN 2 GRUPOS: GRUPO A (FLUJO PRINCIPAL) Y GRUPO B (OPCIONALES)
// =========================================================================
const grupoASecciones = computed(() => [
    {
        id: 'sec-paso-1',
        paso: 1,
        etiquetaPaso: 'Paso 1',
        label: 'Documentación y Análisis',
        estado: estadoPaso1.value,
    },
    {
        id: 'sec-paso-2',
        paso: 2,
        etiquetaPaso: 'Paso 2',
        label: 'Aprobación / Rechazo',
        estado: estadoPaso2.value,
    },
    {
        id: 'sec-paso-3',
        paso: 3,
        etiquetaPaso: 'Paso 3',
        label: 'Pagos y Comprobantes',
        estado: estadoPaso3.value,
    },
]);

const grupoBSecciones = computed(() => {
    const lista = [
        {
            id: 'sec-resumen-ingreso',
            label: 'Resumen y Datos de Ingreso',
            estado: 'ok',
        },
        {
            id: 'sec-control-firmas',
            label: 'Firmas y Contrato',
            estado: esContratoSinDocumentoFisico.value
                ? 'opcional'
                : firmasCompletas.value
                  ? 'ok'
                  : 'pendiente',
        },
    ];

    if (esEmpresaONuevo.value) {
        const llavesOk = !esEmpresa.value || Number(props.validacion.cantidad_llaves_confirmadas || 0) > 0;
        const retiroOk = !props.validacion.puede_marcar_listo_retiro || Boolean(props.validacion.listo_para_retirar_enviado);
        lista.push({
            id: 'sec-llaves-retiro',
            label: esEmpresa.value ? 'Llaves y Retiro' : 'Listo para Retirar',
            estado: llavesOk && retiroOk ? 'ok' : 'pendiente',
        });
    }

    return lista;
});

const todasLasSecciones = computed(() => [...grupoASecciones.value, ...grupoBSecciones.value]);

const seccionActiva = ref('');
let observerSecciones = null;

const iconoEstado = (estado) => {
    if (estado === 'ok') return '✓';
    if (estado === 'alerta') return '!';
    if (estado === 'opcional') return '—';
    return '●';
};

const claseInsigniaEstado = (estado) => {
    if (estado === 'ok') return 'bg-emerald-100 text-emerald-700';
    if (estado === 'alerta') return 'bg-red-100 text-red-700';
    if (estado === 'opcional') return 'bg-gray-100 text-gray-500';
    return 'bg-amber-100 text-amber-700';
};

const tituloEstado = (estado) => {
    if (estado === 'ok') return 'Completado';
    if (estado === 'alerta') return 'Alerta / Rechazado';
    if (estado === 'opcional') return 'Opcional / No aplica';
    return 'Pendiente';
};

const irASeccion = async (id, pasoNum = null) => {
    if (pasoNum !== null && pasoNum >= 1 && pasoNum <= 3) {
        pasosExpandidos[pasoNum] = true;
        await nextTick();
    }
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

    if (!todasLasSecciones.value.length) return;

    if (!seccionActiva.value || !todasLasSecciones.value.some((s) => s.id === seccionActiva.value)) {
        seccionActiva.value = pasoActual.value >= 1 ? `sec-paso-${pasoActual.value}` : 'sec-paso-1';
    }

    if (typeof window === 'undefined' || !('IntersectionObserver' in window)) return;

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

    todasLasSecciones.value.forEach((sec) => {
        const el = document.getElementById(sec.id);
        if (el) observerSecciones.observe(el);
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
    () => todasLasSecciones.value.map((s) => s.id).join(','),
    () => {
        configurarObserverSecciones();
    },
);

// =========================================================================
// FORMULARIOS ESPECÍFICOS (EMPRESA / LISTO PARA RETIRAR)
// =========================================================================
const listoRetiroForm = useForm({});

const marcarListoParaRetirar = () => {
    if (listoRetiroForm.processing || !puedeEnviarListoParaRetirar.value) return;
    listoRetiroForm.post(route('validacion-documentos.listo-para-retirar', props.validacion.id), {
        preserveScroll: true,
    });
};

const normalizarPlacaPosicional = (valor) => {
    const limpia = String(valor || '')
        .toUpperCase()
        .replace(/[^A-Z0-9]/g, '');

    if (limpia.length === 0) return '';

    const mapaLetras = { '0': 'O', '1': 'I', '8': 'B', '5': 'S', '2': 'Z' };
    const mapaNumeros = { O: '0', D: '0', Q: '0', I: '1', L: '1', B: '8', S: '5', Z: '2' };

    const parteLetras = limpia
        .slice(0, 3)
        .split('')
        .map((c) => mapaLetras[c] ?? c)
        .join('');
    const parteNumeros = limpia
        .slice(3)
        .split('')
        .map((c) => mapaNumeros[c] ?? c)
        .join('');

    return (parteLetras + parteNumeros).slice(0, 10);
};

const formCorregirPlaca = useForm({
    placa: normalizarPlacaPosicional(props.validacion.placa_discrepancia?.placa_matricula || props.validacion.placa || ''),
});

const editandoLecturaIaBanner = ref(false);
const formCorregirLecturaIa = useForm({
    placa: normalizarPlacaPosicional(props.validacion.placa || ''),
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
        formCorregirPlaca.placa = normalizarPlacaPosicional(v.placa_discrepancia?.placa_matricula || v.placa || '');
        formCorregirLecturaIa.placa = normalizarPlacaPosicional(v.placa || '');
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
    formCorregirPlaca.placa = normalizarPlacaPosicional(formCorregirPlaca.placa);
    formCorregirPlaca.patch(route('validacion-documentos.placa.update', props.validacion.id), {
        preserveScroll: true,
    });
};

const corregirLecturaIa = (placaForzada = null) => {
    if (formCorregirLecturaIa.processing) return;
    formCorregirLecturaIa.placa = normalizarPlacaPosicional(
        placaForzada !== null ? placaForzada : formCorregirLecturaIa.placa,
    );
    formCorregirLecturaIa.patch(route('validacion-documentos.corregir-lectura-ia', props.validacion.id), {
        preserveScroll: true,
        onSuccess: () => {
            editandoLecturaIaBanner.value = false;
        },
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
                        <h2 class="mt-1.5 text-xl font-semibold leading-tight text-gray-800">
                            Expediente Documental: <span class="font-mono font-extrabold">{{ validacion.placa }}</span>
                        </h2>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="w-fit rounded-full px-3 py-1 text-xs font-semibold uppercase tracking-wide"
                            :class="
                                esEmpresa
                                    ? 'bg-slate-800 text-yellow-400'
                                    : esNuevo
                                      ? 'bg-indigo-900 text-yellow-300'
                                      : 'bg-gray-100 text-gray-700'
                            "
                        >
                            {{ etiquetaCategoria }}
                        </span>
                        <span :class="estadoClases(estadoVisual)" class="w-fit rounded-full px-3 py-1 text-sm font-semibold">
                            {{ estadoTexto(estadoVisual) }}
                        </span>
                    </div>
                </div>
            </template>

            <div class="py-6">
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

                    <!-- ================================================================== -->
                    <!-- STEPPER VISUAL INTERACTIVO SUPERIOR (3 PASOS PRINCIPALES)          -->
                    <!-- ================================================================== -->
                    <section
                        aria-label="Progreso del flujo principal del expediente"
                        class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-5"
                    >
                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="rounded bg-gray-900 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-yellow-400">
                                    Flujo Principal
                                </span>
                                <p class="text-xs font-bold text-gray-700">
                                    Completa los 3 pasos en orden para cerrar el ingreso documental y financiero
                                </p>
                            </div>
                            <span
                                v-if="pasoActual === 0"
                                class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-3 py-1 text-xs font-extrabold text-emerald-800"
                            >
                                ✓ Flujo Principal Completado (3/3)
                            </span>
                            <span
                                v-else
                                class="inline-flex items-center gap-1 rounded-full bg-yellow-100 px-3 py-1 text-xs font-extrabold text-yellow-900"
                            >
                                Paso Actual: {{ pasoActual }} de 3
                            </span>
                        </div>

                        <ol class="grid grid-cols-1 gap-3 md:grid-cols-3">
                            <li v-for="step in pasosStepper" :key="step.numero">
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-3 rounded-xl border p-3.5 text-left transition"
                                    :class="
                                        pasoActual === step.numero
                                            ? 'border-yellow-500 bg-yellow-50/70 ring-2 ring-yellow-400 shadow-sm'
                                            : step.estado === 'ok'
                                              ? 'border-emerald-200 bg-emerald-50/50 hover:bg-emerald-50'
                                              : step.estado === 'alerta'
                                                ? 'border-red-300 bg-red-50/70 hover:bg-red-50'
                                                : 'border-gray-200 bg-gray-50/60 hover:bg-gray-100/70'
                                    "
                                    @click="irASeccion(step.id, step.numero)"
                                >
                                    <span
                                        class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-extrabold"
                                        :class="
                                            step.estado === 'ok'
                                                ? 'bg-emerald-600 text-white'
                                                : step.estado === 'alerta'
                                                  ? 'bg-red-600 text-white'
                                                  : pasoActual === step.numero
                                                    ? 'bg-gray-900 text-yellow-400'
                                                    : 'bg-gray-200 text-gray-600'
                                        "
                                    >
                                        {{ step.estado === 'ok' ? '✓' : step.estado === 'alerta' ? '!' : step.numero }}
                                    </span>

                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="text-[10px] font-extrabold uppercase tracking-wider text-gray-500">
                                                Paso {{ step.numero }}
                                            </span>
                                            <span
                                                v-if="pasoActual === step.numero"
                                                class="rounded-full bg-yellow-400 px-2 py-0.5 text-[10px] font-extrabold text-gray-950"
                                            >
                                                Paso Actual
                                            </span>
                                            <span
                                                v-else-if="step.estado === 'ok'"
                                                class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800"
                                            >
                                                Completado
                                            </span>
                                            <span
                                                v-else-if="step.estado === 'alerta'"
                                                class="rounded-full bg-red-100 px-2 py-0.5 text-[10px] font-bold text-red-800"
                                            >
                                                Atención
                                            </span>
                                        </div>
                                        <p class="truncate text-xs font-extrabold text-gray-900">
                                            {{ step.titulo }}
                                        </p>
                                        <p class="truncate text-[11px] text-gray-500">
                                            {{ step.subtitulo }}
                                        </p>
                                    </div>
                                </button>
                            </li>
                        </ol>
                    </section>

                    <!-- BARRA HORIZONTAL COMPACTA PARA MÓVILES / TABLETS (< lg) -->
                    <nav
                        aria-label="Índice rápido del expediente"
                        class="sticky top-2 z-20 -mx-1 rounded-xl border border-gray-200 bg-white/95 p-2 shadow-sm backdrop-blur lg:hidden"
                    >
                        <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5">
                            <button
                                v-for="sec in grupoASecciones"
                                :key="sec.id"
                                type="button"
                                class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs transition"
                                :class="
                                    seccionActiva === sec.id
                                        ? 'border-yellow-500 bg-yellow-50 font-bold text-gray-900 shadow-xs'
                                        : 'border-gray-200 bg-white font-medium text-gray-700 hover:bg-gray-50'
                                "
                                @click="irASeccion(sec.id, sec.paso)"
                            >
                                <span
                                    class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[10px] font-extrabold"
                                    :class="claseInsigniaEstado(sec.estado)"
                                >
                                    {{ iconoEstado(sec.estado) }}
                                </span>
                                <span>{{ sec.etiquetaPaso }}: {{ sec.label }}</span>
                            </button>

                            <span class="mx-1 h-5 w-px shrink-0 bg-gray-300" />

                            <button
                                v-for="sec in grupoBSecciones"
                                :key="sec.id"
                                type="button"
                                class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-dashed px-2.5 py-1.5 text-xs transition"
                                :class="
                                    seccionActiva === sec.id
                                        ? 'border-indigo-400 bg-indigo-50 font-bold text-indigo-950'
                                        : 'border-gray-300 bg-gray-50 font-medium text-gray-600 hover:bg-gray-100'
                                "
                                @click="irASeccion(sec.id)"
                            >
                                <span
                                    class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[10px] font-extrabold"
                                    :class="claseInsigniaEstado(sec.estado)"
                                >
                                    {{ iconoEstado(sec.estado) }}
                                </span>
                                <span>{{ sec.label }}</span>
                            </button>
                        </div>
                    </nav>

                    <!-- LAYOUT PRINCIPAL EN 2 COLUMNAS (DESKTOP: STICKY SIDEBAR + CONTENIDO) -->
                    <div class="lg:grid lg:grid-cols-12 lg:items-start lg:gap-6">
                        <!-- COLUMNA IZQUIERDA: STICKY SIDEBAR DIVIDIDA EN 2 GRUPOS -->
                        <aside class="hidden lg:col-span-3 lg:block">
                            <nav
                                aria-label="Navegación del expediente"
                                class="sticky top-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm"
                            >
                                <div class="bg-gray-900 px-4 py-3 text-white">
                                    <p class="text-xs font-extrabold uppercase tracking-wider text-yellow-400">
                                        Guía del Expediente
                                    </p>
                                    <p class="mt-0.5 font-mono text-[11px] text-gray-300">
                                        {{ validacion.placa }} · #{{ validacion.id }}
                                    </p>
                                </div>

                                <!-- GRUPO A: FLUJO PRINCIPAL OBLIGATORIO -->
                                <div class="border-b border-gray-200">
                                    <div class="bg-gray-50 px-3.5 py-2">
                                        <p class="text-[10px] font-extrabold uppercase tracking-wider text-gray-600">
                                            Grupo A · Flujo Principal (1–3)
                                        </p>
                                    </div>
                                    <ul class="divide-y divide-gray-100">
                                        <li v-for="sec in grupoASecciones" :key="sec.id">
                                            <button
                                                type="button"
                                                class="flex w-full items-center justify-between gap-2 px-3.5 py-2.5 text-left text-xs transition"
                                                :class="
                                                    seccionActiva === sec.id
                                                        ? 'border-l-4 border-yellow-500 bg-yellow-50 font-bold text-gray-900'
                                                        : pasoActual === sec.paso
                                                          ? 'border-l-4 border-yellow-300 bg-yellow-50/40 font-semibold text-gray-900 hover:bg-yellow-50'
                                                          : 'border-l-4 border-transparent font-medium text-gray-700 hover:bg-gray-50 hover:text-gray-900'
                                                "
                                                @click="irASeccion(sec.id, sec.paso)"
                                            >
                                                <span class="flex min-w-0 items-center gap-2">
                                                    <span
                                                        class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-extrabold"
                                                        :class="
                                                            pasoActual === sec.paso
                                                                ? 'bg-gray-900 text-yellow-400'
                                                                : sec.estado === 'ok'
                                                                  ? 'bg-emerald-600 text-white'
                                                                  : sec.estado === 'alerta'
                                                                    ? 'bg-red-600 text-white'
                                                                    : 'bg-gray-100 text-gray-600'
                                                        "
                                                    >
                                                        {{ sec.paso }}
                                                    </span>
                                                    <span class="truncate">{{ sec.label }}</span>
                                                </span>
                                                <span
                                                    class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[10px] font-extrabold"
                                                    :class="claseInsigniaEstado(sec.estado)"
                                                    :title="tituloEstado(sec.estado)"
                                                >
                                                    {{ iconoEstado(sec.estado) }}
                                                </span>
                                            </button>
                                        </li>
                                    </ul>
                                </div>

                                <!-- GRUPO B: SEGUIMIENTO Y ELEMENTOS OPCIONALES -->
                                <div>
                                    <div class="bg-slate-50 px-3.5 py-2">
                                        <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">
                                            Grupo B · Seguimiento / Opcional
                                        </p>
                                    </div>
                                    <ul class="divide-y divide-gray-100">
                                        <li v-for="sec in grupoBSecciones" :key="sec.id">
                                            <button
                                                type="button"
                                                class="flex w-full items-center justify-between gap-2 px-3.5 py-2.5 text-left text-xs transition"
                                                :class="
                                                    seccionActiva === sec.id
                                                        ? 'border-l-4 border-indigo-500 bg-indigo-50/70 font-bold text-indigo-950'
                                                        : 'border-l-4 border-transparent font-medium text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                                "
                                                @click="irASeccion(sec.id)"
                                            >
                                                <span class="truncate">{{ sec.label }}</span>
                                                <span
                                                    class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[10px] font-extrabold"
                                                    :class="claseInsigniaEstado(sec.estado)"
                                                    :title="tituloEstado(sec.estado)"
                                                >
                                                    {{ iconoEstado(sec.estado) }}
                                                </span>
                                            </button>
                                        </li>
                                    </ul>
                                </div>

                                <!-- LEYENDA COMPACTA -->
                                <div class="flex flex-wrap items-center gap-2.5 border-t border-gray-100 bg-gray-50 px-3.5 py-2.5 text-[10px] font-semibold text-gray-500">
                                    <span class="inline-flex items-center gap-1 text-emerald-700">✓ Listo</span>
                                    <span class="inline-flex items-center gap-1 text-amber-700">● Pendiente</span>
                                    <span class="inline-flex items-center gap-1 text-red-700">! Alerta</span>
                                    <span class="inline-flex items-center gap-1 text-gray-500">— Opcional</span>
                                </div>
                            </nav>
                        </aside>

                        <!-- COLUMNA DERECHA: CONTENIDO GUIADO EN 2 GRUPOS -->
                        <div class="min-w-0 space-y-6 lg:col-span-9">
                            <!-- BANNER DE CIERRE COMPLETADO (EMPRESA) -->
                            <div
                                v-if="esEmpresa && (estadoVisual === 'aprobada' || estadoVisual === 'registrada')"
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

                            <!-- BANNER PENDIENTE GENERAR CONSTANCIA (PARTICULAR / NUEVOS) -->
                            <section
                                v-if="!esEmpresa && estadoVisual === 'pendiente_constancia'"
                                class="flex flex-col justify-between gap-4 rounded-xl border border-indigo-300 bg-indigo-50 p-5 shadow-sm sm:flex-row sm:items-center"
                            >
                                <div>
                                    <p class="text-sm font-bold text-indigo-950">
                                        Comprobante cargado · Falta generar la Constancia de compra
                                    </p>
                                    <p class="mt-1 text-xs text-indigo-800">
                                        El vehículo ya fue registrado en el inventario. Sube la cédula del vendedor, verifica los datos extraídos con Gemini y descarga la Constancia de compra `.docx` para completar el proceso como <strong>Aprobado</strong>.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    class="shrink-0 rounded-md bg-yellow-500 px-5 py-2.5 text-sm font-bold text-gray-900 shadow-sm hover:bg-yellow-400"
                                    @click="mostrarModalConstancia = true"
                                >
                                    Generar Constancia de compra
                                </button>
                            </section>

                            <!-- ============================================================== -->
                            <!-- PASO 1: DOCUMENTACIÓN Y ANÁLISIS (MATRÍCULA + AUDITORÍA)        -->
                            <!-- ============================================================== -->
                            <section
                                id="sec-paso-1"
                                class="scroll-mt-6 overflow-hidden rounded-2xl border bg-white shadow-sm transition"
                                :class="
                                    pasoActual === 1
                                        ? 'border-yellow-500 ring-2 ring-yellow-400'
                                        : estadoPaso1 === 'ok'
                                          ? 'border-emerald-200'
                                          : estadoPaso1 === 'alerta'
                                            ? 'border-red-400 ring-2 ring-red-200'
                                            : 'border-gray-200'
                                "
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5"
                                    :class="
                                        pasoActual === 1
                                            ? 'bg-gray-900 text-white'
                                            : estadoPaso1 === 'ok'
                                              ? 'border-b border-emerald-200 bg-emerald-50/80 text-emerald-950'
                                              : estadoPaso1 === 'alerta'
                                                ? 'border-b border-red-200 bg-red-50 text-red-950'
                                                : 'border-b border-gray-200 bg-gray-50 text-gray-900'
                                    "
                                >
                                    <div class="flex items-center gap-3">
                                        <span
                                            class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-extrabold"
                                            :class="
                                                estadoPaso1 === 'ok'
                                                    ? 'bg-emerald-600 text-white'
                                                    : estadoPaso1 === 'alerta'
                                                      ? 'bg-red-600 text-white'
                                                      : 'bg-yellow-400 text-gray-950'
                                            "
                                        >
                                            {{ estadoPaso1 === 'ok' ? '✓' : '1' }}
                                        </span>
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h3 class="text-sm font-extrabold">
                                                    Paso 1: Documentación y Análisis (Matrícula y Auditoría)
                                                </h3>
                                                <span
                                                    v-if="pasoActual === 1"
                                                    class="rounded-full bg-yellow-400 px-2.5 py-0.5 text-[10px] font-extrabold uppercase text-gray-950"
                                                >
                                                    Paso Actual
                                                </span>
                                                <span
                                                    v-else-if="estadoPaso1 === 'ok'"
                                                    class="rounded-full bg-emerald-600 px-2.5 py-0.5 text-[10px] font-bold uppercase text-white"
                                                >
                                                    Completado
                                                </span>
                                            </div>
                                            <p
                                                class="mt-0.5 text-xs"
                                                :class="pasoActual === 1 ? 'text-gray-300' : 'text-gray-600'"
                                            >
                                                {{ resumenPaso1 }}
                                            </p>
                                        </div>
                                    </div>

                                    <button
                                        type="button"
                                        class="rounded-lg border px-3 py-1.5 text-xs font-bold transition"
                                        :class="
                                            pasoActual === 1
                                                ? 'border-gray-600 bg-gray-800 text-gray-100 hover:bg-gray-700'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                                        "
                                        @click="togglePaso(1)"
                                    >
                                        {{ pasosExpandidos[1] ? 'Ocultar detalle ▲' : 'Ver / Editar detalle ▼' }}
                                    </button>
                                </div>

                                <div v-show="pasosExpandidos[1]" class="space-y-5 p-5">
                                    <!-- BANNER CRÍTICO ANTI-ERROR DE TIPEO DE PLACA / LECTURA IA -->
                                    <div
                                        v-if="placaDiscrepancia.hay_discrepancia"
                                        role="alert"
                                        class="space-y-4 rounded-xl border-2 border-red-500 bg-red-50 p-5 shadow-sm"
                                    >
                                        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                                            <div>
                                                <p class="text-sm font-extrabold text-red-900">
                                                    🚨 Discrepancia de placa detectada entre expediente y lectura IA
                                                </p>
                                                <p class="mt-1 text-sm text-red-800">
                                                    Placa ingresada inicialmente:
                                                    <strong class="rounded bg-white px-1.5 py-0.5 font-mono text-gray-900">{{ placaDiscrepancia.placa_ingresada }}</strong>
                                                    · Placa leída por IA / matrícula:
                                                    <strong class="rounded bg-white px-1.5 py-0.5 font-mono text-red-900">{{ placaDiscrepancia.placa_matricula || placaDiscrepancia.placa_oficial }}</strong>.
                                                </p>
                                                <p class="mt-1 text-xs text-red-700">
                                                    La aprobación permanecerá bloqueada hasta confirmar cuál placa es la correcta (puedes corregir la lectura de Gemini con 1 clic o corregir la placa digitada en el expediente).
                                                </p>
                                            </div>

                                            <!-- Opción A: Corregir la placa digitada en el expediente -->
                                            <form
                                                v-if="validacion.estado_revision === 'pendiente'"
                                                class="flex shrink-0 flex-col gap-1.5 rounded-lg border border-red-200 bg-white/80 p-3"
                                                @submit.prevent="corregirPlacaExpediente"
                                            >
                                                <span class="text-[10px] font-bold uppercase tracking-wide text-red-800">
                                                    Si el error fue al digitar el expediente:
                                                </span>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <input
                                                        :value="formCorregirPlaca.placa"
                                                        type="text"
                                                        maxlength="10"
                                                        placeholder="Ej. POA1234"
                                                        class="w-32 rounded-md border-red-300 bg-white px-2.5 py-1.5 font-mono text-xs font-extrabold uppercase text-gray-900 shadow-xs focus:border-red-500 focus:ring-red-500"
                                                        required
                                                        @input="formCorregirPlaca.placa = normalizarPlacaPosicional($event.target.value)"
                                                    />
                                                    <button
                                                        type="submit"
                                                        :disabled="formCorregirPlaca.processing"
                                                        class="rounded-md bg-red-700 px-3 py-1.5 text-xs font-bold text-white shadow-xs hover:bg-red-800 disabled:opacity-50"
                                                    >
                                                        {{ formCorregirPlaca.processing ? 'Corrigiendo...' : 'Corregir expediente' }}
                                                    </button>
                                                </div>
                                            </form>
                                        </div>

                                        <!-- Opción B: Corregir lo que Gemini leyó mal en la matrícula -->
                                        <div
                                            v-if="validacion.estado_revision === 'pendiente'"
                                            class="rounded-lg border border-amber-300 bg-amber-50/90 p-3.5"
                                        >
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <p class="text-xs font-extrabold text-amber-950">
                                                    🤖 ¿Gemini leyó mal una letra o dígito de la foto de matrícula?
                                                </p>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <button
                                                        type="button"
                                                        :disabled="formCorregirLecturaIa.processing"
                                                        class="rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-xs hover:bg-gray-800 disabled:opacity-50"
                                                        @click="corregirLecturaIa(placaDiscrepancia.placa_ingresada)"
                                                    >
                                                        {{
                                                            formCorregirLecturaIa.processing
                                                                ? 'Re-auditando...'
                                                                : `✓ Usar placa ingresada (${placaDiscrepancia.placa_ingresada}) y re-auditar`
                                                        }}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="rounded-md border border-amber-400 bg-white px-3 py-1.5 text-xs font-bold text-amber-900 hover:bg-amber-100"
                                                        @click="editandoLecturaIaBanner = !editandoLecturaIaBanner"
                                                    >
                                                        ✏️ Corregir lectura IA
                                                    </button>
                                                </div>
                                            </div>

                                            <form
                                                v-if="editandoLecturaIaBanner"
                                                class="mt-3 flex flex-wrap items-end gap-2 border-t border-amber-200 pt-3"
                                                @submit.prevent="corregirLecturaIa()"
                                            >
                                                <div>
                                                    <label class="block text-[10px] font-bold uppercase text-amber-900">
                                                        Placa real de la matrícula (3 letras + números)
                                                    </label>
                                                    <input
                                                        :value="formCorregirLecturaIa.placa"
                                                        type="text"
                                                        maxlength="10"
                                                        required
                                                        placeholder="Ej. PBG1234"
                                                        class="mt-0.5 w-40 rounded-md border-amber-400 bg-white px-3 py-1.5 font-mono text-sm font-extrabold uppercase text-gray-900 shadow-xs focus:border-amber-500 focus:ring-amber-500"
                                                        @input="formCorregirLecturaIa.placa = normalizarPlacaPosicional($event.target.value)"
                                                    />
                                                </div>
                                                <button
                                                    type="submit"
                                                    :disabled="formCorregirLecturaIa.processing"
                                                    class="rounded-md bg-indigo-700 px-3.5 py-2 text-xs font-bold text-white shadow-xs hover:bg-indigo-800 disabled:opacity-50"
                                                >
                                                    {{ formCorregirLecturaIa.processing ? 'Re-auditando...' : 'Guardar corrección y re-auditar' }}
                                                </button>
                                            </form>

                                            <p v-if="formCorregirLecturaIa.errors.placa" class="mt-2 text-xs font-semibold text-red-700">
                                                {{ formCorregirLecturaIa.errors.placa }}
                                            </p>
                                        </div>

                                        <p v-if="formCorregirPlaca.errors.placa" class="text-xs font-semibold text-red-700">
                                            {{ formCorregirPlaca.errors.placa }}
                                        </p>
                                    </div>

                                    <!-- CONTENIDO PASO 1 PARA CATEGORÍA EMPRESA -->
                                    <template v-if="esEmpresa">
                                        <EscanerAuditoriaMatricula
                                            v-if="validacion.estado_revision === 'pendiente'"
                                            :endpoint-url="route('validacion-documentos.escanear.matricula', validacion.id)"
                                            input-id-prefix="show-empresa-matricula"
                                            titulo="Escáner IA de Matrícula + Auditoría Oficial (Categoría Empresa)"
                                            subtitulo="Sube la matrícula de este vehículo de Empresa para extraer sus datos con Gemini y compararlos contra AxisCloud, SRI, Autority, Fiscalía, SUPA y SATJE."
                                            @success="onAuditoriaEmpresaExitosa"
                                        />

                                        <!-- Documentación Empresa (Matrícula + RTV opcional / fecha manual) -->
                                        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
                                            <div class="border-b border-gray-200 bg-gray-50 px-4 py-2.5">
                                                <h4 class="text-xs font-extrabold uppercase tracking-wide text-gray-700">
                                                    Respaldos Documentales (Almacenamiento Privado Seguro)
                                                </h4>
                                                <p class="text-[11px] text-gray-500">
                                                    Para categoría Empresa no se requiere CUV ni cédula de vendedor.
                                                </p>
                                            </div>
                                            <div class="divide-y divide-gray-200">
                                                <div class="flex flex-col justify-between gap-3 px-4 py-3.5 sm:flex-row sm:items-center">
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

                                                <div class="space-y-3 px-4 py-3.5">
                                                    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                                                        <div>
                                                            <p class="text-sm font-semibold text-gray-900">
                                                                Revisión Técnica Vehicular (RTV)
                                                                <span class="text-xs font-normal text-gray-500">(Opcional)</span>
                                                            </p>
                                                            <p class="text-xs text-gray-500">
                                                                Sube el certificado RTV en PDF/imagen o ingresa manualmente la fecha de última revisión.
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
                                                        class="grid grid-cols-1 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3.5 md:grid-cols-12 md:items-end"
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

                                                        <div v-if="!validacion.revision_url" class="md:col-span-4">
                                                            <label for="empresa-fecha-rtv" class="block text-xs font-semibold text-gray-700">
                                                                O ingresa fecha de última revisión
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
                                                                {{ formRevision.processing ? 'Guardando...' : 'Guardar RTV' }}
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
                                        </div>

                                        <DatosExtraidosPanel
                                            v-if="validacion.datos_documento || validacion.datos_oficiales"
                                            :datos-documento="validacion.datos_documento"
                                            :datos-oficiales="validacion.datos_oficiales"
                                            :validacion-id="validacion.id"
                                            :placa-expediente="validacion.placa"
                                            :editable="validacion.estado_revision === 'pendiente'"
                                        />

                                        <AuditoriaIntegralPanel :validacion="validacion" />
                                    </template>

                                    <!-- CONTENIDO PASO 1 PARA CATEGORÍA PARTICULAR Y NUEVOS -->
                                    <template v-else>
                                        <TablaDocumentacionCard
                                            :validacion="validacion"
                                            :estado-visual="estadoVisual"
                                            :cuv-url-actual="cuvUrlActual"
                                            :cedula-url-actual="cedulaUrlActual"
                                            :contrato-url-actual="contratoUrlActual"
                                            @abrir-constancia="mostrarModalConstancia = true"
                                        />

                                        <DatosExtraidosPanel
                                            :datos-documento="validacion.datos_documento"
                                            :datos-oficiales="validacion.datos_oficiales"
                                            :validacion-id="validacion.id"
                                            :placa-expediente="validacion.placa"
                                            :editable="validacion.estado_revision === 'pendiente'"
                                        />

                                        <AuditoriaIntegralPanel :validacion="validacion" />
                                    </template>
                                </div>
                            </section>

                            <!-- ============================================================== -->
                            <!-- PASO 2: APROBACIÓN O RECHAZO DEL EXPEDIENTE                     -->
                            <!-- ============================================================== -->
                            <section
                                id="sec-paso-2"
                                class="scroll-mt-6 overflow-hidden rounded-2xl border bg-white shadow-sm transition"
                                :class="
                                    pasoActual === 2
                                        ? 'border-yellow-500 ring-2 ring-yellow-400'
                                        : estadoPaso2 === 'ok'
                                          ? 'border-emerald-200'
                                          : estadoPaso2 === 'alerta'
                                            ? 'border-red-400 ring-2 ring-red-200'
                                            : 'border-gray-200'
                                "
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5"
                                    :class="
                                        pasoActual === 2
                                            ? 'bg-gray-900 text-white'
                                            : estadoPaso2 === 'ok'
                                              ? 'border-b border-emerald-200 bg-emerald-50/80 text-emerald-950'
                                              : estadoPaso2 === 'alerta'
                                                ? 'border-b border-red-200 bg-red-50 text-red-950'
                                                : 'border-b border-gray-200 bg-gray-50 text-gray-900'
                                    "
                                >
                                    <div class="flex items-center gap-3">
                                        <span
                                            class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-extrabold"
                                            :class="
                                                estadoPaso2 === 'ok'
                                                    ? 'bg-emerald-600 text-white'
                                                    : estadoPaso2 === 'alerta'
                                                      ? 'bg-red-600 text-white'
                                                      : pasoActual === 2
                                                        ? 'bg-yellow-400 text-gray-950'
                                                        : 'bg-gray-200 text-gray-600'
                                            "
                                        >
                                            {{ estadoPaso2 === 'ok' ? '✓' : estadoPaso2 === 'alerta' ? '✕' : '2' }}
                                        </span>
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h3 class="text-sm font-extrabold">
                                                    Paso 2: Aprobación o Rechazo del Expediente
                                                </h3>
                                                <span
                                                    v-if="pasoActual === 2"
                                                    class="rounded-full bg-yellow-400 px-2.5 py-0.5 text-[10px] font-extrabold uppercase text-gray-950"
                                                >
                                                    Paso Actual
                                                </span>
                                                <span
                                                    v-else-if="estadoPaso2 === 'ok'"
                                                    class="rounded-full bg-emerald-600 px-2.5 py-0.5 text-[10px] font-bold uppercase text-white"
                                                >
                                                    Aprobado
                                                </span>
                                                <span
                                                    v-else-if="estadoPaso2 === 'alerta'"
                                                    class="rounded-full bg-red-600 px-2.5 py-0.5 text-[10px] font-bold uppercase text-white"
                                                >
                                                    Rechazado
                                                </span>
                                            </div>
                                            <p
                                                class="mt-0.5 text-xs"
                                                :class="pasoActual === 2 ? 'text-gray-300' : 'text-gray-600'"
                                            >
                                                {{ resumenPaso2 }}
                                            </p>
                                        </div>
                                    </div>

                                    <button
                                        type="button"
                                        class="rounded-lg border px-3 py-1.5 text-xs font-bold transition"
                                        :class="
                                            pasoActual === 2
                                                ? 'border-gray-600 bg-gray-800 text-gray-100 hover:bg-gray-700'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                                        "
                                        @click="togglePaso(2)"
                                    >
                                        {{ pasosExpandidos[2] ? 'Ocultar detalle ▲' : 'Ver / Editar detalle ▼' }}
                                    </button>
                                </div>

                                <div v-show="pasosExpandidos[2]" class="p-4 sm:p-5">
                                    <DecisionHumanaCard
                                        :validacion="validacion"
                                        :tipos-contrato="tiposContrato"
                                        @cuv-actualizado="(url) => (cuvUrlActual = url)"
                                    />
                                </div>
                            </section>

                            <!-- ============================================================== -->
                            <!-- PASO 3: GESTIÓN DE PAGOS Y COMPROBANTES                         -->
                            <!-- ============================================================== -->
                            <section
                                id="sec-paso-3"
                                class="scroll-mt-6 overflow-hidden rounded-2xl border bg-white shadow-sm transition"
                                :class="
                                    pasoActual === 3
                                        ? 'border-yellow-500 ring-2 ring-yellow-400'
                                        : estadoPaso3 === 'ok'
                                          ? 'border-emerald-200'
                                          : 'border-gray-200'
                                "
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5"
                                    :class="
                                        pasoActual === 3
                                            ? 'bg-gray-900 text-white'
                                            : estadoPaso3 === 'ok'
                                              ? 'border-b border-emerald-200 bg-emerald-50/80 text-emerald-950'
                                              : 'border-b border-gray-200 bg-gray-50 text-gray-900'
                                    "
                                >
                                    <div class="flex items-center gap-3">
                                        <span
                                            class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-extrabold"
                                            :class="
                                                estadoPaso3 === 'ok'
                                                    ? 'bg-emerald-600 text-white'
                                                    : pasoActual === 3
                                                      ? 'bg-yellow-400 text-gray-950'
                                                      : 'bg-gray-200 text-gray-600'
                                            "
                                        >
                                            {{ estadoPaso3 === 'ok' ? '✓' : '3' }}
                                        </span>
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h3 class="text-sm font-extrabold">
                                                    Paso 3: Gestión de Pagos y Comprobantes
                                                </h3>
                                                <span
                                                    v-if="pasoActual === 3"
                                                    class="rounded-full bg-yellow-400 px-2.5 py-0.5 text-[10px] font-extrabold uppercase text-gray-950"
                                                >
                                                    Paso Actual
                                                </span>
                                                <span
                                                    v-else-if="estadoPaso3 === 'ok'"
                                                    class="rounded-full bg-emerald-600 px-2.5 py-0.5 text-[10px] font-bold uppercase text-white"
                                                >
                                                    Completado
                                                </span>
                                                <span
                                                    v-else-if="!expedienteAprobado"
                                                    class="rounded-full bg-gray-200 px-2.5 py-0.5 text-[10px] font-bold text-gray-600"
                                                >
                                                    Tras aprobar Paso 2
                                                </span>
                                            </div>
                                            <p
                                                class="mt-0.5 text-xs"
                                                :class="pasoActual === 3 ? 'text-gray-300' : 'text-gray-600'"
                                            >
                                                {{ resumenPaso3 }}
                                            </p>
                                        </div>
                                    </div>

                                    <button
                                        type="button"
                                        class="rounded-lg border px-3 py-1.5 text-xs font-bold transition"
                                        :class="
                                            pasoActual === 3
                                                ? 'border-gray-600 bg-gray-800 text-gray-100 hover:bg-gray-700'
                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                                        "
                                        @click="togglePaso(3)"
                                    >
                                        {{ pasosExpandidos[3] ? 'Ocultar detalle ▲' : 'Ver / Editar detalle ▼' }}
                                    </button>
                                </div>

                                <div v-show="pasosExpandidos[3]" class="space-y-4 p-4 sm:p-5">
                                    <ChecklistRecepcionVendedorCard
                                        v-if="validacion.categoria_ingreso === 'particular' && ['pendiente_comprobante', 'aprobada'].includes(validacion.estado_revision)"
                                        :validacion="validacion"
                                    />
                                    <GestionPagosCard :validacion="validacion" />
                                </div>
                            </section>

                            <!-- ============================================================== -->
                            <!-- SEPARADOR VISUAL: GRUPO B (SEGUIMIENTO Y OPCIONALES)            -->
                            <!-- ============================================================== -->
                            <div class="flex items-center gap-3 pt-2">
                                <div class="h-px flex-1 bg-gray-300" />
                                <span class="rounded-full border border-slate-300 bg-slate-100 px-3.5 py-1 text-[11px] font-extrabold uppercase tracking-wider text-slate-700">
                                    Grupo B · Opcional / Seguimiento según el caso
                                </span>
                                <div class="h-px flex-1 bg-gray-300" />
                            </div>

                            <!-- B1. RESUMEN Y DATOS DE INGRESO -->
                            <section id="sec-resumen-ingreso" class="scroll-mt-6 space-y-4">
                                <div class="flex items-center justify-between gap-2">
                                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-600">
                                        Resumen y Datos de Ingreso
                                    </h3>
                                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600">
                                        Seguimiento informativo
                                    </span>
                                </div>

                                <!-- Cabecera compacta Empresa -->
                                <div
                                    v-if="esEmpresa"
                                    class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm"
                                >
                                    <div class="flex flex-wrap items-center justify-between gap-2 bg-gray-900 px-5 py-3 text-white">
                                        <h4 class="text-sm font-bold tracking-wide">Datos Informativos de la Solicitud</h4>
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
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Placa y Vehículo</p>
                                            <p class="mt-1 font-mono text-base font-extrabold text-gray-900">
                                                {{ validacion.placa }}
                                            </p>
                                            <p class="text-xs text-gray-500">
                                                {{ validacion.datos_ingreso?.id_marca || '' }} {{ validacion.datos_ingreso?.modelo || '' }}
                                                <span v-if="validacion.datos_ingreso?.anio">({{ validacion.datos_ingreso.anio }})</span>
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Particular / Nuevos -->
                                <template v-else>
                                    <ResumenExpedienteCard
                                        :validacion="validacion"
                                        :cuv-url-actual="cuvUrlActual"
                                        :cedula-url-actual="cedulaUrlActual"
                                        :contrato-url-actual="contratoUrlActual"
                                    />
                                    <SolicitudIngresoCard :validacion="validacion" />
                                </template>
                            </section>

                            <!-- B2. CONTROL DE FIRMAS Y POSESIÓN DEL CONTRATO -->
                            <section id="sec-control-firmas" class="scroll-mt-6 space-y-2">
                                <div class="flex items-center justify-between gap-2">
                                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-600">
                                        Firmas y Posesión del Contrato
                                    </h3>
                                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600">
                                        Opcional / Seguimiento según el caso
                                    </span>
                                </div>

                                <div
                                    v-if="esContratoSinDocumentoFisico"
                                    class="rounded-xl border border-gray-200 bg-gray-50 px-5 py-4 text-xs text-gray-700"
                                >
                                    <span class="font-bold text-gray-900">
                                        ✓ No requiere control de contrato físico
                                    </span>
                                    — El tipo de contrato asignado es
                                    <strong>{{ validacion.tipo_contrato_nombre || validacion.tipo_contrato }}</strong>.
                                </div>
                                <ControlFirmasContratoCard v-else :validacion="validacion" />
                            </section>

                            <!-- B3. CONTROL DE LLAVES Y LISTO PARA RETIRAR (EMPRESA / NUEVOS) -->
                            <section
                                v-if="esEmpresaONuevo"
                                id="sec-llaves-retiro"
                                class="scroll-mt-6 space-y-4"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-600">
                                        Control de Llaves y Retiro a Alistamiento
                                    </h3>
                                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600">
                                        Seguimiento logístico ({{ etiquetaCategoria }})
                                    </span>
                                </div>

                                <!-- Llaves confirmadas por el proveedor (Categoría Empresa) -->
                                <div
                                    v-if="esEmpresa"
                                    class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm"
                                >
                                    <div class="border-b border-gray-200 bg-gray-50 px-5 py-3">
                                        <h4 class="text-sm font-bold text-gray-900">Llaves Confirmadas por el Proveedor</h4>
                                        <p class="text-xs text-gray-500">
                                            Registra cuántas llaves confirma entregar el proveedor. Al ingresar al inventario quedarán pendientes de recepción física.
                                        </p>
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
                                </div>

                                <!-- Confirmación manual de Listo para Retirar -->
                                <div
                                    v-if="validacion.puede_marcar_listo_retiro"
                                    class="rounded-xl border p-5 shadow-sm"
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
                                            <h4 class="text-sm font-extrabold text-gray-900">
                                                🚚 Confirmación Manual de Retiro (Alistamiento → Conductor)
                                            </h4>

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
                                                    🔒 Disponible después de aprobar el expediente (Paso 2) y registrar el comprobante de pago (Paso 3).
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
                                            class="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-violet-700 px-4 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-violet-800 disabled:cursor-not-allowed disabled:bg-gray-400 disabled:opacity-60"
                                            @click="marcarListoParaRetirar"
                                        >
                                            {{ listoRetiroForm.processing ? 'Confirmando...' : '✓ Confirmar Listo para Retirar' }}
                                        </button>
                                    </div>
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
