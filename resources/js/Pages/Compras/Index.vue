<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    vehiculos: {
        type: Array,
        default: () => [],
    },
    proveedores: {
        type: Array,
        default: () => [],
    },
    proveedoresAlistamiento: {
        type: Array,
        default: () => [],
    },
    resumen: {
        type: Object,
        default: () => ({
            total_vehiculos: 0,
            vehiculos_con_pendientes: 0,
            pendientes: 0,
            saldados: 0,
            monto_total_comprado: 0,
        }),
    },
    success: {
        type: String,
        default: null,
    },
});

const busqueda = ref('');
const filtroGrupo = ref('todos');
const placasAbiertas = ref({});
const actualizandoEstadoId = ref(null);

const toggleVehiculo = (placa) => {
    placasAbiertas.value[placa] = !placasAbiertas.value[placa];
};

const estaAbierto = (placa) => Boolean(placasAbiertas.value[placa]);

const vehiculosFiltrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.vehiculos.filter((v) => {
        if (filtroGrupo.value === 'con_pendientes' && v.total_pendientes <= 0) {
            return false;
        }
        if (filtroGrupo.value === 'saldados' && v.total_pendientes > 0) {
            return false;
        }
        if (!q) {
            return true;
        }

        const solicitudesTexto = (v.solicitudes || [])
            .map((s) => {
                const items = (s.items_faltantes || [])
                    .map((it) => `${it.item} ${it.detalle} ${it.motivo}`)
                    .join(' ');
                return `${s.categoria_item || ''} ${s.origen || ''} ${s.proveedor_nombre || ''} ${s.numero_factura || ''} ${items}`;
            })
            .join(' ');

        const texto = [
            v.placa,
            v.marca,
            v.modelo,
            v.anio,
            v.color,
            v.estado_vehiculo,
            solicitudesTexto,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const marcarEnGestion = (solicitud) => {
    if (actualizandoEstadoId.value === solicitud.id || solicitud.estado === 'en_gestion') {
        return;
    }
    actualizandoEstadoId.value = solicitud.id;
    router.patch(
        route('compras.estado.update', solicitud.id),
        { estado: 'en_gestion' },
        {
            preserveScroll: true,
            onFinish: () => {
                actualizandoEstadoId.value = null;
            },
        },
    );
};

// Modal de Saldado Individual
const solicitudASaldar = ref(null);
const vehiculoDeSolicitud = ref(null);
const proveedorSelector = ref('');

const saldarForm = useForm({
    proveedor_id: '',
    proveedor_alistamiento_id: '',
    monto_final: '',
    numero_factura: '',
    archivo_factura: null,
    archivo_comprobante: null,
    fecha_comprobante: '',
    nombre_pagador: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    observaciones: '',
});

const abrirModalSaldar = (vehiculo, solicitud) => {
    vehiculoDeSolicitud.value = vehiculo;
    solicitudASaldar.value = solicitud;
    saldarForm.reset();
    saldarForm.clearErrors();
    if (solicitud.proveedor_alistamiento_id) {
        proveedorSelector.value = `alist:${solicitud.proveedor_alistamiento_id}`;
    } else if (solicitud.proveedor_id) {
        proveedorSelector.value = `gen:${solicitud.proveedor_id}`;
    } else {
        proveedorSelector.value = '';
    }
    saldarForm.proveedor_id = solicitud.proveedor_id ?? '';
    saldarForm.proveedor_alistamiento_id = solicitud.proveedor_alistamiento_id ?? '';
    saldarForm.monto_final = solicitud.monto_estimado ?? '';
    saldarForm.numero_factura = '';
    saldarForm.observaciones = '';
};

const cerrarModalSaldar = () => {
    if (saldarForm.processing) return;
    solicitudASaldar.value = null;
    vehiculoDeSolicitud.value = null;
};

const enviarSaldado = () => {
    if (!solicitudASaldar.value || saldarForm.processing) return;

    const sel = String(proveedorSelector.value || '');
    if (sel.startsWith('alist:')) {
        saldarForm.proveedor_alistamiento_id = Number(sel.replace('alist:', ''));
        saldarForm.proveedor_id = '';
    } else if (sel.startsWith('gen:')) {
        saldarForm.proveedor_id = Number(sel.replace('gen:', ''));
        saldarForm.proveedor_alistamiento_id = '';
    } else {
        saldarForm.proveedor_id = '';
        saldarForm.proveedor_alistamiento_id = '';
    }

    saldarForm.post(route('compras.saldar', solicitudASaldar.value.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            solicitudASaldar.value = null;
            vehiculoDeSolicitud.value = null;
            proveedorSelector.value = '';
            saldarForm.reset();
        },
    });
};

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
</script>

<template>
    <Head title="Compras — Gestión Agrupada por Vehículo" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        🛒 Módulo de Compras (Agrupado por Vehículo)
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Requerimientos de Alistamiento y Conductor agrupados por placa con liquidación documental (Factura + Comprobante privado).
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
                    {{ resumen.pendientes }} requerimiento(s) pendiente(s) en {{ resumen.vehiculos_con_pendientes }} vehículo(s)
                </span>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <!-- Flash -->
                <div
                    v-if="success"
                    role="status"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 shadow-sm"
                >
                    ✅ {{ success }}
                </div>

                <!-- KPIs -->
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div class="rounded-xl border border-red-200 bg-red-50/40 p-4 shadow-sm">
                        <span class="text-[11px] font-bold uppercase tracking-wide text-red-700">
                            ⚠️ Vehículos con Pendientes
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-red-900">
                            {{ resumen.vehiculos_con_pendientes }}
                        </p>
                    </div>
                    <div class="rounded-xl border border-amber-200 bg-amber-50/40 p-4 shadow-sm">
                        <span class="text-[11px] font-bold uppercase tracking-wide text-amber-800">
                            🛒 Ítems por Comprar
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-amber-950">
                            {{ resumen.pendientes }}
                        </p>
                    </div>
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/40 p-4 shadow-sm">
                        <span class="text-[11px] font-bold uppercase tracking-wide text-emerald-700">
                            ✓ Ítems Saldados
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-emerald-900">
                            {{ resumen.saldados }}
                        </p>
                    </div>
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                        <span class="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            💲 Total Saldado
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-gray-900">
                            {{ formatoMoneda(resumen.monto_total_comprado) }}
                        </p>
                    </div>
                </div>

                <!-- Buscador y filtros -->
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                    <input
                        v-model="busqueda"
                        type="text"
                        placeholder="Buscar por placa, marca, modelo, repuesto, proveedor o factura..."
                        class="flex-1 rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    />
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="op in [
                                { v: 'todos', label: 'Todos los vehículos' },
                                { v: 'con_pendientes', label: '⚠️ Con pendientes' },
                                { v: 'saldados', label: '✓ 100% Saldados' },
                            ]"
                            :key="op.v"
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-bold transition"
                            :class="
                                filtroGrupo === op.v
                                    ? 'bg-gray-900 text-yellow-400 shadow-xs'
                                    : 'border border-gray-200 bg-gray-50 text-gray-700 hover:bg-gray-100'
                            "
                            @click="filtroGrupo = op.v"
                        >
                            {{ op.label }}
                        </button>
                    </div>
                </div>

                <!-- Estado vacío -->
                <div
                    v-if="vehiculosFiltrados.length === 0"
                    class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center"
                >
                    <p class="text-sm font-bold text-gray-700">
                        No hay vehículos con requerimientos de compra en este filtro.
                    </p>
                </div>

                <!-- TARJETAS AGRUPADAS POR VEHÍCULO (ACORDEÓN DESPLEGABLE) -->
                <div v-else class="space-y-3">
                    <div
                        v-for="vehiculo in vehiculosFiltrados"
                        :key="vehiculo.placa"
                        class="overflow-hidden rounded-xl border bg-white shadow-sm transition"
                        :class="vehiculo.total_pendientes > 0 ? 'border-l-4 border-amber-400 border-l-red-500' : 'border-emerald-200'"
                    >
                        <!-- Cabecera clickeable de la tarjeta del vehículo -->
                        <button
                            type="button"
                            class="flex w-full flex-wrap items-center justify-between gap-3 px-4 py-3.5 text-left transition hover:bg-gray-50/80"
                            @click="toggleVehiculo(vehiculo.placa)"
                        >
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="rounded bg-gray-900 px-2.5 py-1 font-mono text-xs font-extrabold tracking-wider text-yellow-400">
                                    {{ vehiculo.placa }}
                                </span>
                                <div>
                                    <p class="text-sm font-extrabold text-gray-900">
                                        {{ vehiculo.marca }} {{ vehiculo.modelo }}
                                        <span v-if="vehiculo.anio" class="font-semibold text-gray-500">({{ vehiculo.anio }})</span>
                                    </p>
                                    <p class="text-[11px] text-gray-500">
                                        <span v-if="vehiculo.color">{{ vehiculo.color }} · </span>
                                        Estado: <strong class="text-gray-700">{{ vehiculo.estado_vehiculo }}</strong>
                                        <span v-if="vehiculo.monto_total_comprado > 0">
                                            · Comprado: <strong class="text-emerald-700">{{ formatoMoneda(vehiculo.monto_total_comprado) }}</strong>
                                        </span>
                                    </p>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    v-if="vehiculo.total_pendientes > 0"
                                    class="inline-flex items-center rounded-full border border-red-300 bg-red-50 px-3 py-1 text-xs font-extrabold text-red-800"
                                >
                                    ⚠️ {{ vehiculo.total_pendientes }} requerimiento(s) de compra pendiente(s)
                                </span>
                                <span
                                    v-else
                                    class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-3 py-1 text-xs font-extrabold text-emerald-800"
                                >
                                    ✓ Todos los requerimientos saldados
                                </span>

                                <span
                                    v-if="vehiculo.total_saldados > 0 && vehiculo.total_pendientes > 0"
                                    class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                                >
                                    {{ vehiculo.total_saldados }} saldado(s)
                                </span>

                                <span class="ml-1 inline-flex h-7 w-7 items-center justify-center rounded-full bg-gray-100 text-xs font-bold text-gray-600">
                                    {{ estaAbierto(vehiculo.placa) ? '▲' : '▼' }}
                                </span>
                            </div>
                        </button>

                        <!-- Panel desplegable con todas las solicitudes/ítems del vehículo -->
                        <div
                            v-show="estaAbierto(vehiculo.placa)"
                            class="divide-y divide-gray-100 border-t border-gray-200 bg-gray-50/50"
                        >
                            <div
                                v-for="sol in vehiculo.solicitudes"
                                :key="sol.id"
                                class="flex flex-col justify-between gap-3 px-4 py-3.5 sm:flex-row sm:items-center"
                                :class="sol.estado === 'comprado' ? 'bg-emerald-50/20' : 'bg-white'"
                            >
                                <!-- Detalle de la solicitud -->
                                <div class="min-w-0 flex-1 space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="font-mono text-[10px] font-bold text-gray-400">#{{ sol.id }}</span>
                                        <span
                                            class="rounded-full border px-2 py-0.5 text-[10px] font-bold"
                                            :class="
                                                sol.origen === 'Alistamiento - Etapa 1'
                                                    ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                                                    : 'border-gray-300 bg-gray-100 text-gray-700'
                                            "
                                        >
                                            {{ sol.origen }}
                                        </span>
                                        <span
                                            v-if="sol.categoria_item"
                                            class="rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-900"
                                        >
                                            {{ sol.categoria_item }}
                                        </span>
                                        <span
                                            v-if="sol.cantidad_placas"
                                            class="rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 text-[10px] font-bold text-sky-900"
                                        >
                                            🪪 {{ sol.cantidad_placas }} {{ sol.cantidad_placas === 1 ? 'placa' : 'placas' }}
                                            <template v-if="sol.tipo_trabajo_placa_etiqueta"> · {{ sol.tipo_trabajo_placa_etiqueta }}</template>
                                        </span>
                                        <span
                                            v-if="sol.piezas_esponja > 0"
                                            class="rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 text-[10px] font-bold text-sky-900"
                                        >
                                            🧽 {{ sol.cantidad_piezas || 0 }} tapicería · {{ sol.piezas_esponja }} esponja
                                        </span>
                                        <span
                                            class="rounded-full border px-2 py-0.5 text-[10px] font-bold"
                                            :class="
                                                sol.estado === 'comprado'
                                                    ? 'border-emerald-300 bg-emerald-100 text-emerald-800'
                                                    : sol.estado === 'en_gestion'
                                                      ? 'border-blue-300 bg-blue-100 text-blue-800'
                                                      : 'border-red-300 bg-red-100 text-red-800'
                                            "
                                        >
                                            {{
                                                sol.estado === 'comprado'
                                                    ? '✓ Saldado / Comprado'
                                                    : sol.estado === 'en_gestion'
                                                      ? '🛒 En gestión'
                                                      : '⚠️ Pendiente'
                                            }}
                                        </span>
                                    </div>

                                    <!-- Ítems reportados -->
                                    <ul class="space-y-1">
                                        <li v-for="(item, idx) in sol.items_faltantes" :key="idx" class="text-xs">
                                            <span class="font-bold text-gray-900">{{ item.item }}</span>
                                            <span v-if="item.motivo" class="ml-1.5 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-semibold text-gray-700">
                                                {{ item.motivo }}
                                            </span>
                                            <p v-if="item.detalle" class="text-[11px] text-gray-600">
                                                {{ item.detalle }}
                                            </p>
                                        </li>
                                    </ul>

                                    <!-- Metadata de proveedor / montos / factura -->
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-gray-500">
                                        <span>Reportó: <strong class="text-gray-700">{{ sol.solicitante_nombre }}</strong> ({{ sol.fecha_reporte }})</span>
                                        <span>
                                            Proveedor:
                                            <strong :class="sol.proveedor_nombre ? 'text-gray-900' : 'text-amber-700'">
                                                {{ sol.proveedor_nombre || 'Por definir' }}
                                            </strong>
                                        </span>
                                        <span v-if="sol.modalidad_cobro" class="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-800">
                                            {{
                                                sol.modalidad_cobro === 'por_pieza'
                                                    ? (sol.piezas_esponja > 0
                                                        ? `Por pieza (${sol.cantidad_piezas || 0} tap. + ${sol.piezas_esponja} esp.)`
                                                        : `Por pieza (${sol.cantidad_piezas || 1})`)
                                                    : 'Por orden'
                                            }}
                                        </span>
                                        <span v-if="sol.monto_estimado !== null && sol.estado !== 'comprado'" class="font-semibold text-indigo-700">
                                            Tarifario sugerido: {{ formatoMoneda(sol.monto_estimado) }}
                                        </span>
                                        <span v-if="sol.estado === 'comprado'" class="font-extrabold text-emerald-800">
                                            Pagado: {{ formatoMoneda(sol.monto_final) }}
                                            <span v-if="sol.numero_factura" class="font-normal text-gray-600"> · Fact. {{ sol.numero_factura }}</span>
                                        </span>
                                        <span v-if="sol.fecha_saldado" class="text-emerald-700">
                                            Saldado por {{ sol.saldado_por_nombre }} ({{ sol.fecha_saldado }})
                                        </span>
                                    </div>
                                </div>

                                <!-- Acciones por requerimiento -->
                                <div class="flex shrink-0 flex-wrap items-center gap-2">
                                    <template v-if="sol.estado !== 'comprado'">
                                        <button
                                            v-if="sol.estado === 'pendiente'"
                                            type="button"
                                            :disabled="actualizandoEstadoId === sol.id"
                                            class="rounded-lg border border-blue-300 bg-blue-50 px-2.5 py-1.5 text-[11px] font-bold text-blue-800 hover:bg-blue-100 disabled:opacity-50"
                                            @click="marcarEnGestion(sol)"
                                        >
                                            🛒 En gestión
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-lg bg-gray-900 px-3.5 py-1.5 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                                            @click="abrirModalSaldar(vehiculo, sol)"
                                        >
                                            💳 Saldar / Registrar Compra
                                        </button>
                                    </template>
                                    <template v-else>
                                        <a
                                            v-if="sol.factura_url"
                                            :href="sol.factura_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="inline-flex items-center gap-1 rounded-lg border border-indigo-300 bg-indigo-50 px-2.5 py-1.5 text-[11px] font-bold text-indigo-900 hover:bg-indigo-100"
                                        >
                                            📄 Ver Factura
                                        </a>
                                        <a
                                            v-if="sol.comprobante_url"
                                            :href="sol.comprobante_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 text-[11px] font-bold text-emerald-900 hover:bg-emerald-100"
                                        >
                                            🧾 Ver Comprobante
                                        </a>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL DE SALDADO DE COMPRA (FACTURA + COMPROBANTE OBLIGATORIOS) -->
        <div
            v-if="solicitudASaldar"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/65 p-4 backdrop-blur-xs"
            @click.self="cerrarModalSaldar"
        >
            <div class="flex max-h-[92vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-start justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                                {{ vehiculoDeSolicitud?.placa }}
                            </span>
                            <span class="text-xs text-gray-300">Solicitud #{{ solicitudASaldar.id }}</span>
                        </div>
                        <h3 class="mt-1 text-base font-extrabold">
                            💳 Saldar / Registrar Compra
                        </h3>
                    </div>
                    <button type="button" class="text-gray-400 hover:text-white" @click="cerrarModalSaldar">✕</button>
                </div>

                <form class="flex-1 space-y-3.5 overflow-y-auto p-5 text-xs" @submit.prevent="enviarSaldado">
                    <div class="rounded-lg border border-amber-200 bg-amber-50/70 p-3">
                        <p class="text-[10px] font-bold uppercase text-amber-800">Requerimiento a liquidar</p>
                        <p v-for="(it, idx) in solicitudASaldar.items_faltantes" :key="idx" class="mt-0.5 font-bold text-gray-900">
                            • {{ it.item }} <span v-if="it.detalle" class="font-normal text-gray-700">— {{ it.detalle }}</span>
                        </p>
                        <div
                            v-if="solicitudASaldar.cantidad_placas || solicitudASaldar.piezas_esponja > 0 || solicitudASaldar.monto_estimado !== null"
                            class="mt-1.5 flex flex-wrap items-center gap-2 text-[11px]"
                        >
                            <span
                                v-if="solicitudASaldar.cantidad_placas"
                                class="rounded bg-sky-100 px-2 py-0.5 font-bold text-sky-900"
                            >
                                🪪 {{ solicitudASaldar.cantidad_placas }} {{ solicitudASaldar.cantidad_placas === 1 ? 'placa' : 'placas' }}
                                <template v-if="solicitudASaldar.tipo_trabajo_placa_etiqueta"> · {{ solicitudASaldar.tipo_trabajo_placa_etiqueta }}</template>
                            </span>
                            <span
                                v-if="solicitudASaldar.piezas_esponja > 0"
                                class="rounded bg-sky-100 px-2 py-0.5 font-bold text-sky-900"
                            >
                                🧽 {{ solicitudASaldar.cantidad_piezas || 0 }} tapicería · {{ solicitudASaldar.piezas_esponja }} esponja
                            </span>
                            <span
                                v-if="solicitudASaldar.monto_estimado !== null"
                                class="rounded bg-indigo-100 px-2 py-0.5 font-bold text-indigo-900"
                            >
                                💡 Monto sugerido: {{ formatoMoneda(solicitudASaldar.monto_estimado) }}
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="Object.keys(saldarForm.errors).length > 0"
                        class="rounded-lg border border-red-300 bg-red-50 p-3 text-red-800"
                    >
                        <ul class="list-inside list-disc">
                            <li v-for="(err, k) in saldarForm.errors" :key="k">{{ err }}</li>
                        </ul>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="block font-bold text-gray-700">Proveedor *</label>
                            <select
                                v-model="proveedorSelector"
                                required
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="" disabled>Selecciona un proveedor...</option>
                                <optgroup v-if="proveedoresAlistamiento.length" label="Talleres / Proveedores de Alistamiento (Catálogos)">
                                    <option
                                        v-for="pa in proveedoresAlistamiento"
                                        :key="`alist-${pa.id}`"
                                        :value="`alist:${pa.id}`"
                                    >
                                        {{ pa.nombre }} · {{ pa.rubro_etiqueta }} ({{ pa.modalidad_cobro === 'por_pieza' ? 'Por pieza' : 'Por orden' }})
                                    </option>
                                </optgroup>
                                <optgroup label="Proveedores Generales">
                                    <option v-for="p in proveedores" :key="`gen-${p.id_proveedor}`" :value="`gen:${p.id_proveedor}`">
                                        {{ p.nombre }}<span v-if="p.tipo"> ({{ p.tipo }})</span>
                                    </option>
                                </optgroup>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700">Número de Factura</label>
                            <input
                                v-model="saldarForm.numero_factura"
                                type="text"
                                maxlength="80"
                                placeholder="Ej. 001-002-000123456"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-gray-700">📄 Archivo de Factura (PDF o imagen) *</label>
                        <input
                            type="file"
                            required
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            class="mt-1 block w-full text-xs text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 file:py-1.5 file:text-xs file:font-bold file:text-yellow-400 hover:file:bg-gray-800"
                            @change="saldarForm.archivo_factura = $event.target.files?.[0] || null"
                        />
                    </div>

                    <!-- Lector Inteligente OCR de Comprobante (reutilizable) -->
                    <LectorComprobanteForm
                        :form="saldarForm"
                        modulo="compras"
                        campo-monto="monto_final"
                        campo-archivo="archivo_comprobante"
                    />

                    <div>
                        <label class="block font-bold text-gray-700">Observaciones (opcional)</label>
                        <textarea
                            v-model="saldarForm.observaciones"
                            rows="2"
                            maxlength="2000"
                            placeholder="Notas de garantía, entrega o detalles del pago..."
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-200 pt-3">
                        <button
                            type="button"
                            :disabled="saldarForm.processing"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700 hover:bg-gray-100"
                            @click="cerrarModalSaldar"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="saldarForm.processing"
                            class="rounded-lg bg-emerald-700 px-4 py-2 font-extrabold text-white shadow-sm hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ saldarForm.processing ? 'Guardando...' : '✓ Confirmar Compra y Sumar al Costo' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
