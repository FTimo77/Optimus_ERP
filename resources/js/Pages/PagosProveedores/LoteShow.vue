<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    lote: {
        type: Object,
        required: true,
    },
    vehiculos: {
        type: Array,
        default: () => [],
    },
    pagos: {
        type: Array,
        default: () => [],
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

const hoyIso = new Date().toISOString().slice(0, 10);
const sumarDiasIso = (dias) => {
    const d = new Date();
    d.setDate(d.getDate() + dias);
    return d.toISOString().slice(0, 10);
};
const sumarMesesIso = (fechaIso, meses) => {
    const base = fechaIso ? new Date(`${fechaIso}T12:00:00`) : new Date();
    base.setMonth(base.getMonth() + meses);
    return base.toISOString().slice(0, 10);
};

const vehiculosDisponiblesPago = computed(() =>
    (props.vehiculos || []).filter(
        (v) => v.en_inventario && v.estado_pago_proveedor !== 'pagado' && Number(v.saldo_pendiente || 0) > 0,
    ),
);

const pagoLoteForm = useForm({
    modalidad: 'contado_lote',
    alcance: 'lote',
    id_vehiculo: '',
    monto: Number(props.lote.saldo_pendiente || 0),
    comprobante: null,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    cuotas: [],
});

const numCuotasCredito = ref(3);
const fechaInicioCredito = ref(sumarDiasIso(30));

const montoBaseSeleccionado = computed(() => {
    const usaVehiculo =
        pagoLoteForm.modalidad === 'contado_vehiculo'
        || ((pagoLoteForm.modalidad === '50_50' || pagoLoteForm.modalidad === 'credito_total') && pagoLoteForm.alcance === 'vehiculo');

    if (usaVehiculo) {
        const veh = vehiculosDisponiblesPago.value.find((v) => v.id_vehiculo === pagoLoteForm.id_vehiculo);
        return veh ? Number(veh.saldo_pendiente || 0) : 0;
    }

    return Number(props.lote.saldo_pendiente || 0);
});

const generarCuotasMensuales = () => {
    const n = Math.max(1, Math.min(60, Number(numCuotasCredito.value || 1)));
    const total = montoBaseSeleccionado.value;
    const base = Math.floor((total / n) * 100) / 100;
    const filas = [];
    let acumulado = 0;

    for (let i = 0; i < n; i++) {
        const esUltima = i === n - 1;
        const montoCuota = esUltima ? Number((total - acumulado).toFixed(2)) : base;
        acumulado = Number((acumulado + montoCuota).toFixed(2));
        filas.push({
            monto: montoCuota,
            fecha_vencimiento: sumarMesesIso(fechaInicioCredito.value, i),
        });
    }

    pagoLoteForm.cuotas = filas;
};

watch(
    () => [pagoLoteForm.modalidad, pagoLoteForm.alcance, pagoLoteForm.id_vehiculo],
    () => {
        const base = montoBaseSeleccionado.value;
        if (pagoLoteForm.modalidad === '50_50') {
            pagoLoteForm.monto = Number((base / 2).toFixed(2));
        } else {
            pagoLoteForm.monto = base;
        }
        if (pagoLoteForm.modalidad === 'credito_total') {
            generarCuotasMensuales();
        }
    },
);

const sumaCuotasCredito = computed(() =>
    Number(
        (pagoLoteForm.cuotas || [])
            .reduce((acc, c) => acc + Number(c.monto || 0), 0)
            .toFixed(2),
    ),
);

const requiereComprobanteAhora = computed(() =>
    ['contado_lote', 'contado_vehiculo', '50_50'].includes(pagoLoteForm.modalidad),
);

const enviarPagoLote = () => {
    pagoLoteForm.post(route('pagos-proveedores.lotes.pagos.store', props.lote.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            pagoLoteForm.comprobante = null;
            pagoLoteForm.nombre_pagador = '';
            pagoLoteForm.numero_comprobante = '';
            pagoLoteForm.datos_ocr_comprobante = '';
        },
    });
};

