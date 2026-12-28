<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    solicitudes: {
        type: Array,
        default: () => [],
    },
    recepcionesPendientesCompra: {
        type: Array,
        default: () => [],
    },
    stockPermanente: {
        type: Array,
        default: () => [],
    },
    elementos: {
        type: Array,
        default: () => [],
    },
    kardex: {
        type: Array,
        default: () => [],
    },
    vehiculosCatalogo: {
        type: Array,
        default: () => [],
    },
    estadosFisicos: {
        type: Array,
        default: () => ['Bueno', 'Regular', 'Dañado', 'Incompleto'],
    },
    resumen: {
        type: Object,
        default: () => ({
            solicitudes_pendientes: 0,
            recepciones_compra_pendientes: 0,
            stock_permanente_count: 0,
            en_custodia: 0,
            despachados: 0,
            movimientos_kardex: 0,
        }),
    },
    success: {
        type: String,
        default: null,
    },
});

const page = usePage();
const PESTANAS_VALIDAS = ['solicitudes', 'recepciones_compra', 'stock_permanente', 'inventario', 'kardex'];
const resolverPestanaDesdeUrl = (url) => {
    const texto = String(url || '');
    const idx = texto.indexOf('?');
    const tab = idx === -1 ? '' : (new URLSearchParams(texto.slice(idx + 1)).get('tab') || '');
    return PESTANAS_VALIDAS.includes(tab) ? tab : null;
};

const pestanaActiva = ref(
    resolverPestanaDesdeUrl(page.url) ||
    ((props.resumen?.recepciones_compra_pendientes || 0) > 0 && (props.resumen?.solicitudes_pendientes || 0) === 0
        ? 'recepciones_compra'
        : 'solicitudes'),
);

watch(
    () => page.url,
    (nuevaUrl) => {
        const tab = resolverPestanaDesdeUrl(nuevaUrl);
        if (tab) {
            pestanaActiva.value = tab;
        }
    },
);

// Filtros
const filtroSolicitudes = ref('pendiente');
const filtroRecepcionesCompra = ref('pendientes');
const busquedaInventario = ref('');
const filtroCustodia = ref('en_custodia');
const busquedaKardex = ref('');

const recepcionesCompraFiltradas = computed(() => {
    if (filtroRecepcionesCompra.value === 'todas') {
        return props.recepcionesPendientesCompra;
    }
    if (filtroRecepcionesCompra.value === 'recibidas') {
        return props.recepcionesPendientesCompra.filter((r) => r.recibido_bodega);
    }
    return props.recepcionesPendientesCompra.filter((r) => r.pendiente_recepcion_bodega);
});

const recepcionCompraActiva = ref(null);
const confirmarCompraForm = useForm({
    ubicacion_bodega: '',
    observacion_bodega: '',
});

const abrirModalConfirmarCompra = (item) => {
    recepcionCompraActiva.value = item;
    confirmarCompraForm.reset();
    confirmarCompraForm.clearErrors();
};

const cerrarModalConfirmarCompra = () => {
    if (confirmarCompraForm.processing) return;
    recepcionCompraActiva.value = null;
};

const enviarConfirmacionCompra = () => {
    if (!recepcionCompraActiva.value || confirmarCompraForm.processing) return;
    confirmarCompraForm.post(route('bodega.recepciones-compra.confirmar', recepcionCompraActiva.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            recepcionCompraActiva.value = null;
        },
    });
};

const solicitudesFiltradas = computed(() => {
    if (filtroSolicitudes.value === 'todas') {
        return props.solicitudes;
    }
    return props.solicitudes.filter((s) => s.estado === filtroSolicitudes.value);
});

const elementosFiltrados = computed(() => {
    const q = busquedaInventario.value.trim().toLowerCase();
    return props.elementos.filter((el) => {
        if (filtroCustodia.value === 'en_custodia' && !el.en_custodia) return false;
        if (filtroCustodia.value === 'despachado' && el.en_custodia) return false;
        if (!q) return true;
        return (
            (el.id_vehiculo || '').toLowerCase().includes(q) ||
            (el.nombre || '').toLowerCase().includes(q) ||
            (el.ubicacion_bodega || '').toLowerCase().includes(q) ||
            (el.codigo_interno || '').toLowerCase().includes(q) ||
            (el.marca || '').toLowerCase().includes(q) ||
            (el.modelo || '').toLowerCase().includes(q)
        );
    });
});

const kardexFiltrado = computed(() => {
    const q = busquedaKardex.value.trim().toLowerCase();
    if (!q) return props.kardex;
    return props.kardex.filter(
        (m) =>
            (m.id_vehiculo || '').toLowerCase().includes(q) ||
            (m.elemento_nombre || '').toLowerCase().includes(q) ||
            (m.tipo_movimiento || '').toLowerCase().includes(q) ||
            (m.usuario_nombre || '').toLowerCase().includes(q) ||
            (m.motivo || '').toLowerCase().includes(q),
    );
});

