<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import {
    ArcElement,
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Legend,
    LinearScale,
    Title,
    Tooltip,
} from 'chart.js';
import { Bar, Doughnut } from 'vue-chartjs';

ChartJS.register(
    CategoryScale,
    LinearScale,
    BarElement,
    ArcElement,
    Title,
    Tooltip,
    Legend,
);

const props = defineProps({
    puedeVerFinanzas: {
        type: Boolean,
        default: false,
    },
    filtros: {
        type: Object,
        required: true,
    },
    catalogos: {
        type: Object,
        required: true,
    },
    kpis: {
        type: Object,
        required: true,
    },
    porVendedor: {
        type: Array,
        default: () => [],
    },
    porFuente: {
        type: Array,
        default: () => [],
    },
    evolucionMensual: {
        type: Array,
        default: () => [],
    },
    operaciones: {
        type: Array,
        default: () => [],
    },
});

const formFiltros = reactive({
    fecha_inicio: props.filtros.fecha_inicio || '',
    fecha_fin: props.filtros.fecha_fin || '',
    user_id: props.filtros.user_id || '',
    id_fuente_venta: props.filtros.id_fuente_venta || '',
    estado: props.filtros.estado || 'cerradas',
});

watch(
    () => props.filtros,
    (nuevo) => {
        formFiltros.fecha_inicio = nuevo.fecha_inicio || '';
        formFiltros.fecha_fin = nuevo.fecha_fin || '';
        formFiltros.user_id = nuevo.user_id || '';
        formFiltros.id_fuente_venta = nuevo.id_fuente_venta || '';
        formFiltros.estado = nuevo.estado || 'cerradas';
    },
    { deep: true },
);

const cargando = ref(false);
const busquedaTabla = ref('');
const metricaVendedor = ref('unidades'); // 'unidades' | 'monto'

const formatMoney = (valor) => {
    const num = Number(valor ?? 0);
    return new Intl.NumberFormat('es-EC', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(Number.isFinite(num) ? num : 0);
};

const formatDateIso = (date) => {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
};

const aplicarFiltros = () => {
    const params = {};
    if (formFiltros.fecha_inicio) params.fecha_inicio = formFiltros.fecha_inicio;
    if (formFiltros.fecha_fin) params.fecha_fin = formFiltros.fecha_fin;
    if (formFiltros.user_id) params.user_id = formFiltros.user_id;
    if (formFiltros.id_fuente_venta) params.id_fuente_venta = formFiltros.id_fuente_venta;
    if (formFiltros.estado) params.estado = formFiltros.estado;

    cargando.value = true;
    router.get(route('estadisticas.index'), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onFinish: () => {
            cargando.value = false;
        },
    });
};

const aplicarPresetFecha = (preset) => {
    const hoy = new Date();
    if (preset === 'este_mes') {
        const inicio = new Date(hoy.getFullYear(), hoy.getMonth(), 1);
        formFiltros.fecha_inicio = formatDateIso(inicio);
        formFiltros.fecha_fin = formatDateIso(hoy);
    } else if (preset === 'ultimos_3_meses') {
        const inicio = new Date(hoy.getFullYear(), hoy.getMonth() - 2, 1);
        formFiltros.fecha_inicio = formatDateIso(inicio);
        formFiltros.fecha_fin = formatDateIso(hoy);
    } else if (preset === 'este_anio') {
        const inicio = new Date(hoy.getFullYear(), 0, 1);
        formFiltros.fecha_inicio = formatDateIso(inicio);
        formFiltros.fecha_fin = formatDateIso(hoy);
    } else {
        formFiltros.fecha_inicio = '';
        formFiltros.fecha_fin = '';
    }
    aplicarFiltros();
};

const limpiarFiltros = () => {
    formFiltros.fecha_inicio = '';
    formFiltros.fecha_fin = '';
    formFiltros.user_id = '';
    formFiltros.id_fuente_venta = '';
    formFiltros.estado = 'cerradas';
    busquedaTabla.value = '';
    aplicarFiltros();
};