// Modal para saldar cuota pendiente
const cuotaASaldar = ref(null);
const saldarCuotaForm = useForm({
    monto: 0,
    comprobante: null,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});

const abrirModalSaldarCuota = (pago) => {
    cuotaASaldar.value = pago;
    saldarCuotaForm.reset();
    saldarCuotaForm.clearErrors();
    saldarCuotaForm.monto = Number(pago.monto || 0);
    saldarCuotaForm.fecha_comprobante = hoyIso;
};

const cerrarModalSaldarCuota = () => {
    if (saldarCuotaForm.processing) return;
    cuotaASaldar.value = null;
};

const confirmarSaldarCuota = () => {
    if (!cuotaASaldar.value) return;
    saldarCuotaForm.post(
        route('pagos-proveedores.lotes.cuotas.saldar', [props.lote.id, cuotaASaldar.value.id]),
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                cuotaASaldar.value = null;
                saldarCuotaForm.reset();
            },
        },
    );
};

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const etiquetaModalidad = (m) =>
    ({
        contado_lote: 'Contado (Todo el lote)',
        contado_vehiculo: 'Contado (Por vehículo)',
        '50_50': '50% / 50% (30 días)',
        credito_total: 'Crédito total',
    })[m] || m;

const etiquetaEstado = (estado) =>
    ({
        pagado: 'Pagado',
        parcialmente_pagado: 'Parcialmente pagado',
        pendiente: 'Pendiente',
        credito: 'A crédito',
        vencido: 'Vencido',
        proximo: 'Próximo a vencer',
    })[estado] || estado;

const claseBadgeEstado = (estado) => {
    if (estado === 'pagado') return 'border-emerald-300 bg-emerald-50 text-emerald-800';
    if (estado === 'vencido') return 'border-red-300 bg-red-50 text-red-800';
    if (estado === 'parcialmente_pagado' || estado === 'proximo') return 'border-amber-300 bg-amber-50 text-amber-900';
    if (estado === 'credito') return 'border-indigo-300 bg-indigo-50 text-indigo-800';
    return 'border-gray-300 bg-gray-100 text-gray-800';
};
</script>

