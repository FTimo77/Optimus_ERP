<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    solicitudes: {
        type: Array,
        default: () => [],
    },
    resumen: {
        type: Object,
        default: () => ({ total: 0, pendientes: 0, en_gestion: 0, comprados: 0 }),
    },
    success: {
        type: String,
        default: null,
    },
});

const busqueda = ref('');
const filtroEstado = ref('todos');
const actualizandoId = ref(null);

const solicitudesFiltradas = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.solicitudes.filter((sol) => {
        if (filtroEstado.value !== 'todos' && sol.estado !== filtroEstado.value) {
            return false;
        }
        if (!q) {
            return true;
        }

        const itemsTexto = (sol.items_faltantes || [])
            .map((it) => `${it.item} ${it.motivo} ${it.detalle}`)
            .join(' ');

        const texto = [
            sol.placa,
            sol.marca,
            sol.modelo,
            sol.anio,
            sol.solicitante_nombre,
            sol.observaciones,
            itemsTexto,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const cambiarEstado = (solicitud, nuevoEstado) => {
    if (actualizandoId.value === solicitud.id || solicitud.estado === nuevoEstado) {
        return;
    }

    actualizandoId.value = solicitud.id;
    router.patch(
        route('compras.estado.update', solicitud.id),
        { estado: nuevoEstado },
        {
            preserveScroll: true,
            onFinish: () => {
                actualizandoId.value = null;
            },
        },
    );
};

const badgeEstado = (estado) => {
    if (estado === 'comprado') {
        return {
            texto: '✓ Comprado',
            clase: 'border-emerald-300 bg-emerald-100 text-emerald-800',
        };
    }
    if (estado === 'en_gestion') {
        return {
            texto: '🛒 En gestión',
            clase: 'border-blue-300 bg-blue-100 text-blue-800',
        };
    }
    return {
        texto: '⚠️ Pendiente',
        clase: 'border-red-300 bg-red-100 text-red-800',
    };
};
</script>

<template>
    <Head title="Compras — Alertas de Faltantes y Repuestos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-bold leading-tight text-gray-900">
                        🛒 Módulo de Compras
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Alertas automáticas de accesorios faltantes, llantas y repuestos reportados desde la recepción física en Alistamiento.
                    </p>
                </div>
                <span
                    class="inline-flex items-center rounded-full border px-3 py-1 text-xs font-bold"
                    :class="
                        resumen.pendientes > 0
                            ? 'border-red-300 bg-red-50 text-red-800'
                            : 'border-emerald-300 bg-emerald-50 text-emerald-800'
                    "
                >
                    {{ resumen.pendientes }} {{ resumen.pendientes === 1 ? 'alerta pendiente' : 'alertas pendientes' }}
                </span>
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

                <!-- Tarjetas KPI -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                        <span class="text-xs font-bold uppercase tracking-wide text-gray-400">
                            Total Reportes
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-gray-900">
                            {{ resumen.total }}
                        </p>
                    </div>
                    <div class="rounded-xl border border-red-200 bg-red-50/50 p-4 shadow-sm">
                        <span class="text-xs font-bold uppercase tracking-wide text-red-700">
                            ⚠️ Pendientes
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-red-800">
                            {{ resumen.pendientes }}
                        </p>
                    </div>
                    <div class="rounded-xl border border-blue-200 bg-blue-50/50 p-4 shadow-sm">
                        <span class="text-xs font-bold uppercase tracking-wide text-blue-700">
                            🛒 En Gestión
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-blue-800">
                            {{ resumen.en_gestion }}
                        </p>
                    </div>
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 shadow-sm">
                        <span class="text-xs font-bold uppercase tracking-wide text-emerald-700">
                            ✓ Comprados
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-emerald-800">
                            {{ resumen.comprados }}
                        </p>
                    </div>
                </div>

                <!-- Filtros -->
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                    <div class="relative flex-1">
                        <input
                            v-model="busqueda"
                            type="text"
                            placeholder="Buscar por placa, marca, modelo, artículo faltante o repuesto..."
                            class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-for="opcion in [
                                { valor: 'todos', etiqueta: 'Todos' },
                                { valor: 'pendiente', etiqueta: '⚠️ Pendientes' },
                                { valor: 'en_gestion', etiqueta: '🛒 En gestión' },
                                { valor: 'comprado', etiqueta: '✓ Comprados' },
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

                <!-- Listado de alertas -->
                <div
                    v-if="solicitudesFiltradas.length === 0"
                    class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-14 text-center"
                >
                    <p class="text-base font-bold text-gray-700">
                        No hay requerimientos de compra registrados
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Cuando Alistamiento reporte accesorios faltantes o fallas que requieran repuestos durante la recepción física, aparecerán aquí automáticamente.
                    </p>
                </div>

                <div v-else class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-left text-sm">
                            <thead class="bg-gray-900 text-xs uppercase tracking-wider text-gray-200">
                                <tr>
                                    <th class="px-4 py-3 font-bold">Vehículo</th>
                                    <th class="px-4 py-3 font-bold">Faltantes / Repuestos Requeridos</th>
                                    <th class="px-4 py-3 font-bold">Reporte / Observaciones</th>
                                    <th class="px-4 py-3 font-bold">Estado</th>
                                    <th class="px-4 py-3 text-right font-bold">Gestión</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="sol in solicitudesFiltradas"
                                    :key="sol.id"
                                    class="transition hover:bg-gray-50/70"
                                >
                                    <td class="px-4 py-3 align-top">
                                        <span class="inline-block rounded bg-gray-900 px-2 py-0.5 font-mono text-xs font-bold tracking-wider text-yellow-400">
                                            {{ sol.placa }}
                                        </span>
                                        <p class="mt-1 text-sm font-bold text-gray-900">
                                            {{ sol.marca }} {{ sol.modelo }}<span v-if="sol.anio"> ({{ sol.anio }})</span>
                                        </p>
                                        <p class="text-[11px] text-gray-500">
                                            Solicitud #{{ sol.id }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 align-top">
                                        <ul class="space-y-1.5">
                                            <li
                                                v-for="(item, idx) in sol.items_faltantes"
                                                :key="idx"
                                                class="rounded-md border border-amber-200 bg-amber-50/60 px-2.5 py-1.5 text-xs"
                                            >
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="font-bold text-gray-900">{{ item.item }}</span>
                                                    <span class="rounded bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-800">
                                                        {{ item.motivo }}
                                                    </span>
                                                </div>
                                                <p v-if="item.detalle" class="mt-0.5 text-[11px] text-gray-700">
                                                    {{ item.detalle }}
                                                </p>
                                            </li>
                                        </ul>
                                    </td>
                                    <td class="px-4 py-3 align-top text-xs text-gray-700">
                                        <p class="font-semibold text-gray-900">{{ sol.solicitante_nombre }}</p>
                                        <p class="text-[11px] text-gray-500">{{ sol.fecha_reporte }}</p>
                                        <p
                                            v-if="sol.observaciones"
                                            class="mt-1.5 rounded bg-gray-100 px-2 py-1 text-[11px] text-gray-700"
                                        >
                                            {{ sol.observaciones }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 align-top">
                                        <span
                                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold"
                                            :class="badgeEstado(sol.estado).clase"
                                        >
                                            {{ badgeEstado(sol.estado).texto }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right align-top">
                                        <select
                                            :value="sol.estado"
                                            :disabled="actualizandoId === sol.id"
                                            @change="cambiarEstado(sol, $event.target.value)"
                                            class="rounded-lg border-gray-300 text-xs font-semibold shadow-sm focus:border-yellow-500 focus:ring-yellow-500 disabled:opacity-50"
                                        >
                                            <option value="pendiente">⚠️ Pendiente</option>
                                            <option value="en_gestion">🛒 En gestión</option>
                                            <option value="comprado">✓ Comprado</option>
                                        </select>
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
