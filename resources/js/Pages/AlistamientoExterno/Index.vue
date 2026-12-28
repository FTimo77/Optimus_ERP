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
            en_proceso_count: 0,
            bloqueados_interno_count: 0,
            con_pintura_count: 0,
            nivel_activo_cascada: 1,
        }),
    },
    completadosRecientes: {
        type: Array,
        default: () => [],
    },
    catalogoActividades: {
        type: Array,
        default: () => [],
    },
});

const PIEZAS_SUGERIDAS = [
    'Parachoques delantero',
    'Parachoques posterior',
    'Capó',
    'Guardafango del. izq.',
    'Guardafango del. der.',
    'Puerta del. izq.',
    'Puerta del. der.',
    'Puerta post. izq.',
    'Puerta post. der.',
    'Compuerta / Maletero',
    'Techo exterior',
    'Estribos',
];

const PASOS_FLUJO = [
    { numero: 1, titulo: 'Trabajos', subtitulo: 'Qué hacer' },
    { numero: 2, titulo: 'Pintura', subtitulo: '¿Necesita?' },
    { numero: 3, titulo: 'Fecha y Notas', subtitulo: 'Agenda' },
    { numero: 4, titulo: 'Iniciar / Terminar', subtitulo: 'Confirmar' },
];

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success ?? null);
const erroresGlobales = computed(() => page.props.errors ?? {});

const fechaFiltro = ref(props.fechaSeleccionada);
const tabInicial = () => {
    const tieneCompletados4 = (props.cola || []).some((i) => i.prioridad_nivel === 1);
    return tieneCompletados4 ? 'completados_4' : 'recien_ingresados';
};
const pestanaVista = ref(tabInicial());
const busqueda = ref('');
const mostrarModalCatalogo = ref(false);
const procesandoPlaca = ref(null);
const guardandoActividadId = ref(null);
const vehiculoAbiertoPlaca = ref(null);

const estadoLocalPorPlaca = reactive({});
const pasoActualPorPlaca = reactive({});

const inicializarEstadoVehiculo = (item) => {
    estadoLocalPorPlaca[item.id_vehiculo] = {
        fecha_planificada: item.fecha_planificada || props.fechaSeleccionada,
        actividades_ids: Array.isArray(item.actividades_seleccionadas_ids)
            ? [...item.actividades_seleccionadas_ids]
            : [],
        requiere_pintura: Boolean(item.requiere_pintura),
        piezas_pintura: Array.isArray(item.piezas_pintura) ? [...item.piezas_pintura] : [],
        nueva_pieza: '',
        observaciones: item.observaciones || '',
    };
    if (!pasoActualPorPlaca[item.id_vehiculo]) {
        pasoActualPorPlaca[item.id_vehiculo] = item.estado_orden === 'en_proceso' ? 4 : 1;
    }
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

const minutosCatalogoEdit = reactive({});
watch(
    () => props.catalogoActividades,
    (lista) => {
        for (const act of lista || []) {
            if (act.id) {
                minutosCatalogoEdit[act.id] = Number(act.minutos_estandar || 30);
            }
        }
    },
    { immediate: true, deep: true },
);

const cambiarFechaPlan = () => {
    if (!fechaFiltro.value) return;
    router.get(
        route('alistamiento-externo.index'),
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

const esActividadPulido = (act) => String(act?.nombre || '').trim().toLowerCase() === 'pulido';

const minutosActividadParaVehiculo = (item, act) => {
    if (esActividadPulido(act) && item?.es_camioneta) {
        return Number(item.minutos_pulido_efectivo || 240);
    }
    return Number(act?.minutos_estandar || 0);
};

const etiquetaActividadParaVehiculo = (item, act) => {
    if (esActividadPulido(act) && item?.es_camioneta) {
        return 'Pulido — Camioneta';
    }
    return act?.nombre || '';
};

const calcularMinutosLocal = (item) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (!local) return 0;
    const ids = new Set((local.actividades_ids || []).map(Number));
    return props.catalogoActividades
        .filter((act) => ids.has(Number(act.id)))
        .reduce((acc, act) => acc + minutosActividadParaVehiculo(item, act), 0);
};

const toggleActividadLocal = (placa, actividadId) => {
    const local = estadoLocalPorPlaca[placa];
    if (!local) return;
    const idNum = Number(actividadId);
    const idx = local.actividades_ids.indexOf(idNum);
    if (idx === -1) {
        local.actividades_ids.push(idNum);
    } else {
        local.actividades_ids.splice(idx, 1);
    }
};

const togglePiezaPintura = (placa, pieza) => {
    const local = estadoLocalPorPlaca[placa];
    if (!local) return;
    const idx = local.piezas_pintura.indexOf(pieza);
    if (idx === -1) {
        local.piezas_pintura.push(pieza);
    } else {
        local.piezas_pintura.splice(idx, 1);
    }
};

const agregarPiezaManual = (placa) => {
    const local = estadoLocalPorPlaca[placa];
    if (!local) return;
    const limpia = String(local.nueva_pieza || '').trim();
    if (!limpia) return;
    if (!local.piezas_pintura.includes(limpia)) {
        local.piezas_pintura.push(limpia);
    }
    local.nueva_pieza = '';
};

const filtrarPorBusqueda = (lista) => {
    const q = busqueda.value.trim().toLowerCase();
    if (!q) return lista;
    return lista.filter((item) => {
        const texto = [
            item.placa,
            item.id_vehiculo,
            item.marca,
            item.modelo,
            item.anio,
            item.color,
            item.patio,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return texto.includes(q);
    });
};

const vehiculosCompletados4 = computed(() =>
    filtrarPorBusqueda((props.cola || []).filter((i) => i.prioridad_nivel === 1)),
);

const vehiculosRecienIngresados = computed(() =>
    filtrarPorBusqueda((props.cola || []).filter((i) => i.prioridad_nivel !== 1)),
);

const listaActiva = computed(() => {
    if (pestanaVista.value === 'completados_4') return vehiculosCompletados4.value;
    if (pestanaVista.value === 'recien_ingresados') return vehiculosRecienIngresados.value;
    return [];
});

const toggleVehiculoAbierto = (item) => {
    if (vehiculoAbiertoPlaca.value === item.id_vehiculo) {
        vehiculoAbiertoPlaca.value = null;
        return;
    }
    vehiculoAbiertoPlaca.value = item.id_vehiculo;
    if (!pasoActualPorPlaca[item.id_vehiculo]) {
        pasoActualPorPlaca[item.id_vehiculo] = item.estado_orden === 'en_proceso' ? 4 : 1;
    }
};

const irAPaso = (placa, numeroPaso) => {
    pasoActualPorPlaca[placa] = numeroPaso;
};

const estadoPasoVisual = (item, numeroPaso) => {
    const actual = pasoActualPorPlaca[item.id_vehiculo] || 1;
    if (actual === numeroPaso) return 'actual';
    if (numeroPaso < actual) return 'completado';
    if (numeroPaso === 1 && calcularMinutosLocal(item) > 0) return 'completado';
    return 'pendiente';
};

const planificarVehiculo = (item, avanzarPaso4 = false) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (!local || procesandoPlaca.value) return;

    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-externo.planificar', item.id_vehiculo),
        {
            fecha_planificada: local.fecha_planificada || props.fechaSeleccionada,
            actividades_ids: local.actividades_ids,
            observaciones: local.observaciones,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                if (avanzarPaso4) {
                    pasoActualPorPlaca[item.id_vehiculo] = 4;
                }
            },
            onFinish: () => {
                procesandoPlaca.value = null;
            },
        },
    );
};

