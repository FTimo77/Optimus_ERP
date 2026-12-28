<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import LectorFacturaIA from '@/Components/Contabilidad/LectorFacturaIA.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    ordenes: {
        type: Array,
        default: () => [],
    },
    lotes: {
        type: Array,
        default: () => [],
    },
    alertasLotes: {
        type: Object,
        default: () => ({
            lotes_pendientes: 0,
            monto_adeudado: 0,
            cuotas_pendientes: 0,
            cuotas_vencidas: 0,
            cuotas_proximas: 0,
        }),
    },
    deudas_particulares_pendientes: {
        type: Array,
        default: () => [],
    },
    total_deudas_particulares: {
        type: Number,
        default: 0,
    },
    monto_total_deudas_particulares: {
        type: Number,
        default: 0,
    },
    filtros: {
        type: Object,
        default: () => ({ estado: '', proveedor_id: null, buscar: '' }),
    },
    estados: {
        type: Array,
        default: () => ['pendiente', 'pagado', 'anulado'],
    },
    proveedores: {
        type: Array,
        default: () => [],
    },
    resumen: {
        type: Object,
        default: () => ({
            total: 0,
            pendientes: 0,
            pagados: 0,
            anulados: 0,
            monto_pendiente: 0,
            monto_pagado: 0,
            total_subtotal: 0,
            total_iva: 0,
            total_retenciones: 0,
            total_general_pagar: 0,
            impuestos_sri_total: 0,
            impuestos_sri_pendientes: 0,
            impuestos_sri_iva_pendiente: 0,
            impuestos_sri_retencion_pendiente: 0,
            impuestos_sri_monto_pendiente: 0,
        }),
    },
    success: {
        type: String,
        default: null,
    },
    warning: {
        type: String,
        default: null,
    },
});

const tabInicial = () => {
    if (typeof window !== 'undefined') {
        const params = new URLSearchParams(window.location.search);
        if (params.get('tab') === 'lotes') return 'lotes';
        if (params.get('tab') === 'particulares') return 'particulares';
        if (params.get('tab') === 'impuestos_sri') return 'impuestos_sri';
    }
    if (props.ordenes.length === 0 && props.lotes.length > 0) return 'lotes';
    if (props.ordenes.length === 0 && props.deudas_particulares_pendientes.length > 0) return 'particulares';
    return 'ordenes';
};
const pestanaActiva = ref(tabInicial());

const ordenesOperativas = computed(() =>
    (props.ordenes || []).filter((o) => o.categoria_pago !== 'impuestos_sri'),
);

const ordenesImpuestosSri = computed(() =>
    (props.ordenes || []).filter((o) => o.categoria_pago === 'impuestos_sri'),
);
const busquedaLote = ref('');
const filtroEstadoLote = ref('');
const busquedaParticular = ref('');
const filtroModalidadParticular = ref('');

const deudasParticularesFiltradas = computed(() => {
    const termino = busquedaParticular.value.trim().toLowerCase();
    return (props.deudas_particulares_pendientes || []).filter((item) => {
        if (filtroModalidadParticular.value && item.forma_pago !== filtroModalidadParticular.value) {
            return false;
        }
        if (!termino) return true;
        return (
            String(item.placa || '').toLowerCase().includes(termino)
            || String(item.modelo || '').toLowerCase().includes(termino)
            || String(item.beneficiario || '').toLowerCase().includes(termino)
        );
    });
});

const lotesFiltrados = computed(() => {
    const termino = busquedaLote.value.trim().toLowerCase();
    return (props.lotes || []).filter((l) => {
        if (filtroEstadoLote.value && l.estado !== filtroEstadoLote.value) return false;
        if (!termino) return true;
        return (
            String(l.numero_lote || '').toLowerCase().includes(termino)
            || String(l.proveedor_nombre || '').toLowerCase().includes(termino)
        );
    });
});

const etiquetaEstadoLote = (estado) =>
    ({
        pendiente: 'Pendiente',
        parcialmente_pagado: 'Parcialmente pagado',
        pagado: 'Pagado',
    })[estado] || estado;

const claseEstadoLote = (lote) => {
    if (lote.tiene_vencidos) return 'border-red-300 bg-red-50 text-red-800';
    if (lote.estado === 'pagado') return 'border-emerald-300 bg-emerald-50 text-emerald-800';
    if (lote.estado === 'parcialmente_pagado') return 'border-amber-300 bg-amber-50 text-amber-900';
    return 'border-gray-300 bg-gray-100 text-gray-800';
};