// Modal: Confirmar recepción de solicitud
const solicitudActiva = ref(null);
const recibirForm = useForm({
    items: [],
    observaciones_bodega: '',
});

const abrirModalRecepcion = (sol) => {
    solicitudActiva.value = sol;
    recibirForm.clearErrors();
    recibirForm.observaciones_bodega = '';
    recibirForm.items = (sol.items_reportados || []).map((item) => ({
        recibido: true,
        nombre: item.nombre || 'Herramienta',
        categoria: item.categoria || 'Herramienta Vehicular',
        cantidad: Number(item.cantidad || 1),
        estado_reportado: item.estado_reportado || 'Presente',
        estado_fisico:
            item.estado_reportado && item.estado_reportado.toLowerCase().includes('mal')
                ? 'Dañado'
                : item.estado_reportado && item.estado_reportado.toLowerCase().includes('desgastada')
                  ? 'Regular'
                  : 'Bueno',
        ubicacion_bodega: '',
        codigo_interno: '',
        observaciones: item.observacion || '',
    }));
};

const cerrarModalRecepcion = () => {
    if (recibirForm.processing) return;
    solicitudActiva.value = null;
};

const enviarRecepcion = () => {
    if (!solicitudActiva.value || recibirForm.processing) return;
    recibirForm.post(route('bodega.solicitudes.recibir', solicitudActiva.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            solicitudActiva.value = null;
        },
    });
};

// Modal: Ingreso manual de herramienta
const modalIngresoAbierto = ref(false);
const ingresoForm = useForm({
    id_vehiculo: '',
    nombre: '',
    categoria: 'Herramienta Vehicular',
    cantidad: 1,
    estado_fisico: 'Bueno',
    ubicacion_bodega: '',
    codigo_interno: '',
    observaciones: '',
});

const abrirModalIngreso = () => {
    ingresoForm.reset();
    ingresoForm.clearErrors();
    modalIngresoAbierto.value = true;
};

const cerrarModalIngreso = () => {
    if (ingresoForm.processing) return;
    modalIngresoAbierto.value = false;
};

const enviarIngresoManual = () => {
    if (ingresoForm.processing) return;
    ingresoForm.post(route('bodega.elementos.store'), {
        preserveScroll: true,
        onSuccess: () => {
            modalIngresoAbierto.value = false;
            ingresoForm.reset();
        },
    });
};

// Modal: Despachar herramienta al vehículo
const elementoADespachar = ref(null);
const despachoForm = useForm({
    motivo: '',
});

const abrirModalDespacho = (el) => {
    elementoADespachar.value = el;
    despachoForm.reset();
    despachoForm.clearErrors();
};

const cerrarModalDespacho = () => {
    if (despachoForm.processing) return;
    elementoADespachar.value = null;
};

const confirmarDespacho = () => {
    if (!elementoADespachar.value || despachoForm.processing) return;
    despachoForm.post(route('bodega.elementos.despachar', elementoADespachar.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            elementoADespachar.value = null;
        },
    });
};

const badgeEstadoSolicitud = (estado) => {
    if (estado === 'pendiente') return 'border-amber-300 bg-amber-50 text-amber-900';
    if (estado === 'recibido_completo') return 'border-emerald-300 bg-emerald-50 text-emerald-800';
    if (estado === 'recibido_parcial') return 'border-sky-300 bg-sky-50 text-sky-900';
    return 'border-red-300 bg-red-50 text-red-800';
};

const etiquetaEstadoSolicitud = (estado) => {
    if (estado === 'pendiente') return '⏳ Pendiente de recibir';
    if (estado === 'recibido_completo') return '✓ Recibido completo';
    if (estado === 'recibido_parcial') return '⚠ Recibido parcial';
    return '✕ Rechazado';
};

const badgeEstadoFisico = (estado) => {
    if (estado === 'Bueno') return 'border-emerald-200 bg-emerald-50 text-emerald-800';
    if (estado === 'Regular') return 'border-amber-200 bg-amber-50 text-amber-800';
    return 'border-red-200 bg-red-50 text-red-800';
};
</script>

