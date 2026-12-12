<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    vehiculos: {
        type: Array,
        default: () => [],
    },
    kpis: {
        type: Object,
        default: () => ({}),
    },
    success: {
        type: String,
        default: null,
    },
});

const busqueda = ref('');
const filtroEstado = ref('todos');

const vehiculosFiltrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return (props.vehiculos || []).filter((v) => {
        const estadoNorm = (v.estado || '').toLowerCase();
        if (filtroEstado.value === 'alistamiento' && !estadoNorm.includes('alistamiento') && !estadoNorm.includes('retiro') && !estadoNorm.includes('traslado')) {
            return false;
        }
        if (filtroEstado.value === 'disponible' && !estadoNorm.includes('disponible') && !estadoNorm.includes('reservado')) {
            return false;
        }
        if (filtroEstado.value === 'vendido' && v.tipo_precio_venta !== 'vendido' && !estadoNorm.includes('vendido')) {
            return false;
        }
        if (filtroEstado.value === 'perdida' && !(v.precio_venta > 0 && v.utilidad_neta < 0)) {
            return false;
        }

        if (!q) {
            return true;
        }

        const texto = [v.placa, v.marca, v.modelo, v.anio, v.color, v.estado, v.patio]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;

const claseUtilidad = (v) => {
    if (Number(v.precio_venta || 0) <= 0) {
        return 'bg-gray-100 text-gray-600 border-gray-200';
    }
    if (v.estado_margen === 'perdida') {
        return 'bg-red-100 text-red-800 border-red-300';
    }
    if (v.estado_margen === 'bajo') {
        return 'bg-amber-100 text-amber-900 border-amber-300';
    }
    return 'bg-emerald-100 text-emerald-800 border-emerald-300';
};
</script>

<template>
    <Head title="Pagos y Costos por Vehículo" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        💰 Pagos y Costos por Vehículo
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Consolidado auditable de adquisición + gastos de alistamiento, compras y trámites vs. precio de venta real.
                    </p>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <!-- Flash success -->
                <div
                    v-if="success"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-900 shadow-2xs"
                >
                    ✓ {{ success }}
                </div>

                <!-- 4 Tarjetas KPI -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            Inversión en Adquisiciones
                        </p>
                        <p class="mt-1 text-2xl font-black text-gray-900">
                            {{ formatoMoneda(kpis.inversion_adquisiciones) }}
                        </p>
                        <p class="mt-1 text-[11px] text-gray-500">
                            {{ kpis.total_vehiculos ?? 0 }} vehículo(s) registrados
                        </p>
                    </div>

                    <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-amber-800">
                            Gastos Alistamiento / Varios
                        </p>
                        <p class="mt-1 text-2xl font-black text-amber-900">
                            {{ formatoMoneda(kpis.total_gastos_alistamiento) }}
                        </p>
                        <p class="mt-1 text-[11px] text-amber-800">
                            Repuestos, taller, trámites y compras
                        </p>
                    </div>

                    <div class="rounded-xl border border-gray-800 bg-gray-900 p-4 text-white shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                            Costo Total Invertido
                        </p>
                        <p class="mt-1 text-2xl font-black text-white">
                            {{ formatoMoneda(kpis.costo_total_invertido) }}
                        </p>
                        <p class="mt-1 text-[11px] text-gray-300">
                            Adquisición + Gastos Acumulados
                        </p>
                    </div>

                    <div
                        class="rounded-xl border p-4 shadow-2xs"
                        :class="
                            Number(kpis.utilidad_total || 0) >= 0
                                ? 'border-emerald-200 bg-emerald-50/80'
                                : 'border-red-200 bg-red-50/80'
                        "
                    >
                        <p
                            class="text-[11px] font-bold uppercase tracking-wide"
                            :class="Number(kpis.utilidad_total || 0) >= 0 ? 'text-emerald-800' : 'text-red-800'"
                        >
                            Utilidad Neta Proyectada / Real
                        </p>
                        <p
                            class="mt-1 text-2xl font-black"
                            :class="Number(kpis.utilidad_total || 0) >= 0 ? 'text-emerald-900' : 'text-red-900'"
                        >
                            {{ formatoMoneda(kpis.utilidad_total) }}
                        </p>
                        <p v-if="kpis.vehiculos_con_perdida > 0" class="mt-1 text-[11px] font-bold text-red-700">
                            ⚠ {{ kpis.vehiculos_con_perdida }} unidad(es) con pérdida
                        </p>
                        <p v-else class="mt-1 text-[11px] text-emerald-700">
                            Margen acumulado sobre ventas/sugerido
                        </p>
                    </div>
                </div>

                <!-- Filtros y Buscador -->
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-2xs sm:flex-row sm:items-center sm:justify-between">
                    <div class="relative flex-1">
                        <input
                            v-model="busqueda"
                            type="text"
                            placeholder="Buscar por placa, marca, modelo, patio o estado..."
                            class="w-full rounded-lg border-gray-300 text-sm shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-for="tab in [
                                { id: 'todos', label: 'Todos' },
                                { id: 'alistamiento', label: 'En Alistamiento' },
                                { id: 'disponible', label: 'Disponible' },
                                { id: 'vendido', label: 'Vendido' },
                                { id: 'perdida', label: '⚠ Con Pérdida' },
                            ]"
                            :key="tab.id"
                            type="button"
                            class="rounded-full px-3 py-1.5 text-xs font-bold transition"
                            :class="
                                filtroEstado === tab.id
                                    ? 'bg-gray-900 text-yellow-400 shadow-xs'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="filtroEstado = tab.id"
                        >
                            {{ tab.label }}
                        </button>
                    </div>
                </div>

                <!-- Tabla Comparativa por Vehículo -->
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xs">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-left text-[11px] font-bold uppercase tracking-wider text-yellow-400">
                                <tr>
                                    <th class="px-4 py-3">Vehículo</th>
                                    <th class="px-4 py-3 text-right">Costo Adquisición</th>
                                    <th class="px-4 py-3 text-right">Gastos Alist./Varios</th>
                                    <th class="px-4 py-3 text-right">Costo Total Real</th>
                                    <th class="px-4 py-3 text-right">Precio de Venta</th>
                                    <th class="px-4 py-3 text-right">Utilidad Neta</th>
                                    <th class="px-4 py-3 text-center">Acción</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="v in vehiculosFiltrados"
                                    :key="v.placa"
                                    class="transition hover:bg-amber-50/40"
                                >
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-xs font-black text-yellow-400">
                                                {{ v.placa }}
                                            </span>
                                            <span class="rounded-full border border-gray-200 bg-gray-100 px-2 py-0.5 text-[10px] font-bold text-gray-700">
                                                {{ v.estado }}
                                            </span>
                                        </div>
                                        <p class="mt-1 font-bold text-gray-900">
                                            {{ v.marca }} {{ v.modelo }} {{ v.anio }}
                                        </p>
                                        <p class="text-[11px] text-gray-500">
                                            {{ v.color || 'Sin color' }} · Patio: {{ v.patio }}
                                        </p>
                                    </td>

                                    <td class="px-4 py-3 text-right font-semibold text-gray-800">
                                        {{ formatoMoneda(v.costo_adquisicion) }}
                                    </td>

                                    <td class="px-4 py-3 text-right">
                                        <p class="font-bold text-amber-800">
                                            {{ formatoMoneda(v.gastos_acumulados) }}
                                        </p>
                                        <span class="mt-0.5 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-900">
                                            {{ v.cantidad_gastos }} gasto(s)
                                        </span>
                                    </td>

                                    <td class="px-4 py-3 text-right font-black text-gray-900">
                                        {{ formatoMoneda(v.costo_total_real) }}
                                    </td>

                                    <td class="px-4 py-3 text-right">
                                        <p class="font-bold text-gray-900">
                                            {{ v.precio_venta > 0 ? formatoMoneda(v.precio_venta) : 'Sin definir' }}
                                        </p>
                                        <span
                                            v-if="v.precio_venta > 0"
                                            class="mt-0.5 inline-block rounded-full px-2 py-0.5 text-[10px] font-bold"
                                            :class="
                                                v.tipo_precio_venta === 'vendido'
                                                    ? 'bg-indigo-100 text-indigo-800'
                                                    : 'bg-gray-100 text-gray-600'
                                            "
                                        >
                                            {{ v.tipo_precio_venta === 'vendido' ? '✓ Vendido Final' : 'Sugerido' }}
                                        </span>
                                    </td>

                                    <td class="px-4 py-3 text-right">
                                        <div
                                            v-if="v.precio_venta > 0"
                                            class="inline-flex flex-col items-end rounded-lg border px-2.5 py-1"
                                            :class="claseUtilidad(v)"
                                        >
                                            <span class="font-black">{{ formatoMoneda(v.utilidad_neta) }}</span>
                                            <span class="text-[10px] font-extrabold">{{ v.margen_porcentaje }}% margen</span>
                                        </div>
                                        <span v-else class="text-[11px] italic text-gray-400">
                                            —
                                        </span>
                                    </td>

                                    <td class="px-4 py-3 text-center">
                                        <Link
                                            :href="route('costos-vehiculos.show', v.placa)"
                                            class="inline-flex items-center rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-2xs transition hover:bg-gray-800"
                                        >
                                            Gestionar Costos
                                        </Link>
                                    </td>
                                </tr>

                                <tr v-if="vehiculosFiltrados.length === 0">
                                    <td colspan="7" class="px-4 py-10 text-center text-sm text-gray-500">
                                        No se encontraron vehículos que coincidan con el filtro aplicado.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