const filtroEstado = ref(props.filtros?.estado || '');
const filtroProveedorId = ref(props.filtros?.proveedor_id ? String(props.filtros.proveedor_id) : '');
const filtroBuscar = ref(props.filtros?.buscar || '');

const aplicarFiltros = () => {
    router.get(
        route('pagos-proveedores.index'),
        {
            estado: filtroEstado.value || undefined,
            proveedor_id: filtroProveedorId.value || undefined,
            buscar: filtroBuscar.value.trim() || undefined,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
};

const limpiarFiltros = () => {
    filtroEstado.value = '';
    filtroProveedorId.value = '';
    filtroBuscar.value = '';
    aplicarFiltros();
};

const ordenPagoActiva = ref(null);
const inputComprobante = ref(null);
const pagoForm = useForm({
    comprobante_pago: null,
    archivo_factura: null,
    numero_factura: '',
    clave_acceso_sri: '',
    fecha_emision_factura: '',
    ruc_emisor: '',
    razon_social_emisor: '',
    subtotal_0: 0,
    subtotal_iva: 0,
    porcentaje_iva: 15,
    valor_iva: 0,
    total_factura: 0,
    retencion_ir_id: null,
    retencion_iva_id: null,
    fecha_comprobante: '',
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    monto_pago: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    observaciones: '',
});

const abrirModalPago = (orden) => {
    ordenPagoActiva.value = orden;
    pagoForm.reset();
    pagoForm.clearErrors();
    if (inputComprobante.value) inputComprobante.value.value = '';
};

const cerrarModalPago = () => {
    if (pagoForm.processing) return;
    ordenPagoActiva.value = null;
    pagoForm.clearErrors();
};

const confirmarPago = () => {
    if (!ordenPagoActiva.value) return;
    pagoForm.post(route('pagos-proveedores.marcar-pagado', ordenPagoActiva.value.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            ordenPagoActiva.value = null;
            pagoForm.reset();
            if (inputComprobante.value) inputComprobante.value.value = '';
        },
    });
};

const ordenAnularActiva = ref(null);
const anularForm = useForm({
    motivo: '',
});

const abrirModalAnular = (orden) => {
    ordenAnularActiva.value = orden;
    anularForm.reset();
    anularForm.clearErrors();
};

const cerrarModalAnular = () => {
    if (anularForm.processing) return;
    ordenAnularActiva.value = null;
    anularForm.clearErrors();
};

const confirmarAnulacion = () => {
    if (!ordenAnularActiva.value) return;
    anularForm.post(route('pagos-proveedores.anular', ordenAnularActiva.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            ordenAnularActiva.value = null;
            anularForm.reset();
        },
    });
};

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const etiquetaEstado = (estado) =>
    ({
        pendiente: 'Pendiente',
        pagado: 'Pagado',
        anulado: 'Anulado',
    })[estado] || estado;

const claseEstado = (estado) => {
    if (estado === 'pagado') return 'border-emerald-300 bg-emerald-50 text-emerald-800';
    if (estado === 'anulado') return 'border-gray-300 bg-gray-100 text-gray-600';
    return 'border-amber-300 bg-amber-50 text-amber-900';
};
</script>