<template>
    <Head title="Bodega — Inventario de Herramientas" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        📦 Bodega de Herramientas y Accesorios Vehiculares
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Control físico por placa, recepción desde Conductor y Kardex auditable de movimientos.
                    </p>
                </div>
                <button
                    type="button"
                    @click="abrirModalIngreso"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800"
                >
                    <span>＋</span>
                    <span>Ingreso Manual</span>
                </button>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <!-- Flash -->
                <div
                    v-if="success || $page.props.flash?.success"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 shadow-sm"
                >
                    ✅ {{ success || $page.props.flash?.success }}
                </div>

                <!-- KPIs -->
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div class="rounded-xl border border-amber-200 bg-white p-4 shadow-sm">
                        <span class="block text-[11px] font-bold uppercase tracking-wide text-amber-700">
                            Solicitudes Pendientes
                        </span>
                        <span class="mt-1 block text-2xl font-extrabold text-amber-900">
                            {{ resumen.solicitudes_pendientes }}
                        </span>
                    </div>
                    <div class="rounded-xl border border-emerald-200 bg-white p-4 shadow-sm">
                        <span class="block text-[11px] font-bold uppercase tracking-wide text-emerald-700">
                            En Custodia (Bodega)
                        </span>
                        <span class="mt-1 block text-2xl font-extrabold text-emerald-900">
                            {{ resumen.en_custodia }}
                        </span>
                    </div>
                    <div class="rounded-xl border border-sky-200 bg-white p-4 shadow-sm">
                        <span class="block text-[11px] font-bold uppercase tracking-wide text-sky-700">
                            Despachados al Vehículo
                        </span>
                        <span class="mt-1 block text-2xl font-extrabold text-sky-900">
                            {{ resumen.despachados }}
                        </span>
                    </div>
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                        <span class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            Movimientos Kardex
                        </span>
                        <span class="mt-1 block text-2xl font-extrabold text-gray-900">
                            {{ resumen.movimientos_kardex }}
                        </span>
                    </div>
                </div>

                <!-- Navegación de 3 pestañas -->
                <div class="flex flex-wrap gap-2 border-b border-gray-200 pb-2">
                    <button
                        type="button"
                        @click="pestanaActiva = 'solicitudes'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaActiva === 'solicitudes'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>📥 Solicitudes de Recibimiento</span>
                        <span
                            v-if="resumen.solicitudes_pendientes > 0"
                            class="rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ resumen.solicitudes_pendientes }}
                        </span>
                    </button>
                    <button
                        type="button"
                        @click="pestanaActiva = 'recepciones_compra'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaActiva === 'recepciones_compra'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>🛒 Recepción de Repuestos Comprados</span>
                        <span
                            v-if="(resumen.recepciones_compra_pendientes || 0) > 0"
                            class="rounded-full bg-emerald-600 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ resumen.recepciones_compra_pendientes }}
                        </span>
                    </button>
                    <button
                        type="button"
                        @click="pestanaActiva = 'stock_permanente'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaActiva === 'stock_permanente'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>📦 Stock Permanente / Liberados por Venta</span>
                        <span
                            v-if="(resumen.stock_permanente_count || 0) > 0"
                            class="rounded-full bg-indigo-600 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ resumen.stock_permanente_count }}
                        </span>
                    </button>
                    <button
                        type="button"
                        @click="pestanaActiva = 'inventario'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaActiva === 'inventario'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>🧰 Inventario por Placa ({{ resumen.en_custodia }})</span>
                    </button>
                    <button
                        type="button"
                        @click="pestanaActiva = 'kardex'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="
                            pestanaActiva === 'kardex'
                                ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                : 'bg-white text-gray-700 hover:bg-gray-100'
                        "
                    >
                        <span>📜 Kardex de Bodega</span>
                    </button>
                </div>

                <!-- PESTAÑA STOCK PERMANENTE / LIBERADOS POR VENTA -->
                <div v-if="pestanaActiva === 'stock_permanente'" class="space-y-4">
                    <div class="rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-3 text-xs text-indigo-950">
                        <p class="font-bold">📦 Stock Permanente de Bodega (Repuestos liberados por venta)</p>
                        <p class="mt-0.5 text-indigo-900/80">
                            Estos repuestos y herramientas pertenecían a vehículos que ya fueron vendidos antes de despacharse. Se conservan vinculados históricamente a su placa de origen y pueden ser reasignados desde <strong>Compras</strong> sin generar un nuevo gasto.
                        </p>
                    </div>

                    <div
                        v-if="!stockPermanente || stockPermanente.length === 0"
                        class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-10 text-center text-xs text-gray-500"
                    >
                        No hay repuestos ni herramientas en stock permanente disponibles para reasignar.
                    </div>

                    <div v-else class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-50 text-[11px] font-extrabold uppercase tracking-wide text-gray-600">
                                    <tr>
                                        <th class="px-4 py-2.5 text-left">Repuesto / Herramienta</th>
                                        <th class="px-4 py-2.5 text-left">Modelo compatible</th>
                                        <th class="px-4 py-2.5 text-left">Vehículo de origen</th>
                                        <th class="px-4 py-2.5 text-left">Fecha de liberación</th>
                                        <th class="px-4 py-2.5 text-left">Estado</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="item in stockPermanente" :key="item.id" class="hover:bg-gray-50/70">
                                        <td class="px-4 py-2.5">
                                            <p class="font-bold text-gray-900">{{ item.descripcion }}</p>
                                            <p class="text-[11px] text-gray-500">{{ item.categoria_item }} · #{{ item.id }}</p>
                                        </td>
                                        <td class="px-4 py-2.5 font-semibold text-gray-800">
                                            {{ item.modelo_referencia }}
                                        </td>
                                        <td class="px-4 py-2.5">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-extrabold text-yellow-400">
                                                {{ item.placa_origen }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-2.5 text-gray-600">
                                            {{ item.fecha_liberacion || '—' }}
                                        </td>
                                        <td class="px-4 py-2.5">
                                            <span class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-extrabold text-emerald-800">
                                                ✓ {{ item.estado_etiqueta || 'Disponible para reasignar' }}
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 1: SOLICITUDES DE RECIBIMIENTO -->
                <div v-if="pestanaActiva === 'solicitudes'" class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="op in [
                                    { v: 'pendiente', label: 'Pendientes' },
                                    { v: 'todas', label: 'Todas' },
                                    { v: 'recibido_completo', label: 'Recibidas Completas' },
                                    { v: 'recibido_parcial', label: 'Recibidas Parciales' },
                                ]"
                                :key="op.v"
                                type="button"
                                @click="filtroSolicitudes = op.v"
                                class="rounded-full border px-3 py-1 text-xs font-bold transition"
                                :class="
                                    filtroSolicitudes === op.v
                                        ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                "
                            >
                                {{ op.label }}
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="solicitudesFiltradas.length === 0"
                        class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500"
                    >
                        No hay solicitudes de recibimiento en este filtro.
                    </div>

                    <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div
                            v-for="sol in solicitudesFiltradas"
                            :key="sol.id"
                            class="flex flex-col justify-between rounded-xl border bg-white p-4 shadow-sm"
                            :class="sol.estado === 'pendiente' ? 'border-amber-300' : 'border-gray-200'"
                        >
                            <div class="space-y-2.5">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-xs font-extrabold text-yellow-400">
                                                {{ sol.id_vehiculo }}
                                            </span>
                                            <span class="text-xs font-bold text-gray-900">
                                                {{ sol.marca }} {{ sol.modelo }}<span v-if="sol.anio"> ({{ sol.anio }})</span>
                                            </span>
                                        </div>
                                        <p class="mt-1 text-[11px] text-gray-500">
                                            🚚 Reportado por <strong>{{ sol.conductor_nombre }}</strong> · {{ sol.fecha_solicitud }}
                                        </p>
                                    </div>
                                    <span
                                        class="inline-flex shrink-0 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold"
                                        :class="badgeEstadoSolicitud(sol.estado)"
                                    >
                                        {{ etiquetaEstadoSolicitud(sol.estado) }}
                                    </span>
                                </div>

                                <!-- Ítems reportados -->
                                <div class="rounded-lg border border-gray-100 bg-gray-50 p-2.5">
                                    <p class="mb-1.5 text-[10px] font-bold uppercase tracking-wide text-gray-500">
                                        Herramientas / Accesorios reportados ({{ sol.items_reportados.length }})
                                    </p>
                                    <div class="flex flex-wrap gap-1.5">
                                        <span
                                            v-for="(item, idx) in sol.items_reportados"
                                            :key="idx"
                                            class="inline-flex items-center rounded-full border border-gray-300 bg-white px-2.5 py-0.5 text-[11px] font-bold text-gray-800"
                                        >
                                            ✓ {{ item.nombre }} ({{ item.cantidad || 1 }})
                                            <span v-if="item.estado_reportado && item.estado_reportado !== 'Presente'" class="ml-1 font-normal text-amber-700">
                                                · {{ item.estado_reportado }}
                                            </span>
                                        </span>
                                    </div>
                                </div>

                                <p v-if="sol.observaciones_conductor" class="text-[11px] text-gray-600">
                                    <strong>Nota conductor:</strong> {{ sol.observaciones_conductor }}
                                </p>
                                <p v-if="sol.fecha_recepcion" class="text-[11px] text-emerald-700">
                                    ✓ Recibido por <strong>{{ sol.bodeguero_nombre }}</strong> el {{ sol.fecha_recepcion }}
                                    <span v-if="sol.observaciones_bodega"> — {{ sol.observaciones_bodega }}</span>
                                </p>
                            </div>

                            <div v-if="sol.estado === 'pendiente'" class="mt-4 flex justify-end border-t border-gray-100 pt-3">
                                <button
                                    type="button"
                                    @click="abrirModalRecepcion(sol)"
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800"
                                >
                                    📦 Verificar y Confirmar Recepción
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 1B: RECEPCIÓN DE REPUESTOS COMPRADOS -->
                <div v-if="pestanaActiva === 'recepciones_compra'" class="space-y-4">
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="op in [
                                { v: 'pendientes', label: 'Pendientes de Recibir' },
                                { v: 'recibidas', label: 'Recibidas Físicamente' },
                                { v: 'todas', label: 'Todas' },
                            ]"
                            :key="op.v"
                            type="button"
                            @click="filtroRecepcionesCompra = op.v"
                            class="rounded-full border px-3 py-1 text-xs font-bold transition"
                            :class="
                                filtroRecepcionesCompra === op.v
                                    ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                            "
                        >
                            {{ op.label }}
                        </button>
                    </div>

                    <div
                        v-if="recepcionesCompraFiltradas.length === 0"
                        class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500"
                    >
                        No hay repuestos o herramientas compradas pendientes de recepción en este filtro.
                    </div>

                    <div v-else class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-left text-xs">
                                <thead class="bg-gray-900 text-[11px] uppercase tracking-wider text-gray-200">
                                    <tr>
                                        <th class="px-4 py-3 font-bold">Vehículo Destino</th>
                                        <th class="px-4 py-3 font-bold">Repuesto / Herramienta Comprada</th>
                                        <th class="px-4 py-3 font-bold">Cantidad</th>
                                        <th class="px-4 py-3 font-bold">Compra / Proveedor</th>
                                        <th class="px-4 py-3 font-bold">Estado Recepción</th>
                                        <th class="px-4 py-3 text-right font-bold">Acción</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="rc in recepcionesCompraFiltradas" :key="rc.id" class="hover:bg-gray-50">
                                        <td class="px-4 py-3">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400">
                                                {{ rc.id_vehiculo }}
                                            </span>
                                            <p class="mt-0.5 text-[11px] font-semibold text-gray-700">
                                                {{ rc.marca }} {{ rc.modelo }}<span v-if="rc.anio"> ({{ rc.anio }})</span>
                                            </p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <p class="font-bold text-gray-900">{{ rc.item_nombre }}</p>
                                            <span class="inline-flex rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-[10px] font-semibold text-gray-600">
                                                {{ rc.categoria_item }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 font-bold text-gray-900">
                                            x{{ rc.cantidad }}
                                        </td>
                                        <td class="px-4 py-3 text-gray-700">
                                            <p class="font-semibold">{{ rc.proveedor_nombre }}</p>
                                            <p class="text-[11px] text-gray-500">
                                                Comprado por {{ rc.comprado_por }} · {{ rc.fecha_compra || 'Reciente' }}
                                            </p>
                                            <p v-if="rc.numero_factura" class="text-[11px] text-gray-500">
                                                Fact: {{ rc.numero_factura }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <template v-if="rc.recibido_bodega">
                                                <span class="inline-flex rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800">
                                                    ✓ Recibido en Bodega
                                                </span>
                                                <p class="mt-0.5 text-[11px] text-gray-500">
                                                    Por {{ rc.recibido_bodega_por }} · {{ rc.recibido_bodega_at }}
                                                </p>
                                                <p v-if="rc.observacion_bodega" class="text-[11px] italic text-gray-500">
                                                    {{ rc.observacion_bodega }}
                                                </p>
                                            </template>
                                            <span
                                                v-else
                                                class="inline-flex rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-900"
                                            >
                                                ⏳ Pendiente recepción física
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <button
                                                v-if="rc.pendiente_recepcion_bodega"
                                                type="button"
                                                @click="abrirModalConfirmarCompra(rc)"
                                                class="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-800"
                                            >
                                                ✓ Confirmar Recepción Física
                                            </button>
                                            <span v-else class="text-[11px] font-semibold text-emerald-700">
                                                Ingresado
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 2: INVENTARIO DE HERRAMIENTAS POR PLACA -->
                <div v-if="pestanaActiva === 'inventario'" class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-3.5 shadow-sm">
                        <input
                            v-model="busquedaInventario"
                            type="text"
                            placeholder="Buscar por placa, herramienta, estante o código..."
                            class="w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500 sm:w-80"
                        />
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="op in [
                                    { v: 'en_custodia', label: 'En Custodia' },
                                    { v: 'despachado', label: 'Despachados al Auto' },
                                    { v: 'todos', label: 'Todos' },
                                ]"
                                :key="op.v"
                                type="button"
                                @click="filtroCustodia = op.v"
                                class="rounded-full border px-3 py-1 text-xs font-bold transition"
                                :class="
                                    filtroCustodia === op.v
                                        ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                "
                            >
                                {{ op.label }}
                            </button>
                        </div>
                    </div>

                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-left text-xs">
                                <thead class="bg-gray-900 text-[11px] uppercase tracking-wider text-gray-200">
                                    <tr>
                                        <th class="px-4 py-3 font-bold">Vehículo / Placa</th>
                                        <th class="px-4 py-3 font-bold">Herramienta / Accesorio</th>
                                        <th class="px-4 py-3 font-bold">Estado Físico</th>
                                        <th class="px-4 py-3 font-bold">Ubicación</th>
                                        <th class="px-4 py-3 font-bold">Custodia</th>
                                        <th class="px-4 py-3 text-right font-bold">Acción</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-if="elementosFiltrados.length === 0">
                                        <td colspan="6" class="px-4 py-8 text-center text-gray-500">
                                            No hay herramientas registradas con este filtro.
                                        </td>
                                    </tr>
                                    <tr v-for="el in elementosFiltrados" :key="el.id" class="hover:bg-gray-50">
                                        <td class="px-4 py-3">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400">
                                                {{ el.id_vehiculo }}
                                            </span>
                                            <p class="mt-0.5 text-[11px] font-semibold text-gray-700">
                                                {{ el.marca }} {{ el.modelo }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <p class="font-bold text-gray-900">
                                                {{ el.nombre }} <span class="font-normal text-gray-500">(x{{ el.cantidad }})</span>
                                            </p>
                                            <p class="text-[11px] text-gray-500">
                                                {{ el.categoria }}<span v-if="el.codigo_interno"> · Cód: {{ el.codigo_interno }}</span>
                                            </p>
                                            <p v-if="el.observaciones" class="text-[11px] italic text-gray-500">
                                                {{ el.observaciones }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <span
                                                class="inline-flex rounded-full border px-2 py-0.5 text-[11px] font-bold"
                                                :class="badgeEstadoFisico(el.estado_fisico)"
                                            >
                                                {{ el.estado_fisico }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-gray-700">
                                            {{ el.ubicacion_bodega || 'Sin estante asignado' }}
                                        </td>
                                        <td class="px-4 py-3">
                                            <span
                                                v-if="el.en_custodia"
                                                class="inline-flex rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-bold text-emerald-800"
                                            >
                                                📦 En Bodega
                                            </span>
                                            <span
                                                v-else
                                                class="inline-flex rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 text-[11px] font-bold text-sky-800"
                                            >
                                                🚗 Entregado al Auto
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <button
                                                v-if="el.en_custodia"
                                                type="button"
                                                @click="abrirModalDespacho(el)"
                                                class="rounded-lg border border-gray-300 bg-white px-2.5 py-1 text-[11px] font-bold text-gray-800 shadow-sm transition hover:bg-gray-900 hover:text-yellow-400"
                                            >
                                                🚗 Despachar al Auto
                                            </button>
                                            <span v-else class="text-[11px] italic text-gray-400">Despachado</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 3: KARDEX DE BODEGA -->
                <div v-if="pestanaActiva === 'kardex'" class="space-y-4">
                    <div class="rounded-xl border border-gray-200 bg-white p-3.5 shadow-sm">
                        <input
                            v-model="busquedaKardex"
                            type="text"
                            placeholder="Filtrar Kardex por placa, herramienta, tipo de movimiento o usuario..."
                            class="w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500 sm:w-96"
                        />
                    </div>

                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-left text-xs">
                                <thead class="bg-gray-900 text-[11px] uppercase tracking-wider text-gray-200">
                                    <tr>
                                        <th class="px-4 py-3 font-bold">Fecha</th>
                                        <th class="px-4 py-3 font-bold">Placa</th>
                                        <th class="px-4 py-3 font-bold">Herramienta</th>
                                        <th class="px-4 py-3 font-bold">Movimiento</th>
                                        <th class="px-4 py-3 font-bold">Stock</th>
                                        <th class="px-4 py-3 font-bold">Responsable</th>
                                        <th class="px-4 py-3 font-bold">Motivo</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-if="kardexFiltrado.length === 0">
                                        <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                            Aún no existen movimientos registrados en el Kardex de Bodega.
                                        </td>
                                    </tr>
                                    <tr v-for="mov in kardexFiltrado" :key="mov.id" class="hover:bg-gray-50">
                                        <td class="whitespace-nowrap px-4 py-2.5 text-gray-600">{{ mov.fecha }}</td>
                                        <td class="whitespace-nowrap px-4 py-2.5">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400">
                                                {{ mov.id_vehiculo }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-2.5 font-bold text-gray-900">{{ mov.elemento_nombre }}</td>
                                        <td class="whitespace-nowrap px-4 py-2.5">
                                            <span
                                                class="inline-flex rounded-full border px-2 py-0.5 text-[11px] font-bold"
                                                :class="
                                                    mov.tipo_movimiento.includes('Ingreso')
                                                        ? 'border-emerald-300 bg-emerald-50 text-emerald-800'
                                                        : 'border-sky-300 bg-sky-50 text-sky-900'
                                                "
                                            >
                                                {{ mov.tipo_movimiento }}
                                            </span>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-2.5 font-mono text-[11px] text-gray-700">
                                            {{ mov.stock_anterior }} → <strong>{{ mov.stock_nuevo }}</strong>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-2.5 text-gray-700">{{ mov.usuario_nombre }}</td>
                                        <td class="px-4 py-2.5 text-gray-600">{{ mov.motivo }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL: CONFIRMAR RECEPCIÓN DE SOLICITUD -->
        <div
            v-if="solicitudActiva"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm"
            @click.self="cerrarModalRecepcion"
        >
            <div class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center justify-between bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                            {{ solicitudActiva.id_vehiculo }}
                        </span>
                        <h3 class="mt-1 text-base font-bold">
                            Confirmar Recepción Física en Bodega
                        </h3>
                    </div>
                    <button type="button" @click="cerrarModalRecepcion" class="text-gray-400 hover:text-white">✕</button>
                </div>

                <div class="flex-1 space-y-4 overflow-y-auto p-5">
                    <div
                        v-if="Object.keys(recibirForm.errors).length > 0"
                        class="rounded-lg border border-red-300 bg-red-50 p-3 text-xs text-red-800"
                    >
                        <ul class="list-inside list-disc">
                            <li v-for="(err, k) in recibirForm.errors" :key="k">{{ err }}</li>
                        </ul>
                    </div>

                    <div class="space-y-3">
                        <div
                            v-for="(item, idx) in recibirForm.items"
                            :key="idx"
                            class="rounded-xl border p-3 transition"
                            :class="item.recibido ? 'border-emerald-300 bg-emerald-50/40' : 'border-gray-200 bg-gray-50 opacity-70'"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-bold text-gray-900">
                                    <input
                                        v-model="item.recibido"
                                        type="checkbox"
                                        class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                                    />
                                    <span>{{ item.nombre }}</span>
                                    <span class="text-[11px] font-normal text-gray-500">({{ item.estado_reportado }})</span>
                                </label>
                                <span class="text-[11px] font-bold" :class="item.recibido ? 'text-emerald-700' : 'text-gray-500'">
                                    {{ item.recibido ? '✓ Recibido' : 'No recibido' }}
                                </span>
                            </div>

                            <div v-if="item.recibido" class="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Estado Físico</label>
                                    <select
                                        v-model="item.estado_fisico"
                                        class="mt-0.5 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                    >
                                        <option v-for="est in estadosFisicos" :key="est" :value="est">{{ est }}</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Ubicación / Estante</label>
                                    <input
                                        v-model="item.ubicacion_bodega"
                                        type="text"
                                        placeholder="Ej. Estante A-1"
                                        class="mt-0.5 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                    />
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Cantidad</label>
                                    <input
                                        v-model.number="item.cantidad"
                                        type="number"
                                        min="1"
                                        max="100"
                                        class="mt-0.5 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700">Observaciones de Bodega (opcional)</label>
                        <textarea
                            v-model="recibirForm.observaciones_bodega"
                            rows="2"
                            placeholder="Novedades al recibir las herramientas..."
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                </div>

                <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3">
                    <button
                        type="button"
                        @click="cerrarModalRecepcion"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        :disabled="recibirForm.processing"
                        @click="enviarRecepcion"
                        class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:opacity-50"
                    >
                        {{ recibirForm.processing ? 'Guardando...' : '✓ Confirmar Ingreso a Bodega y Kardex' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- MODAL: INGRESO MANUAL -->
        <div
            v-if="modalIngresoAbierto"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm"
            @click.self="cerrarModalIngreso"
        >
            <div class="w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center justify-between bg-gray-900 px-5 py-4 text-white">
                    <h3 class="text-base font-bold">＋ Ingreso Manual de Herramienta</h3>
                    <button type="button" @click="cerrarModalIngreso" class="text-gray-400 hover:text-white">✕</button>
                </div>
                <form @submit.prevent="enviarIngresoManual" class="space-y-3 p-5 text-xs">
                    <div>
                        <label class="block font-bold text-gray-700">Vehículo / Placa *</label>
                        <select
                            v-model="ingresoForm.id_vehiculo"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        >
                            <option value="" disabled>Selecciona una placa...</option>
                            <option v-for="v in vehiculosCatalogo" :key="v.id_vehiculo" :value="v.id_vehiculo">
                                {{ v.label }}
                            </option>
                        </select>
                        <p v-if="ingresoForm.errors.id_vehiculo" class="mt-1 text-red-600">{{ ingresoForm.errors.id_vehiculo }}</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-gray-700">Nombre de herramienta *</label>
                            <input
                                v-model="ingresoForm.nombre"
                                type="text"
                                required
                                placeholder="Ej. Gata, Extintor, Triángulos..."
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700">Estado Físico *</label>
                            <select
                                v-model="ingresoForm.estado_fisico"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option v-for="est in estadosFisicos" :key="est" :value="est">{{ est }}</option>
                            </select>
                        </div>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-gray-700">Cantidad *</label>
                            <input
                                v-model.number="ingresoForm.cantidad"
                                type="number"
                                min="1"
                                max="100"
                                required
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700">Ubicación</label>
                            <input
                                v-model="ingresoForm.ubicacion_bodega"
                                type="text"
                                placeholder="Estante B-2"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700">Código Interno</label>
                            <input
                                v-model="ingresoForm.codigo_interno"
                                type="text"
                                placeholder="BOD-001"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700">Observaciones</label>
                        <textarea
                            v-model="ingresoForm.observaciones"
                            rows="2"
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button
                            type="button"
                            @click="cerrarModalIngreso"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700 hover:bg-gray-100"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="ingresoForm.processing"
                            class="rounded-lg bg-gray-900 px-4 py-2 font-bold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                        >
                            {{ ingresoForm.processing ? 'Guardando...' : 'Registrar en Bodega' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL: DESPACHAR AL VEHÍCULO -->
        <div
            v-if="elementoADespachar"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm"
            @click.self="cerrarModalDespacho"
        >
            <div class="w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center justify-between bg-gray-900 px-5 py-4 text-white">
                    <h3 class="text-base font-bold">🚗 Despachar Herramienta al Vehículo</h3>
                    <button type="button" @click="cerrarModalDespacho" class="text-gray-400 hover:text-white">✕</button>
                </div>
                <form @submit.prevent="confirmarDespacho" class="space-y-3 p-5 text-xs">
                    <p class="text-gray-700">
                        Se registrará la salida de <strong>{{ elementoADespachar.nombre }}</strong> para devolverla al vehículo
                        <span class="rounded bg-gray-900 px-1.5 py-0.5 font-mono font-bold text-yellow-400">
                            {{ elementoADespachar.id_vehiculo }}
                        </span>.
                    </p>
                    <div>
                        <label class="block font-bold text-gray-700">Motivo del despacho (opcional)</label>
                        <input
                            v-model="despachoForm.motivo"
                            type="text"
                            placeholder="Ej. Entrega del vehículo al cliente / envío a patio"
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button
                            type="button"
                            @click="cerrarModalDespacho"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700 hover:bg-gray-100"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="despachoForm.processing"
                            class="rounded-lg bg-gray-900 px-4 py-2 font-bold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                        >
                            {{ despachoForm.processing ? 'Despachando...' : 'Confirmar Despacho' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Confirmar Recepción Física de Repuesto Comprado -->
        <div
            v-if="recepcionCompraActiva"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm"
            @click.self="cerrarModalConfirmarCompra"
        >
            <div class="w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center justify-between bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <h3 class="text-base font-bold">✓ Confirmar Recepción Física en Bodega</h3>
                        <p class="mt-0.5 text-xs text-yellow-400">
                            {{ recepcionCompraActiva.id_vehiculo }} · {{ recepcionCompraActiva.item_nombre }} (x{{ recepcionCompraActiva.cantidad }})
                        </p>
                    </div>
                    <button type="button" @click="cerrarModalConfirmarCompra" class="text-gray-400 hover:text-white">✕</button>
                </div>
                <form @submit.prevent="enviarConfirmacionCompra" class="space-y-3 p-5 text-xs">
                    <p class="text-gray-700">
                        Se registrará el ingreso físico del ítem comprado para el vehículo
                        <span class="rounded bg-gray-900 px-1.5 py-0.5 font-mono font-bold text-yellow-400">
                            {{ recepcionCompraActiva.id_vehiculo }}
                        </span>
                        en el inventario y Kardex de Bodega, y se notificará a Alistamiento.
                    </p>
                    <div>
                        <label class="block font-bold text-gray-700">Ubicación / Estante en Bodega (opcional)</label>
                        <input
                            v-model="confirmarCompraForm.ubicacion_bodega"
                            type="text"
                            maxlength="100"
                            placeholder="Ej. Estante B-04 / Gaveta 2"
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700">Observación de recepción (opcional)</label>
                        <textarea
                            v-model="confirmarCompraForm.observacion_bodega"
                            rows="2"
                            maxlength="1000"
                            placeholder="Ej. Caja sellada, verificado en físico..."
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button
                            type="button"
                            @click="cerrarModalConfirmarCompra"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700 hover:bg-gray-100"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="confirmarCompraForm.processing"
                            class="rounded-lg bg-emerald-700 px-4 py-2 font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ confirmarCompraForm.processing ? 'Confirmando...' : '✓ Confirmar Recepción Física' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
