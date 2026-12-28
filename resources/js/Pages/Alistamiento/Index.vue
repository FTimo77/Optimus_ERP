<script setup>
import CrearOrdenCompraModal from '@/Components/Alistamiento/CrearOrdenCompraModal.vue';
import Etapa1InspeccionCompras from '@/Components/Alistamiento/Etapa1InspeccionCompras.vue';
import Etapa2PreparacionVenta from '@/Components/Alistamiento/Etapa2PreparacionVenta.vue';
import Etapa3AcabadoCombustible from '@/Components/Alistamiento/Etapa3AcabadoCombustible.vue';
import Etapa4CierrePatio from '@/Components/Alistamiento/Etapa4CierrePatio.vue';
import ResumenRecepcionConductor from '@/Components/Alistamiento/ResumenRecepcionConductor.vue';
import ServiciosExternosTab from '@/Components/Alistamiento/ServiciosExternosTab.vue';
import TarjetaVehiculoAlistamiento from '@/Components/Alistamiento/TarjetaVehiculoAlistamiento.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    vehiculos: {
        type: Array,
        default: () => [],
    },
    vehiculosCatalogoOrden: {
        type: Array,
        default: () => [],
    },
    patios: {
        type: Array,
        default: () => [],
    },
    usuariosConductor: {
        type: Array,
        default: () => [],
    },
    checklistCatalogo: {
        type: Array,
        default: () => [],
    },
    catalogoRepuestos: {
        type: Array,
        default: () => [],
    },
    catalogoAccesorios: {
        type: Array,
        default: () => [],
    },
    catalogoTapiceriaPiezas: {
        type: Array,
        default: () => [],
    },
    servicioVolante: {
        type: Object,
        default: null,
    },
    estadosLlantaCatalogo: {
        type: Array,
        default: () => [],
    },
    proveedoresLavanderia: {
        type: Array,
        default: () => [],
    },
    proveedoresPintura: {
        type: Array,
        default: () => [],
    },
    proveedoresPulido: {
        type: Array,
        default: () => [],
    },
    proveedoresLimpiezaInteriores: {
        type: Array,
        default: () => [],
    },
    proveedoresEtapa1: {
        type: Object,
        default: () => ({ tapiceria: [], volantes: [], placas: [], plasticos: [] }),
    },
    catalogoOrdenTrabajoInterno: {
        type: Array,
        default: () => [],
    },
    serviciosExternos: {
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
    resumenServicios: {
        type: Object,
        default: () => ({ pendientes: 0, completados: 0, total: 0, monto_total: 0 }),
    },
    resumen: {
        type: Object,
        default: () => ({ total: 0, listos_retiro: 0, pendientes: 0, en_proceso: 0 }),
    },
    success: {
        type: String,
        default: null,
    },
});

const etiquetasLlanta = {
    buen_estado: '🟢 Buen estado',
    desgastada: '🟡 Desgastada / Media vida',
    mal_estado: '🟠 En mal estado / Pinchada',
    no_tiene: '🔴 No tiene / Faltante',
};

const page = usePage();
const extraerTabUrl = (url) => {
    const texto = String(url || '');
    const idx = texto.indexOf('?');
    return idx === -1 ? '' : (new URLSearchParams(texto.slice(idx + 1)).get('tab') || '');
};

const tabInicial = extraerTabUrl(page.url);
const pestanaPrincipal = ref(tabInicial === 'servicios' ? 'servicios' : 'vehiculos');
const busqueda = ref('');
const filtroEstado = ref(tabInicial === 'listos_patio' ? 'listos_patio' : 'todos');
const itemSeleccionadoKey = ref(null);
const mostrarModalOrdenCompra = ref(false);

watch(
    () => page.url,
    (nuevaUrl) => {
        const tab = extraerTabUrl(nuevaUrl);
        if (tab === 'servicios') {
            pestanaPrincipal.value = 'servicios';
        } else if (tab === 'listos_patio') {
            pestanaPrincipal.value = 'vehiculos';
            filtroEstado.value = 'listos_patio';
        } else if (tab === 'vehiculos') {
            pestanaPrincipal.value = 'vehiculos';
            filtroEstado.value = 'todos';
        }
    },
);

const obtenerKeyItem = (auto) =>
    auto.id_alistamiento ? `orden-${auto.id_alistamiento}` : `vehiculo-${auto.placa}`;

const vehiculosFiltrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.vehiculos.filter((auto) => {
        if (['etapa_1', 'etapa_2', 'etapa_3', 'etapa_4'].includes(filtroEstado.value)) {
            if (auto.etapa_actual !== filtroEstado.value) {
                return false;
            }
        } else if (filtroEstado.value === 'esperando_retiro') {
            if (!['listo_para_retirar', 'pendiente_retiro'].includes(auto.estado_alistamiento)) {
                return false;
            }
        } else if (filtroEstado.value === 'con_pendientes') {
            if (!auto.progreso_etapas?.tiene_pendientes_compras_o_servicios) {
                return false;
            }
        } else if (filtroEstado.value === 'listos_patio') {
            if (!auto.progreso_etapas?.listo_para_etapa4) {
                return false;
            }
        } else if (filtroEstado.value !== 'todos' && auto.estado_alistamiento !== filtroEstado.value) {
            return false;
        }
        if (!q) {
            return true;
        }

        const texto = [
            auto.placa,
            auto.marca,
            auto.modelo,
            auto.anio,
            auto.color,
            auto.patio,
            auto.conductor_nombre,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const vehiculoActivo = computed(
    () => props.vehiculos.find((v) => obtenerKeyItem(v) === itemSeleccionadoKey.value) ?? null,
);

const form = useForm({
    id_patio: '',
    kilometraje: 0,
    tipo_pulido_externo: 'pulir',
    observaciones: '',
});

const asignarConductorForm = useForm({
    ya_en_concesionario: false,
    conductor_user_id: '',
    prioridad: 'media',
});

const opcionesPrioridad = [
    {
        valor: 'alta',
        etiqueta: '🔴 Alta',
        subtitulo: 'Urgente',
        claseActiva: 'border-red-500 bg-red-50 text-red-900 ring-2 ring-red-200',
    },
    {
        valor: 'media',
        etiqueta: '🟡 Media',
        subtitulo: 'Normal',
        claseActiva: 'border-amber-500 bg-amber-50 text-amber-900 ring-2 ring-amber-200',
    },
    {
        valor: 'baja',
        etiqueta: '🔵 Baja',
        subtitulo: 'Programable',
        claseActiva: 'border-sky-500 bg-sky-50 text-sky-900 ring-2 ring-sky-200',
    },
];

const badgePrioridadClase = (prioridad) => {
    if (prioridad === 'alta') {
        return 'border-red-300 bg-red-100 text-red-900';
    }
    if (prioridad === 'baja') {
        return 'border-sky-300 bg-sky-100 text-sky-900';
    }

    return 'border-amber-300 bg-amber-100 text-amber-900';
};

const badgePrioridadTexto = (prioridad) => {
    if (prioridad === 'alta') {
        return '🔴 Prioridad Alta';
    }
    if (prioridad === 'baja') {
        return '🔵 Prioridad Baja';
    }

    return '🟡 Prioridad Media';
};

const sincronizarFormulario = (auto) => {
    form.id_patio = auto?.id_patio ?? '';
    form.kilometraje = auto?.kilometraje ?? 0;
    form.tipo_pulido_externo = auto?.tipo_pulido_externo === 'pasar_maquina' ? 'pasar_maquina' : 'pulir';
    form.observaciones = auto?.observaciones ?? '';
    form.clearErrors();

    asignarConductorForm.ya_en_concesionario = false;
    asignarConductorForm.conductor_user_id = '';
    asignarConductorForm.prioridad = auto?.prioridad || 'media';
    asignarConductorForm.clearErrors();
};

const esPendienteValidacion = (auto) =>
    auto?.estado_alistamiento === 'pendiente_validacion_documental';

const esPendienteRetiro = (auto) =>
    auto?.estado_alistamiento === 'pendiente_retiro';

const esSoloLecturaEnBandeja = (auto) =>
    esPendienteValidacion(auto) || esPendienteRetiro(auto);

const esListoParaRetirar = computed(
    () => vehiculoActivo.value?.estado_alistamiento === 'listo_para_retirar',
);

const esCategoriaParticularActivo = computed(
    () => vehiculoActivo.value?.categoria_ingreso === 'particular',
);

const omitirConductorPorConcesionario = computed(
    () => esCategoriaParticularActivo.value && Boolean(asignarConductorForm.ya_en_concesionario),
);

watch(
    () => asignarConductorForm.ya_en_concesionario,
    (activo) => {
        if (activo) {
            asignarConductorForm.conductor_user_id = '';
            asignarConductorForm.clearErrors('conductor_user_id');
        }
    },
);

const asignarConductor = () => {
    if (!vehiculoActivo.value?.id_alistamiento || asignarConductorForm.processing) {
        return;
    }
    if (!omitirConductorPorConcesionario.value && !asignarConductorForm.conductor_user_id) {
        return;
    }

    asignarConductorForm.post(route('alistamiento.asignar-conductor', vehiculoActivo.value.id_alistamiento), {
        preserveScroll: true,
        onSuccess: () => {
            itemSeleccionadoKey.value = null;
        },
    });
};

const abrirVerificacion = (auto, etapaInicial = 'etapa1') => {
    if (esSoloLecturaEnBandeja(auto)) {
        return;
    }
    itemSeleccionadoKey.value = obtenerKeyItem(auto);
    subpestanaModal.value = ['etapa1', 'etapa2', 'etapa3', 'etapa4'].includes(etapaInicial)
        ? etapaInicial
        : 'etapa1';
    sincronizarFormulario(auto);
};

const subpestanaModal = ref('etapa1');

const cerrarModal = () => {
    if (form.processing) {
        return;
    }
    itemSeleccionadoKey.value = null;
};

watch(vehiculoActivo, (nuevo) => {
    if (nuevo) {
        sincronizarFormulario(nuevo);
    } else if (itemSeleccionadoKey.value !== null) {
        itemSeleccionadoKey.value = null;
    }
});

const etapa1Ref = ref(null);
const etapa2Ref = ref(null);
const etapa3Ref = ref(null);

const guardarAvance = () => {
    if (!vehiculoActivo.value?.id_vehiculo || form.processing) {
        return;
    }

    form.post(route('alistamiento.guardar', vehiculoActivo.value.id_vehiculo), {
        preserveScroll: true,
    });
};

const finalizarAlistamiento = () => {
    if (!vehiculoActivo.value?.id_vehiculo || form.processing) {
        return;
    }

    form.post(route('alistamiento.finalizar', vehiculoActivo.value.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            itemSeleccionadoKey.value = null;
        },
    });
};
</script>

<template>
    <Head title="Alistamiento de Vehículos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-bold leading-tight text-gray-900">
                        🔧 Módulo de Alistamiento
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Preparación técnica y estética de los vehículos recibidos por el Conductor o aprobados en Validación, listos para pasar a Inventario.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                        @click="mostrarModalOrdenCompra = true"
                    >
                        <span>🛒 Crear orden de compras</span>
                    </button>
                    <span class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800">
                        {{ resumen.total }} {{ resumen.total === 1 ? 'unidad en alistamiento' : 'unidades en alistamiento' }}
                    </span>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800 shadow-sm"
                >
                    ✅ {{ success }}
                </div>

                <!-- Pestañas Principales: Vehículos en Alistamiento vs Servicios Externos -->
                <div class="flex flex-wrap gap-2 border-b border-gray-200 pb-2">
                    <button
                        type="button"
                        @click="pestanaPrincipal = 'vehiculos'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaPrincipal === 'vehiculos'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>🔧 Vehículos en Alistamiento</span>
                        <span class="rounded-full bg-yellow-500 px-1.5 py-0.5 text-[10px] font-extrabold text-gray-950">
                            {{ resumen.total }}
                        </span>
                    </button>
                    <button
                        type="button"
                        @click="pestanaPrincipal = 'servicios'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaPrincipal === 'servicios'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>🛠️ Servicios Externos / Pendientes</span>
                        <span
                            v-if="(resumenServicios?.pendientes || 0) > 0"
                            class="rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ resumenServicios.pendientes }}
                        </span>
                    </button>
                </div>

                <ServiciosExternosTab
                    v-if="pestanaPrincipal === 'servicios'"
                    :servicios="serviciosExternos"
                    :proveedores-generales="proveedoresGenerales"
                    :proveedores-alistamiento-catalogo="proveedoresAlistamientoCatalogo"
                    :responsables-traslado="responsablesTraslado"
                    :patios="patios"
                    :resumen="resumenServicios"
                />

                <template v-else>
                <!-- 4 KPIs Visuales Superiores por Etapa (Filtros rápidos al hacer clic) -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <button
                        type="button"
                        @click="filtroEstado = filtroEstado === 'etapa_1' ? 'todos' : 'etapa_1'"
                        class="group cursor-pointer rounded-2xl border bg-white p-4 text-left shadow-sm transition-all hover:shadow-md"
                        :class="filtroEstado === 'etapa_1' ? 'border-gray-900 ring-2 ring-gray-900/15' : 'border-gray-200'"
                    >
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-extrabold uppercase tracking-wide text-gray-500">
                                Etapa 1 — Inspección / Compras
                            </span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-gray-900 text-sm text-yellow-400">
                                📋
                            </span>
                        </div>
                        <p class="mt-2 text-3xl font-black text-gray-900">
                            {{ resumen.etapa_1 ?? 0 }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-gray-500">
                            Recepción, checklist y requerimientos
                        </p>
                    </button>

                    <button
                        type="button"
                        @click="filtroEstado = filtroEstado === 'etapa_2' ? 'todos' : 'etapa_2'"
                        class="group cursor-pointer rounded-2xl border bg-sky-50/50 p-4 text-left shadow-sm transition-all hover:bg-sky-50 hover:shadow-md"
                        :class="filtroEstado === 'etapa_2' ? 'border-sky-600 ring-2 ring-sky-500/20' : 'border-sky-200'"
                    >
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-extrabold uppercase tracking-wide text-sky-800">
                                Etapa 2 — Preparación Venta
                            </span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-sky-600 text-sm text-white">
                                🧼
                            </span>
                        </div>
                        <p class="mt-2 text-3xl font-black text-sky-950">
                            {{ resumen.etapa_2 ?? 0 }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-sky-800/80">
                            Lavandería, pintura, electrónica y mecánica
                        </p>
                    </button>

                    <button
                        type="button"
                        @click="filtroEstado = filtroEstado === 'etapa_3' ? 'todos' : 'etapa_3'"
                        class="group cursor-pointer rounded-2xl border bg-amber-50/50 p-4 text-left shadow-sm transition-all hover:bg-amber-50 hover:shadow-md"
                        :class="filtroEstado === 'etapa_3' ? 'border-amber-600 ring-2 ring-amber-500/20' : 'border-amber-200'"
                    >
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-extrabold uppercase tracking-wide text-amber-800">
                                Etapa 3 — Servicios / Acabado
                            </span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-amber-500 text-sm text-white">
                                ✨
                            </span>
                        </div>
                        <p class="mt-2 text-3xl font-black text-amber-950">
                            {{ resumen.etapa_3 ?? 0 }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-amber-800/80">
                            Pulido, interiores y nivel de combustible
                        </p>
                    </button>

                    <button
                        type="button"
                        @click="filtroEstado = filtroEstado === 'etapa_4' ? 'todos' : 'etapa_4'"
                        class="group cursor-pointer rounded-2xl border bg-emerald-50/50 p-4 text-left shadow-sm transition-all hover:bg-emerald-50 hover:shadow-md"
                        :class="filtroEstado === 'etapa_4' ? 'border-emerald-600 ring-2 ring-emerald-500/20' : 'border-emerald-200'"
                    >
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-extrabold uppercase tracking-wide text-emerald-800">
                                Etapa 4 — Cierre / Asignar Patio
                            </span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-600 text-sm text-white">
                                ✅
                            </span>
                        </div>
                        <p class="mt-2 text-3xl font-black text-emerald-950">
                            {{ resumen.etapa_4 ?? 0 }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-emerald-800/80">
                            Etapas 1–3 al día · listos para asignar patio
                        </p>
                    </button>
                </div>

                <!-- Buscador y Filtros Rápidos -->
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                    <div class="relative flex-1">
                        <input
                            v-model="busqueda"
                            type="text"
                            placeholder="Buscar por placa, marca, modelo, color, patio o conductor..."
                            class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-for="opcion in [
                                { valor: 'todos', etiqueta: 'Todos' },
                                { valor: 'esperando_retiro', etiqueta: '🚚 Esperando retiro' },
                                { valor: 'con_pendientes', etiqueta: '🛒 Con pendientes' },
                                { valor: 'listos_patio', etiqueta: '✅ Listos Etapa 4' },
                                { valor: 'pendiente_validacion_documental', etiqueta: '🔒 Pend. validación' },
                                { valor: 'pendiente', etiqueta: 'Por iniciar' },
                                { valor: 'en_proceso', etiqueta: 'En proceso' },
                            ]"
                            :key="opcion.valor"
                            type="button"
                            @click="filtroEstado = opcion.valor"
                            class="rounded-lg px-3 py-1.5 text-xs font-bold transition"
                            :class="
                                filtroEstado === opcion.valor
                                    ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                    : 'border border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100'
                            "
                        >
                            {{ opcion.etiqueta }}
                        </button>
                    </div>
                </div>

                <!-- Bandeja Visual de Tarjetas por Vehículo -->
                <div v-if="vehiculosFiltrados.length === 0" class="rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-14 text-center">
                    <p class="text-base font-bold text-gray-700">
                        No hay vehículos que coincidan con el filtro en Alistamiento
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Cuando el Conductor entregue una unidad en patio/taller o se apruebe un expediente particular en Validación de Documentos, aparecerá aquí con su progreso por etapas.
                    </p>
                </div>

                <div v-else class="space-y-4">
                    <TarjetaVehiculoAlistamiento
                        v-for="auto in vehiculosFiltrados"
                        :key="obtenerKeyItem(auto)"
                        :auto="auto"
                        @abrir-etapa="abrirVerificacion"
                    />
                </div>
                </template>
            </div>
        </div>

        <!-- Modal de Preparación de Alistamiento -->
        <div
            v-if="vehiculoActivo"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 backdrop-blur-sm sm:p-4"
            @click.self="cerrarModal"
        >
            <div class="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-start justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                                {{ vehiculoActivo.placa }}
                            </span>
                            <span
                                v-if="vehiculoActivo.categoria_ingreso === 'nuevos'"
                                class="rounded-full bg-emerald-500/20 px-2 py-0.5 text-[10px] font-bold text-emerald-200"
                            >
                                ✨ Categoría Nuevos
                            </span>
                            <span class="text-xs font-semibold text-gray-300">
                                {{ vehiculoActivo.patio_destino_nombre || vehiculoActivo.patio }} · {{ vehiculoActivo.color }}
                            </span>
                        </div>
                        <h3 class="mt-1 text-lg font-bold">
                            {{ vehiculoActivo.marca }} {{ vehiculoActivo.modelo }}<span v-if="vehiculoActivo.anio"> ({{ vehiculoActivo.anio }})</span>
                        </h3>
                    </div>
                    <button type="button" @click="cerrarModal" class="rounded-md p-1 text-gray-400 hover:bg-gray-800 hover:text-white">
                        ✕
                    </button>
                </div>

                <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4">
                    <!-- MODO A: ASIGNAR CONDUCTOR PARA RETIRO (LISTO PARA RETIRAR DESDE VALIDACIÓN) -->
                    <div
                        v-if="esListoParaRetirar"
                        class="space-y-4 rounded-xl border border-violet-300 bg-violet-50/60 p-5"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <h4 class="text-base font-extrabold text-violet-950">
                                    🚚 Listo para Retirar — Asignar Conductor
                                </h4>
                                <p class="mt-1 text-xs text-violet-900/80">
                                    Administración habilitó esta unidad para recepción en Alistamiento. Selecciona el usuario con rol <strong>Conductor</strong> encargado de recoger el vehículo, o confirma si la unidad Particular ya se encuentra en nuestras instalaciones.
                                </p>
                            </div>
                            <span
                                class="inline-flex shrink-0 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold uppercase"
                                :class="
                                    esCategoriaParticularActivo
                                        ? 'border-sky-300 bg-sky-100 text-sky-900'
                                        : vehiculoActivo.categoria_ingreso === 'nuevos'
                                          ? 'border-emerald-300 bg-emerald-100 text-emerald-900'
                                          : 'border-slate-300 bg-slate-100 text-slate-800'
                                "
                            >
                                {{ esCategoriaParticularActivo ? 'Particular' : vehiculoActivo.categoria_ingreso === 'nuevos' ? 'Nuevos' : 'Empresa' }}
                            </span>
                        </div>

                        <div class="grid grid-cols-1 gap-2 rounded-lg border border-violet-200 bg-white p-3 text-xs sm:grid-cols-2">
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-gray-400">Lugar de Retiro</span>
                                <span class="font-bold text-gray-900">📍 {{ vehiculoActivo.lugar_retiro || 'No especificado' }}</span>
                            </div>
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-gray-400">Proveedor</span>
                                <span class="font-bold text-gray-900">{{ vehiculoActivo.proveedor_nombre || 'No registrado' }}</span>
                            </div>
                        </div>

                        <!-- Casilla exclusiva para categoría Particular -->
                        <div
                            v-if="esCategoriaParticularActivo"
                            class="rounded-xl border-2 p-3.5 transition"
                            :class="
                                asignarConductorForm.ya_en_concesionario
                                    ? 'border-emerald-400 bg-emerald-50'
                                    : 'border-sky-300 bg-sky-50/70'
                            "
                        >
                            <label
                                for="alistamiento-ya-en-concesionario"
                                class="flex cursor-pointer items-start gap-2.5 text-xs font-extrabold"
                                :class="asignarConductorForm.ya_en_concesionario ? 'text-emerald-950' : 'text-sky-950'"
                            >
                                <input
                                    id="alistamiento-ya-en-concesionario"
                                    v-model="asignarConductorForm.ya_en_concesionario"
                                    type="checkbox"
                                    class="mt-0.5 h-4 w-4 rounded border-gray-400 text-emerald-600 focus:ring-emerald-500"
                                />
                                <span>
                                    El vehículo ya se encuentra en el concesionario (No requiere conductor)
                                </span>
                            </label>
                            <p
                                v-if="asignarConductorForm.ya_en_concesionario"
                                class="mt-2 rounded-md border border-emerald-200 bg-white/80 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-900"
                            >
                                ✓ Al confirmar, se omitirá el módulo Conductor, se registrará en el Kardex y el vehículo pasará directamente a Etapa 1 de Alistamiento.
                            </p>
                        </div>

                        <template v-if="!omitirConductorPorConcesionario">
                            <div>
                                <label for="alistamiento-conductor-select" class="mb-1 block text-xs font-bold uppercase tracking-wide text-violet-950">
                                    Usuario Conductor responsable del retiro *
                                </label>
                                <select
                                    id="alistamiento-conductor-select"
                                    v-model="asignarConductorForm.conductor_user_id"
                                    required
                                    class="w-full rounded-lg border-gray-300 bg-white text-sm font-semibold shadow-sm focus:border-violet-500 focus:ring-violet-500"
                                >
                                    <option value="" disabled>Seleccione un Conductor...</option>
                                    <option
                                        v-for="usr in usuariosConductor"
                                        :key="usr.id"
                                        :value="usr.id"
                                    >
                                        {{ usr.name }} ({{ usr.email }})
                                    </option>
                                </select>
                                <p v-if="!usuariosConductor.length" class="mt-1.5 text-xs font-semibold text-amber-700">
                                    No hay usuarios con rol Conductor registrados todavía.
                                </p>
                                <p v-if="asignarConductorForm.errors.conductor_user_id" class="mt-1.5 text-xs font-bold text-red-600">
                                    ⚠️ {{ asignarConductorForm.errors.conductor_user_id }}
                                </p>
                            </div>

                            <div>
                                <span class="mb-1.5 block text-xs font-bold uppercase tracking-wide text-violet-950">
                                    Prioridad del retiro *
                                </span>
                                <div class="grid grid-cols-3 gap-2.5">
                                    <button
                                        v-for="op in opcionesPrioridad"
                                        :key="op.valor"
                                        type="button"
                                        @click="asignarConductorForm.prioridad = op.valor"
                                        class="flex flex-col items-center rounded-lg border px-3 py-2.5 text-center transition"
                                        :class="
                                            asignarConductorForm.prioridad === op.valor
                                                ? op.claseActiva
                                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                                        "
                                    >
                                        <span class="text-xs font-extrabold">{{ op.etiqueta }}</span>
                                        <span class="mt-0.5 text-[10px] opacity-80">{{ op.subtitulo }}</span>
                                    </button>
                                </div>
                                <p v-if="asignarConductorForm.errors.prioridad" class="mt-1.5 text-xs font-bold text-red-600">
                                    ⚠️ {{ asignarConductorForm.errors.prioridad }}
                                </p>
                            </div>
                        </template>
                    </div>

                    <!-- MODO B: PREPARACIÓN TÉCNICA Y ASIGNACIÓN DE PATIO (YA ENTREGADO A ALISTAMIENTO) -->
                    <template v-else>
                    <!-- Sugerencia compacta de patio visible desde Etapa 1, 2 y 3 -->
                    <div
                        v-if="subpestanaModal !== 'etapa4' && vehiculoActivo.recomendacion_patio?.patio_recomendado_id"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50/80 px-3.5 py-2 text-xs text-emerald-950"
                    >
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                            <span class="font-extrabold">
                                ★ Patio sugerido: {{ vehiculoActivo.recomendacion_patio.patio_recomendado_nombre }}
                            </span>
                            <span
                                v-if="vehiculoActivo.recomendacion_patio.modelo_base_detectado"
                                class="rounded border border-emerald-200 bg-white px-1.5 py-0.5 font-mono text-[10px] font-bold text-emerald-800"
                            >
                                {{ vehiculoActivo.recomendacion_patio.modelo_base_detectado }}
                            </span>
                            <span class="text-[11px] text-emerald-900/85">
                                {{ vehiculoActivo.recomendacion_patio.motivo }}
                            </span>
                        </div>
                    </div>
                    <!-- Barra de Subpestañas: Etapa 1 (Inspección y Compras) vs Etapa 2 (Preparación para la Venta) vs Cierre (Patio y Finalización) -->
                    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 p-1.5">
                        <button
                            type="button"
                            class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-xs font-extrabold transition"
                            :class="
                                subpestanaModal === 'etapa1'
                                    ? 'bg-gray-900 text-yellow-400 shadow-xs'
                                    : 'bg-white text-gray-700 hover:bg-gray-100'
                            "
                            @click="subpestanaModal = 'etapa1'"
                        >
                            <span>🔍 Etapa 1 — Inspección y Compras</span>
                            <span
                                v-if="vehiculoActivo.etapa1_guardada_en"
                                class="rounded-full bg-emerald-500 px-1.5 py-0.5 text-[10px] font-bold text-white"
                            >
                                ✓
                            </span>
                        </button>
                        <button
                            type="button"
                            class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-xs font-extrabold transition"
                            :class="
                                subpestanaModal === 'etapa2'
                                    ? 'bg-gray-900 text-yellow-400 shadow-xs'
                                    : 'bg-white text-gray-700 hover:bg-gray-100'
                            "
                            @click="subpestanaModal = 'etapa2'"
                        >
                            <span>🧼 Etapa 2 — Preparación para la Venta</span>
                        </button>
                        <button
                            type="button"
                            class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-xs font-extrabold transition"
                            :class="
                                subpestanaModal === 'etapa3'
                                    ? 'bg-gray-900 text-yellow-400 shadow-xs'
                                    : 'bg-white text-gray-700 hover:bg-gray-100'
                            "
                            @click="subpestanaModal = 'etapa3'"
                        >
                            <span>✨ Etapa 3 — Acabado Final y Combustible</span>
                        </button>
                        <button
                            type="button"
                            class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-xs font-extrabold transition"
                            :class="
                                subpestanaModal === 'etapa4'
                                    ? 'bg-gray-900 text-yellow-400 shadow-xs'
                                    : 'bg-white text-gray-700 hover:bg-gray-100'
                            "
                            @click="subpestanaModal = 'etapa4'"
                        >
                            <span>✅ Etapa 4 — Asignación de Patio</span>
                        </button>
                    </div>

                    <div
                        v-if="vehiculoActivo.categoria_ingreso === 'particular'"
                        class="flex items-start gap-2.5 rounded-xl border border-sky-300 bg-sky-50 px-4 py-3 text-xs text-sky-950"
                    >
                        <span class="text-base leading-none">🏠</span>
                        <div>
                            <p class="font-extrabold">
                                Vehículo Particular — Ya en instalaciones (No requiere conductor)
                            </p>
                            <p class="mt-0.5 text-[11px] text-sky-900/80">
                                Registra la preparación si aplica, selecciona el <strong>Patio Destino</strong> definitivo y finaliza el alistamiento para habilitar la unidad como <strong>Disponible</strong> para venta.
                            </p>
                        </div>
                    </div>

                    <!-- Resumen compacto de solo lectura de la entrega del Conductor -->
                    <ResumenRecepcionConductor
                        v-if="vehiculoActivo.conductor_nombre || (vehiculoActivo.fotos_recepcion?.length || 0) > 0 || vehiculoActivo.fecha_recepcion_fisica || vehiculoActivo.tipo_checklist"
                        :vehiculo="vehiculoActivo"
                        :etiquetas-llanta="etiquetasLlanta"
                    />

                    <!-- SUBPESTAÑA 1: ETAPA 1 — INSPECCIÓN TÉCNICA INTEGRAL Y ENVÍO AUTOMÁTICO A COMPRAS -->
                    <Etapa1InspeccionCompras
                        v-if="subpestanaModal === 'etapa1'"
                        ref="etapa1Ref"
                        :vehiculo="vehiculoActivo"
                        :catalogo-repuestos="catalogoRepuestos"
                        :catalogo-accesorios="catalogoAccesorios"
                        :catalogo-tapiceria-piezas="catalogoTapiceriaPiezas"
                        :servicio-volante="servicioVolante"
                        :estados-llanta-catalogo="estadosLlantaCatalogo"
                        :proveedores-etapa1="proveedoresEtapa1"
                        :catalogo-orden-trabajo-interno="catalogoOrdenTrabajoInterno"
                        @ir-etapa2="subpestanaModal = 'etapa2'"
                    />

                    <!-- SUBPESTAÑA 2: ETAPA 2 — PREPARACIÓN PARA LA VENTA (LAVANDERÍA, PINTURA, ELECTRÓNICA Y MECÁNICA) -->
                    <Etapa2PreparacionVenta
                        v-else-if="subpestanaModal === 'etapa2'"
                        ref="etapa2Ref"
                        :vehiculo="vehiculoActivo"
                        :proveedores-lavanderia="proveedoresLavanderia"
                        :proveedores-pintura="proveedoresPintura"
                        @ir-etapa1="subpestanaModal = 'etapa1'"
                        @ir-cierre="subpestanaModal = 'etapa3'"
                    />

                    <!-- SUBPESTAÑA 3: ETAPA 3 — ACABADO FINAL (PULIDO, LIMPIEZA DE INTERIORES Y COMBUSTIBLE) -->
                    <Etapa3AcabadoCombustible
                        v-else-if="subpestanaModal === 'etapa3'"
                        ref="etapa3Ref"
                        :vehiculo="vehiculoActivo"
                        :proveedores-pulido="proveedoresPulido"
                        :proveedores-limpieza-interiores="proveedoresLimpiezaInteriores"
                        :proveedores-generales="proveedoresGenerales"
                        @ir-etapa4="subpestanaModal = 'etapa4'"
                    />

                    <!-- SUBPESTAÑA 4: ETAPA 4 — ASIGNACIÓN DE PATIO -->
                    <Etapa4CierrePatio
                        v-else
                        :vehiculo="vehiculoActivo"
                        :patios="patios"
                        :form="form"
                        @ir-etapa="(etapa) => (subpestanaModal = etapa)"
                    />
                    </template>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                    <button
                        type="button"
                        @click="cerrarModal"
                        :disabled="form.processing || asignarConductorForm.processing"
                        class="rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                    >
                        Cerrar
                    </button>
                    <div v-if="esListoParaRetirar" class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            @click="asignarConductor"
                            :disabled="asignarConductorForm.processing || (!omitirConductorPorConcesionario && !asignarConductorForm.conductor_user_id)"
                            class="rounded-lg px-4 py-2 text-xs font-bold text-white shadow-sm disabled:cursor-not-allowed disabled:opacity-50"
                            :class="omitirConductorPorConcesionario ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-violet-700 hover:bg-violet-800'"
                        >
                            {{
                                asignarConductorForm.processing
                                    ? 'Procesando...'
                                    : omitirConductorPorConcesionario
                                      ? '✓ Confirmar Recepción e Iniciar Alistamiento'
                                      : '🚚 Asignar Conductor'
                            }}
                        </button>
                    </div>
                    <div v-else-if="subpestanaModal === 'etapa1'" class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="etapa1Ref?.guardando || etapa1Ref?.deshabilitado"
                            @click="etapa1Ref?.guardarYContinuar()"
                            class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ etapa1Ref?.guardando ? 'Guardando...' : 'Guardar y continuar a Etapa 2 →' }}
                        </button>
                    </div>
                    <div v-else-if="subpestanaModal === 'etapa2'" class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="etapa2Ref?.guardando"
                            @click="subpestanaModal = 'etapa1'"
                            class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-50"
                        >
                            ← Volver a Etapa 1
                        </button>
                        <button
                            type="button"
                            :disabled="etapa2Ref?.guardando"
                            @click="etapa2Ref?.guardarYContinuar()"
                            class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ etapa2Ref?.guardando ? 'Guardando...' : 'Guardar y continuar a Etapa 3 →' }}
                        </button>
                    </div>
                    <div v-else-if="subpestanaModal === 'etapa3'" class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="etapa3Ref?.guardando"
                            @click="subpestanaModal = 'etapa2'"
                            class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-50"
                        >
                            ← Volver a Etapa 2
                        </button>
                        <button
                            type="button"
                            :disabled="etapa3Ref?.guardando"
                            @click="etapa3Ref?.guardarYContinuar()"
                            class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ etapa3Ref?.guardando ? 'Guardando...' : 'Guardar y continuar a Etapa 4 →' }}
                        </button>
                    </div>
                    <div v-else class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :disabled="form.processing"
                            @click="subpestanaModal = 'etapa3'"
                            class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-50"
                        >
                            ← Volver a Etapa 3
                        </button>
                        <button
                            type="button"
                            @click="guardarAvance"
                            :disabled="form.processing"
                            class="rounded-lg border border-amber-400 bg-amber-50 px-4 py-2 text-xs font-bold text-amber-900 shadow-sm hover:bg-amber-100 disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : '💾 Solo guardar borrador' }}
                        </button>
                        <button
                            type="button"
                            @click="finalizarAlistamiento"
                            :disabled="form.processing || !form.id_patio || form.kilometraje === '' || form.kilometraje === null || Number(form.kilometraje) < Number(vehiculoActivo?.kilometraje ?? 0)"
                            :title="!form.id_patio ? 'Selecciona primero el patio destino para enviar a Inventario' : (Number(form.kilometraje) < Number(vehiculoActivo?.kilometraje ?? 0) ? 'El kilometraje no puede ser menor al registrado previamente' : 'Finalizar alistamiento y asignar patio')"
                            class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ form.processing ? 'Procesando...' : '✅ Finalizar Alistamiento y Asignar Patio' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <CrearOrdenCompraModal
            :show="mostrarModalOrdenCompra"
            :vehiculos="vehiculosCatalogoOrden"
            :catalogo-repuestos="catalogoRepuestos"
            :catalogo-accesorios="catalogoAccesorios"
            :estados-llanta-catalogo="estadosLlantaCatalogo"
            @close="mostrarModalOrdenCompra = false"
        />
    </AuthenticatedLayout>
</template>
