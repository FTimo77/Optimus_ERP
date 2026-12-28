<script setup>
import ModalRecepcionConductor from '@/Components/Conductor/ModalRecepcionConductor.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    ordenes: {
        type: Array,
        default: () => [],
    },
    patios: {
        type: Array,
        default: () => [],
    },
    checklistCatalogo: {
        type: Array,
        default: () => [],
    },
    resumen: {
        type: Object,
        default: () => ({ total: 0, pendientes_retiro: 0, en_traslado: 0 }),
    },
    success: {
        type: String,
        default: null,
    },
});

const busqueda = ref('');
const filtroEstado = ref('todos');
const ordenSeleccionadaId = ref(null);

const pesoPrioridad = (prioridad) => {
    if (prioridad === 'alta') return 1;
    if (prioridad === 'media') return 2;
    if (prioridad === 'baja') return 3;
    return 4;
};

const badgePrioridadClase = (prioridad) => {
    if (prioridad === 'alta') return 'border-red-300 bg-red-100 text-red-900';
    if (prioridad === 'baja') return 'border-sky-300 bg-sky-100 text-sky-900';
    return 'border-amber-300 bg-amber-100 text-amber-900';
};

const badgePrioridadTexto = (prioridad) => {
    if (prioridad === 'alta') return '🔴 Prioridad Alta';
    if (prioridad === 'baja') return '🔵 Prioridad Baja';
    return '🟡 Prioridad Media';
};

const ordenesFiltradas = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.ordenes
        .filter((orden) => {
            if (filtroEstado.value !== 'todos' && orden.estado_conductor !== filtroEstado.value) {
                return false;
            }
            if (!q) {
                return true;
            }

            const texto = [
                orden.placa,
                orden.marca,
                orden.modelo,
                orden.anio,
                orden.color,
                orden.lugar_retiro,
                orden.conductor_nombre,
                orden.proveedor_nombre,
                orden.patio,
                orden.prioridad,
            ]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();

            return texto.includes(q);
        })
        .slice()
        .sort((a, b) => {
            const diffPrioridad = pesoPrioridad(a.prioridad) - pesoPrioridad(b.prioridad);
            if (diffPrioridad !== 0) {
                return diffPrioridad;
            }
            return Number(a.created_at_ts || 0) - Number(b.created_at_ts || 0);
        });
});

const ordenActiva = computed(
    () => props.ordenes.find((o) => o.id_alistamiento === ordenSeleccionadaId.value) ?? null,
);

const abrirOrden = (orden) => {
    ordenSeleccionadaId.value = orden.id_alistamiento;
};

const cerrarModal = () => {
    ordenSeleccionadaId.value = null;
};
</script>