// Paleta consistente con el ERP
const paletaFuentes = [
    '#EAB308', // yellow-500
    '#1F2937', // gray-800
    '#10B981', // emerald-500
    '#3B82F6', // blue-500
    '#8B5CF6', // violet-500
    '#F97316', // orange-500
    '#EC4899', // pink-500
    '#14B8A6', // teal-500
    '#6B7280', // gray-500
];

// Gráfico 1: Rendimiento por Vendedor (Barras Horizontales)
const chartVendedoresData = computed(() => {
    const labels = props.porVendedor.map((v) => v.nombre);

    if (metricaVendedor.value === 'unidades') {
        return {
            labels,
            datasets: [
                {
                    label: 'Vehículos vendidos',
                    data: props.porVendedor.map((v) => v.unidades),
                    backgroundColor: '#EAB308',
                    borderRadius: 6,
                    maxBarThickness: 28,
                },
            ],
        };
    }

    const datasets = [
        {
            label: 'Facturación ($)',
            data: props.porVendedor.map((v) => v.facturacion),
            backgroundColor: '#1F2937',
            borderRadius: 6,
            maxBarThickness: 24,
        },
    ];

    if (props.puedeVerFinanzas) {
        datasets.push({
            label: 'Ganancia Neta ($)',
            data: props.porVendedor.map((v) => v.ganancia_neta ?? 0),
            backgroundColor: '#10B981',
            borderRadius: 6,
            maxBarThickness: 24,
        });
    }

    return { labels, datasets };
});

const chartVendedoresOptions = computed(() => ({
    indexAxis: 'y',
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: {
            position: 'bottom',
            labels: { usePointStyle: true, boxWidth: 10 },
        },
        tooltip: {
            callbacks: {
                label: (ctx) => {
                    const val = ctx.parsed.x ?? 0;
                    if (metricaVendedor.value === 'unidades') {
                        return ` ${ctx.dataset.label}: ${val} unidad(es)`;
                    }
                    return ` ${ctx.dataset.label}: ${formatMoney(val)}`;
                },
            },
        },
    },
    scales: {
        x: {
            beginAtZero: true,
            ticks: {
                precision: metricaVendedor.value === 'unidades' ? 0 : 2,
                callback: (value) =>
                    metricaVendedor.value === 'unidades' ? value : `$${Number(value).toLocaleString('es-EC')}`,
            },
            grid: { color: '#F3F4F6' },
        },
        y: {
            grid: { display: false },
        },
    },
}));

// Gráfico 2: Distribución por Fuente de Venta (Dona)
const chartFuentesData = computed(() => ({
    labels: props.porFuente.map((f) => f.nombre),
    datasets: [
        {
            data: props.porFuente.map((f) => f.unidades),
            backgroundColor: props.porFuente.map((_, idx) => paletaFuentes[idx % paletaFuentes.length]),
            borderWidth: 2,
            borderColor: '#FFFFFF',
            hoverOffset: 6,
        },
    ],
}));

const chartFuentesOptions = {
    responsive: true,
    maintainAspectRatio: false,
    cutout: '62%',
    plugins: {
        legend: {
            position: 'bottom',
            labels: {
                usePointStyle: true,
                padding: 14,
                font: { size: 12 },
            },
        },
        tooltip: {
            callbacks: {
                label: (ctx) => {
                    const item = props.porFuente[ctx.dataIndex];
                    if (!item) return '';
                    const extra = props.puedeVerFinanzas
                        ? ` | Ganancia: ${formatMoney(item.ganancia_neta)}`
                        : ` | Ventas: ${formatMoney(item.facturacion)}`;
                    return ` ${item.nombre}: ${item.unidades} (${item.porcentaje}%)${extra}`;
                },
            },
        },
    },
};