<template>
    <Head :title="`Lote ${lote.numero_lote} — Pago a Proveedores`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Link
                            :href="route('pagos-proveedores.index', { tab: 'lotes' })"
                            class="rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-bold text-gray-700 hover:bg-gray-50"
                        >
                            ← Volver a Lotes
                        </Link>
                        <h2 class="font-mono text-xl font-extrabold text-gray-900">
                            {{ lote.numero_lote }}
                        </h2>
                        <span
                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-extrabold"
                            :class="claseBadgeEstado(lote.cuotas_vencidas > 0 ? 'vencido' : lote.estado)"
                        >
                            {{ lote.cuotas_vencidas > 0 ? 'Con cuotas vencidas' : etiquetaEstado(lote.estado) }}
                        </span>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">
                        Proveedor: <strong class="text-gray-800">{{ lote.proveedor_nombre }}</strong>
                        <span v-if="lote.proveedor_ruc"> ({{ lote.proveedor_ruc }})</span>
                        · Fecha de lote: <strong>{{ lote.fecha_lote_texto || lote.fecha_lote }}</strong>
                    </p>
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

                <!-- Alerta de pagos pendientes / vencidos del lote -->
                <div
                    v-if="lote.cuotas_vencidas > 0 || lote.cuotas_proximas > 0 || lote.saldo_pendiente > 0"
                    class="rounded-xl border px-4 py-3 text-xs"
                    :class="lote.cuotas_vencidas > 0 ? 'border-red-300 bg-red-50 text-red-950' : 'border-amber-300 bg-amber-50 text-amber-950'"
                >
                    <p class="font-extrabold">
                        {{
                            lote.cuotas_vencidas > 0
                                ? `🚨 Este lote tiene ${lote.cuotas_vencidas} cuota(s) vencida(s)`
                                : lote.cuotas_proximas > 0
                                  ? `⏰ Este lote tiene ${lote.cuotas_proximas} cuota(s) próxima(s) a vencer (≤ 5 días)`
                                  : '⚠️ Este lote mantiene un saldo pendiente por pagar al proveedor'
                        }}
                    </p>
                    <p class="mt-0.5">
                        Saldo pendiente actual: <strong>{{ formatoMoneda(lote.saldo_pendiente) }}</strong>
                        <span v-if="lote.cuotas_pendientes > 0"> · {{ lote.cuotas_pendientes }} cuota(s) pendiente(s) de saldar.</span>
                    </p>
                </div>

                <!-- Tarjetas KPI + Desglose Fiscal del Lote (asientos_contables) -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">Total Lote</p>
                        <p class="mt-1 font-mono text-2xl font-extrabold text-gray-900">
                            {{ formatoMoneda(lote.total_lote ?? lote.monto_total) }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-gray-500">{{ vehiculos.length }} vehículo(s) en este lote</p>
                    </div>
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-emerald-800">Pagado</p>
                        <p class="mt-1 font-mono text-2xl font-extrabold text-emerald-800">
                            {{ formatoMoneda(lote.monto_pagado) }}
                        </p>
                    </div>
                    <div class="rounded-xl border p-4 shadow-sm" :class="lote.saldo_pendiente > 0 ? 'border-red-200 bg-red-50/40' : 'border-emerald-200 bg-emerald-50/40'">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-600">Saldo Pendiente</p>
                        <p class="mt-1 font-mono text-2xl font-extrabold" :class="lote.saldo_pendiente > 0 ? 'text-red-700' : 'text-emerald-700'">
                            {{ formatoMoneda(lote.saldo_pendiente) }}
                        </p>
                    </div>
                </div>

                <!-- Franja de Desglose Fiscal del Lote (Subtotal + IVA - Retención = Total a pagar) -->
                <div class="grid grid-cols-2 gap-3 rounded-xl border border-indigo-200 bg-indigo-50/50 p-3.5 text-xs sm:grid-cols-4">
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-gray-600">Subtotal Lote</span>
                        <span class="font-mono text-base font-extrabold text-gray-900">
                            {{ formatoMoneda(lote.total_subtotal_lote ?? lote.monto_total) }}
                        </span>
                    </div>
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-indigo-800">+ IVA Facturas</span>
                        <span class="font-mono text-base font-extrabold text-indigo-900">
                            {{ formatoMoneda(lote.total_iva_lote ?? 0) }}
                        </span>
                    </div>
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-amber-800">- Retenciones</span>
                        <span class="font-mono text-base font-extrabold text-amber-900">
                            {{ formatoMoneda(lote.total_retencion_lote ?? 0) }}
                        </span>
                    </div>
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-emerald-800">= Total a Pagar</span>
                        <span class="font-mono text-base font-black text-emerald-900">
                            {{ formatoMoneda(lote.total_lote ?? lote.monto_total) }}
                        </span>
                    </div>
                </div>

                <!-- Desglose de Vehículos del Lote -->
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="border-b border-gray-200 bg-gray-50 px-4 py-3">
                        <h3 class="text-sm font-extrabold text-gray-900">
                            Vehículos del Lote y Desglose Fiscal de Facturas
                        </h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                <tr>
                                    <th class="px-3 py-2.5 text-left">Placa</th>
                                    <th class="px-3 py-2.5 text-left">Vehículo / Factura</th>
                                    <th class="px-3 py-2.5 text-left">Estado operativo</th>
                                    <th class="px-3 py-2.5 text-right">Costo adq.</th>
                                    <th class="px-3 py-2.5 text-right">Subtotal</th>
                                    <th class="px-3 py-2.5 text-right">IVA</th>
                                    <th class="px-3 py-2.5 text-right">Retención</th>
                                    <th class="px-3 py-2.5 text-right">Total</th>
                                    <th class="px-3 py-2.5 text-right">Pagado</th>
                                    <th class="px-3 py-2.5 text-right">Saldo</th>
                                    <th class="px-3 py-2.5 text-center">Estado pago</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="v in vehiculos" :key="v.placa" class="hover:bg-gray-50/80">
                                    <td class="whitespace-nowrap px-3 py-2.5">
                                        <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-extrabold text-yellow-400">
                                            {{ v.placa }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2.5 font-semibold text-gray-900">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span>{{ v.marca }} {{ v.modelo }} <span v-if="v.anio" class="text-gray-500">({{ v.anio }})</span></span>
                                            <span
                                                class="inline-flex items-center rounded-full border px-2 py-0.2 text-[9px] font-bold uppercase"
                                                :class="v.categoria_ingreso === 'nuevos'
                                                    ? 'border-emerald-300 bg-emerald-50 text-emerald-800'
                                                    : 'border-slate-300 bg-slate-100 text-slate-700'"
                                            >
                                                {{ v.categoria_ingreso === 'nuevos' ? 'Nuevo' : 'Empresa' }}
                                            </span>
                                        </div>
                                        <p v-if="v.numero_factura" class="mt-0.5 font-mono text-[10px] font-normal text-indigo-700">
                                            Fac. {{ v.numero_factura }}
                                        </p>
                                        <p v-else-if="!v.tiene_factura_asiento" class="mt-0.5 text-[10px] font-normal italic text-gray-400">
                                            Sin factura escaneada (respaldo costo adq.)
                                        </p>
                                    </td>
                                    <td class="px-3 py-2.5 text-gray-600">{{ v.estado_vehiculo }}</td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-gray-600">
                                        {{ formatoMoneda(v.costo_adquisicion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-gray-800">
                                        {{ formatoMoneda(v.subtotal ?? v.costo_adquisicion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-indigo-800">
                                        {{ formatoMoneda(v.iva ?? 0) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-amber-800">
                                        {{ formatoMoneda(v.retencion ?? 0) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                        {{ formatoMoneda(v.total_neto ?? v.total_factura ?? v.costo_adquisicion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-emerald-700">
                                        {{ formatoMoneda(v.monto_pagado) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold" :class="v.saldo_pendiente > 0 ? 'text-red-700' : 'text-emerald-700'">
                                        {{ formatoMoneda(v.saldo_pendiente) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                        <span
                                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                            :class="claseBadgeEstado(v.estado_pago_proveedor)"
                                        >
                                            {{ etiquetaEstado(v.estado_pago_proveedor) }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-gray-50 font-extrabold">
                                <tr>
                                    <td colspan="3" class="px-3 py-2.5 text-right text-gray-700">TOTAL DEL LOTE:</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-gray-700">{{ formatoMoneda(lote.monto_total) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-gray-900">{{ formatoMoneda(lote.total_subtotal_lote ?? lote.monto_total) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-indigo-900">{{ formatoMoneda(lote.total_iva_lote ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-amber-900">{{ formatoMoneda(lote.total_retencion_lote ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-gray-950">{{ formatoMoneda(lote.total_lote ?? lote.monto_total) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-emerald-800">{{ formatoMoneda(lote.monto_pagado) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-red-700">{{ formatoMoneda(lote.saldo_pendiente) }}</td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <!-- Panel Registrar Forma de Pago (4 Modalidades) -->
                <div v-if="lote.saldo_pendiente > 0" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                    <h3 class="text-sm font-extrabold text-gray-900">
                        Registrar Forma de Pago del Lote
                    </h3>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Elige cómo deseas pagar este lote o alguno de sus vehículos. Los comprobantes se guardan en almacenamiento privado y se escanean automáticamente con IA.
                    </p>

                    <div v-if="Object.keys(pagoLoteForm.errors).length" class="mt-3 rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-800">
                        <p v-for="(err, k) in pagoLoteForm.errors" :key="k">{{ err }}</p>
                    </div>

                    <form class="mt-4 space-y-4" @submit.prevent="enviarPagoLote">
                        <!-- Selector de las 4 modalidades -->
                        <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                            <button
                                v-for="op in [
                                    { v: 'contado_lote', t: '1. Contado (Todo el lote)', d: 'Salda todo el saldo pendiente con un comprobante.' },
                                    { v: 'contado_vehiculo', t: '2. Contado (Por vehículo)', d: 'Salda un vehículo puntual del lote.' },
                                    { v: '50_50', t: '3. 50% / 50% a 30 días', d: '50% hoy con comprobante + 50% vence en 30 días.' },
                                    { v: 'credito_total', t: '4. Crédito total', d: 'Programa cuotas y fechas de vencimiento sin pago hoy.' },
                                ]"
                                :key="op.v"
                                type="button"
                                class="rounded-lg border p-3 text-left transition"
                                :class="
                                    pagoLoteForm.modalidad === op.v
                                        ? 'border-gray-900 bg-gray-900 text-white shadow-xs'
                                        : 'border-gray-200 bg-gray-50/70 text-gray-800 hover:bg-gray-100'
                                "
                                @click="pagoLoteForm.modalidad = op.v"
                            >
                                <p class="text-xs font-extrabold" :class="pagoLoteForm.modalidad === op.v ? 'text-yellow-400' : 'text-gray-900'">
                                    {{ op.t }}
                                </p>
                                <p class="mt-0.5 text-[11px]" :class="pagoLoteForm.modalidad === op.v ? 'text-gray-300' : 'text-gray-500'">
                                    {{ op.d }}
                                </p>
                            </button>
                        </div>

                        <!-- Alcance para 50/50 o Crédito total -->
                        <div
                            v-if="pagoLoteForm.modalidad === '50_50' || pagoLoteForm.modalidad === 'credito_total'"
                            class="flex flex-wrap items-center gap-4 rounded-lg border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-xs"
                        >
                            <span class="font-bold text-gray-700">Aplicar sobre:</span>
                            <label class="inline-flex items-center gap-1.5 font-semibold">
                                <input v-model="pagoLoteForm.alcance" type="radio" value="lote" />
                                Todo el saldo del lote ({{ formatoMoneda(lote.saldo_pendiente) }})
                            </label>
                            <label class="inline-flex items-center gap-1.5 font-semibold">
                                <input v-model="pagoLoteForm.alcance" type="radio" value="vehiculo" />
                                Un vehículo específico
                            </label>
                        </div>

                        <!-- Selector de vehículo -->
                        <div
                            v-if="
                                pagoLoteForm.modalidad === 'contado_vehiculo'
                                || ((pagoLoteForm.modalidad === '50_50' || pagoLoteForm.modalidad === 'credito_total') && pagoLoteForm.alcance === 'vehiculo')
                            "
                        >
                            <label for="lote-vehiculo-select" class="block text-xs font-bold text-gray-700">
                                Selecciona el vehículo del lote *
                            </label>
                            <select
                                id="lote-vehiculo-select"
                                v-model="pagoLoteForm.id_vehiculo"
                                required
                                class="mt-1 block w-full max-w-md rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="" disabled>Seleccione una placa...</option>
                                <option v-for="v in vehiculosDisponiblesPago" :key="v.id_vehiculo" :value="v.id_vehiculo">
                                    {{ v.placa }} — {{ v.marca }} {{ v.modelo }} (Saldo: {{ formatoMoneda(v.saldo_pendiente) }})
                                </option>
                            </select>
                            <p v-if="!vehiculosDisponiblesPago.length" class="mt-1 text-xs text-amber-700">
                                Los vehículos deben haber ingresado al inventario (tras subir su factura en Documentos) para pagarse individualmente.
                            </p>
                        </div>

                        <!-- Resumen 50% / 50% -->
                        <div
                            v-if="pagoLoteForm.modalidad === '50_50' && montoBaseSeleccionado > 0"
                            class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950"
                        >
                            Se registrará hoy el pago inicial del <strong>50% ({{ formatoMoneda(montoBaseSeleccionado / 2) }})</strong> con comprobante y se generará automáticamente la segunda cuota por
                            <strong>{{ formatoMoneda(montoBaseSeleccionado - Number((montoBaseSeleccionado / 2).toFixed(2))) }}</strong> con vencimiento el <strong>{{ sumarDiasIso(30) }}</strong> (+30 días).
                        </div>

                        <!-- Lector inteligente de comprobante (Modalidades 1, 2 y 3) -->
                        <div v-if="requiereComprobanteAhora">
                            <LectorComprobanteForm
                                :form="pagoLoteForm"
                                modulo="pagos_proveedores"
                                campo-monto="monto"
                                campo-archivo="comprobante"
                                :requerido="true"
                            />
                        </div>

                        <!-- Configuración de cuotas (Modalidad 4: Crédito total) -->
                        <div v-if="pagoLoteForm.modalidad === 'credito_total'" class="space-y-3 rounded-lg border border-indigo-200 bg-indigo-50/40 p-4">
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div>
                                    <label class="block text-xs font-bold text-gray-700">Número de cuotas *</label>
                                    <input
                                        v-model.number="numCuotasCredito"
                                        type="number"
                                        min="1"
                                        max="60"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                    />
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-gray-700">Primer vencimiento *</label>
                                    <input
                                        v-model="fechaInicioCredito"
                                        type="date"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm"
                                    />
                                </div>
                                <div class="flex items-end">
                                    <button
                                        type="button"
                                        class="w-full rounded-md bg-gray-900 px-3 py-2 text-xs font-bold text-yellow-400 hover:bg-gray-800"
                                        @click="generarCuotasMensuales"
                                    >
                                        Generar cuotas mensuales
                                    </button>
                                </div>
                            </div>

                            <div v-if="pagoLoteForm.cuotas.length" class="space-y-2">
                                <div
                                    v-for="(cuota, idx) in pagoLoteForm.cuotas"
                                    :key="idx"
                                    class="grid grid-cols-1 items-center gap-2 rounded border border-indigo-200 bg-white p-2.5 sm:grid-cols-12"
                                >
                                    <span class="font-mono text-xs font-bold text-gray-700 sm:col-span-2">Cuota #{{ idx + 1 }}</span>
                                    <div class="sm:col-span-5">
                                        <input
                                            v-model.number="cuota.monto"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            required
                                            class="block w-full rounded-md border-gray-300 font-mono text-xs"
                                        />
                                    </div>
                                    <div class="sm:col-span-5">
                                        <input
                                            v-model="cuota.fecha_vencimiento"
                                            type="date"
                                            required
                                            class="block w-full rounded-md border-gray-300 text-xs"
                                        />
                                    </div>
                                </div>
                                <p class="text-right text-xs font-bold" :class="Math.abs(sumaCuotasCredito - montoBaseSeleccionado) <= 0.05 ? 'text-emerald-700' : 'text-red-700'">
                                    Suma de cuotas: {{ formatoMoneda(sumaCuotasCredito) }} / Saldo objetivo: {{ formatoMoneda(montoBaseSeleccionado) }}
                                </p>
                            </div>
                        </div>

                        <div class="flex justify-end">
                            <button
                                type="submit"
                                :disabled="pagoLoteForm.processing"
                                class="rounded-lg bg-emerald-700 px-5 py-2 text-xs font-extrabold text-white shadow-xs transition hover:bg-emerald-800 disabled:opacity-50"
                            >
                                {{ pagoLoteForm.processing ? 'Registrando...' : 'Guardar y registrar pago' }}
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Historial de Pagos y Cuotas -->
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="border-b border-gray-200 bg-gray-50 px-4 py-3">
                        <h3 class="text-sm font-extrabold text-gray-900">
                            Historial de Pagos y Cuotas del Lote
                        </h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                <tr>
                                    <th class="px-3 py-2.5 text-left">Cuota / Modalidad</th>
                                    <th class="px-3 py-2.5 text-left">Alcance</th>
                                    <th class="px-3 py-2.5 text-right">Monto</th>
                                    <th class="px-3 py-2.5 text-left">Vencimiento</th>
                                    <th class="px-3 py-2.5 text-left">Fecha pago / Comprobante</th>
                                    <th class="px-3 py-2.5 text-center">Estado</th>
                                    <th class="px-3 py-2.5 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="p in pagos" :key="p.id" class="hover:bg-gray-50/80">
                                    <td class="px-3 py-2.5">
                                        <p class="font-bold text-gray-900">
                                            {{ p.numero_cuota ? `Cuota #${p.numero_cuota}` : 'Pago' }} · {{ etiquetaModalidad(p.modalidad) }}
                                        </p>
                                        <p v-if="p.nombre_pagador" class="text-[11px] text-gray-500">
                                            Pagador: {{ p.nombre_pagador }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5">
                                        <span
                                            v-if="p.id_vehiculo"
                                            class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400"
                                        >
                                            {{ p.id_vehiculo }}
                                        </span>
                                        <span v-else class="font-semibold text-gray-700">Lote completo</span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                        {{ formatoMoneda(p.monto) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-gray-700">
                                        {{ p.fecha_vencimiento_texto || '—' }}
                                    </td>
                                    <td class="px-3 py-2.5 text-gray-700">
                                        <p>{{ p.fecha_pago_texto || '—' }}</p>
                                        <p v-if="p.numero_comprobante" class="font-mono text-[10px] text-gray-500">
                                            Comp.: {{ p.numero_comprobante }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                        <span
                                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                            :class="claseBadgeEstado(p.estado_visual)"
                                        >
                                            {{ etiquetaEstado(p.estado_visual) }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                        <div class="inline-flex items-center gap-1.5">
                                            <button
                                                v-if="p.estado !== 'pagado'"
                                                type="button"
                                                class="rounded bg-emerald-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-800"
                                                @click="abrirModalSaldarCuota(p)"
                                            >
                                                Saldar cuota
                                            </button>
                                            <a
                                                v-if="p.comprobante_url"
                                                :href="p.comprobante_url"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="rounded border border-indigo-300 bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100"
                                            >
                                                Ver comprobante
                                            </a>
                                            <a
                                                v-if="p.comprobante_url"
                                                :href="`${p.comprobante_url}?download=1`"
                                                class="rounded border border-gray-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-50"
                                            >
                                                Descargar
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!pagos.length">
                                    <td colspan="7" class="px-4 py-8 text-center text-xs text-gray-500">
                                        Aún no se han registrado pagos ni cuotas para este lote.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Saldar Cuota Pendiente con LectorComprobanteForm -->
        <div
            v-if="cuotaASaldar"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalSaldarCuota"
        >
            <div class="flex max-h-[92vh] w-full max-w-2xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-yellow-400">
                            Saldar Cuota #{{ cuotaASaldar.numero_cuota || cuotaASaldar.id }} — {{ formatoMoneda(cuotaASaldar.monto) }}
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            Lote {{ lote.numero_lote }} · Vencimiento: {{ cuotaASaldar.fecha_vencimiento_texto || 'N/D' }}
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalSaldarCuota">
                        &times;
                    </button>
                </div>

                <form class="flex-1 space-y-4 overflow-y-auto p-5" @submit.prevent="confirmarSaldarCuota">
                    <LectorComprobanteForm
                        :form="saldarCuotaForm"
                        modulo="pagos_proveedores"
                        campo-monto="monto"
                        campo-archivo="comprobante"
                        :requerido="true"
                    />

                    <p v-if="saldarCuotaForm.errors.comprobante" class="text-xs font-bold text-red-600">
                        {{ saldarCuotaForm.errors.comprobante }}
                    </p>
                    <p v-if="saldarCuotaForm.errors.pago" class="text-xs font-bold text-red-600">
                        {{ saldarCuotaForm.errors.pago }}
                    </p>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalSaldarCuota"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="saldarCuotaForm.processing"
                            class="rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ saldarCuotaForm.processing ? 'Saldando...' : 'Confirmar pago de cuota' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