<template>
    <Head title="Módulo Conductor — Retiro y Entrega" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-bold leading-tight text-gray-900">
                        🚚 Módulo de Conductor
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Retiro de vehículos de Empresa/Nuevos, inspección física inicial, evidencia fotográfica y entrega a Alistamiento.
                    </p>
                </div>
                <span class="inline-flex items-center rounded-full border border-violet-300 bg-violet-50 px-3 py-1 text-xs font-bold text-violet-900">
                    {{ resumen.total }} {{ resumen.total === 1 ? 'unidad asignada' : 'unidades asignadas' }}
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

                <!-- KPIs -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <button
                        type="button"
                        @click="filtroEstado = 'todos'"
                        class="cursor-pointer rounded-xl border bg-white p-4 text-left shadow-sm transition hover:shadow-md"
                        :class="filtroEstado === 'todos' ? 'border-gray-900 ring-2 ring-gray-900/15' : 'border-gray-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-gray-400">
                            Total Asignados
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-gray-900">
                            {{ resumen.total }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'pendiente_retiro'"
                        class="cursor-pointer rounded-xl border bg-violet-50/50 p-4 text-left shadow-sm transition hover:bg-violet-50 hover:shadow-md"
                        :class="filtroEstado === 'pendiente_retiro' ? 'border-violet-600 ring-2 ring-violet-500/20' : 'border-violet-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-violet-700">
                            🚚 Pendientes de Retiro
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-violet-900">
                            {{ resumen.pendientes_retiro }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'en_traslado'"
                        class="cursor-pointer rounded-xl border bg-blue-50/50 p-4 text-left shadow-sm transition hover:bg-blue-50 hover:shadow-md"
                        :class="filtroEstado === 'en_traslado' ? 'border-blue-600 ring-2 ring-blue-500/20' : 'border-blue-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-blue-700">
                            🛣️ En Traslado
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-blue-900">
                            {{ resumen.en_traslado }}
                        </p>
                    </button>
                </div>

                <!-- Filtros -->
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                    <input
                        v-model="busqueda"
                        type="text"
                        placeholder="Buscar por placa, marca, modelo, lugar de retiro o proveedor..."
                        class="w-full flex-1 rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    />
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-for="op in [
                                { valor: 'todos', etiqueta: 'Todos' },
                                { valor: 'pendiente_retiro', etiqueta: '🚚 Pend. Retiro' },
                                { valor: 'en_traslado', etiqueta: '🛣️ En Traslado' },
                            ]"
                            :key="op.valor"
                            type="button"
                            @click="filtroEstado = op.valor"
                            class="rounded-lg px-3 py-1.5 text-xs font-bold transition"
                            :class="
                                filtroEstado === op.valor
                                    ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                    : 'border border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100'
                            "
                        >
                            {{ op.etiqueta }}
                        </button>
                    </div>
                </div>

                <!-- Bandeja -->
                <div
                    v-if="ordenesFiltradas.length === 0"
                    class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-14 text-center"
                >
                    <p class="text-base font-bold text-gray-700">
                        No tienes vehículos pendientes de retiro o entrega
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Cuando se ingrese un vehículo de categoría Empresa o Nuevos y te sea asignado, aparecerá aquí con su lugar de retiro.
                    </p>
                </div>

                <div v-else class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-left text-sm">
                            <thead class="bg-gray-900 text-xs uppercase tracking-wider text-gray-200">
                                <tr>
                                    <th class="px-4 py-3 font-bold">Vehículo</th>
                                    <th class="px-4 py-3 font-bold">Lugar de Retiro / Proveedor</th>
                                    <th class="px-4 py-3 font-bold">Evidencias / Alertas</th>
                                    <th class="px-4 py-3 font-bold">Estado</th>
                                    <th class="px-4 py-3 text-right font-bold">Acción</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="orden in ordenesFiltradas"
                                    :key="orden.id_alistamiento"
                                    role="button"
                                    tabindex="0"
                                    @click="abrirOrden(orden)"
                                    @keydown.enter.prevent="abrirOrden(orden)"
                                    @keydown.space.prevent="abrirOrden(orden)"
                                    class="cursor-pointer transition hover:bg-violet-50/50"
                                    :class="orden.prioridad === 'alta' ? 'border-l-4 border-l-red-500 bg-red-50/25' : ''"
                                >
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-3">
                                            <img
                                                v-if="orden.imagen_url"
                                                :src="orden.imagen_url"
                                                :alt="orden.placa"
                                                class="h-11 w-14 rounded-md border border-gray-200 object-cover"
                                            />
                                            <div
                                                v-else
                                                class="flex h-11 w-14 items-center justify-center rounded-md border border-gray-200 bg-gray-100 text-lg text-gray-400"
                                            >
                                                🚗
                                            </div>
                                            <div>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="inline-block rounded bg-gray-900 px-2 py-0.5 font-mono text-xs font-bold tracking-wider text-yellow-400">
                                                        {{ orden.placa }}
                                                    </span>
                                                    <span
                                                        class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-bold"
                                                        :class="badgePrioridadClase(orden.prioridad)"
                                                    >
                                                        {{ badgePrioridadTexto(orden.prioridad) }}
                                                    </span>
                                                    <span
                                                        v-if="orden.en_validacion_documental"
                                                        class="inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-800"
                                                    >
                                                        📄 En Validación
                                                    </span>
                                                </div>
                                                <p class="mt-0.5 text-sm font-bold text-gray-900">
                                                    {{ orden.marca }} {{ orden.modelo }}<span v-if="orden.anio"> ({{ orden.anio }})</span>
                                                </p>
                                                <p class="text-[11px] text-gray-500">
                                                    {{ orden.tipo_vehiculo }} · {{ orden.color }}
                                                </p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-700">
                                        <p class="font-bold text-violet-950">
                                            📍 {{ orden.lugar_retiro || 'Sin dirección especificada' }}
                                        </p>
                                        <p v-if="orden.proveedor_nombre" class="text-[11px] text-gray-500">
                                            Prov.: {{ orden.proveedor_nombre }}
                                        </p>
                                        <p v-if="orden.conductor_nombre" class="mt-0.5 text-[11px] font-semibold text-gray-700">
                                            👤 {{ orden.conductor_nombre }}
                                        </p>
                                        <p v-if="orden.fecha_planificada_texto" class="mt-0.5 text-[11px] font-semibold text-emerald-700">
                                            📅 {{ orden.fecha_planificada_texto }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <div class="flex flex-col gap-1">
                                            <span class="font-semibold text-gray-700">
                                                📷 {{ orden.fotos_recepcion?.length || 0 }} foto(s)
                                            </span>
                                            <span
                                                v-if="orden.alertas_compras_activas_count > 0"
                                                class="inline-flex w-fit items-center rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700"
                                            >
                                                🛒 Alerta en Compras
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold"
                                            :class="
                                                orden.estado_conductor === 'en_traslado'
                                                    ? 'border-blue-300 bg-blue-100 text-blue-900'
                                                    : 'border-violet-300 bg-violet-100 text-violet-900'
                                            "
                                        >
                                            {{ orden.estado_conductor === 'en_traslado' ? '🛣️ En Traslado' : '🚚 Pendiente Retiro' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            @click.stop="abrirOrden(orden)"
                                            class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800"
                                        >
                                            📋 Recibir / Entregar
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal modular del Conductor -->
        <ModalRecepcionConductor
            :orden="ordenActiva"
            :patios="patios"
            :checklist-catalogo="checklistCatalogo"
            @close="cerrarModal"
        />
    </AuthenticatedLayout>
</template>