// Gráfico 3: Evolución Financiera Mensual (Barras Agrupadas)
const chartMensualData = computed(() => {
    const labels = props.evolucionMensual.map((m) => m.etiqueta);

    if (props.puedeVerFinanzas) {
        return {
            labels,
            datasets: [
                {
                    label: 'Costo Total ($)',
                    data: props.evolucionMensual.map((m) => m.costo_total ?? 0),
                    backgroundColor: '#6B7280',
                    borderRadius: 5,
                },
                {
                    label: 'Precio de Venta ($)',
                    data: props.evolucionMensual.map((m) => m.facturacion),
                    backgroundColor: '#1F2937',
                    borderRadius: 5,
                },
                {
                    label: 'Ganancia Neta ($)',
                    data: props.evolucionMensual.map((m) => m.ganancia_neta ?? 0),
                    backgroundColor: '#10B981',
                    borderRadius: 5,
                },
            ],
        };
    }

    return {
        labels,
        datasets: [
            {
                label: 'Facturación ($)',
                data: props.evolucionMensual.map((m) => m.facturacion),
                backgroundColor: '#1F2937',
                borderRadius: 5,
            },
        ],
    };
});

const chartMensualOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: {
            position: 'bottom',
            labels: { usePointStyle: true, boxWidth: 10 },
        },
        tooltip: {
            callbacks: {
                label: (ctx) => ` ${ctx.dataset.label}: ${formatMoney(ctx.parsed.y ?? 0)}`,
            },
        },
    },
    scales: {
        y: {
            beginAtZero: true,
            ticks: {
                callback: (value) => `$${Number(value).toLocaleString('es-EC')}`,
            },
            grid: { color: '#F3F4F6' },
        },
        x: {
            grid: { display: false },
        },
    },
};

// Filtro rápido en tabla detallada
const operacionesFiltradas = computed(() => {
    const q = busquedaTabla.value.trim().toLowerCase();
    if (!q) return props.operaciones;

    return props.operaciones.filter((op) =>
        [op.placa, op.vehiculo, op.vendedor, op.cliente, op.fuente_venta, op.estado]
            .filter(Boolean)
            .some((campo) => String(campo).toLowerCase().includes(q)),
    );
});

const claseBadgeMargen = (margen) => {
    const num = Number(margen ?? 0);
    if (num >= 15) return 'bg-emerald-100 text-emerald-800 border-emerald-200';
    if (num >= 5) return 'bg-amber-100 text-amber-800 border-amber-200';
    return 'bg-rose-100 text-rose-800 border-rose-200';
};

const etiquetaEstado = (estado) => {
    const map = {
        aprobada: 'Aprobada',
        pagada: 'Pagada',
        completada: 'Completada',
        en_proceso: 'En proceso',
        pendiente_aprobacion: 'Pend. descuento',
        pendiente_aprobacion_credito: 'Pend. crédito',
        descuento_rechazado: 'Desc. rechazado',
    };
    return map[estado] || estado;
};
</script>

