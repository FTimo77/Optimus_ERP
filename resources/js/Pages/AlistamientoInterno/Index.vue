<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    fechaSeleccionada: {
        type: String,
        required: true,
    },
    capacidadDiaria: {
        type: Object,
        default: () => ({
            maximo_minutos: 480,
            minutos_planificados_hoy: 0,
            minutos_en_proceso_hoy: 0,
            minutos_completados_hoy: 0,
            minutos_disponibles_hoy: 480,
            excede_capacidad: false,
            ordenes_dia_count: 0,
        }),
    },
    cola: {
        type: Array,
        default: () => [],
    },
    resumenCola: {
        type: Object,
        default: () => ({
            total: 0,
            p1_count: 0,
            p2_count: 0,
            p3_count: 0,
            en_proceso_count: 0,
            bloqueados_externo_count: 0,
            nivel_activo_cascada: 1,
        }),
    },
    completadosRecientes: {
        type: Array,
        default: () => [],
    },
    catalogoOrdenTrabajo: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success ?? null);
const erroresGlobales = computed(() => page.props.errors ?? {});

const fechaFiltro = ref(props.fechaSeleccionada);
const pestanaVista = ref('cola');
const filtroPrioridad = ref('todas');
const busqueda = ref('');
const mostrarModalCatalogo = ref(false);
const procesandoPlaca = ref(null);
const guardandoActividadId = ref(null);

// Estado editable local por vehículo (fecha planificada, áreas asignadas a ejecutar y observaciones)
const estadoLocalPorPlaca = reactive({});

const inicializarEstadoVehiculo = (item) => {
    const areasAsignadas = (item.orden_trabajo?.items || []).map((it) => it.area);
    const areasIniciales = Array.isArray(item.areas_ejecutar) && item.areas_ejecutar.length > 0
        ? item.areas_ejecutar.filter((a) => areasAsignadas.includes(a))
        : areasAsignadas;

    estadoLocalPorPlaca[item.id_vehiculo] = {
        fecha_planificada: item.fecha_planificada || props.fechaSeleccionada,
        observaciones: item.observaciones || '',
        areas_ejecutar: [...areasIniciales],
    };
};

watch(
    () => [props.cola, props.fechaSeleccionada],
    () => {
        fechaFiltro.value = props.fechaSeleccionada;
        for (const item of props.cola) {
            inicializarEstadoVehiculo(item);
        }
    },
    { immediate: true, deep: true },
);

// Estado editable para minutos estándar del catálogo
const minutosCatalogoEdit = reactive({});
watch(
    () => props.catalogoOrdenTrabajo,
    (grupos) => {
        for (const g of grupos || []) {
            for (const n of g.niveles || []) {
                if (n.id) {
                    minutosCatalogoEdit[n.id] = Number(n.minutos_estandar || 30);
                }
            }
        }
    },
    { immediate: true, deep: true },
);

const cambiarFechaPlan = () => {
    if (!fechaFiltro.value) return;
    router.get(
        route('alistamiento-interno.index'),
        { fecha: fechaFiltro.value },
        { preserveState: true, preserveScroll: true },
    );
};

const irAHoy = () => {
    const hoy = new Date().toISOString().slice(0, 10);
    fechaFiltro.value = hoy;
    cambiarFechaPlan();
};

const formatoHoras = (minutos) => {
    const mins = Math.max(0, Number(minutos || 0));
    return (mins / 60).toFixed(1).replace(/\.0$/, '');
};

const porcentajeCapacidad = computed(() => {
    const max = Number(props.capacidadDiaria?.maximo_minutos || 480);
    const plan = Number(props.capacidadDiaria?.minutos_planificados_hoy || 0);
    if (max <= 0) return 0;
    return Math.min(100, Math.round((plan / max) * 100));
});