const iniciarVehiculo = (item) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (!local || procesandoPlaca.value || item.ocupado_otro_modulo || item.bloqueado_por_cascada) return;

    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-externo.iniciar', item.id_vehiculo),
        {
            fecha_planificada: local.fecha_planificada || props.fechaSeleccionada,
            actividades_ids: local.actividades_ids,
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
        route('alistamiento-externo.liberar', item.id_vehiculo),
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
        route('alistamiento-externo.completar', item.id_vehiculo),
        {
            actividades_ids: local?.actividades_ids ?? [],
            observaciones: local?.observaciones ?? '',
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                vehiculoAbiertoPlaca.value = null;
            },
            onFinish: () => {
                procesandoPlaca.value = null;
            },
        },
    );
};

const guardarHallazgoPintura = (item, avanzarPaso3 = false) => {
    const local = estadoLocalPorPlaca[item.id_vehiculo];
    if (!local || procesandoPlaca.value || item.ocupado_otro_modulo) return;

    if (local.nueva_pieza.trim()) {
        agregarPiezaManual(item.id_vehiculo);
    }

    procesandoPlaca.value = item.id_vehiculo;
    router.post(
        route('alistamiento-externo.pintura', item.id_vehiculo),
        {
            requiere_pintura: Boolean(local.requiere_pintura),
            piezas_pintura: local.requiere_pintura ? local.piezas_pintura : [],
            observaciones: local.observaciones,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                if (avanzarPaso3) {
                    pasoActualPorPlaca[item.id_vehiculo] = 3;
                }
            },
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
        route('alistamiento-externo.actividades.update', actividadId),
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
    <Head title="Alistamiento Externo" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-2xl font-black leading-tight text-gray-900">
                        ✨ Alistamiento Externo
                    </h2>
                    <p class="mt-1 text-sm font-medium text-gray-700">
                        Elige un vehículo y sigue los 4 pasos sencillos en orden.
                    </p>
                </div>

                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <div class="flex items-center gap-2 rounded-xl border-2 border-gray-300 bg-white px-3 py-2">
                        <label class="text-sm font-bold text-gray-800">Fecha:</label>
                        <input
                            v-model="fechaFiltro"
                            type="date"
                            class="min-w-0 flex-1 rounded-lg border-gray-300 py-1.5 text-base font-bold text-gray-900"
                            @change="cambiarFechaPlan"
                        />
                        <button
                            type="button"
                            class="min-h-[40px] rounded-lg bg-gray-200 px-3 text-sm font-extrabold text-gray-900 hover:bg-gray-300"
                            @click="irAHoy"
                        >
                            Hoy
                        </button>
                    </div>

                    <button
                        type="button"
                        class="min-h-[48px] w-full rounded-xl bg-gray-900 px-4 py-2.5 text-sm font-extrabold text-yellow-400 shadow-xs hover:bg-gray-800 sm:w-auto"
                        @click="mostrarModalCatalogo = true"
                    >
                        ⚙️ Tiempos estándar
                    </button>
                </div>
            </div>
        </template>

        <div class="py-5">
            <div class="mx-auto w-full max-w-5xl space-y-5 px-3 sm:px-6 lg:px-8">
                <!-- Mensajes de éxito y error grandes y claros -->
                <div
                    v-if="flashSuccess"
                    role="status"
                    class="rounded-2xl border-2 border-emerald-400 bg-emerald-50 px-5 py-4 text-base font-extrabold text-emerald-950 shadow-xs"
                >
                    ✅ {{ flashSuccess }}
                </div>

                <div
                    v-if="Object.keys(erroresGlobales).length > 0"
                    role="alert"
                    class="rounded-2xl border-2 border-red-400 bg-red-50 px-5 py-4 text-base text-red-950 shadow-xs"
                >
                    <p class="font-extrabold">⚠️ Revise lo siguiente antes de continuar:</p>
                    <ul class="mt-2 list-inside list-disc space-y-1 font-semibold">
                        <li v-for="(msg, key) in erroresGlobales" :key="key">{{ msg }}</li>
                    </ul>
                </div>

                <!-- RESUMEN DE JORNADA DIARIA (8 HORAS = 480 MIN) -->
                <div class="rounded-2xl border-2 border-gray-800 bg-gray-900 p-4 text-white shadow-sm sm:p-5">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <span class="text-sm font-extrabold uppercase tracking-wide text-yellow-400">
                                Trabajo del día ({{ fechaSeleccionada }})
                            </span>
                            <div class="mt-1 text-2xl font-black text-white">
                                {{ formatoHoras(capacidadDiaria.minutos_planificados_hoy) }}h de {{ formatoHoras(capacidadDiaria.maximo_minutos) }}h
                                <span class="text-base font-bold text-gray-300">
                                    ({{ capacidadDiaria.minutos_planificados_hoy }} / {{ capacidadDiaria.maximo_minutos }} min)
                                </span>
                            </div>
                        </div>

                        <div
                            class="inline-flex items-center justify-center rounded-xl border-2 px-4 py-2 text-sm font-extrabold"
                            :class="
                                capacidadDiaria.excede_capacidad
                                    ? 'border-red-400 bg-red-600/20 text-red-200'
                                    : 'border-emerald-400 bg-emerald-600/20 text-emerald-200'
                            "
                        >
                            {{
                                capacidadDiaria.excede_capacidad
                                    ? `⚠️ Sobrepasa el día (+${capacidadDiaria.minutos_planificados_hoy - capacidadDiaria.maximo_minutos} min)`
                                    : `✓ Libre hoy: ${formatoHoras(capacidadDiaria.minutos_disponibles_hoy)}h (${capacidadDiaria.minutos_disponibles_hoy} min)`
                            }}
                        </div>
                    </div>

                    <div class="mt-3 h-4 w-full overflow-hidden rounded-full bg-gray-800">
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

                <!-- PESTAÑAS GRANDES PARA SEPARAR: COMPLETADOS (4 ETAPAS) vs RECIÉN INGRESADOS vs TERMINADOS -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <button
                        type="button"
                        class="flex min-h-[60px] items-center justify-between rounded-2xl border-2 px-4 py-3 text-left transition"
                        :class="
                            pestanaVista === 'completados_4'
                                ? 'border-emerald-600 bg-emerald-600 text-white shadow-md'
                                : 'border-emerald-300 bg-emerald-50 text-emerald-950 hover:bg-emerald-100'
                        "
                        @click="pestanaVista = 'completados_4'"
                    >
                        <div>
                            <span class="block text-base font-black">✅ Completados (4 etapas)</span>
                            <span
                                class="block text-sm font-semibold"
                                :class="pestanaVista === 'completados_4' ? 'text-emerald-100' : 'text-emerald-800'"
                            >
                                Prioridad 1 · Atender primero
                            </span>
                        </div>
                        <span
                            class="ms-2 inline-flex h-10 min-w-[2.5rem] items-center justify-center rounded-full px-2.5 text-lg font-black"
                            :class="pestanaVista === 'completados_4' ? 'bg-white text-emerald-800' : 'bg-emerald-600 text-white'"
                        >
                            {{ vehiculosCompletados4.length }}
                        </span>
                    </button>

                    <button
                        type="button"
                        class="flex min-h-[60px] items-center justify-between rounded-2xl border-2 px-4 py-3 text-left transition"
                        :class="
                            pestanaVista === 'recien_ingresados'
                                ? 'border-amber-600 bg-amber-500 text-gray-950 shadow-md'
                                : 'border-amber-300 bg-amber-50 text-amber-950 hover:bg-amber-100'
                        "
                        @click="pestanaVista = 'recien_ingresados'"
                    >
                        <div>
                            <span class="block text-base font-black">⏳ Recién Ingresados</span>
                            <span
                                class="block text-sm font-semibold"
                                :class="pestanaVista === 'recien_ingresados' ? 'text-amber-950' : 'text-amber-800'"
                            >
                                Pendientes de etapas
                            </span>
                        </div>
                        <span
                            class="ms-2 inline-flex h-10 min-w-[2.5rem] items-center justify-center rounded-full px-2.5 text-lg font-black"
                            :class="pestanaVista === 'recien_ingresados' ? 'bg-gray-900 text-yellow-400' : 'bg-amber-600 text-white'"
                        >
                            {{ vehiculosRecienIngresados.length }}
                        </span>
                    </button>

                    <button
                        type="button"
                        class="flex min-h-[60px] items-center justify-between rounded-2xl border-2 px-4 py-3 text-left transition"
                        :class="
                            pestanaVista === 'historial'
                                ? 'border-gray-900 bg-gray-900 text-yellow-400 shadow-md'
                                : 'border-gray-300 bg-white text-gray-900 hover:bg-gray-50'
                        "
                        @click="pestanaVista = 'historial'"
                    >
                        <div>
                            <span class="block text-base font-black">📋 Terminados</span>
                            <span
                                class="block text-sm font-semibold"
                                :class="pestanaVista === 'historial' ? 'text-gray-300' : 'text-gray-600'"
                            >
                                Trabajos ya cerrados
                            </span>
                        </div>
                        <span
                            class="ms-2 inline-flex h-10 min-w-[2.5rem] items-center justify-center rounded-full px-2.5 text-lg font-black"
                            :class="pestanaVista === 'historial' ? 'bg-yellow-400 text-gray-950' : 'bg-gray-800 text-white'"
                        >
                            {{ completadosRecientes.length }}
                        </span>
                    </button>
                </div>

                <!-- BUSCADOR GRANDE Y SENCILLO -->
                <div v-if="pestanaVista !== 'historial'" class="rounded-2xl border-2 border-gray-200 bg-white p-3.5 shadow-2xs">
                    <label for="buscador-ext" class="block text-sm font-extrabold text-gray-800">
                        🔎 Buscar vehículo por placa o modelo:
                    </label>
                    <input
                        id="buscador-ext"
                        v-model="busqueda"
                        type="text"
                        placeholder="Escriba la placa (ej. PDR7015) o el modelo..."
                        class="mt-1.5 block min-h-[48px] w-full rounded-xl border-2 border-gray-300 px-4 text-base font-semibold text-gray-900 focus:border-blue-600 focus:ring-blue-600"
                    />
                </div>

                <!-- LISTA DE VEHÍCULOS (PESTAÑAS COMPLETADOS 4 ETAPAS / RECIÉN INGRESADOS) -->
                <div v-if="pestanaVista !== 'historial'" class="space-y-4">
                    <div
                        v-if="listaActiva.length === 0"
                        class="rounded-2xl border-2 border-dashed border-gray-300 bg-white p-8 text-center text-base font-bold text-gray-700"
                    >
                        No hay vehículos en esta sección en este momento.
                    </div>

                    <article
                        v-for="item in listaActiva"
                        :key="item.id_vehiculo"
                        class="overflow-hidden rounded-2xl border-2 bg-white shadow-sm transition"
                        :class="
                            item.ocupado_otro_modulo
                                ? 'border-red-400'
                                : item.estado_orden === 'en_proceso'
                                  ? 'border-blue-600 ring-2 ring-blue-200'
                                  : item.prioridad_nivel === 1
                                    ? 'border-emerald-300'
                                    : 'border-amber-300'
                        "
                    >
                        <!-- Banda superior de estado muy evidente -->
                        <div
                            class="border-b-2 px-4 py-2.5 text-sm font-black uppercase tracking-wide"
                            :class="
                                item.prioridad_nivel === 1
                                    ? 'border-emerald-300 bg-emerald-100 text-emerald-950'
                                    : 'border-amber-300 bg-amber-100 text-amber-950'
                            "
                        >
                            {{
                                item.prioridad_nivel === 1
                                    ? '✅ LISTO — Completó las 4 etapas'
                                    : '⏳ RECIÉN INGRESADO — En proceso'
                            }}
                        </div>

                        <!-- Resumen de la tarjeta del vehículo -->
                        <div class="space-y-3 p-4 sm:p-5">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="rounded-xl bg-gray-900 px-3.5 py-1.5 font-mono text-xl font-extrabold tracking-wider text-yellow-400">
                                            {{ item.placa }}
                                        </span>

                                        <span
                                            v-if="item.ocupado_otro_modulo"
                                            class="inline-flex items-center rounded-xl bg-red-600 px-3 py-1.5 text-sm font-extrabold text-white"
                                        >
                                            🔒 {{ item.badge_bloqueo }}
                                        </span>

                                        <span
                                            v-else-if="item.estado_orden === 'en_proceso'"
                                            class="inline-flex items-center rounded-xl bg-blue-600 px-3 py-1.5 text-sm font-extrabold text-white"
                                        >
                                            ⚙ Trabajando ahora
                                        </span>

                                        <span
                                            v-if="item.requiere_pintura"
                                            class="inline-flex items-center rounded-xl border-2 border-orange-400 bg-orange-100 px-3 py-1 text-sm font-extrabold text-orange-950"
                                        >
                                            🎨 Necesita pintura
                                        </span>
                                    </div>

                                    <h3 class="text-lg font-extrabold text-gray-900">
                                        {{ item.marca }} {{ item.modelo }}
                                        <span v-if="item.anio" class="font-bold text-gray-700">({{ item.anio }})</span>
                                    </h3>

                                    <p class="text-sm font-semibold text-gray-700">
                                        Patio: <strong class="text-gray-950">{{ item.patio }}</strong> · Color: <strong class="text-gray-950">{{ item.color }}</strong>
                                    </p>
                                </div>

                                <div class="flex flex-col gap-2 sm:items-end">
                                    <div class="rounded-xl border-2 border-gray-200 bg-gray-50 px-3.5 py-2 text-left sm:text-right">
                                        <span class="block text-sm font-bold text-gray-700">Tiempo estimado:</span>
                                        <span class="text-lg font-black text-gray-950">
                                            {{ calcularMinutosLocal(item) }} min ({{ formatoHoras(calcularMinutosLocal(item)) }}h)
                                        </span>
                                    </div>

                                    <button
                                        type="button"
                                        class="min-h-[48px] w-full rounded-xl px-5 py-3 text-base font-extrabold shadow-xs transition sm:w-auto"
                                        :class="
                                            vehiculoAbiertoPlaca === item.id_vehiculo
                                                ? 'border-2 border-gray-400 bg-gray-100 text-gray-900 hover:bg-gray-200'
                                                : 'bg-blue-700 text-white hover:bg-blue-800'
                                        "
                                        @click="toggleVehiculoAbierto(item)"
                                    >
                                        {{ vehiculoAbiertoPlaca === item.id_vehiculo ? 'Ocultar pasos ▲' : 'Trabajar en este vehículo →' }}
                                    </button>
                                </div>
                            </div>

                            <!-- Indicadores grandes de Etapa 1 y Etapa 4 -->
                            <div class="flex flex-wrap gap-2 border-t border-gray-200 pt-3">
                                <span
                                    class="rounded-xl border-2 px-3 py-1.5 text-sm font-extrabold"
                                    :class="
                                        item.tipo_pulido_etapa4 === 'pasar_maquina'
                                            ? 'border-emerald-400 bg-emerald-50 text-emerald-950'
                                            : 'border-indigo-300 bg-indigo-50 text-indigo-950'
                                    "
                                >
                                    {{
                                        item.tipo_pulido_etapa4 === 'pasar_maquina'
                                            ? `⚡ ${item.etiqueta_pulido_etapa4 || 'Pasar máquina (30 min)'}`
                                            : `✨ ${item.etiqueta_pulido_etapa4 || (item.es_camioneta ? 'Pulido — Camioneta (240 min)' : 'Pulido (180 min)')}`
                                    }}
                                </span>
                                <span
                                    class="rounded-xl border-2 px-3 py-1.5 text-sm font-extrabold"
                                    :class="
                                        item.requiere_lijado_etapa1
                                            ? 'border-amber-400 bg-amber-50 text-amber-950'
                                            : 'border-gray-300 bg-gray-100 text-gray-800'
                                    "
                                >
                                    {{ item.requiere_lijado_etapa1 ? '✨ Con Lijado (45 min)' : 'Sin Lijado' }}
                                </span>
                            </div>
                        </div>

                        <!-- FLUJO GUIADO DE 4 PASOS (SOLO PARA EL VEHÍCULO ABIERTO) -->
                        <div
                            v-if="vehiculoAbiertoPlaca === item.id_vehiculo"
                            class="space-y-5 border-t-2 border-gray-200 bg-slate-50 p-4 sm:p-6"
                        >
                            <!-- STEPPER VISUAL GRANDE: PASO 1 → PASO 2 → PASO 3 → PASO 4 -->
                            <div>
                                <p class="mb-2 text-sm font-extrabold uppercase tracking-wide text-gray-700">
                                    Pasos del trabajo (toque un paso para ir):
                                </p>
                                <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                                    <button
                                        v-for="paso in PASOS_FLUJO"
                                        :key="`${item.id_vehiculo}-step-${paso.numero}`"
                                        type="button"
                                        class="flex min-h-[68px] flex-col items-start justify-center rounded-xl border-2 p-3 text-left transition"
                                        :class="
                                            estadoPasoVisual(item, paso.numero) === 'actual'
                                                ? 'border-blue-600 bg-blue-50 text-blue-950 ring-2 ring-blue-300'
                                                : estadoPasoVisual(item, paso.numero) === 'completado'
                                                  ? 'border-emerald-500 bg-emerald-50 text-emerald-950'
                                                  : 'border-gray-300 bg-white text-gray-700'
                                        "
                                        @click="irAPaso(item.id_vehiculo, paso.numero)"
                                    >
                                        <div class="flex w-full items-center justify-between gap-1">
                                            <span class="text-sm font-black">
                                                {{ estadoPasoVisual(item, paso.numero) === 'completado' ? '✓' : '' }} Paso {{ paso.numero }}
                                            </span>
                                            <span
                                                v-if="estadoPasoVisual(item, paso.numero) === 'actual'"
                                                class="rounded-full bg-blue-600 px-2 py-0.5 text-xs font-extrabold text-white"
                                            >
                                                Aquí
                                            </span>
                                        </div>
                                        <span class="mt-0.5 text-sm font-bold leading-snug">
                                            {{ paso.titulo }}
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <!-- ======================================================= -->
                            <!-- PASO 1: SELECCIONAR TRABAJOS EXTERNOS                   -->
                            <!-- ======================================================= -->
                            <div
                                v-if="(pasoActualPorPlaca[item.id_vehiculo] || 1) === 1"
                                class="space-y-4 rounded-2xl border-2 border-blue-300 bg-white p-4 sm:p-5"
                            >
                                <div>
                                    <span class="inline-block rounded-full bg-blue-600 px-3 py-1 text-sm font-extrabold text-white">
                                        Paso 1 de 4 · Usted está aquí
                                    </span>
                                    <h4 class="mt-2 text-lg font-black text-gray-900">
                                        Marque los trabajos que se harán en este vehículo
                                    </h4>
                                    <p class="mt-1 text-base text-gray-700">
                                        Toque cada cuadro para marcarlo o desmarcarlo.
                                    </p>
                                </div>

                                <div class="grid grid-cols-1 gap-3">
                                    <label
                                        v-for="act in catalogoActividades"
                                        :key="`${item.id_vehiculo}-act-${act.id}`"
                                        class="flex min-h-[60px] cursor-pointer items-center justify-between gap-3 rounded-xl border-2 p-4 transition"
                                        :class="
                                            estadoLocalPorPlaca[item.id_vehiculo]?.actividades_ids?.includes(act.id)
                                                ? 'border-blue-700 bg-blue-50 text-blue-950'
                                                : 'border-gray-300 bg-white text-gray-900 hover:bg-gray-50'
                                        "
                                    >
                                        <div class="flex items-center gap-3">
                                            <input
                                                type="checkbox"
                                                :disabled="item.ocupado_otro_modulo"
                                                :checked="estadoLocalPorPlaca[item.id_vehiculo]?.actividades_ids?.includes(act.id)"
                                                class="h-6 w-6 rounded-md border-2 border-gray-400 text-blue-700 focus:ring-blue-600"
                                                @change="toggleActividadLocal(item.id_vehiculo, act.id)"
                                            />
                                            <div>
                                                <span class="block text-base font-extrabold">
                                                    {{ etiquetaActividadParaVehiculo(item, act) }}
                                                </span>
                                                <span
                                                    v-if="act.es_opcional"
                                                    class="text-sm font-semibold text-gray-700"
                                                >
                                                    {{ act.nombre.toLowerCase() === 'lijado' ? 'Opcional (Etapa 1)' : 'Opcional (Etapa 4)' }}
                                                </span>
                                            </div>
                                        </div>

                                        <span
                                            class="shrink-0 rounded-xl px-3 py-1.5 text-sm font-black"
                                            :class="
                                                estadoLocalPorPlaca[item.id_vehiculo]?.actividades_ids?.includes(act.id)
                                                    ? 'bg-blue-700 text-white'
                                                    : 'bg-gray-200 text-gray-900'
                                            "
                                        >
                                            {{ minutosActividadParaVehiculo(item, act) }} min
                                        </span>
                                    </label>
                                </div>

                                <div class="flex flex-col gap-3 border-t-2 border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                                    <p class="text-base font-extrabold text-gray-900">
                                        Total marcado: {{ calcularMinutosLocal(item) }} min ({{ formatoHoras(calcularMinutosLocal(item)) }}h)
                                    </p>
                                    <button
                                        type="button"
                                        class="min-h-[48px] w-full rounded-xl bg-blue-700 px-5 py-3 text-base font-bold text-white shadow-sm hover:bg-blue-800 sm:w-auto"
                                        @click="irAPaso(item.id_vehiculo, 2)"
                                    >
                                        Continuar al Paso 2 (Pintura) →
                                    </button>
                                </div>
                            </div>

                            <!-- ======================================================= -->
                            <!-- PASO 2: ¿ESTE VEHÍCULO NECESITA TRABAJO DE PINTURA?     -->
                            <!-- ======================================================= -->
                            <div
                                v-else-if="(pasoActualPorPlaca[item.id_vehiculo] || 1) === 2"
                                class="space-y-4 rounded-2xl border-2 border-blue-300 bg-white p-4 sm:p-5"
                            >
                                <div>
                                    <span class="inline-block rounded-full bg-blue-600 px-3 py-1 text-sm font-extrabold text-white">
                                        Paso 2 de 4 · Usted está aquí
                                    </span>
                                    <h4 class="mt-2 text-xl font-black text-gray-900">
                                        ¿Este vehículo necesita trabajo de pintura?
                                    </h4>
                                    <p class="mt-1 text-base text-gray-700">
                                        Toque una de las dos opciones grandes de abajo.
                                    </p>
                                </div>

                                <!-- Dos botones grandes tipo tarjeta -->
                                <div v-if="estadoLocalPorPlaca[item.id_vehiculo]" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <button
                                        type="button"
                                        :disabled="item.ocupado_otro_modulo"
                                        class="flex min-h-[76px] flex-col items-center justify-center rounded-2xl border-2 px-5 py-4 text-center transition"
                                        :class="
                                            estadoLocalPorPlaca[item.id_vehiculo].requiere_pintura
                                                ? 'border-orange-600 bg-orange-100 text-orange-950 ring-2 ring-orange-400'
                                                : 'border-gray-300 bg-white text-gray-900 hover:bg-orange-50'
                                        "
                                        @click="estadoLocalPorPlaca[item.id_vehiculo].requiere_pintura = true"
                                    >
                                        <span class="text-lg font-black">🎨 SÍ, necesita pintura</span>
                                        <span
                                            v-if="estadoLocalPorPlaca[item.id_vehiculo].requiere_pintura"
                                            class="mt-1 rounded-full bg-orange-600 px-3 py-0.5 text-sm font-extrabold text-white"
                                        >
                                            ✓ Seleccionado
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        :disabled="item.ocupado_otro_modulo"
                                        class="flex min-h-[76px] flex-col items-center justify-center rounded-2xl border-2 px-5 py-4 text-center transition"
                                        :class="
                                            !estadoLocalPorPlaca[item.id_vehiculo].requiere_pintura
                                                ? 'border-emerald-600 bg-emerald-100 text-emerald-950 ring-2 ring-emerald-400'
                                                : 'border-gray-300 bg-white text-gray-900 hover:bg-emerald-50'
                                        "
                                        @click="estadoLocalPorPlaca[item.id_vehiculo].requiere_pintura = false"
                                    >
                                        <span class="text-lg font-black">✓ NO necesita pintura</span>
                                        <span
                                            v-if="!estadoLocalPorPlaca[item.id_vehiculo].requiere_pintura"
                                            class="mt-1 rounded-full bg-emerald-600 px-3 py-0.5 text-sm font-extrabold text-white"
                                        >
                                            ✓ Seleccionado
                                        </span>
                                    </button>
                                </div>

                                <!-- Detalle de piezas si marcó SÍ -->
                                <div
                                    v-if="estadoLocalPorPlaca[item.id_vehiculo]?.requiere_pintura"
                                    class="space-y-3 rounded-2xl border-2 border-orange-300 bg-orange-50/70 p-4"
                                >
                                    <p class="text-base font-extrabold text-orange-950">
                                        Toque las piezas que necesitan pintura (se avisará automáticamente a Alistamiento):
                                    </p>

                                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        <button
                                            v-for="piezaSug in PIEZAS_SUGERIDAS"
                                            :key="`${item.id_vehiculo}-${piezaSug}`"
                                            type="button"
                                            :disabled="item.ocupado_otro_modulo"
                                            class="min-h-[44px] rounded-xl border-2 px-3 py-2 text-left text-sm font-extrabold transition"
                                            :class="
                                                estadoLocalPorPlaca[item.id_vehiculo].piezas_pintura.includes(piezaSug)
                                                    ? 'border-orange-700 bg-orange-600 text-white'
                                                    : 'border-gray-300 bg-white text-gray-900 hover:bg-orange-100'
                                            "
                                            @click="togglePiezaPintura(item.id_vehiculo, piezaSug)"
                                        >
                                            {{ estadoLocalPorPlaca[item.id_vehiculo].piezas_pintura.includes(piezaSug) ? '✓ ' : '+ ' }}{{ piezaSug }}
                                        </button>
                                    </div>

                                    <div class="flex flex-col gap-2 pt-2 sm:flex-row">
                                        <input
                                            v-model="estadoLocalPorPlaca[item.id_vehiculo].nueva_pieza"
                                            type="text"
                                            :disabled="item.ocupado_otro_modulo"
                                            placeholder="Escribir otra pieza..."
                                            class="min-h-[48px] w-full rounded-xl border-2 border-gray-300 bg-white px-4 text-base text-gray-900"
                                            @keyup.enter="agregarPiezaManual(item.id_vehiculo)"
                                        />
                                        <button
                                            type="button"
                                            :disabled="item.ocupado_otro_modulo"
                                            class="min-h-[48px] shrink-0 rounded-xl border-2 border-gray-800 bg-gray-900 px-5 text-base font-bold text-yellow-400 hover:bg-gray-800"
                                            @click="agregarPiezaManual(item.id_vehiculo)"
                                        >
                                            + Añadir pieza
                                        </button>
                                    </div>

                                    <div
                                        v-if="estadoLocalPorPlaca[item.id_vehiculo].piezas_pintura.length > 0"
                                        class="rounded-xl border-2 border-orange-300 bg-white p-3"
                                    >
                                        <p class="mb-2 text-sm font-extrabold text-gray-900">
                                            Piezas seleccionadas ({{ estadoLocalPorPlaca[item.id_vehiculo].piezas_pintura.length }}):
                                        </p>
                                        <div class="flex flex-wrap gap-2">
                                            <span
                                                v-for="pSel in estadoLocalPorPlaca[item.id_vehiculo].piezas_pintura"
                                                :key="`sel-${pSel}`"
                                                class="inline-flex items-center gap-2 rounded-full bg-orange-100 px-3 py-1.5 text-sm font-extrabold text-orange-950"
                                            >
                                                {{ pSel }}
                                                <button
                                                    type="button"
                                                    class="text-base font-black text-orange-800 hover:text-red-700"
                                                    @click="togglePiezaPintura(item.id_vehiculo, pSel)"
                                                >
                                                    ✕
                                                </button>
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div class="flex flex-col gap-3 border-t-2 border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                                    <button
                                        type="button"
                                        class="min-h-[48px] w-full rounded-xl border-2 border-gray-300 bg-white px-5 py-3 text-base font-bold text-gray-900 hover:bg-gray-100 sm:w-auto"
                                        @click="irAPaso(item.id_vehiculo, 1)"
                                    >
                                        ← Volver al Paso 1
                                    </button>
                                    <button
                                        type="button"
                                        :disabled="procesandoPlaca === item.id_vehiculo || item.ocupado_otro_modulo"
                                        class="min-h-[48px] w-full rounded-xl bg-blue-700 px-5 py-3 text-base font-bold text-white shadow-sm hover:bg-blue-800 disabled:opacity-50 sm:w-auto"
                                        @click="guardarHallazgoPintura(item, true)"
                                    >
                                        {{
                                            procesandoPlaca === item.id_vehiculo
                                                ? 'Guardando...'
                                                : 'Guardar y continuar al Paso 3 →'
                                        }}
                                    </button>
                                </div>
                            </div>

                            <!-- ======================================================= -->
                            <!-- PASO 3: FECHA PLANIFICADA Y NOTAS                       -->
                            <!-- ======================================================= -->
                            <div
                                v-else-if="(pasoActualPorPlaca[item.id_vehiculo] || 1) === 3"
                                class="space-y-4 rounded-2xl border-2 border-blue-300 bg-white p-4 sm:p-5"
                            >
                                <div>
                                    <span class="inline-block rounded-full bg-blue-600 px-3 py-1 text-sm font-extrabold text-white">
                                        Paso 3 de 4 · Usted está aquí
                                    </span>
                                    <h4 class="mt-2 text-lg font-black text-gray-900">
                                        Elija la fecha y escriba notas (si necesita)
                                    </h4>
                                </div>

                                <div v-if="estadoLocalPorPlaca[item.id_vehiculo]" class="space-y-4">
                                    <div>
                                        <label class="block text-base font-extrabold text-gray-900">
                                            📅 Fecha en que se trabajará este vehículo:
                                        </label>
                                        <input
                                            v-model="estadoLocalPorPlaca[item.id_vehiculo].fecha_planificada"
                                            type="date"
                                            class="mt-1.5 block min-h-[48px] w-full rounded-xl border-2 border-gray-300 px-4 text-base font-bold text-gray-900"
                                        />
                                    </div>

                                    <div>
                                        <label class="block text-base font-extrabold text-gray-900">
                                            📝 Notas u observaciones (opcional):
                                        </label>
                                        <textarea
                                            v-model="estadoLocalPorPlaca[item.id_vehiculo].observaciones"
                                            rows="3"
                                            placeholder="Escriba aquí cualquier detalle importante..."
                                            class="mt-1.5 block w-full rounded-xl border-2 border-gray-300 p-3 text-base text-gray-900"
                                        />
                                    </div>
                                </div>

                                <div class="flex flex-col gap-3 border-t-2 border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                                    <button
                                        type="button"
                                        class="min-h-[48px] w-full rounded-xl border-2 border-gray-300 bg-white px-5 py-3 text-base font-bold text-gray-900 hover:bg-gray-100 sm:w-auto"
                                        @click="irAPaso(item.id_vehiculo, 2)"
                                    >
                                        ← Volver al Paso 2
                                    </button>
                                    <button
                                        v-if="item.estado_orden === 'pendiente'"
                                        type="button"
                                        :disabled="procesandoPlaca === item.id_vehiculo"
                                        class="min-h-[48px] w-full rounded-xl bg-blue-700 px-5 py-3 text-base font-bold text-white shadow-sm hover:bg-blue-800 disabled:opacity-50 sm:w-auto"
                                        @click="planificarVehiculo(item, true)"
                                    >
                                        {{ procesandoPlaca === item.id_vehiculo ? 'Guardando...' : 'Guardar y continuar al Paso 4 →' }}
                                    </button>
                                    <button
                                        v-else
                                        type="button"
                                        class="min-h-[48px] w-full rounded-xl bg-blue-700 px-5 py-3 text-base font-bold text-white shadow-sm hover:bg-blue-800 sm:w-auto"
                                        @click="irAPaso(item.id_vehiculo, 4)"
                                    >
                                        Continuar al Paso 4 →
                                    </button>
                                </div>
                            </div>

                            <!-- ======================================================= -->
                            <!-- PASO 4: INICIAR O TERMINAR EL TRABAJO                   -->
                            <!-- ======================================================= -->
                            <div
                                v-else
                                class="space-y-4 rounded-2xl border-2 border-blue-300 bg-white p-4 sm:p-5"
                            >
                                <div>
                                    <span class="inline-block rounded-full bg-blue-600 px-3 py-1 text-sm font-extrabold text-white">
                                        Paso 4 de 4 · Usted está aquí
                                    </span>
                                    <h4 class="mt-2 text-lg font-black text-gray-900">
                                        {{ item.estado_orden === 'en_proceso' ? 'Finalizar trabajo del vehículo' : 'Confirmar e iniciar el trabajo' }}
                                    </h4>
                                </div>

                                <div class="rounded-xl border-2 border-gray-200 bg-gray-50 p-4 text-base text-gray-900 space-y-1.5">
                                    <p>
                                        <strong>Vehículo:</strong> {{ item.placa }} — {{ item.marca }} {{ item.modelo }}
                                    </p>
                                    <p>
                                        <strong>Tiempo total:</strong> {{ calcularMinutosLocal(item) }} min ({{ formatoHoras(calcularMinutosLocal(item)) }}h)
                                    </p>
                                    <p>
                                        <strong>Pintura:</strong>
                                        {{
                                            estadoLocalPorPlaca[item.id_vehiculo]?.requiere_pintura
                                                ? `Sí (${(estadoLocalPorPlaca[item.id_vehiculo]?.piezas_pintura || []).join(', ') || 'Sin piezas especificadas'})`
                                                : 'No necesita pintura'
                                        }}
                                    </p>
                                </div>

                                <div
                                    v-if="item.ocupado_otro_modulo"
                                    class="rounded-xl border-2 border-red-400 bg-red-100 p-4 text-center text-base font-extrabold text-red-950"
                                >
                                    🔒 Este vehículo está ocupado en otro módulo: {{ item.badge_bloqueo }}
                                </div>

                                <div
                                    v-else-if="item.estado_orden === 'pendiente' && item.bloqueado_por_cascada"
                                    class="rounded-xl border-2 border-amber-400 bg-amber-100 p-4 text-center text-base font-extrabold text-amber-950"
                                >
                                    ⏳ Primero se deben atender los vehículos de "Completados (4 etapas)".
                                </div>

                                <div class="flex flex-col gap-3 border-t-2 border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                                    <button
                                        type="button"
                                        class="min-h-[48px] w-full rounded-xl border-2 border-gray-300 bg-white px-5 py-3 text-base font-bold text-gray-900 hover:bg-gray-100 sm:w-auto"
                                        @click="irAPaso(item.id_vehiculo, 3)"
                                    >
                                        ← Volver al Paso 3
                                    </button>

                                    <button
                                        v-if="!item.ocupado_otro_modulo && item.estado_orden === 'pendiente'"
                                        type="button"
                                        :disabled="
                                            procesandoPlaca === item.id_vehiculo ||
                                            item.bloqueado_por_cascada ||
                                            calcularMinutosLocal(item) <= 0
                                        "
                                        class="min-h-[52px] w-full rounded-xl bg-emerald-600 px-6 py-3 text-base font-black text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50 sm:w-auto"
                                        @click="iniciarVehiculo(item)"
                                    >
                                        {{
                                            procesandoPlaca === item.id_vehiculo
                                                ? 'Iniciando...'
                                                : calcularMinutosLocal(item) <= 0
                                                  ? 'Marque al menos 1 trabajo en el Paso 1'
                                                  : '▶ Iniciar Alistamiento Externo'
                                        }}
                                    </button>

                                    <div
                                        v-else-if="!item.ocupado_otro_modulo && item.estado_orden === 'en_proceso'"
                                        class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row"
                                    >
                                        <button
                                            type="button"
                                            :disabled="procesandoPlaca === item.id_vehiculo"
                                            class="min-h-[48px] w-full rounded-xl border-2 border-amber-500 bg-amber-100 px-5 py-3 text-base font-extrabold text-amber-950 hover:bg-amber-200 disabled:opacity-50 sm:w-auto"
                                            @click="liberarVehiculo(item)"
                                        >
                                            ⏸ Pausar / Liberar
                                        </button>
                                        <button
                                            type="button"
                                            :disabled="procesandoPlaca === item.id_vehiculo"
                                            class="min-h-[52px] w-full rounded-xl bg-emerald-600 px-6 py-3 text-base font-black text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50 sm:w-auto"
                                            @click="completarVehiculo(item)"
                                        >
                                            ✅ Terminar Trabajo
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </article>
                </div>

                <!-- VISTA: TERMINADOS RECIENTES (TARJETAS SIN SCROLL HORIZONTAL) -->
                <div v-else class="space-y-3">
                    <div
                        v-if="completadosRecientes.length === 0"
                        class="rounded-2xl border-2 border-dashed border-gray-300 bg-white p-8 text-center text-base font-bold text-gray-700"
                    >
                        Aún no hay trabajos terminados registrados.
                    </div>

                    <div
                        v-for="ord in completadosRecientes"
                        :key="ord.id"
                        class="rounded-2xl border-2 border-emerald-200 bg-white p-4 shadow-2xs sm:p-5"
                    >
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <span class="rounded-lg bg-gray-900 px-3 py-1 font-mono text-lg font-black text-yellow-400">
                                    {{ ord.id_vehiculo }}
                                </span>
                                <h4 class="mt-1.5 text-base font-extrabold text-gray-900">
                                    {{ ord.marca }} {{ ord.modelo }}
                                </h4>
                            </div>
                            <span class="inline-flex items-center rounded-xl bg-emerald-100 px-3 py-1.5 text-sm font-extrabold text-emerald-950">
                                ✅ {{ ord.minutos_estimados }} min ({{ formatoHoras(ord.minutos_estimados) }}h)
                            </span>
                        </div>

                        <div class="mt-3 space-y-1 border-t border-gray-200 pt-3 text-sm text-gray-800">
                            <p>
                                <strong>Trabajos:</strong>
                                {{ (ord.detalle_orden_trabajo?.actividades || []).map((a) => a.nombre).join(', ') || '—' }}
                            </p>
                            <p>
                                <strong>Pintura:</strong>
                                <span v-if="ord.requiere_pintura" class="font-bold text-orange-800">
                                    Sí ({{ (ord.piezas_pintura || []).join(', ') }})
                                </span>
                                <span v-else>No</span>
                            </p>
                            <p class="text-gray-700">
                                <strong>Terminado:</strong> {{ ord.completado_at }} · {{ ord.responsable_nombre || '—' }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL: CONFIGURAR TIEMPOS ESTÁNDAR -->
        <Modal :show="mostrarModalCatalogo" max-width="lg" @close="mostrarModalCatalogo = false">
            <div class="p-5">
                <div class="flex items-center justify-between gap-2 border-b-2 border-gray-200 pb-3">
                    <div>
                        <h3 class="text-lg font-black text-gray-900">
                            ⚙️ Tiempos Estándar
                        </h3>
                        <p class="text-sm text-gray-700">
                            Ajuste los minutos de cada actividad externa.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="min-h-[44px] rounded-xl border-2 border-gray-300 px-4 text-sm font-extrabold text-gray-900 hover:bg-gray-100"
                        @click="mostrarModalCatalogo = false"
                    >
                        Cerrar
                    </button>
                </div>

                <div class="mt-4 space-y-3">
                    <div
                        v-for="act in catalogoActividades"
                        :key="`cfg-ext-${act.id}`"
                        class="flex flex-col gap-3 rounded-xl border-2 border-gray-200 bg-gray-50 p-3.5 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div>
                            <span class="text-base font-extrabold text-gray-900">{{ act.nombre }}</span>
                            <p class="text-sm text-gray-700">{{ act.descripcion }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <input
                                v-model.number="minutosCatalogoEdit[act.id]"
                                type="number"
                                min="5"
                                max="480"
                                step="5"
                                class="min-h-[44px] w-24 rounded-xl border-2 border-gray-300 bg-white text-right text-base font-bold text-gray-900"
                            />
                            <span class="text-sm font-bold text-gray-700">min</span>
                            <button
                                type="button"
                                :disabled="guardandoActividadId === act.id"
                                class="min-h-[44px] rounded-xl bg-gray-900 px-4 text-sm font-extrabold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                                @click="guardarMinutosActividad(act.id)"
                            >
                                Guardar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