<template>
    <div>
        <Head title="Estadísticas Comerciales y Financieras" />

        <AuthenticatedLayout>
            <template #header>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="text-xl font-bold leading-tight text-gray-900">
                            Análisis y Estadísticas Comerciales y Financieras
                        </h2>
                        <p class="mt-0.5 text-sm text-gray-500">
                            Rendimiento por vendedor, origen de ventas, costos de adquisición y utilidad neta real.
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span
                            v-if="!puedeVerFinanzas"
                            class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800"
                        >
                            Vista Comercial (costos y márgenes restringidos)
                        </span>
                        <span
                            v-else
                            class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800"
                        >
                            Vista Financiera Completa
                        </span>
                    </div>
                </div>
            </template>

            <div class="py-6">
                <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <!-- Barra de Filtros -->
                    <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-xs font-semibold uppercase tracking-wider text-gray-500">
                                    Período rápido:
                                </span>
                                <button
                                    type="button"
                                    @click="aplicarPresetFecha('este_mes')"
                                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 transition hover:border-gray-900 hover:bg-gray-900 hover:text-white"
                                >
                                    Este mes
                                </button>
                                <button
                                    type="button"
                                    @click="aplicarPresetFecha('ultimos_3_meses')"
                                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 transition hover:border-gray-900 hover:bg-gray-900 hover:text-white"
                                >
                                    Últimos 3 meses
                                </button>
                                <button
                                    type="button"
                                    @click="aplicarPresetFecha('este_anio')"
                                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 transition hover:border-gray-900 hover:bg-gray-900 hover:text-white"
                                >
                                    Este año
                                </button>
                                <button
                                    type="button"
                                    @click="aplicarPresetFecha('todo')"
                                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 transition hover:border-gray-900 hover:bg-gray-900 hover:text-white"
                                >
                                    Todo
                                </button>
                            </div>

                            <button
                                type="button"
                                @click="limpiarFiltros"
                                class="text-xs font-semibold text-gray-500 underline hover:text-gray-900"
                            >
                                Limpiar filtros
                            </button>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-6">
                            <div>
                                <label class="mb-1 block text-xs font-semibold text-gray-600">Desde</label>
                                <input
                                    v-model="formFiltros.fecha_inicio"
                                    type="date"
                                    @change="aplicarFiltros"
                                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>

                            <div>
                                <label class="mb-1 block text-xs font-semibold text-gray-600">Hasta</label>
                                <input
                                    v-model="formFiltros.fecha_fin"
                                    type="date"
                                    @change="aplicarFiltros"
                                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>

                            <div>
                                <label class="mb-1 block text-xs font-semibold text-gray-600">Vendedor</label>
                                <select
                                    v-model="formFiltros.user_id"
                                    @change="aplicarFiltros"
                                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todos los vendedores</option>
                                    <option
                                        v-for="v in catalogos.vendedores"
                                        :key="v.id"
                                        :value="String(v.id)"
                                    >
                                        {{ v.name }}
                                    </option>
                                </select>
                            </div>

                            <div>
                                <label class="mb-1 block text-xs font-semibold text-gray-600">Fuente de Venta</label>
                                <select
                                    v-model="formFiltros.id_fuente_venta"
                                    @change="aplicarFiltros"
                                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todas las fuentes</option>
                                    <option
                                        v-for="f in catalogos.fuentes"
                                        :key="f.id_fuente_venta"
                                        :value="String(f.id_fuente_venta)"
                                    >
                                        {{ f.nombre }}{{ !f.activo ? ' (Inactiva)' : '' }}
                                    </option>
                                    <option value="sin_especificar">Sin especificar</option>
                                </select>
                            </div>

                            <div>
                                <label class="mb-1 block text-xs font-semibold text-gray-600">Estado de Venta</label>
                                <select
                                    v-model="formFiltros.estado"
                                    @change="aplicarFiltros"
                                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="cerradas">Cerradas / Pagadas</option>
                                    <option value="en_proceso">En proceso / Reservas</option>
                                    <option value="todas">Todas (excl. canceladas)</option>
                                </select>
                            </div>

                            <div class="flex items-end">
                                <button
                                    type="button"
                                    @click="aplicarFiltros"
                                    :disabled="cargando"
                                    class="w-full rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-gray-800 disabled:opacity-50"
                                >
                                    {{ cargando ? 'Actualizando...' : 'Aplicar' }}
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- 4 Tarjetas KPI -->
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">
                                Vehículos Vendidos
                            </p>
                            <p class="mt-2 text-3xl font-extrabold text-gray-900">
                                {{ kpis.total_vendidos }}
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                Ticket promedio: <span class="font-semibold text-gray-700">{{ formatMoney(kpis.ticket_promedio) }}</span>
                            </p>
                        </div>

                        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">
                                Facturación Total
                            </p>
                            <p class="mt-2 text-3xl font-extrabold text-gray-900">
                                {{ formatMoney(kpis.facturacion_total) }}
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                Suma de precios finales de venta
                            </p>
                        </div>

                        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">
                                Inversión / Costo Total
                            </p>
                            <p
                                v-if="puedeVerFinanzas"
                                class="mt-2 text-3xl font-extrabold text-gray-900"
                            >
                                {{ formatMoney(kpis.inversion_total) }}
                            </p>
                            <p v-else class="mt-2 text-lg font-bold text-gray-400">
                                Restringido
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                Costo de adquisición + gastos acumulados
                            </p>
                        </div>

                        <div class="rounded-xl border border-yellow-300 bg-gray-900 p-5 text-white shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-wider text-yellow-400">
                                Ganancia Neta Total
                            </p>
                            <template v-if="puedeVerFinanzas">
                                <p
                                    class="mt-2 text-3xl font-extrabold"
                                    :class="(kpis.ganancia_neta_total ?? 0) >= 0 ? 'text-emerald-400' : 'text-rose-400'"
                                >
                                    {{ formatMoney(kpis.ganancia_neta_total) }}
                                </p>
                                <p class="mt-1 text-xs text-gray-300">
                                    Margen promedio:
                                    <span class="font-bold text-yellow-400">{{ kpis.margen_promedio }}%</span>
                                </p>
                            </template>
                            <template v-else>
                                <p class="mt-2 text-lg font-bold text-gray-400">
                                    Restringido
                                </p>
                                <p class="mt-1 text-xs text-gray-400">
                                    Requiere permiso financiero
                                </p>
                            </template>
                        </div>
                    </div>

                    <!-- Gráficos Fila 1: Vendedores + Fuentes -->
                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                        <!-- Gráfico 1: Rendimiento por Vendedor -->
                        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm lg:col-span-2">
                            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h3 class="text-base font-bold text-gray-900">
                                        Rendimiento por Vendedor
                                    </h3>
                                    <p class="text-xs text-gray-500">
                                        Comparativa de volumen y rentabilidad por asesor comercial.
                                    </p>
                                </div>
                                <div class="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5">
                                    <button
                                        type="button"
                                        @click="metricaVendedor = 'unidades'"
                                        class="rounded-md px-3 py-1 text-xs font-semibold transition"
                                        :class="metricaVendedor === 'unidades' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:text-gray-900'"
                                    >
                                        Unidades
                                    </button>
                                    <button
                                        type="button"
                                        @click="metricaVendedor = 'monto'"
                                        class="rounded-md px-3 py-1 text-xs font-semibold transition"
                                        :class="metricaVendedor === 'monto' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:text-gray-900'"
                                    >
                                        {{ puedeVerFinanzas ? 'Ventas vs Ganancia ($)' : 'Facturación ($)' }}
                                    </button>
                                </div>
                            </div>

                            <div v-if="porVendedor.length > 0" class="h-72">
                                <Bar :data="chartVendedoresData" :options="chartVendedoresOptions" />
                            </div>
                            <div v-else class="flex h-72 items-center justify-center text-sm text-gray-400">
                                No hay datos de vendedores para los filtros seleccionados.
                            </div>
                        </div>

                        <!-- Gráfico 2: Distribución por Fuente de Venta -->
                        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                            <div class="mb-4">
                                <h3 class="text-base font-bold text-gray-900">
                                    Origen de Ventas
                                </h3>
                                <p class="text-xs text-gray-500">
                                    Distribución por canal (`fuente_venta`).
                                </p>
                            </div>

                            <div v-if="porFuente.length > 0" class="h-72">
                                <Doughnut :data="chartFuentesData" :options="chartFuentesOptions" />
                            </div>
                            <div v-else class="flex h-72 items-center justify-center text-sm text-gray-400">
                                Sin ventas registradas en este período.
                            </div>
                        </div>
                    </div>

                    <!-- Gráfico 3: Evolución Financiera Mensual -->
                    <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h3 class="text-base font-bold text-gray-900">
                                    {{ puedeVerFinanzas ? 'Evolución Financiera Mensual: Costo vs. Venta vs. Ganancia' : 'Evolución Mensual de Facturación' }}
                                </h3>
                                <p class="text-xs text-gray-500">
                                    Comportamiento mes a mes de las operaciones dentro del rango seleccionado.
                                </p>
                            </div>
                        </div>

                        <div v-if="evolucionMensual.length > 0" class="h-80">
                            <Bar :data="chartMensualData" :options="chartMensualOptions" />
                        </div>
                        <div v-else class="flex h-64 items-center justify-center text-sm text-gray-400">
                            No hay operaciones en el rango seleccionado para graficar evolución mensual.
                        </div>
                    </div>

                    <!-- Resúmenes Tabulares Rápidos: Vendedores y Canales -->
                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                            <div class="border-b border-gray-100 bg-gray-50 px-5 py-3">
                                <h4 class="text-sm font-bold text-gray-900">Resumen por Vendedor</h4>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200 text-sm">
                                    <thead class="bg-white text-xs uppercase text-gray-500">
                                        <tr>
                                            <th class="px-4 py-2.5 text-left font-semibold">Vendedor</th>
                                            <th class="px-4 py-2.5 text-center font-semibold">Autos</th>
                                            <th class="px-4 py-2.5 text-right font-semibold">Facturado</th>
                                            <th v-if="puedeVerFinanzas" class="px-4 py-2.5 text-right font-semibold">Ganancia</th>
                                            <th v-if="puedeVerFinanzas" class="px-4 py-2.5 text-right font-semibold">Margen</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <tr v-for="v in porVendedor" :key="v.nombre" class="hover:bg-gray-50">
                                            <td class="px-4 py-2.5 font-medium text-gray-900">{{ v.nombre }}</td>
                                            <td class="px-4 py-2.5 text-center font-bold text-gray-800">{{ v.unidades }}</td>
                                            <td class="px-4 py-2.5 text-right text-gray-700">{{ formatMoney(v.facturacion) }}</td>
                                            <td
                                                v-if="puedeVerFinanzas"
                                                class="px-4 py-2.5 text-right font-semibold"
                                                :class="(v.ganancia_neta ?? 0) >= 0 ? 'text-emerald-700' : 'text-rose-600'"
                                            >
                                                {{ formatMoney(v.ganancia_neta) }}
                                            </td>
                                            <td v-if="puedeVerFinanzas" class="px-4 py-2.5 text-right">
                                                <span
                                                    class="inline-flex rounded-full border px-2 py-0.5 text-xs font-semibold"
                                                    :class="claseBadgeMargen(v.margen_promedio)"
                                                >
                                                    {{ v.margen_promedio }}%
                                                </span>
                                            </td>
                                        </tr>
                                        <tr v-if="porVendedor.length === 0">
                                            <td :colspan="puedeVerFinanzas ? 5 : 3" class="px-4 py-6 text-center text-gray-400">
                                                Sin registros.
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                            <div class="border-b border-gray-100 bg-gray-50 px-5 py-3">
                                <h4 class="text-sm font-bold text-gray-900">Resumen por Fuente de Venta</h4>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200 text-sm">
                                    <thead class="bg-white text-xs uppercase text-gray-500">
                                        <tr>
                                            <th class="px-4 py-2.5 text-left font-semibold">Fuente</th>
                                            <th class="px-4 py-2.5 text-center font-semibold">Ventas</th>
                                            <th class="px-4 py-2.5 text-right font-semibold">Part.</th>
                                            <th class="px-4 py-2.5 text-right font-semibold">Facturado</th>
                                            <th v-if="puedeVerFinanzas" class="px-4 py-2.5 text-right font-semibold">Ganancia</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <tr v-for="f in porFuente" :key="f.nombre" class="hover:bg-gray-50">
                                            <td class="px-4 py-2.5 font-medium text-gray-900">{{ f.nombre }}</td>
                                            <td class="px-4 py-2.5 text-center font-bold text-gray-800">{{ f.unidades }}</td>
                                            <td class="px-4 py-2.5 text-right text-gray-500">{{ f.porcentaje }}%</td>
                                            <td class="px-4 py-2.5 text-right text-gray-700">{{ formatMoney(f.facturacion) }}</td>
                                            <td
                                                v-if="puedeVerFinanzas"
                                                class="px-4 py-2.5 text-right font-semibold"
                                                :class="(f.ganancia_neta ?? 0) >= 0 ? 'text-emerald-700' : 'text-rose-600'"
                                            >
                                                {{ formatMoney(f.ganancia_neta) }}
                                            </td>
                                        </tr>
                                        <tr v-if="porFuente.length === 0">
                                            <td :colspan="puedeVerFinanzas ? 5 : 4" class="px-4 py-6 text-center text-gray-400">
                                                Sin registros.
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Tabla Detallada de Operaciones (Auditoría por Vehículo) -->
                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="flex flex-col gap-3 border-b border-gray-200 bg-gray-50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 class="text-base font-bold text-gray-900">
                                    Detalle de Operaciones por Vehículo
                                </h3>
                                <p class="text-xs text-gray-500">
                                    Mostrando {{ operacionesFiltradas.length }} de {{ operaciones.length }} operación(es).
                                </p>
                            </div>
                            <div class="w-full sm:w-72">
                                <input
                                    v-model="busquedaTabla"
                                    type="text"
                                    placeholder="Buscar por placa, modelo, vendedor..."
                                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                        </div>

                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-sm">
                                <thead class="bg-gray-900 text-xs uppercase text-gray-200">
                                    <tr>
                                        <th class="px-4 py-3 text-left font-semibold">Fecha</th>
                                        <th class="px-4 py-3 text-left font-semibold">Placa / Vehículo</th>
                                        <th class="px-4 py-3 text-left font-semibold">Vendedor</th>
                                        <th class="px-4 py-3 text-left font-semibold">Fuente</th>
                                        <th class="px-4 py-3 text-center font-semibold">Estado</th>
                                        <th v-if="puedeVerFinanzas" class="px-4 py-3 text-right font-semibold">Costo Total</th>
                                        <th class="px-4 py-3 text-right font-semibold">Precio Venta</th>
                                        <th v-if="puedeVerFinanzas" class="px-4 py-3 text-right font-semibold">Ganancia</th>
                                        <th v-if="puedeVerFinanzas" class="px-4 py-3 text-right font-semibold">Margen</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 bg-white">
                                    <tr
                                        v-for="op in operacionesFiltradas"
                                        :key="op.id_venta"
                                        class="hover:bg-yellow-50/40"
                                    >
                                        <td class="whitespace-nowrap px-4 py-3 text-xs text-gray-600">
                                            {{ op.fecha }}
                                        </td>
                                        <td class="px-4 py-3">
                                            <div class="font-bold text-gray-900">{{ op.placa }}</div>
                                            <div class="text-xs text-gray-500">{{ op.vehiculo }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-gray-700">
                                            {{ op.vendedor }}
                                        </td>
                                        <td class="px-4 py-3">
                                            <span class="inline-flex rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">
                                                {{ op.fuente_venta }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-center">
                                            <span class="inline-flex rounded-full bg-blue-50 px-2.5 py-0.5 text-xs font-semibold text-blue-700">
                                                {{ etiquetaEstado(op.estado) }}
                                            </span>
                                        </td>
                                        <td v-if="puedeVerFinanzas" class="whitespace-nowrap px-4 py-3 text-right">
                                            <div class="font-semibold text-gray-800">{{ formatMoney(op.costo_total) }}</div>
                                            <div
                                                v-if="(op.gastos_acumulados ?? 0) > 0"
                                                class="text-[11px] text-gray-400"
                                            >
                                                Adq: {{ formatMoney(op.costo_adquisicion) }} + Gastos: {{ formatMoney(op.gastos_acumulados) }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-bold text-gray-900">
                                            {{ formatMoney(op.ingreso_venta) }}
                                        </td>
                                        <td
                                            v-if="puedeVerFinanzas"
                                            class="whitespace-nowrap px-4 py-3 text-right font-bold"
                                            :class="(op.ganancia_neta ?? 0) >= 0 ? 'text-emerald-700' : 'text-rose-600'"
                                        >
                                            {{ formatMoney(op.ganancia_neta) }}
                                        </td>
                                        <td v-if="puedeVerFinanzas" class="whitespace-nowrap px-4 py-3 text-right">
                                            <span
                                                class="inline-flex rounded-full border px-2.5 py-0.5 text-xs font-bold"
                                                :class="claseBadgeMargen(op.margen_porcentaje)"
                                            >
                                                {{ op.margen_porcentaje }}%
                                            </span>
                                        </td>
                                    </tr>
                                    <tr v-if="operacionesFiltradas.length === 0">
                                        <td
                                            :colspan="puedeVerFinanzas ? 9 : 6"
                                            class="px-4 py-10 text-center text-sm text-gray-400"
                                        >
                                            No se encontraron operaciones con los filtros actuales.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    </div>
</template>