const calcularResumenEjecucion = (item) => {
    const asignadas = Array.isArray(item.orden_trabajo?.items) ? item.orden_trabajo.items : [];
    const seleccionadasSet = new Set(estadoLocalPorPlaca[item.id_vehiculo]?.areas_ejecutar || []);

    let totalMinutosSeleccionados = 0;
    let totalMinutosAsignados = 0;
    let cantidadSeleccionadas = 0;

    for (const act of asignadas) {
        const mins = Number(act.minutos || 0);
        totalMinutosAsignados += mins;
        if (seleccionadasSet.has(act.area)) {
            totalMinutosSeleccionados += mins;
            cantidadSeleccionadas++;
        }
    }

    return {
        asignadas,
        cantidadSeleccionadas,
        totalMinutosSeleccionados,
        totalMinutosAsignados,
    };
};

const toggleAreaEjecucion = (placa, area) => {
    const local = estadoLocalPorPlaca[placa];
    if (!local) return;
    const idx = local.areas_ejecutar.indexOf(area);
    if (idx === -1) {
        local.areas_ejecutar.push(area);
    } else {
        local.areas_ejecutar.splice(idx, 1);
    }
};

const colaFiltrada = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.cola.filter((item) => {
        if (filtroPrioridad.value === 'p1' && item.prioridad_nivel !== 1) return false;
        if (filtroPrioridad.value === 'p2' && item.prioridad_nivel !== 2) return false;
        if (filtroPrioridad.value === 'p3' && item.prioridad_nivel !== 3) return false;
        if (filtroPrioridad.value === 'planificados_dia' && !item.planificado_para_fecha_vista) return false;
        if (filtroPrioridad.value === 'en_proceso' && item.estado_orden !== 'en_proceso') return false;

        if (!q) return true;

        const texto = [
            item.placa,
            item.marca,
            item.modelo,
            item.anio,
            item.color,
            item.patio,
            item.prioridad_badge,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const clasePrioridadBadge = (nivel) => {
    if (nivel === 1) return 'border-emerald-400 bg-emerald-100 text-emerald-950';
    if (nivel === 2) return 'border-amber-400 bg-amber-100 text-amber-950';
    return 'border-indigo-300 bg-indigo-100 text-indigo-950';
};

const planificarVehiculo = (item) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (!local || procesandoPlaca.value || local.areas_ejecutar.length === 0) return;

    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-interno.planificar', item.id_vehiculo),
        {
            fecha_planificada: local.fecha_planificada || props.fechaSeleccionada,
            areas_ejecutar: local.areas_ejecutar,
            observaciones: local.observaciones,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                procesandoPlaca.value = null;
            },
        },
    );
};

const iniciarVehiculo = (item) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (
        !local ||
        procesandoPlaca.value ||
        item.ocupado_otro_modulo ||
        item.bloqueado_por_cascada ||
        local.areas_ejecutar.length === 0
    ) {
        return;
    }

    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-interno.iniciar', item.id_vehiculo),
        {
            fecha_planificada: local.fecha_planificada || props.fechaSeleccionada,
            areas_ejecutar: local.areas_ejecutar,
            observaciones: local.observaciones,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                procesandoPlaca.value = null;
            },
        },
    );
};

const liberarVehiculo = (item) => {
    if (procesandoPlaca.value) return;
    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-interno.liberar', item.id_vehiculo),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                procesandoPlaca.value = null;
            },
        },
    );
};

const completarVehiculo = (item) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (procesandoPlaca.value) return;

    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-interno.completar', item.id_vehiculo),
        {
            areas_ejecutar: local?.areas_ejecutar ?? [],
            observaciones: local?.observaciones ?? '',
        },
        {
            preserveScroll: true,
            onFinish: () => {
                procesandoPlaca.value = null;
            },
        },
    );
};