<template>
    <Head title="Pago a Proveedores" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        Pago a proveedores
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Órdenes de pago generadas a notarías y proveedores con comprobante de respaldo en almacenamiento privado.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs font-bold">
                    <span class="rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-amber-900">
                        Pendientes: {{ resumen.pendientes }} ({{ formatoMoneda(resumen.monto_pendiente) }})
                    </span>
                    <span class="rounded-full border border-emerald-300 bg-emerald-50 px-3 py-1 text-emerald-800">
                        Pagadas: {{ resumen.pagados }} ({{ formatoMoneda(resumen.monto_pagado) }})
                    </span>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-900 shadow-2xs"
                >
                    ✓ {{ success }}
                </div>
                <div
                    v-if="warning"
                    class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900 shadow-2xs"
                >
                    ⚠ {{ warning }}
                </div>

                <!-- Tarjetas resumen fiscal: Subtotal, IVA acumulado, Retenciones y Total a pagar -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-xl border border-gray-200 bg-white p-3.5 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            Subtotal
                        </p>
                        <p class="mt-1 font-mono text-xl font-black text-gray-900">
                            {{ formatoMoneda(resumen.total_subtotal) }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-gray-500">
                            Base imponible acumulada
                        </p>
                    </div>
                    <div class="rounded-xl border border-indigo-200 bg-indigo-50/50 p-3.5 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-indigo-800">
                            IVA acumulado
                        </p>
                        <p class="mt-1 font-mono text-xl font-black text-indigo-950">
                            {{ formatoMoneda(resumen.total_iva) }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-indigo-700">
                            Impuesto al valor agregado
                        </p>
                    </div>
                    <div class="rounded-xl border border-amber-200 bg-amber-50/50 p-3.5 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-amber-800">
                            Retenciones
                        </p>
                        <p class="mt-1 font-mono text-xl font-black text-amber-950">
                            {{ formatoMoneda(resumen.total_retenciones) }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-amber-800">
                            IR + IVA retenidos (SRI fin de mes)
                        </p>
                    </div>
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-3.5 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-emerald-800">
                            Total a pagar
                        </p>
                        <p class="mt-1 font-mono text-xl font-black text-emerald-950">
                            {{ formatoMoneda(resumen.total_general_pagar) }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-emerald-800">
                            Pendiente neto a proveedores/notarías
                        </p>
                    </div>
                </div>

                <!-- Banner superior de alerta: Saldos Particulares (Crédito / Cuotas) -->
                <div
                    v-if="deudas_particulares_pendientes.length > 0"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-950 shadow-2xs"
                >
                    <p class="font-bold">
                        ⚠ Hay <strong>{{ total_deudas_particulares || deudas_particulares_pendientes.length }}</strong> vehículo(s) de ingreso Particular (crédito/cuotas) con saldo pendiente por saldar (Total: <strong>{{ formatoMoneda(monto_total_deudas_particulares) }}</strong>).
                    </p>
                    <button
                        v-if="pestanaActiva !== 'particulares'"
                        type="button"
                        class="rounded-lg bg-gray-900 px-3 py-1.5 text-[11px] font-bold text-yellow-400 hover:bg-gray-800"
                        @click="pestanaActiva = 'particulares'"
                    >
                        Ver Saldos Particulares →
                    </button>
                </div>

                <!-- Banner superior de alertas de Lotes / Cuotas pendientes o vencidas -->
                <div
                    v-if="(alertasLotes.lotes_pendientes || 0) > 0 || (alertasLotes.cuotas_vencidas || 0) > 0 || (alertasLotes.cuotas_proximas || 0) > 0"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3 text-xs shadow-2xs"
                    :class="
                        (alertasLotes.cuotas_vencidas || 0) > 0
                            ? 'border-red-300 bg-red-50 text-red-950'
                            : 'border-amber-300 bg-amber-50 text-amber-950'
                    "
                >
                    <div class="space-y-0.5">
                        <p class="font-extrabold">
                            {{
                                (alertasLotes.cuotas_vencidas || 0) > 0
                                    ? `🚨 Atención: ${alertasLotes.cuotas_vencidas} cuota(s) de lotes vencida(s)`
                                    : '⚠️ Pagos pendientes en Lotes de Vehículos (Empresa / Nuevos)'
                            }}
                        </p>
                        <p>
                            Tienes <strong>{{ alertasLotes.lotes_pendientes }}</strong> lote(s) con saldo pendiente por un total adeudado de
                            <strong>{{ formatoMoneda(alertasLotes.monto_adeudado) }}</strong>
                            <span v-if="(alertasLotes.cuotas_pendientes || 0) > 0">
                                · {{ alertasLotes.cuotas_pendientes }} cuota(s) por saldar
                            </span>
                            <span v-if="(alertasLotes.cuotas_proximas || 0) > 0">
                                · {{ alertasLotes.cuotas_proximas }} próxima(s) a vencer (≤ 5 días)
                            </span>.
                        </p>
                    </div>
                    <button
                        v-if="pestanaActiva !== 'lotes'"
                        type="button"
                        class="rounded-lg bg-gray-900 px-3 py-1.5 text-[11px] font-bold text-yellow-400 hover:bg-gray-800"
                        @click="pestanaActiva = 'lotes'"
                    >
                        Ver Lotes de Vehículos →
                    </button>
                </div>

                <!-- Pestañas del módulo -->
                <div class="flex flex-wrap items-center gap-2 border-b border-gray-200 pb-2">
                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="pestanaActiva === 'ordenes' ? 'bg-gray-900 text-yellow-400 shadow-xs' : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                        @click="pestanaActiva = 'ordenes'"
                    >
                        <span>Órdenes de Pago (Notarías / Proveedores)</span>
                        <span
                            v-if="(resumen.pendientes || 0) > 0"
                            class="rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ resumen.pendientes }}
                        </span>
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="pestanaActiva === 'lotes' ? 'bg-gray-900 text-yellow-400 shadow-xs' : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                        @click="pestanaActiva = 'lotes'"
                    >
                        <span>Lotes de Vehículos (Empresa / Nuevos)</span>
                        <span
                            v-if="(alertasLotes.lotes_pendientes || 0) > 0"
                            class="rounded-full px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                            :class="(alertasLotes.cuotas_vencidas || 0) > 0 ? 'bg-red-600' : 'bg-amber-600'"
                        >
                            {{ alertasLotes.lotes_pendientes }}
                        </span>
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="pestanaActiva === 'particulares' ? 'bg-gray-900 text-yellow-400 shadow-xs' : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                        @click="pestanaActiva = 'particulares'"
                    >
                        <span>Saldos Particulares (Crédito / Cuotas)</span>
                        <span
                            v-if="deudas_particulares_pendientes.length > 0"
                            class="rounded-full bg-amber-600 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ deudas_particulares_pendientes.length }}
                        </span>
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-bold transition"
                        :class="pestanaActiva === 'impuestos_sri' ? 'bg-gray-900 text-yellow-400 shadow-xs' : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                        @click="pestanaActiva = 'impuestos_sri'"
                    >
                        <span>🏛️ Impuestos / SRI (Fin de mes)</span>
                        <span
                            v-if="(resumen.impuestos_sri_pendientes || 0) > 0"
                            class="rounded-full bg-indigo-600 px-1.5 py-0.5 text-[10px] font-extrabold text-white"
                        >
                            {{ resumen.impuestos_sri_pendientes }}
                        </span>
                    </button>
                </div>

                <!-- PESTAÑA 4: IMPUESTOS / SRI (FIN DE MES) -->
                <div v-if="pestanaActiva === 'impuestos_sri'" class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-xs text-indigo-950">
                        <div>
                            <p class="font-extrabold">
                                🏛️ Consolidado SRI / Impuestos Mensuales (Beneficiario independiente)
                            </p>
                            <p class="mt-0.5">
                                Pendiente por liquidar:
                                <strong>IVA {{ formatoMoneda(resumen.impuestos_sri_iva_pendiente) }}</strong>
                                ·
                                <strong>Retenciones {{ formatoMoneda(resumen.impuestos_sri_retencion_pendiente) }}</strong>
                                ·
                                <strong>Total SRI: {{ formatoMoneda(resumen.impuestos_sri_monto_pendiente) }}</strong>
                            </p>
                        </div>
                        <span class="rounded-full border border-indigo-300 bg-white px-3 py-1 font-extrabold text-indigo-900">
                            {{ ordenesImpuestosSri.length }} registro(s)
                        </span>
                    </div>

                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                    <tr>
                                        <th class="px-3 py-2.5 text-left">N° Orden</th>
                                        <th class="px-3 py-2.5 text-left">Vehículo / Placa</th>
                                        <th class="px-3 py-2.5 text-left">Factura / Concepto</th>
                                        <th class="px-3 py-2.5 text-right">Subtotal Base</th>
                                        <th class="px-3 py-2.5 text-right">IVA</th>
                                        <th class="px-3 py-2.5 text-right">Retención</th>
                                        <th class="px-3 py-2.5 text-right">Total SRI</th>
                                        <th class="px-3 py-2.5 text-center">Estado</th>
                                        <th class="px-3 py-2.5 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="orden in ordenesImpuestosSri" :key="orden.id" class="hover:bg-gray-50/80">
                                        <td class="whitespace-nowrap px-3 py-2.5 font-mono font-bold text-gray-900">
                                            {{ orden.numero_orden }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5">
                                            <span
                                                v-if="orden.placa"
                                                class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-extrabold text-yellow-400"
                                            >
                                                {{ orden.placa }}
                                            </span>
                                            <span v-else class="text-gray-400">—</span>
                                        </td>
                                        <td class="px-3 py-2.5">
                                            <p class="font-semibold text-gray-900">{{ orden.concepto }}</p>
                                            <p v-if="orden.proveedor_origen_nombre" class="text-[11px] text-gray-500">
                                                Proveedor origen: {{ orden.proveedor_origen_nombre }}
                                            </p>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-gray-700">
                                            {{ formatoMoneda(orden.subtotal) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-indigo-800">
                                            {{ formatoMoneda(orden.iva) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-amber-800">
                                            {{ formatoMoneda(orden.retencion) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                            {{ formatoMoneda(orden.monto) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                            <span
                                                class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                                :class="claseEstado(orden.estado)"
                                            >
                                                {{ etiquetaEstado(orden.estado) }}
                                            </span>
                                            <p v-if="orden.fecha_pago" class="mt-0.5 text-[10px] text-gray-500">
                                                {{ orden.fecha_pago }}
                                            </p>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                            <div class="inline-flex flex-wrap items-center justify-end gap-1.5">
                                                <button
                                                    v-if="orden.estado === 'pendiente'"
                                                    type="button"
                                                    class="rounded bg-emerald-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-800"
                                                    @click="abrirModalPago(orden)"
                                                >
                                                    Registrar pago
                                                </button>
                                                <button
                                                    v-if="orden.estado === 'pendiente'"
                                                    type="button"
                                                    class="rounded border border-red-300 bg-red-50 px-2.5 py-1 text-[11px] font-bold text-red-700 hover:bg-red-100"
                                                    @click="abrirModalAnular(orden)"
                                                >
                                                    Anular
                                                </button>
                                                <a
                                                    v-if="orden.comprobante_url"
                                                    :href="orden.comprobante_url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="rounded border border-indigo-300 bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100"
                                                >
                                                    Ver comprobante
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr v-if="!ordenesImpuestosSri.length">
                                        <td colspan="9" class="px-4 py-10 text-center text-xs text-gray-500">
                                            No hay registros de impuestos (IVA / Retenciones) acumulados para el SRI todavía.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 3: SALDOS PARTICULARES (CRÉDITO / CUOTAS) -->
                <div v-if="pestanaActiva === 'particulares'" class="space-y-4">
                    <div class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:grid-cols-12">
                        <div class="sm:col-span-8">
                            <label for="particulares-buscar" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                Buscar por placa, modelo o propietario
                            </label>
                            <input
                                id="particulares-buscar"
                                v-model="busquedaParticular"
                                type="text"
                                placeholder="Ej. PDR7015, Toyota, nombre del vendedor..."
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <label for="particulares-modalidad" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                Modalidad de pago
                            </label>
                            <select
                                id="particulares-modalidad"
                                v-model="filtroModalidadParticular"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todas</option>
                                <option value="credito">Crédito</option>
                                <option value="cuotas">Cuotas</option>
                            </select>
                        </div>
                    </div>

                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                    <tr>
                                        <th class="px-3 py-2.5 text-left">Vehículo / Placa</th>
                                        <th class="px-3 py-2.5 text-center">Modalidad</th>
                                        <th class="px-3 py-2.5 text-left">Vendedor / Propietario</th>
                                        <th class="px-3 py-2.5 text-right">Total</th>
                                        <th class="px-3 py-2.5 text-right">Pagado</th>
                                        <th class="px-3 py-2.5 text-right">Saldo Pendiente</th>
                                        <th class="px-3 py-2.5 text-center">Próx. Vencimiento</th>
                                        <th class="px-3 py-2.5 text-right">Acción</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="item in deudasParticularesFiltradas" :key="item.expediente_id" class="hover:bg-gray-50/80">
                                        <td class="whitespace-nowrap px-3 py-2.5">
                                            <div class="font-mono font-extrabold text-gray-900">
                                                {{ item.placa }}
                                            </div>
                                            <div class="text-[11px] text-gray-500">
                                                {{ item.modelo }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                            <span
                                                class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                                :class="item.forma_pago === 'credito' ? 'border-indigo-300 bg-indigo-50 text-indigo-800' : 'border-amber-300 bg-amber-50 text-amber-900'"
                                            >
                                                {{ item.forma_pago === 'credito' ? 'Crédito' : 'Cuotas' }}
                                            </span>
                                        </td>
                                        <td class="px-3 py-2.5 font-semibold text-gray-900">
                                            {{ item.beneficiario }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold text-gray-900">
                                            {{ formatoMoneda(item.total_acordado) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-emerald-700">
                                            {{ formatoMoneda(item.total_pagado) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-red-700">
                                            {{ formatoMoneda(item.saldo_pendiente) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                            <span
                                                v-if="item.proxima_fecha_vencimiento"
                                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-bold"
                                                :class="item.esta_vencido ? 'bg-red-100 text-red-800' : 'bg-gray-100 text-gray-700'"
                                            >
                                                {{ item.proxima_fecha_vencimiento }}
                                                <span v-if="item.esta_vencido" class="ms-1">(Vencido)</span>
                                            </span>
                                            <span v-else class="text-gray-400">—</span>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                            <Link
                                                :href="item.expediente_url"
                                                class="inline-flex items-center rounded-md bg-gray-900 px-3 py-1.5 text-[11px] font-bold text-yellow-400 hover:bg-gray-800"
                                            >
                                                Ir a saldar →
                                            </Link>
                                        </td>
                                    </tr>
                                    <tr v-if="!deudasParticularesFiltradas.length">
                                        <td colspan="8" class="px-4 py-10 text-center text-xs text-gray-500">
                                            No hay vehículos de ingreso Particular con saldos pendientes de crédito o cuotas.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 2: LOTES DE VEHÍCULOS (EMPRESA / NUEVOS) -->
                <div v-if="pestanaActiva === 'lotes'" class="space-y-4">
                    <div class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:grid-cols-12">
                        <div class="sm:col-span-8">
                            <label for="lotes-buscar" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                Buscar lote o proveedor
                            </label>
                            <input
                                id="lotes-buscar"
                                v-model="busquedaLote"
                                type="text"
                                placeholder="Ej. LOT-20261218 o nombre del proveedor..."
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <label for="lotes-estado" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                Estado del lote
                            </label>
                            <select
                                id="lotes-estado"
                                v-model="filtroEstadoLote"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos</option>
                                <option value="pendiente">Pendiente</option>
                                <option value="parcialmente_pagado">Parcialmente pagado</option>
                                <option value="pagado">Pagado</option>
                            </select>
                        </div>
                    </div>

                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                    <tr>
                                        <th class="px-3 py-2.5 text-left">N° Lote</th>
                                        <th class="px-3 py-2.5 text-left">Proveedor</th>
                                        <th class="px-3 py-2.5 text-left">Fecha lote</th>
                                        <th class="px-3 py-2.5 text-center">Vehículos</th>
                                        <th class="px-3 py-2.5 text-right">Total lote</th>
                                        <th class="px-3 py-2.5 text-right">Pagado</th>
                                        <th class="px-3 py-2.5 text-right">Saldo pendiente</th>
                                        <th class="px-3 py-2.5 text-center">Estado / Cuotas</th>
                                        <th class="px-3 py-2.5 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="lote in lotesFiltrados" :key="lote.id" class="hover:bg-gray-50/80">
                                        <td class="whitespace-nowrap px-3 py-2.5 font-mono font-extrabold text-gray-900">
                                            {{ lote.numero_lote }}
                                        </td>
                                        <td class="px-3 py-2.5 font-semibold text-gray-900">
                                            {{ lote.proveedor_nombre }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-gray-600">
                                            {{ lote.fecha_lote_texto || lote.fecha_lote }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center font-bold text-gray-900">
                                            {{ lote.vehiculos_count }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold text-gray-900">
                                            {{ formatoMoneda(lote.monto_total) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-emerald-700">
                                            {{ formatoMoneda(lote.monto_pagado) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold" :class="lote.saldo_pendiente > 0 ? 'text-red-700' : 'text-emerald-700'">
                                            {{ formatoMoneda(lote.saldo_pendiente) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                            <span
                                                class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                                :class="claseEstadoLote(lote)"
                                            >
                                                {{ lote.tiene_vencidos ? 'Vencido' : etiquetaEstadoLote(lote.estado) }}
                                            </span>
                                            <p v-if="lote.cuotas_vencidas > 0" class="mt-0.5 text-[10px] font-bold text-red-700">
                                                {{ lote.cuotas_vencidas }} cuota(s) vencida(s)
                                            </p>
                                            <p v-else-if="lote.cuotas_pendientes > 0" class="mt-0.5 text-[10px] text-amber-800">
                                                {{ lote.cuotas_pendientes }} cuota(s) · Vence {{ lote.proximo_vencimiento || '—' }}
                                            </p>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                            <Link
                                                :href="route('pagos-proveedores.lotes.show', lote.id)"
                                                class="inline-flex items-center rounded-md bg-gray-900 px-3 py-1.5 text-[11px] font-bold text-yellow-400 hover:bg-gray-800"
                                            >
                                                Ver detalle / Pagar →
                                            </Link>
                                        </td>
                                    </tr>
                                    <tr v-if="!lotesFiltrados.length">
                                        <td colspan="9" class="px-4 py-10 text-center text-xs text-gray-500">
                                            No hay lotes de vehículos registrados con los filtros actuales.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- PESTAÑA 1: ÓRDENES DE PAGO -->
                <template v-if="pestanaActiva === 'ordenes'">

                <!-- Filtros -->
                <form
                    class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:grid-cols-12"
                    @submit.prevent="aplicarFiltros"
                >
                    <div class="sm:col-span-5">
                        <label for="pp-buscar" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            Buscar (Placa / N° orden / concepto)
                        </label>
                        <input
                            id="pp-buscar"
                            v-model="filtroBuscar"
                            type="text"
                            placeholder="Ej. PBA1234 o OP-20261218-0001"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="sm:col-span-3">
                        <label for="pp-estado" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            Estado
                        </label>
                        <select
                            id="pp-estado"
                            v-model="filtroEstado"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            @change="aplicarFiltros"
                        >
                            <option value="">Todos</option>
                            <option v-for="est in estados" :key="est" :value="est">
                                {{ etiquetaEstado(est) }}
                            </option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="pp-proveedor" class="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            Proveedor / Notaría
                        </label>
                        <select
                            id="pp-proveedor"
                            v-model="filtroProveedorId"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            @change="aplicarFiltros"
                        >
                            <option value="">Todos</option>
                            <option v-for="prov in proveedores" :key="prov.id_proveedor" :value="String(prov.id_proveedor)">
                                {{ prov.nombre }}
                            </option>
                        </select>
                    </div>
                    <div class="flex items-end gap-2 sm:col-span-2">
                        <button
                            type="submit"
                            class="flex-1 rounded-md bg-gray-900 px-3 py-2 text-xs font-bold text-yellow-400 hover:bg-gray-800"
                        >
                            Filtrar
                        </button>
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-2.5 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="limpiarFiltros"
                        >
                            Limpiar
                        </button>
                    </div>
                </form>

                <!-- Tabla de órdenes -->
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                <tr>
                                    <th class="px-3 py-2.5 text-left">N° Orden</th>
                                    <th class="px-3 py-2.5 text-left">Vehículo / Placa</th>
                                    <th class="px-3 py-2.5 text-left">Concepto / Factura</th>
                                    <th class="px-3 py-2.5 text-left">Beneficiario</th>
                                    <th class="px-3 py-2.5 text-right">Subtotal</th>
                                    <th class="px-3 py-2.5 text-right">IVA</th>
                                    <th class="px-3 py-2.5 text-right">Retención</th>
                                    <th class="px-3 py-2.5 text-right">Total</th>
                                    <th class="px-3 py-2.5 text-center">Estado</th>
                                    <th class="px-3 py-2.5 text-left">Emisión</th>
                                    <th class="px-3 py-2.5 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="orden in ordenesOperativas" :key="orden.id" class="hover:bg-gray-50/80">
                                    <td class="whitespace-nowrap px-3 py-2.5 font-mono font-bold text-gray-900">
                                        {{ orden.numero_orden }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5">
                                        <span
                                            v-if="orden.placa"
                                            class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-extrabold text-yellow-400"
                                        >
                                            {{ orden.placa }}
                                        </span>
                                        <span v-else class="text-gray-400">—</span>
                                    </td>
                                    <td class="px-3 py-2.5">
                                        <p class="font-semibold text-gray-900">{{ orden.concepto }}</p>
                                        <p v-if="orden.tipo_contrato || orden.numero_factura" class="text-[11px] text-gray-500">
                                            {{ orden.tipo_contrato || '' }}{{ orden.numero_factura ? ` · Fac. ${orden.numero_factura}` : '' }}
                                        </p>
                                    </td>
                                    <td class="px-3 py-2.5">
                                        <p class="font-semibold text-gray-900">{{ orden.proveedor_nombre }}</p>
                                        <p v-if="orden.proveedor_origen_nombre && orden.proveedor_origen_nombre !== orden.proveedor_nombre" class="text-[11px] text-gray-500">
                                            Origen: {{ orden.proveedor_origen_nombre }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-gray-700">
                                        {{ formatoMoneda(orden.subtotal) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-indigo-800">
                                        {{ formatoMoneda(orden.iva) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-amber-800">
                                        {{ formatoMoneda(orden.retencion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                        {{ formatoMoneda(orden.monto) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                        <span
                                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                            :class="claseEstado(orden.estado)"
                                        >
                                            {{ etiquetaEstado(orden.estado) }}
                                        </span>
                                        <p v-if="orden.fecha_pago" class="mt-0.5 text-[10px] text-gray-500">
                                            {{ orden.fecha_pago }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-gray-600">
                                        {{ orden.fecha_emision || '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                        <div class="inline-flex flex-wrap items-center justify-end gap-1.5">
                                            <button
                                                v-if="orden.estado === 'pendiente'"
                                                type="button"
                                                class="rounded bg-emerald-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-800"
                                                @click="abrirModalPago(orden)"
                                            >
                                                Registrar pago
                                            </button>
                                            <button
                                                v-if="orden.estado === 'pendiente'"
                                                type="button"
                                                class="rounded border border-red-300 bg-red-50 px-2.5 py-1 text-[11px] font-bold text-red-700 hover:bg-red-100"
                                                @click="abrirModalAnular(orden)"
                                            >
                                                Anular
                                            </button>
                                            <a
                                                v-if="orden.comprobante_url"
                                                :href="orden.comprobante_url"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="rounded border border-indigo-300 bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100"
                                            >
                                                Ver comprobante
                                            </a>
                                            <a
                                                v-if="orden.comprobante_url"
                                                :href="`${orden.comprobante_url}?download=1`"
                                                class="rounded border border-gray-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-50"
                                            >
                                                Descargar
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!ordenesOperativas.length">
                                    <td colspan="11" class="px-4 py-10 text-center text-xs text-gray-500">
                                        No hay órdenes de pago que coincidan con los filtros actuales.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                </template>
            </div>
        </div>

        <!-- Modal Registrar Pago -->
        <div
            v-if="ordenPagoActiva"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalPago"
        >
            <div class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-yellow-400">
                            Registrar pago — {{ ordenPagoActiva.numero_orden }}
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            {{ ordenPagoActiva.proveedor_nombre }} · {{ formatoMoneda(ordenPagoActiva.monto) }}
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalPago">
                        &times;
                    </button>
                </div>

                <form class="max-h-[80vh] space-y-4 overflow-y-auto p-5" @submit.prevent="confirmarPago">
                    <LectorComprobanteForm
                        :form="pagoForm"
                        modulo="pagos_proveedores"
                        campo-monto="monto_pago"
                        campo-archivo="comprobante_pago"
                        :requerido="false"
                    />
                    <p v-if="pagoForm.errors.comprobante_pago" class="text-xs font-bold text-red-600">
                        {{ pagoForm.errors.comprobante_pago }}
                    </p>

                    <LectorFacturaIA
                        :form="pagoForm"
                        modulo="pagos_proveedores"
                    />

                    <div>
                        <label for="pp-obs" class="block text-xs font-bold text-gray-700">
                            Observaciones (opcional)
                        </label>
                        <textarea
                            id="pp-obs"
                            v-model="pagoForm.observaciones"
                            rows="2"
                            maxlength="2000"
                            placeholder="Ej. Transferencia #12345 Banco Pichincha"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>

                    <p v-if="pagoForm.errors.orden" class="text-xs font-bold text-red-600">
                        {{ pagoForm.errors.orden }}
                    </p>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalPago"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="pagoForm.processing"
                            class="rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ pagoForm.processing ? 'Guardando...' : 'Confirmar pago' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Anular Orden -->
        <div
            v-if="ordenAnularActiva"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalAnular"
        >
            <div class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-red-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-red-300">
                            Anular orden — {{ ordenAnularActiva.numero_orden }}
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            {{ ordenAnularActiva.concepto }} · {{ formatoMoneda(ordenAnularActiva.monto) }}
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalAnular">
                        &times;
                    </button>
                </div>

                <form class="space-y-4 p-5" @submit.prevent="confirmarAnulacion">
                    <div>
                        <label for="pp-motivo" class="block text-xs font-bold text-gray-700">
                            Motivo de anulación *
                        </label>
                        <textarea
                            id="pp-motivo"
                            v-model="anularForm.motivo"
                            rows="3"
                            maxlength="1000"
                            required
                            placeholder="Describe el motivo por el cual se anula esta orden..."
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-red-500 focus:ring-red-500"
                        />
                        <p v-if="anularForm.errors.motivo" class="mt-1 text-xs font-bold text-red-600">
                            {{ anularForm.errors.motivo }}
                        </p>
                    </div>

                    <p v-if="anularForm.errors.orden" class="text-xs font-bold text-red-600">
                        {{ anularForm.errors.orden }}
                    </p>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalAnular"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="anularForm.processing"
                            class="rounded-md bg-red-600 px-4 py-1.5 text-xs font-bold text-white hover:bg-red-700 disabled:opacity-50"
                        >
                            {{ anularForm.processing ? 'Anulando...' : 'Confirmar anulación' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
