<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import LectorFacturaIA from '@/Components/Contabilidad/LectorFacturaIA.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    vehiculos: {
        type: Array,
        default: () => [],
    },
    comprasCreditoPendientes: {
        type: Array,
        default: () => [],
    },
    totalCreditoPendientes: {
        type: Number,
        default: 0,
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

const page = usePage();
const resolverFiltroDesdeUrl = (url) => {
    const texto = String(url || '');
    const idx = texto.indexOf('?');
    const tab = idx === -1 ? '' : (new URLSearchParams(texto.slice(idx + 1)).get('tab') || '');
    if (tab === 'pendientes') return 'con_pendientes';
    if (tab === 'saldados') return 'saldados';
    return 'todos';
};

const resolverTabPrincipalDesdeUrl = (url) => {
    const texto = String(url || '');
    const idx = texto.indexOf('?');
    const tab = idx === -1 ? '' : (new URLSearchParams(texto.slice(idx + 1)).get('tab') || '');
    return tab === 'creditos' ? 'creditos_pendientes' : 'vehiculos';
};

const pestanaPrincipal = ref(resolverTabPrincipalDesdeUrl(page.url));
const busqueda = ref('');
const filtroGrupo = ref(resolverFiltroDesdeUrl(page.url));

watch(
    () => page.url,
    (nuevaUrl) => {
        pestanaPrincipal.value = resolverTabPrincipalDesdeUrl(nuevaUrl);
        const nuevoFiltro = resolverFiltroDesdeUrl(nuevaUrl);
        if (nuevoFiltro !== 'todos' || String(nuevaUrl || '').includes('tab=')) {
            filtroGrupo.value = nuevoFiltro;
        }
    },
);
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
            v.placa_mostrar || v.placa,
            v.vehiculo_mostrar,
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
    es_credito: false,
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
    saldarForm.es_credito = false;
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

// Modal para subir factura / comprobante faltante en compra a crédito
const solicitudCreditoActiva = ref(null);
const docsCreditoForm = useForm({
    archivo_factura: null,
    archivo_comprobante: null,
    numero_factura: '',
    monto_final: '',
    fecha_comprobante: '',
    nombre_pagador: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});

const abrirModalDocsCredito = (sol) => {
    solicitudCreditoActiva.value = sol;
    docsCreditoForm.reset();
    docsCreditoForm.clearErrors();
    docsCreditoForm.numero_factura = sol.numero_factura || '';
    docsCreditoForm.monto_final = sol.monto_final ?? '';
};

const cerrarModalDocsCredito = () => {
    if (docsCreditoForm.processing) return;
    solicitudCreditoActiva.value = null;
};

const enviarDocsCredito = () => {
    if (!solicitudCreditoActiva.value || docsCreditoForm.processing) return;
    docsCreditoForm.post(route('compras.subir-docs-credito', solicitudCreditoActiva.value.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            solicitudCreditoActiva.value = null;
            docsCreditoForm.reset();
        },
    });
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

const asignandoBodegaKey = ref(null);
const asignarDesdeBodega = (sol, match) => {
    const clave = `${sol.id}-${match.id}`;
    if (asignandoBodegaKey.value) return;
    if (!window.confirm(`¿Asignar «${match.descripcion}» (origen placa ${match.placa_origen}) desde el stock permanente de Bodega para ${sol.placa} sin generar una nueva compra?`)) {
        return;
    }
    asignandoBodegaKey.value = clave;
    router.post(
        route('compras.asignar-desde-bodega', sol.id),
        { item_bodega_id: match.id },
        {
            preserveScroll: true,
            onFinish: () => {
                asignandoBodegaKey.value = null;
            },
        },
    );
};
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
                <!-- Banner informativo ámbar de compras a crédito con documentos pendientes -->
                <div
                    v-if="totalCreditoPendientes > 0"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-950 shadow-xs"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-base">⚠️</span>
                        <p>
                            Tienes <strong>{{ totalCreditoPendientes }}</strong> compra(s) a crédito pendientes de factura y/o comprobante. Recuerda subir los documentos en la pestaña <strong>Créditos / Docs. Pendientes</strong>.
                        </p>
                    </div>
                    <button
                        v-if="pestanaPrincipal !== 'creditos_pendientes'"
                        type="button"
                        class="rounded-lg bg-amber-600 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-amber-700"
                        @click="pestanaPrincipal = 'creditos_pendientes'"
                    >
                        Ver pendientes ({{ totalCreditoPendientes }}) →
                    </button>
                </div>

                <!-- Pestañas principales del módulo de Compras -->
                <div class="flex flex-wrap items-center gap-2 border-b border-gray-200 pb-2">
                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="pestanaPrincipal === 'vehiculos' ? 'bg-gray-900 text-yellow-400 shadow-xs' : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                        @click="pestanaPrincipal = 'vehiculos'"
                    >
                        <span>🛒 Gestión por Vehículo</span>
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="pestanaPrincipal === 'creditos_pendientes' ? 'bg-amber-600 text-white shadow-xs' : 'border border-amber-300 bg-amber-50 text-amber-950 hover:bg-amber-100'"
                        @click="pestanaPrincipal = 'creditos_pendientes'"
                    >
                        <span>💳 Créditos / Docs. Pendientes</span>
                        <span
                            v-if="totalCreditoPendientes > 0"
                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full px-1.5 py-0.5 text-[10px] font-extrabold leading-none"
                            :class="pestanaPrincipal === 'creditos_pendientes' ? 'bg-white text-amber-700' : 'bg-red-600 text-white'"
                        >
                            {{ totalCreditoPendientes }}
                        </span>
                    </button>
                </div>

                <!-- PESTAÑA: CRÉDITOS / DOCS. PENDIENTES -->
                <div v-if="pestanaPrincipal === 'creditos_pendientes'" class="space-y-3">
                    <div
                        v-if="comprasCreditoPendientes.length === 0"
                        class="rounded-xl border border-dashed border-emerald-300 bg-emerald-50/40 px-6 py-12 text-center"
                    >
                        <p class="text-sm font-bold text-emerald-900">
                            ✓ Todas las compras a crédito están regularizadas con factura y comprobante.
                        </p>
                    </div>
                    <div
                        v-else
                        class="overflow-x-auto rounded-xl border border-amber-200 bg-white shadow-sm"
                    >
                        <table class="min-w-full divide-y divide-gray-200 text-left text-xs">
                            <thead class="bg-gray-900 text-[11px] uppercase tracking-wide text-gray-200">
                                <tr>
                                    <th class="px-4 py-3">Placa / Vehículo</th>
                                    <th class="px-4 py-3">Repuesto / Herramienta</th>
                                    <th class="px-4 py-3">Proveedor</th>
                                    <th class="px-4 py-3">Monto / Fecha</th>
                                    <th class="px-4 py-3">Documentos Faltantes</th>
                                    <th class="px-4 py-3 text-right">Acción</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="cred in comprasCreditoPendientes" :key="cred.id" class="hover:bg-amber-50/30">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400">
                                            {{ cred.placa_mostrar }}
                                        </span>
                                        <p class="mt-1 font-semibold text-gray-900">{{ cred.vehiculo_mostrar }}</p>
                                    </td>
                                    <td class="px-4 py-3">
                                        <p v-for="(it, idx) in cred.items_faltantes" :key="idx" class="font-bold text-gray-900">
                                            • {{ it.item }}
                                        </p>
                                        <span class="text-[10px] text-gray-500">Solicitud #{{ cred.id }}</span>
                                    </td>
                                    <td class="px-4 py-3 font-semibold text-gray-800">{{ cred.proveedor_nombre }}</td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <p class="font-mono font-bold text-gray-900">
                                            {{ cred.monto_final !== null ? formatoMoneda(cred.monto_final) : 'Por definir' }}
                                        </p>
                                        <p class="text-[10px] text-gray-500">{{ cred.fecha_saldado }}</p>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap gap-1">
                                            <span
                                                v-if="cred.falta_factura"
                                                class="rounded-full border border-red-300 bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-800"
                                            >
                                                ⚠ Falta Factura
                                            </span>
                                            <a
                                                v-else-if="cred.factura_url"
                                                :href="cred.factura_url"
                                                target="_blank"
                                                class="rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-800 hover:bg-emerald-100"
                                            >
                                                ✓ Factura OK
                                            </a>
                                            <span
                                                v-if="cred.falta_comprobante"
                                                class="rounded-full border border-amber-400 bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-950"
                                            >
                                                ⚠ Falta Comprobante
                                            </span>
                                            <a
                                                v-else-if="cred.comprobante_url"
                                                :href="cred.comprobante_url"
                                                target="_blank"
                                                class="rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-800 hover:bg-emerald-100"
                                            >
                                                ✓ Comprobante OK
                                            </a>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            class="rounded-lg bg-gray-900 px-3 py-1.5 text-[11px] font-bold text-yellow-400 shadow-xs hover:bg-gray-800"
                                            @click="abrirModalDocsCredito(cred)"
                                        >
                                            📤 Subir Factura / Comprobante
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- PESTAÑA: GESTIÓN POR VEHÍCULO -->
                <template v-else>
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
                                    {{ vehiculo.placa_mostrar || vehiculo.placa }}
                                </span>
                                <div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="text-sm font-extrabold text-gray-900">
                                            {{ vehiculo.vehiculo_mostrar || `${vehiculo.marca || ''} ${vehiculo.modelo || ''}`.trim() }}
                                            <span
                                                v-if="!vehiculo.vehiculo_mostrar && vehiculo.anio"
                                                class="font-semibold text-gray-500"
                                            >
                                                ({{ vehiculo.anio }})
                                            </span>
                                        </p>
                                        <span
                                            v-if="vehiculo.en_documentos_particular"
                                            class="inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-800"
                                        >
                                            📋 Ingreso Particular - En Documentos
                                        </span>
                                    </div>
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
                                class="flex flex-col gap-2.5 px-4 py-3.5"
                                :class="
                                    sol.desvinculado_logico
                                        ? 'bg-gray-50/80 opacity-85'
                                        : sol.estado === 'comprado' || sol.estado === 'asignado_bodega'
                                          ? 'bg-emerald-50/20'
                                          : 'bg-white'
                                "
                            >
                            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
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
                                                sol.desvinculado_logico
                                                    ? 'border-indigo-300 bg-indigo-100 text-indigo-800'
                                                    : sol.estado === 'asignado_bodega'
                                                      ? 'border-teal-300 bg-teal-100 text-teal-800'
                                                      : sol.estado === 'comprado'
                                                        ? 'border-emerald-300 bg-emerald-100 text-emerald-800'
                                                        : sol.estado === 'en_gestion'
                                                          ? 'border-blue-300 bg-blue-100 text-blue-800'
                                                          : 'border-red-300 bg-red-100 text-red-800'
                                            "
                                        >
                                            {{
                                                sol.desvinculado_logico
                                                    ? (sol.vehiculo_reasignado_id
                                                        ? `📦 Reasignado a ${sol.vehiculo_reasignado_id}`
                                                        : '📦 Liberado a Bodega (Venta)')
                                                    : sol.estado === 'asignado_bodega'
                                                      ? '📦 Asignado desde Bodega'
                                                      : sol.estado === 'comprado'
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
                                    <template v-if="sol.desvinculado_logico">
                                        <span class="inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[10px] font-bold text-indigo-800">
                                            {{
                                                sol.vehiculo_reasignado_id
                                                    ? `Reasignado a ${sol.vehiculo_reasignado_id}`
                                                    : 'En stock permanente de Bodega'
                                            }}
                                        </span>
                                    </template>
                                    <template v-else-if="sol.estado === 'asignado_bodega'">
                                        <span class="inline-flex items-center gap-1 rounded-full border border-teal-300 bg-teal-50 px-2.5 py-1 text-[10px] font-extrabold text-teal-900">
                                            📦 Asignado desde Bodega (Sin compra)
                                        </span>
                                    </template>
                                    <template v-else-if="sol.estado !== 'comprado'">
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
                                        <span
                                            v-if="sol.es_credito && sol.docs_credito_pendientes"
                                            class="inline-flex items-center gap-1 rounded-full border border-amber-400 bg-amber-100 px-2.5 py-1 text-[10px] font-extrabold text-amber-950"
                                        >
                                            💳 Crédito · Docs pendientes
                                        </span>
                                        <button
                                            v-if="sol.es_credito && sol.docs_credito_pendientes"
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded-lg bg-gray-900 px-2.5 py-1.5 text-[11px] font-bold text-yellow-400 hover:bg-gray-800"
                                            @click="abrirModalDocsCredito({ ...sol, placa_mostrar: vehiculo.placa_mostrar || vehiculo.placa, vehiculo_mostrar: vehiculo.vehiculo_mostrar })"
                                        >
                                            📤 Subir docs
                                        </button>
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

                            <!-- Alerta de coincidencia en stock permanente de Bodega -->
                            <div
                                v-if="sol.coincidencias_bodega && sol.coincidencias_bodega.length > 0"
                                class="rounded-lg border-2 border-emerald-400 bg-emerald-50/90 p-3 shadow-xs"
                            >
                                <p class="text-xs font-extrabold text-emerald-950">
                                    📦 Stock disponible en Bodega — No es necesario comprar
                                </p>
                                <div class="mt-2 space-y-1.5">
                                    <div
                                        v-for="match in sol.coincidencias_bodega"
                                        :key="match.id"
                                        class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-200 bg-white px-3 py-2 text-[11px]"
                                    >
                                        <div class="space-y-0.5 text-gray-800">
                                            <p class="font-bold text-gray-900">
                                                {{ match.descripcion }}
                                                <span class="font-normal text-gray-500">(#{{ match.id }})</span>
                                            </p>
                                            <p class="text-gray-600">
                                                Modelo: <strong class="text-gray-800">{{ match.modelo_referencia }}</strong>
                                                · Origen: <strong class="font-mono text-gray-900">{{ match.placa_origen }}</strong>
                                                <span v-if="match.fecha_liberacion"> · Liberado: {{ match.fecha_liberacion }}</span>
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            :disabled="asignandoBodegaKey !== null"
                                            class="inline-flex items-center gap-1 rounded-lg bg-emerald-700 px-3 py-1.5 text-[11px] font-extrabold text-white shadow-xs transition hover:bg-emerald-800 disabled:opacity-50"
                                            @click="asignarDesdeBodega(sol, match)"
                                        >
                                            {{ asignandoBodegaKey === `${sol.id}-${match.id}` ? 'Asignando...' : '✓ Asignar desde Bodega (Sin comprar)' }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                            </div>
                        </div>
                    </div>
                </div>
                </template>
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

                    <label class="flex cursor-pointer items-center gap-2.5 rounded-lg border border-amber-300 bg-amber-50/70 px-3 py-2.5 text-xs font-bold text-amber-950">
                        <input
                            v-model="saldarForm.es_credito"
                            type="checkbox"
                            class="rounded border-amber-400 text-amber-600 focus:ring-amber-500"
                        />
                        <span>Esta compra es a crédito con el proveedor</span>
                    </label>
                    <p
                        v-if="saldarForm.es_credito"
                        class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-900"
                    >
                        ℹ️ La compra se confirmará ahora, pero quedará en la pestaña <strong>Créditos / Docs. Pendientes</strong> hasta que adjuntes la factura y el comprobante.
                    </p>

                    <!-- Lector Inteligente OCR de Factura Electrónica (reutilizable) -->
                    <LectorFacturaIA
                        :form="saldarForm"
                        modulo="compras"
                        campo-total="monto_final"
                    />

                    <!-- Lector Inteligente OCR de Comprobante (reutilizable) -->
                    <LectorComprobanteForm
                        :form="saldarForm"
                        modulo="compras"
                        campo-monto="monto_final"
                        campo-archivo="archivo_comprobante"
                        :requerido="!saldarForm.es_credito"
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

        <!-- MODAL PARA SUBIR FACTURA / COMPROBANTE FALTANTE EN COMPRA A CRÉDITO -->
        <div
            v-if="solicitudCreditoActiva"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/65 p-4 backdrop-blur-xs"
            @click.self="cerrarModalDocsCredito"
        >
            <div class="flex max-h-[92vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-start justify-between border-b-4 border-amber-500 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                                {{ solicitudCreditoActiva.placa_mostrar }}
                            </span>
                            <span class="text-xs text-gray-300">Solicitud #{{ solicitudCreditoActiva.id }}</span>
                        </div>
                        <h3 class="mt-1 text-base font-extrabold">
                            📤 Regularizar Compra a Crédito
                        </h3>
                        <p class="mt-0.5 text-[11px] text-gray-300">
                            Proveedor: {{ solicitudCreditoActiva.proveedor_nombre }}
                        </p>
                    </div>
                    <button type="button" class="text-gray-400 hover:text-white" @click="cerrarModalDocsCredito">✕</button>
                </div>

                <form class="flex-1 space-y-3.5 overflow-y-auto p-5 text-xs" @submit.prevent="enviarDocsCredito">
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-if="solicitudCreditoActiva.falta_factura"
                            class="rounded-full border border-red-300 bg-red-50 px-2.5 py-0.5 text-[11px] font-bold text-red-800"
                        >
                            ⚠ Falta Factura
                        </span>
                        <span
                            v-else
                            class="rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                        >
                            ✓ Factura ya cargada
                        </span>
                        <span
                            v-if="solicitudCreditoActiva.falta_comprobante"
                            class="rounded-full border border-amber-400 bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-950"
                        >
                            ⚠ Falta Comprobante
                        </span>
                        <span
                            v-else
                            class="rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                        >
                            ✓ Comprobante ya cargado
                        </span>
                    </div>

                    <div
                        v-if="Object.keys(docsCreditoForm.errors).length > 0"
                        class="rounded-lg border border-red-300 bg-red-50 p-3 text-red-800"
                    >
                        <ul class="list-inside list-disc">
                            <li v-for="(err, k) in docsCreditoForm.errors" :key="k">{{ err }}</li>
                        </ul>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="block font-bold text-gray-700">Número de Factura</label>
                            <input
                                v-model="docsCreditoForm.numero_factura"
                                type="text"
                                maxlength="80"
                                placeholder="Ej. 001-002-000123456"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700">Monto final ($)</label>
                            <input
                                v-model="docsCreditoForm.monto_final"
                                type="number"
                                step="0.01"
                                min="0.01"
                                placeholder="Ej. 45.00"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-gray-700">
                            📄 {{ solicitudCreditoActiva.falta_factura ? 'Subir Factura (PDF o imagen)' : 'Reemplazar Factura (opcional)' }}
                        </label>
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            class="mt-1 block w-full text-xs text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 file:py-1.5 file:text-xs file:font-bold file:text-yellow-400 hover:file:bg-gray-800"
                            @change="docsCreditoForm.archivo_factura = $event.target.files?.[0] || null"
                        />
                    </div>

                    <LectorComprobanteForm
                        :form="docsCreditoForm"
                        modulo="compras"
                        campo-monto="monto_final"
                        campo-archivo="archivo_comprobante"
                        :requerido="false"
                    />

                    <div class="flex justify-end gap-2 border-t border-gray-200 pt-3">
                        <button
                            type="button"
                            :disabled="docsCreditoForm.processing"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700 hover:bg-gray-100"
                            @click="cerrarModalDocsCredito"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="docsCreditoForm.processing || (!docsCreditoForm.archivo_factura && !docsCreditoForm.archivo_comprobante)"
                            class="rounded-lg bg-emerald-700 px-4 py-2 font-extrabold text-white shadow-sm hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ docsCreditoForm.processing ? 'Subiendo...' : '✓ Guardar Documentos' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