const guardarMinutosActividad = (actividadId) => {
    if (!actividadId || guardandoActividadId.value) return;
    guardandoActividadId.value = actividadId;

    router.patch(
        route('alistamiento-interno.actividades.update', actividadId),
        {
            minutos_estandar: Number(minutosCatalogoEdit[actividadId] || 30),
        },
        {
            preserveScroll: true,
            onFinish: () => {
                guardandoActividadId.value = null;
            },
        },
    );
};
</script>

<template>
    <Head title="Alistamiento Interno" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        🧽 Alistamiento Interno — Orden de Trabajo y Carga Diaria
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-600">
                        Cola en cascada estricta (P1 Etapa 4 → P2 Bodega 1/2 → P3 En Pintura) · Exclusión mutua con Alistamiento Externo.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 shadow-2xs">
                        <label class="text-[11px] font-bold text-gray-600">Fecha plan:</label>
                        <input
                            v-model="fechaFiltro"
                            type="date"
                            class="rounded border-gray-300 py-1 text-xs font-semibold"
                            @change="cambiarFechaPlan"
                        />
                        <button
                            type="button"
                            class="rounded bg-gray-100 px-2 py-1 text-[11px] font-bold text-gray-700 hover:bg-gray-200"
                            @click="irAHoy"
                        >
                            Hoy
                        </button>
                    </div>

                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-extrabold text-yellow-400 shadow-xs hover:bg-gray-800"
                        @click="mostrarModalCatalogo = true"
                    >
                        <span>⚙️ Tiempos estándar</span>
                    </button>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <!-- Alertas Flash y Errores -->
                <div
                    v-if="flashSuccess"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 shadow-2xs"
                >
                    ✓ {{ flashSuccess }}
                </div>

                <div
                    v-if="Object.keys(erroresGlobales).length > 0"
                    class="rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-xs text-red-900 shadow-2xs"
                >
                    <p class="font-extrabold">No se pudo procesar la acción:</p>
                    <ul class="mt-1 list-inside list-disc font-semibold">
                        <li v-for="(msg, key) in erroresGlobales" :key="key">{{ msg }}</li>
                    </ul>
                </div>

                <!-- BARRA SUPERIOR DE CAPACIDAD DIARIA: X / 480 min (Xh / 8h) -->
                <div class="rounded-2xl border border-gray-800 bg-gray-900 p-4 text-white shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-yellow-400">
                                Planificación de Carga Diaria ({{ fechaSeleccionada }})
                            </span>
                            <div class="mt-0.5 flex flex-wrap items-baseline gap-2">
                                <span class="text-xl font-black text-white">
                                    {{ capacidadDiaria.minutos_planificados_hoy }} / {{ capacidadDiaria.maximo_minutos }} min
                                    ({{ formatoHoras(capacidadDiaria.minutos_planificados_hoy) }}h / {{ formatoHoras(capacidadDiaria.maximo_minutos) }}h)
                                </span>
                                <span
                                    class="rounded-full px-2.5 py-0.5 text-[11px] font-extrabold"
                                    :class="
                                        capacidadDiaria.excede_capacidad
                                            ? 'bg-red-500/20 text-red-300 border border-red-500/40'
                                            : 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/40'
                                    "
                                >
                                    {{
                                        capacidadDiaria.excede_capacidad
                                            ? `⚠ Sobrecarga (+${capacidadDiaria.minutos_planificados_hoy - capacidadDiaria.maximo_minutos} min)`
                                            : `Disponible: ${capacidadDiaria.minutos_disponibles_hoy} min (${formatoHoras(capacidadDiaria.minutos_disponibles_hoy)}h)`
                                    }}
                                </span>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-3 text-xs">
                            <div class="rounded-lg bg-gray-800 px-3 py-1.5">
                                <span class="text-gray-400">Órdenes del día:</span>
                                <strong class="ms-1 text-white">{{ capacidadDiaria.ordenes_dia_count }}</strong>
                            </div>
                            <div class="rounded-lg bg-gray-800 px-3 py-1.5">
                                <span class="text-gray-400">En proceso:</span>
                                <strong class="ms-1 text-amber-300">{{ capacidadDiaria.minutos_en_proceso_hoy }} min</strong>
                            </div>
                            <div class="rounded-lg bg-gray-800 px-3 py-1.5">
                                <span class="text-gray-400">Completado:</span>
                                <strong class="ms-1 text-emerald-400">{{ capacidadDiaria.minutos_completados_hoy }} min</strong>
                            </div>
                        </div>
                    </div>

                    <div class="mt-3 h-3 w-full overflow-hidden rounded-full bg-gray-800">
                        <div
                            class="h-full rounded-full transition-all duration-300"
                            :class="
                                capacidadDiaria.excede_capacidad
                                    ? 'bg-red-500'
                                    : porcentajeCapacidad >= 85
                                      ? 'bg-amber-400'
                                      : 'bg-yellow-400'
                            "
                            :style="{ width: `${porcentajeCapacidad}%` }"
                        />
                    </div>
                </div>

                <!-- CONTROLES DE PESTAÑAS Y FILTROS DE CASCADA -->
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-3 shadow-2xs">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-extrabold transition"
                            :class="
                                pestanaVista === 'cola'
                                    ? 'bg-gray-900 text-yellow-400'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="pestanaVista = 'cola'"
                        >
                            Cola Priorizada ({{ resumenCola.total }})
                        </button>
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-extrabold transition"
                            :class="
                                pestanaVista === 'historial'
                                    ? 'bg-gray-900 text-yellow-400'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="pestanaVista = 'historial'"
                        >
                            Completados Recientes ({{ completadosRecientes.length }})
                        </button>

                        <span class="mx-1 hidden h-5 w-px bg-gray-200 sm:inline-block" />

                        <span class="rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-extrabold text-indigo-900">
                            Turno activo cascada: P{{ resumenCola.nivel_activo_cascada }}
                        </span>
                    </div>

                    <div v-if="pestanaVista === 'cola'" class="flex flex-wrap items-center gap-2">
                        <select
                            v-model="filtroPrioridad"
                            class="rounded-lg border-gray-300 py-1.5 text-xs font-semibold"
                        >
                            <option value="todas">Todas las prioridades ({{ resumenCola.total }})</option>
                            <option value="p1">P1: Etapa 4 ({{ resumenCola.p1_count }})</option>
                            <option value="p2">P2: Bodega 1/2 ({{ resumenCola.p2_count }})</option>
                            <option value="p3">P3: En Pintura ({{ resumenCola.p3_count }})</option>
                            <option value="planificados_dia">Planificados en {{ fechaSeleccionada }}</option>
                            <option value="en_proceso">En proceso ({{ resumenCola.en_proceso_count }})</option>
                        </select>

                        <input
                            v-model="busqueda"
                            type="text"
                            placeholder="Buscar placa, marca, modelo o patio..."
                            class="w-60 rounded-lg border-gray-300 py-1.5 text-xs"
                        />
                    </div>
                </div>

                <!-- VISTA 1: COLA PRIORIZADA POR CASCADA -->
                <div v-if="pestanaVista === 'cola'" class="space-y-3">
                    <div
                        v-if="colaFiltrada.length === 0"
                        class="rounded-2xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500"
                    >
                        No hay vehículos pendientes en la cola de Alistamiento Interno con los filtros seleccionados.
                    </div>

                    <div
                        v-for="item in colaFiltrada"
                        :key="item.id_vehiculo"
                        class="overflow-hidden rounded-2xl border bg-white shadow-xs transition"
                        :class="
                            item.ocupado_otro_modulo
                                ? 'border-red-300 bg-red-50/20'
                                : item.estado_orden === 'en_proceso'
                                  ? 'border-amber-400 ring-2 ring-amber-200'
                                  : 'border-gray-200'
                        "
                    >
                        <!-- Cabecera del Vehículo -->
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 bg-gray-50/80 px-4 py-3">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <span class="rounded-lg bg-gray-900 px-2.5 py-1 font-mono text-sm font-black tracking-wider text-yellow-400">
                                    {{ item.placa }}
                                </span>

                                <span
                                    class="rounded-full border px-2.5 py-0.5 text-xs font-extrabold"
                                    :class="clasePrioridadBadge(item.prioridad_nivel)"
                                >
                                    {{ item.prioridad_badge }}
                                </span>

                                <span
                                    v-if="item.ocupado_otro_modulo"
                                    class="inline-flex items-center gap-1 rounded-full border border-red-400 bg-red-600 px-2.5 py-0.5 text-xs font-extrabold text-white shadow-2xs"
                                >
                                    🔒 {{ item.badge_bloqueo }}
                                </span>

                                <span
                                    v-else-if="item.estado_orden === 'en_proceso'"
                                    class="inline-flex items-center gap-1 rounded-full bg-amber-500 px-2.5 py-0.5 text-xs font-extrabold text-gray-950"
                                >
                                    ⚙ En proceso ({{ item.responsable_nombre || 'Técnico' }})
                                </span>

                                <span
                                    v-else-if="item.bloqueado_por_cascada"
                                    class="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-900"
                                >
                                    ⏳ En espera de P{{ resumenCola.nivel_activo_cascada }}
                                </span>

                                <div>
                                    <h3 class="text-sm font-extrabold text-gray-900">
                                        {{ item.marca }} {{ item.modelo }}
                                        <span v-if="item.anio" class="text-gray-500">({{ item.anio }})</span>
                                    </h3>
                                    <p class="text-[11px] text-gray-600">
                                        Patio: <strong>{{ item.patio }}</strong> · {{ item.color }} · {{ item.prioridad_detalle }}
                                    </p>
                                </div>
                            </div>

                            <!-- Tiempo total de la Orden de Trabajo -->
                            <div class="flex items-center gap-2">
                                <span
                                    class="rounded-full px-2.5 py-0.5 text-[10px] font-extrabold"
                                    :class="
                                        item.heredada_etapa1
                                            ? 'bg-indigo-100 text-indigo-900'
                                            : 'bg-amber-100 text-amber-900'
                                    "
                                >
                                    {{ item.heredada_etapa1 ? '📋 Orden definida en Etapa 1' : '⚠ Pendiente en Etapa 1' }}
                                </span>
                                <div class="rounded-xl bg-gray-900 px-3 py-1.5 text-right">
                                    <span class="block text-[9px] font-bold uppercase text-gray-400">Tiempo a Ejecutar</span>
                                    <span class="text-xs font-black text-yellow-400">
                                        {{ calcularResumenEjecucion(item).totalMinutosSeleccionados }} min
                                        ({{ formatoHoras(calcularResumenEjecucion(item).totalMinutosSeleccionados) }}h)
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Cuerpo: Actividades asignadas en Etapa 1 (solo lectura de nivel) + Planificación y Acciones -->
                        <div class="grid grid-cols-1 gap-4 p-4 lg:grid-cols-12">
                            <!-- Izquierda: Solo las actividades marcadas en Etapa 1 con checkbox de ejecución -->
                            <div class="space-y-2.5 lg:col-span-8">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h4 class="text-xs font-extrabold uppercase tracking-wide text-gray-800">
                                        Actividades Asignadas en Etapa 1 (Selecciona cuáles ejecutar en tu turno)
                                    </h4>
                                    <span
                                        v-if="calcularResumenEjecucion(item).asignadas.length > 0"
                                        class="rounded-full bg-gray-100 px-2.5 py-0.5 text-[11px] font-bold text-gray-700"
                                    >
                                        {{ calcularResumenEjecucion(item).cantidadSeleccionadas }} de {{ calcularResumenEjecucion(item).asignadas.length }} seleccionadas · Total Etapa 1: {{ calcularResumenEjecucion(item).totalMinutosAsignados }} min
                                    </span>
                                </div>

                                <div
                                    v-if="calcularResumenEjecucion(item).asignadas.length > 0"
                                    class="grid grid-cols-1 gap-2 sm:grid-cols-2"
                                >
                                    <label
                                        v-for="areaItem in calcularResumenEjecucion(item).asignadas"
                                        :key="`${item.id_vehiculo}-${areaItem.area}`"
                                        class="flex cursor-pointer items-start gap-2.5 rounded-xl border p-3 text-xs transition"
                                        :class="
                                            estadoLocalPorPlaca[item.id_vehiculo]?.areas_ejecutar?.includes(areaItem.area)
                                                ? 'border-gray-900 bg-gray-900 text-white shadow-2xs'
                                                : 'border-gray-200 bg-gray-50/70 text-gray-800 hover:border-gray-400 hover:bg-white'
                                        "
                                    >
                                        <input
                                            type="checkbox"
                                            :disabled="item.ocupado_otro_modulo"
                                            :checked="estadoLocalPorPlaca[item.id_vehiculo]?.areas_ejecutar?.includes(areaItem.area)"
                                            class="mt-0.5 h-4 w-4 rounded border-gray-300 text-yellow-500 focus:ring-yellow-400"
                                            @change="toggleAreaEjecucion(item.id_vehiculo, areaItem.area)"
                                        />
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="font-extrabold">
                                                        {{ areaItem.etiqueta_area || areaItem.area }}
                                                    </span>
                                                    <span
                                                        class="rounded-full px-2 py-0.5 text-[10px] font-extrabold"
                                                        :class="
                                                            estadoLocalPorPlaca[item.id_vehiculo]?.areas_ejecutar?.includes(areaItem.area)
                                                                ? 'bg-white/15 text-yellow-300'
                                                                : 'bg-indigo-100 text-indigo-900'
                                                        "
                                                    >
                                                        Nivel {{ areaItem.nivel }}
                                                    </span>
                                                </div>
                                                <span
                                                    class="rounded-full px-2 py-0.5 text-[10px] font-extrabold"
                                                    :class="
                                                        estadoLocalPorPlaca[item.id_vehiculo]?.areas_ejecutar?.includes(areaItem.area)
                                                            ? 'bg-yellow-400 text-gray-950'
                                                            : 'bg-gray-900 text-yellow-400'
                                                    "
                                                >
                                                    {{ areaItem.minutos }} min
                                                </span>
                                            </div>
                                            <p
                                                class="mt-1 text-[11px] leading-snug"
                                                :class="
                                                    estadoLocalPorPlaca[item.id_vehiculo]?.areas_ejecutar?.includes(areaItem.area)
                                                        ? 'text-gray-200'
                                                        : 'text-gray-600'
                                                "
                                            >
                                                {{ areaItem.descripcion }}
                                            </p>
                                        </div>
                                    </label>
                                </div>

                                <div
                                    v-else
                                    class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-950"
                                >
                                    ⚠ Este vehículo todavía no tiene actividades asignadas en la <strong>Orden de Trabajo de Etapa 1</strong>. Debe definirse primero desde el módulo de <strong>Alistamiento → Etapa 1</strong>.
                                </div>
                            </div>

                            <!-- Derecha: Selector de Fecha Planificada y Botones Iniciar / Completar -->
                            <div class="flex flex-col justify-between space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-3.5 lg:col-span-4">
                                <div class="space-y-2.5">
                                    <div>
                                        <label class="block text-[11px] font-extrabold uppercase text-gray-600">
                                            Fecha planificada (carga 480 min)
                                        </label>
                                        <div class="mt-1 flex items-center gap-1.5">
                                            <input
                                                v-if="estadoLocalPorPlaca[item.id_vehiculo]"
                                                v-model="estadoLocalPorPlaca[item.id_vehiculo].fecha_planificada"
                                                type="date"
                                                :disabled="item.estado_orden === 'completado'"
                                                class="w-full rounded-lg border-gray-300 text-xs font-semibold"
                                            />
                                            <button
                                                v-if="item.estado_orden === 'pendiente'"
                                                type="button"
                                                :disabled="
                                                    procesandoPlaca === item.id_vehiculo ||
                                                    calcularResumenEjecucion(item).totalMinutosSeleccionados <= 0
                                                "
                                                class="shrink-0 rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-xs font-bold text-gray-800 hover:bg-gray-100 disabled:opacity-50"
                                                @click="planificarVehiculo(item)"
                                            >
                                                📅 Planificar
                                            </button>
                                        </div>
                                    </div>

                                    <div>
                                        <label class="block text-[11px] font-extrabold uppercase text-gray-600">
                                            Observaciones internas
                                        </label>
                                        <textarea
                                            v-if="estadoLocalPorPlaca[item.id_vehiculo]"
                                            v-model="estadoLocalPorPlaca[item.id_vehiculo].observaciones"
                                            rows="2"
                                            placeholder="Notas opcionales del trabajo interior..."
                                            class="mt-1 w-full rounded-lg border-gray-300 text-xs"
                                        />
                                    </div>
                                </div>

                                <!-- Acciones principales respetando exclusión mutua y cascada -->
                                <div class="space-y-2 border-t border-gray-200 pt-2.5">
                                    <div
                                        v-if="item.ocupado_otro_modulo"
                                        class="rounded-lg border border-red-300 bg-red-100 px-3 py-2 text-center text-xs font-extrabold text-red-900"
                                    >
                                        🔒 Bloqueado: {{ item.badge_bloqueo }}
                                    </div>

                                    <button
                                        v-else-if="item.estado_orden === 'pendiente'"
                                        type="button"
                                        :disabled="
                                            procesandoPlaca === item.id_vehiculo ||
                                            item.bloqueado_por_cascada ||
                                            calcularResumenEjecucion(item).totalMinutosSeleccionados <= 0
                                        "
                                        class="w-full rounded-lg bg-gray-900 px-4 py-2.5 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                                        @click="iniciarVehiculo(item)"
                                    >
                                        {{
                                            item.bloqueado_por_cascada
                                                ? `⏳ Bloqueado por cascada (Atender P${resumenCola.nivel_activo_cascada} primero)`
                                                : calcularResumenEjecucion(item).asignadas.length === 0
                                                  ? 'Sin actividades asignadas en Etapa 1'
                                                  : calcularResumenEjecucion(item).totalMinutosSeleccionados <= 0
                                                    ? 'Marca al menos 1 actividad asignada'
                                                    : '▶ Iniciar Alistamiento Interno'
                                        }}
                                    </button>

                                    <div v-else-if="item.estado_orden === 'en_proceso'" class="grid grid-cols-2 gap-2">
                                        <button
                                            type="button"
                                            :disabled="procesandoPlaca === item.id_vehiculo"
                                            class="rounded-lg border border-amber-400 bg-amber-50 px-3 py-2 text-xs font-extrabold text-amber-950 hover:bg-amber-100 disabled:opacity-50"
                                            @click="liberarVehiculo(item)"
                                        >
                                            ⏸ Liberar
                                        </button>
                                        <button
                                            type="button"
                                            :disabled="procesandoPlaca === item.id_vehiculo"
                                            class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-extrabold text-white shadow-xs hover:bg-emerald-700 disabled:opacity-50"
                                            @click="completarVehiculo(item)"
                                        >
                                            ✅ Completar
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- VISTA 2: HISTORIAL DE COMPLETADOS RECIENTES -->
                <div v-else class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-xs">
                    <div v-if="completadosRecientes.length === 0" class="p-8 text-center text-sm text-gray-500">
                        Aún no hay órdenes completadas de Alistamiento Interno.
                    </div>
                    <table v-else class="min-w-full divide-y divide-gray-200 text-xs">
                        <thead class="bg-gray-900 text-yellow-400">
                            <tr>
                                <th class="px-4 py-3 text-left font-extrabold uppercase">Placa / Vehículo</th>
                                <th class="px-4 py-3 text-left font-extrabold uppercase">Patio</th>
                                <th class="px-4 py-3 text-left font-extrabold uppercase">Áreas trabajadas</th>
                                <th class="px-4 py-3 text-left font-extrabold uppercase">Tiempo</th>
                                <th class="px-4 py-3 text-left font-extrabold uppercase">Completado</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 bg-white">
                            <tr v-for="ord in completadosRecientes" :key="ord.id">
                                <td class="px-4 py-3 font-bold text-gray-900">
                                    {{ ord.id_vehiculo }} · {{ ord.marca }} {{ ord.modelo }}
                                </td>
                                <td class="px-4 py-3 text-gray-700">{{ ord.patio }}</td>
                                <td class="px-4 py-3 text-gray-600">
                                    {{
                                        (ord.detalle_orden_trabajo?.items_ejecutados || ord.detalle_orden_trabajo?.items || [])
                                            .map((it) => `${it.area} N${it.nivel}`)
                                            .join(' · ') || '—'
                                    }}
                                </td>
                                <td class="px-4 py-3 font-extrabold text-gray-900">
                                    {{ ord.minutos_estimados }} min ({{ formatoHoras(ord.minutos_estimados) }}h)
                                </td>
                                <td class="px-4 py-3 text-gray-600">
                                    {{ ord.completado_at }} · {{ ord.responsable_nombre || '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- MODAL: CONFIGURAR TIEMPOS ESTÁNDAR DE CADA NIVEL -->
        <Modal :show="mostrarModalCatalogo" max-width="2xl" @close="mostrarModalCatalogo = false">
            <div class="p-5">
                <div class="flex items-center justify-between border-b border-gray-200 pb-3">
                    <div>
                        <h3 class="text-base font-extrabold text-gray-900">
                            ⚙️ Configurar Tiempos Estándar — Alistamiento Interno
                        </h3>
                        <p class="text-xs text-gray-500">
                            Ajusta los minutos estándar de cada área y nivel para el cálculo automático de carga diaria.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        @click="mostrarModalCatalogo = false"
                    >
                        Cerrar
                    </button>
                </div>

                <div class="mt-4 max-h-[65vh] space-y-3 overflow-y-auto pr-1">
                    <div
                        v-for="grupo in catalogoOrdenTrabajo"
                        :key="`cfg-${grupo.area}`"
                        class="rounded-xl border border-gray-200 bg-gray-50 p-3"
                    >
                        <h4 class="text-xs font-extrabold uppercase text-gray-900">{{ grupo.etiqueta }}</h4>
                        <div class="mt-2 space-y-2">
                            <div
                                v-for="niv in grupo.niveles"
                                :key="`cfg-niv-${niv.id}`"
                                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 bg-white p-2.5 text-xs"
                            >
                                <div class="max-w-md">
                                    <span class="font-extrabold text-gray-900">Nivel {{ niv.nivel }}</span>
                                    <p class="text-[11px] text-gray-600">{{ niv.descripcion }}</p>
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <input
                                        v-model.number="minutosCatalogoEdit[niv.id]"
                                        type="number"
                                        min="5"
                                        max="480"
                                        step="5"
                                        class="w-20 rounded-lg border-gray-300 text-right text-xs font-bold"
                                    />
                                    <span class="text-[11px] font-semibold text-gray-500">min</span>
                                    <button
                                        type="button"
                                        :disabled="guardandoActividadId === niv.id"
                                        class="rounded-lg bg-gray-900 px-2.5 py-1.5 text-[11px] font-extrabold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                                        @click="guardarMinutosActividad(niv.id)"
                                    >
                                        Guardar
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
