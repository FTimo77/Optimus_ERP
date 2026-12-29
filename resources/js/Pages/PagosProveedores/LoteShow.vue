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
    const diaOriginal = base.getDate();
    base.setDate(1);
    base.setMonth(base.getMonth() + meses);
    const ultimoDia = new Date(base.getFullYear(), base.getMonth() + 1, 0).getDate();
    base.setDate(Math.min(diaOriginal, ultimoDia));
    return base.toISOString().slice(0, 10);
};

const saldoPendienteLoteReal = computed(() => {
    const total = Number(props.lote.total_lote ?? props.lote.monto_total ?? 0);
    const pagado = Number(props.lote.monto_pagado ?? 0);
    const calculado = Math.max(0, Number((total - pagado).toFixed(2)));
    return calculado <= 0.01 && total > 0 ? 0 : calculado;
});

const saldoVehiculoDinamico = (v) => {
    const total = Number(v.total_neto ?? v.total_factura ?? v.costo_adquisicion ?? 0);
    const pagado = Number(v.monto_pagado ?? 0);
    const calculado = Math.max(0, Number((total - pagado).toFixed(2)));
    return calculado <= 0.01 && total > 0 ? 0 : calculado;
};

const porcentajePagadoVehiculo = (v) => {
    const total = Number(v.total_neto ?? v.total_factura ?? v.costo_adquisicion ?? 0);
    const pagado = Number(v.monto_pagado ?? 0);
    if (total <= 0) return 0;
    return Math.min(100, Math.max(0, Math.round((pagado / total) * 100)));
};

const vehiculosDisponiblesPago = computed(() =>
    (props.vehiculos || []).filter(
        (v) => v.en_inventario && v.estado_pago_proveedor !== 'pagado' && saldoVehiculoDinamico(v) > 0.01,
    ),
);

// =========================================================================
// BLOQUE 2: APLICAR PAGO / ABONO + ASIGNACIÓN MANUAL POR VEHÍCULO
// =========================================================================
const pagoForm = useForm({
    tipo_registro: 'pago',
    modalidad: 'unificado',
    monto: saldoPendienteLoteReal.value > 0 ? saldoPendienteLoteReal.value : '',
    comprobante: null,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    asignaciones: [],
});

const asignacionesManuales = ref({});

const obtenerEstadoAsignacion = (placa) => {
    if (!asignacionesManuales.value[placa]) {
        asignacionesManuales.value[placa] = { seleccionado: false, monto: '' };
    }
    return asignacionesManuales.value[placa];
};

const toggleVehiculoAsignacion = (v) => {
    const st = obtenerEstadoAsignacion(v.id_vehiculo);
    st.seleccionado = !st.seleccionado;
    if (!st.seleccionado) {
        st.monto = '';
    }
};

const asignarSaldoTotalVehiculo = (v) => {
    const st = obtenerEstadoAsignacion(v.id_vehiculo);
    st.seleccionado = true;
    st.monto = saldoVehiculoDinamico(v).toFixed(2);
};

const limpiarAsignacionesManuales = () => {
    asignacionesManuales.value = {};
};

watch(saldoPendienteLoteReal, (nuevoSaldo) => {
    pagoForm.monto = nuevoSaldo > 0 ? nuevoSaldo : '';
    limpiarAsignacionesManuales();
});

const montoIngresadoPago = computed(() => {
    const num = Number(pagoForm.monto);
    return Number.isFinite(num) ? Number(num.toFixed(2)) : 0;
});

const listaAsignacionesActivas = computed(() => {
    const filas = [];
    for (const v of vehiculosDisponiblesPago.value) {
        const st = asignacionesManuales.value[v.id_vehiculo];
        if (!st || !st.seleccionado) continue;
        const montoNum = Number(st.monto);
        const montoRed = Number.isFinite(montoNum) ? Number(montoNum.toFixed(2)) : 0;
        const saldoVeh = saldoVehiculoDinamico(v);
        filas.push({
            vehiculo_id: v.id_vehiculo,
            monto: montoRed,
            saldo_vehiculo: saldoVeh,
            invalido_cero: montoRed <= 0,
            excede_saldo: montoRed > saldoVeh + 0.01,
        });
    }
    return filas;
});

const totalAsignadoManual = computed(() =>
    Number(
        listaAsignacionesActivas.value
            .reduce((acc, item) => acc + (item.monto > 0 ? item.monto : 0), 0)
            .toFixed(2),
    ),
);

const porAsignarManual = computed(() =>
    Number((montoIngresadoPago.value - totalAsignadoManual.value).toFixed(2)),
);

const excedeSaldoLotePago = computed(
    () => saldoPendienteLoteReal.value > 0 && montoIngresadoPago.value > saldoPendienteLoteReal.value + 0.01,
);

const errorAsignacionesManuales = computed(() => {
    if (!listaAsignacionesActivas.value.length) return '';
    const sinMonto = listaAsignacionesActivas.value.find((i) => i.invalido_cero);
    if (sinMonto) {
        return `Ingresa un monto mayor a $0.00 para el vehículo marcado ${sinMonto.vehiculo_id}.`;
    }
    const excedido = listaAsignacionesActivas.value.find((i) => i.excede_saldo);
    if (excedido) {
        return `El monto asignado a ${excedido.vehiculo_id} (${formatoMoneda(excedido.monto)}) supera su saldo pendiente (${formatoMoneda(excedido.saldo_vehiculo)}).`;
    }
    if (totalAsignadoManual.value > montoIngresadoPago.value + 0.01) {
        return `La suma asignada (${formatoMoneda(totalAsignadoManual.value)}) supera el monto del pago (${formatoMoneda(montoIngresadoPago.value)}).`;
    }
    return '';
});

const puedeGuardarPago = computed(
    () => !pagoForm.processing
        && saldoPendienteLoteReal.value > 0
        && montoIngresadoPago.value > 0
        && !excedeSaldoLotePago.value
        && !errorAsignacionesManuales.value,
);

const enviarPago = () => {
    if (!puedeGuardarPago.value) return;
    pagoForm.tipo_registro = 'pago';
    pagoForm.modalidad = 'unificado';
    pagoForm.asignaciones = listaAsignacionesActivas.value.map((i) => ({
        vehiculo_id: i.vehiculo_id,
        monto: i.monto,
    }));

    pagoForm.post(route('pagos-proveedores.lotes.pagos.store', props.lote.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            pagoForm.comprobante = null;
            pagoForm.nombre_pagador = '';
            pagoForm.numero_comprobante = '';
            pagoForm.datos_ocr_comprobante = '';
            pagoForm.asignaciones = [];
            limpiarAsignacionesManuales();
        },
    });
};

// =========================================================================
// BLOQUE 3A: CUOTAS / CRÉDITOS PENDIENTES (ABIERTAS SIN FECHA O CON FECHA)
// =========================================================================
const saldoSinProgramarLote = computed(() =>
    Number(props.lote.saldo_sin_programar ?? saldoPendienteLoteReal.value ?? 0),
);

const cuotaForm = useForm({
    tipo_registro: 'cuota',
    modalidad: 'unificado',
    id_vehiculo: '',
    cuotas: [
        {
            monto: saldoSinProgramarLote.value > 0 ? String(saldoSinProgramarLote.value) : '',
            fecha_vencimiento: '',
            es_cuota_abierta: true,
        },
    ],
});

const sumaCuotasProgramadas = computed(() =>
    Number(
        (cuotaForm.cuotas || [])
            .reduce((acc, c) => acc + (Number(c.monto) || 0), 0)
            .toFixed(2),
    ),
);

const saldoRestanteParaCuotas = computed(() =>
    Number((saldoPendienteLoteReal.value - sumaCuotasProgramadas.value).toFixed(2)),
);

const cuotasExcedenSaldo = computed(
    () => saldoPendienteLoteReal.value > 0 && sumaCuotasProgramadas.value > saldoPendienteLoteReal.value + 0.01,
);

const agregarCuotaPendiente = (comoAbierta = true) => {
    const ultimaFecha = cuotaForm.cuotas[cuotaForm.cuotas.length - 1]?.fecha_vencimiento || hoyIso;
    const sugerido = Math.max(0, Number((saldoSinProgramarLote.value - sumaCuotasProgramadas.value).toFixed(2)));
    cuotaForm.cuotas.push({
        monto: sugerido > 0 ? String(sugerido) : '',
        fecha_vencimiento: comoAbierta ? '' : (sumarMesesIso(ultimaFecha, 1) || hoyIso),
        es_cuota_abierta: Boolean(comoAbierta),
    });
};

const usarRemanenteEnCuotaAbierta = () => {
    const montoBase = saldoSinProgramarLote.value > 0 ? saldoSinProgramarLote.value : saldoPendienteLoteReal.value;
    cuotaForm.cuotas = [
        {
            monto: montoBase > 0 ? String(montoBase) : '',
            fecha_vencimiento: '',
            es_cuota_abierta: true,
        },
    ];
};

const toggleCuotaAbierta = (cuota) => {
    if (cuota.es_cuota_abierta) {
        cuota.fecha_vencimiento = '';
    } else if (!cuota.fecha_vencimiento) {
        cuota.fecha_vencimiento = sumarDiasIso(30);
    }
};

const eliminarCuotaPendiente = (index) => {
    if (cuotaForm.cuotas.length <= 1) return;
    cuotaForm.cuotas.splice(index, 1);
};

const puedeGuardarCuotas = computed(
    () => !cuotaForm.processing
        && saldoPendienteLoteReal.value > 0
        && cuotaForm.cuotas.length > 0
        && sumaCuotasProgramadas.value > 0
        && !cuotasExcedenSaldo.value
        && cuotaForm.cuotas.every((c) => Number(c.monto) > 0),
);

const enviarCuotasPendientes = () => {
    if (!puedeGuardarCuotas.value) return;
    cuotaForm.tipo_registro = 'cuota';
    cuotaForm.modalidad = 'unificado';
    cuotaForm.post(route('pagos-proveedores.lotes.pagos.store', props.lote.id), {
        preserveScroll: true,
        onSuccess: () => {
            cuotaForm.cuotas = [
                {
                    monto: '',
                    fecha_vencimiento: '',
                    es_cuota_abierta: true,
                },
            ];
            cuotaForm.id_vehiculo = '';
        },
    });
};

// =========================================================================
// HISTORIAL POR VEHÍCULO + MODAL SALDAR CUOTA EXISTENTE
// =========================================================================
const pagosAplicados = computed(() =>
    (props.pagos || []).filter((p) => p.estado === 'pagado'),
);
const cuotasPendientesLista = computed(() =>
    (props.pagos || []).filter((p) => p.estado !== 'pagado'),
);

const vehiculoHistorialActivo = ref(null);
const abrirHistorialVehiculo = (v) => {
    vehiculoHistorialActivo.value = v;
};
const cerrarHistorialVehiculo = () => {
    vehiculoHistorialActivo.value = null;
};

const cuotaASaldar = ref(null);
const asignacionesCuotaManuales = ref({});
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
    asignaciones: [],
});

const saldoCuotaObjetivo = computed(() =>
    cuotaASaldar.value
        ? Math.min(
            Number(cuotaASaldar.value.monto || 0),
            saldoPendienteLoteReal.value || Number(cuotaASaldar.value.monto || 0),
        )
        : 0,
);

const montoIngresadoCuota = computed(() => {
    const num = Number(saldarCuotaForm.monto);
    return Number.isFinite(num) ? Number(num.toFixed(2)) : 0;
});

const excedeSaldoCuota = computed(
    () => cuotaASaldar.value !== null
        && saldoCuotaObjetivo.value > 0
        && montoIngresadoCuota.value > saldoCuotaObjetivo.value + 0.01,
);

const esPagoParcialCuota = computed(
    () => cuotaASaldar.value !== null
        && saldoCuotaObjetivo.value > 0
        && montoIngresadoCuota.value > 0
        && montoIngresadoCuota.value < saldoCuotaObjetivo.value - 0.01,
);

const saldoRestanteTrasCuota = computed(() =>
    Math.max(0, Number((saldoCuotaObjetivo.value - montoIngresadoCuota.value).toFixed(2))),
);

const mostrarAsignacionManualCuota = computed(
    () => cuotaASaldar.value !== null
        && !cuotaASaldar.value.id_vehiculo
        && vehiculosDisponiblesPago.value.length > 0,
);

const obtenerEstadoAsignacionCuota = (placa) => {
    if (!asignacionesCuotaManuales.value[placa]) {
        asignacionesCuotaManuales.value[placa] = { seleccionado: false, monto: '' };
    }
    return asignacionesCuotaManuales.value[placa];
};

const toggleVehiculoAsignacionCuota = (v) => {
    const st = obtenerEstadoAsignacionCuota(v.id_vehiculo);
    st.seleccionado = !st.seleccionado;
    if (!st.seleccionado) {
        st.monto = '';
    }
};

const asignarSaldoTotalVehiculoCuota = (v) => {
    const st = obtenerEstadoAsignacionCuota(v.id_vehiculo);
    st.seleccionado = true;
    st.monto = saldoVehiculoDinamico(v).toFixed(2);
};

const listaAsignacionesCuotaActivas = computed(() => {
    if (!mostrarAsignacionManualCuota.value) return [];
    const filas = [];
    for (const v of vehiculosDisponiblesPago.value) {
        const st = asignacionesCuotaManuales.value[v.id_vehiculo];
        if (!st || !st.seleccionado) continue;
        const montoNum = Number(st.monto);
        const montoRed = Number.isFinite(montoNum) ? Number(montoNum.toFixed(2)) : 0;
        const saldoVeh = saldoVehiculoDinamico(v);
        filas.push({
            vehiculo_id: v.id_vehiculo,
            monto: montoRed,
            saldo_vehiculo: saldoVeh,
            invalido_cero: montoRed <= 0,
            excede_saldo: montoRed > saldoVeh + 0.01,
        });
    }
    return filas;
});

const totalAsignadoCuota = computed(() =>
    Number(
        listaAsignacionesCuotaActivas.value
            .reduce((acc, item) => acc + (item.monto > 0 ? item.monto : 0), 0)
            .toFixed(2),
    ),
);

const porAsignarCuota = computed(() =>
    Number((montoIngresadoCuota.value - totalAsignadoCuota.value).toFixed(2)),
);

const errorAsignacionesCuota = computed(() => {
    if (!mostrarAsignacionManualCuota.value || !listaAsignacionesCuotaActivas.value.length) return '';
    const sinMonto = listaAsignacionesCuotaActivas.value.find((i) => i.invalido_cero);
    if (sinMonto) {
        return `Ingresa un monto mayor a $0.00 para el vehículo marcado ${sinMonto.vehiculo_id}.`;
    }
    const excedido = listaAsignacionesCuotaActivas.value.find((i) => i.excede_saldo);
    if (excedido) {
        return `El monto asignado a ${excedido.vehiculo_id} (${formatoMoneda(excedido.monto)}) supera su saldo pendiente (${formatoMoneda(excedido.saldo_vehiculo)}).`;
    }
    if (totalAsignadoCuota.value > montoIngresadoCuota.value + 0.01) {
        return `La suma asignada (${formatoMoneda(totalAsignadoCuota.value)}) supera el monto del pago (${formatoMoneda(montoIngresadoCuota.value)}).`;
    }
    return '';
});

const puedeConfirmarCuota = computed(
    () => !saldarCuotaForm.processing
        && cuotaASaldar.value !== null
        && montoIngresadoCuota.value > 0
        && !excedeSaldoCuota.value
        && !errorAsignacionesCuota.value,
);

const abrirModalSaldarCuota = (pago) => {
    cuotaASaldar.value = pago;
    asignacionesCuotaManuales.value = {};
    saldarCuotaForm.reset();
    saldarCuotaForm.clearErrors();
    saldarCuotaForm.monto = Number(pago.monto || 0);
    saldarCuotaForm.fecha_comprobante = hoyIso;
};

const cerrarModalSaldarCuota = () => {
    if (saldarCuotaForm.processing) return;
    cuotaASaldar.value = null;
    asignacionesCuotaManuales.value = {};
};

const confirmarSaldarCuota = () => {
    if (!cuotaASaldar.value || !puedeConfirmarCuota.value) return;
    saldarCuotaForm.asignaciones = listaAsignacionesCuotaActivas.value.map((i) => ({
        vehiculo_id: i.vehiculo_id,
        monto: i.monto,
    }));
    saldarCuotaForm.post(
        route('pagos-proveedores.lotes.cuotas.saldar', [props.lote.id, cuotaASaldar.value.id]),
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                cuotaASaldar.value = null;
                asignacionesCuotaManuales.value = {};
                saldarCuotaForm.reset();
            },
        },
    );
};

// =========================================================================
// FORMATO Y ETIQUETAS
// =========================================================================
const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const etiquetaEstado = (estado) =>
    ({
        pagado: 'Pagado',
        parcialmente_pagado: 'Parcialmente pagado',
        parcial: 'Parcial',
        pendiente: 'Pendiente',
        pendiente_solicitud: 'Pendiente / Sin fecha fija',
        credito: 'A crédito',
        vencido: 'Vencido',
        proximo: 'Próximo a vencer',
    })[estado] || estado;

const claseBadgeEstado = (estado) => {
    if (estado === 'pagado') return 'border-emerald-300 bg-emerald-50 text-emerald-800';
    if (estado === 'vencido') return 'border-red-300 bg-red-50 text-red-800';
    if (estado === 'parcialmente_pagado' || estado === 'parcial' || estado === 'proximo') return 'border-amber-300 bg-amber-50 text-amber-900';
    if (estado === 'credito' || estado === 'pendiente_solicitud') return 'border-indigo-300 bg-indigo-50 text-indigo-800';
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
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-900 shadow-2xs"
                >
                    ✓ {{ success }}
                </div>
                <div
                    v-if="warning"
                    role="alert"
                    class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900 shadow-2xs"
                >
                    ⚠ {{ warning }}
                </div>

                <!-- ============================================================== -->
                <!-- BLOQUE 1: KPIs DEL LOTE + DESGLOSE FISCAL + VEHÍCULOS DEL LOTE -->
                <!-- ============================================================== -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">Total lote</p>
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
                        <p class="mt-0.5 text-[11px] text-emerald-700">{{ pagosAplicados.length }} comprobante(s) aplicado(s)</p>
                    </div>
                    <div
                        class="rounded-xl border p-4 shadow-sm"
                        :class="lote.saldo_pendiente > 0 ? 'border-red-200 bg-red-50/40' : 'border-emerald-200 bg-emerald-50/40'"
                    >
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-600">Saldo pendiente</p>
                        <p
                            class="mt-1 font-mono text-2xl font-extrabold"
                            :class="lote.saldo_pendiente > 0 ? 'text-red-700' : 'text-emerald-700'"
                        >
                            {{ formatoMoneda(lote.saldo_pendiente) }}
                        </p>
                        <p v-if="cuotasPendientesLista.length > 0" class="mt-0.5 text-[11px] text-amber-800">
                            {{ cuotasPendientesLista.length }} cuota(s) abierta(s)/pendiente(s)
                        </p>
                    </div>
                </div>

                <!-- Franja de Desglose Fiscal del Lote -->
                <div class="grid grid-cols-2 gap-3 rounded-xl border border-indigo-200 bg-indigo-50/50 p-3.5 text-xs sm:grid-cols-4">
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-gray-600">Subtotal Lote</span>
                        <span class="font-mono text-base font-extrabold text-gray-900">
                            {{ formatoMoneda(lote.total_subtotal_lote ?? lote.monto_total) }}
                        </span>
                    </div>
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-indigo-800">+ IVA Facturas</span>
                        <span v-if="lote.tiene_alguna_factura" class="font-mono text-base font-extrabold text-indigo-900">
                            {{ formatoMoneda(lote.total_iva_lote ?? 0) }}
                        </span>
                        <span
                            v-else
                            class="mt-1 inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-900"
                        >
                            Factura no subida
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

                <!-- Tabla de Vehículos del Lote -->
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="border-b border-gray-200 bg-gray-50 px-4 py-3">
                        <h3 class="text-sm font-extrabold text-gray-900">
                            Vehículos del Lote y Saldo Individual
                        </h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                <tr>
                                    <th class="px-3 py-2.5 text-left">Placa</th>
                                    <th class="px-3 py-2.5 text-left">Vehículo / Factura</th>
                                    <th class="px-3 py-2.5 text-right">Subtotal</th>
                                    <th class="px-3 py-2.5 text-right">IVA</th>
                                    <th class="px-3 py-2.5 text-right">Retención</th>
                                    <th class="px-3 py-2.5 text-right">Total</th>
                                    <th class="px-3 py-2.5 text-right">Pagado</th>
                                    <th class="px-3 py-2.5 text-right">Saldo</th>
                                    <th class="px-3 py-2.5 text-center">Avance / Estado</th>
                                    <th class="px-3 py-2.5 text-right">Historial</th>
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
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-gray-800">
                                        {{ formatoMoneda(v.subtotal ?? v.costo_adquisicion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono">
                                        <span
                                            v-if="!v.tiene_factura_subida"
                                            class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 font-sans text-[10px] font-bold text-amber-900"
                                        >
                                            Factura no subida
                                        </span>
                                        <span v-else class="font-semibold text-indigo-800">
                                            {{ formatoMoneda(v.iva ?? 0) }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-amber-800">
                                        {{ formatoMoneda(v.retencion ?? 0) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                        {{ formatoMoneda(v.total_neto ?? v.total_factura ?? v.costo_adquisicion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-emerald-700">
                                        {{ formatoMoneda(v.monto_pagado) }}
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold"
                                        :class="saldoVehiculoDinamico(v) > 0 ? 'text-red-700' : 'text-emerald-700'"
                                    >
                                        {{ formatoMoneda(saldoVehiculoDinamico(v)) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                        <span
                                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                            :class="claseBadgeEstado(v.estado_pago_proveedor)"
                                        >
                                            {{ etiquetaEstado(v.estado_pago_proveedor) }}
                                        </span>
                                        <div class="mx-auto mt-1 h-1.5 w-20 overflow-hidden rounded-full bg-gray-200">
                                            <div
                                                class="h-full rounded-full transition-all"
                                                :class="porcentajePagadoVehiculo(v) >= 100 ? 'bg-emerald-600' : 'bg-indigo-600'"
                                                :style="{ width: `${porcentajePagadoVehiculo(v)}%` }"
                                            />
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                        <button
                                            v-if="(v.historial_pagos || []).length > 0"
                                            type="button"
                                            class="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100"
                                            @click="abrirHistorialVehiculo(v)"
                                        >
                                            Ver pagos ({{ v.historial_pagos.length }})
                                        </button>
                                        <span v-else class="text-[11px] text-gray-400">Sin pagos</span>
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-gray-50 font-extrabold">
                                <tr>
                                    <td colspan="2" class="px-3 py-2.5 text-right text-gray-700">TOTAL DEL LOTE:</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-gray-900">{{ formatoMoneda(lote.total_subtotal_lote ?? lote.monto_total) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-indigo-900">
                                        <span v-if="lote.tiene_alguna_factura">{{ formatoMoneda(lote.total_iva_lote ?? 0) }}</span>
                                        <span v-else class="font-sans text-[10px] font-bold text-amber-800">Factura no subida</span>
                                    </td>
                                    <td class="px-3 py-2.5 text-right font-mono text-amber-900">{{ formatoMoneda(lote.total_retencion_lote ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-gray-950">{{ formatoMoneda(lote.total_lote ?? lote.monto_total) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-emerald-800">{{ formatoMoneda(lote.monto_pagado) }}</td>
                                    <td class="px-3 py-2.5 text-right font-mono text-red-700">{{ formatoMoneda(lote.total_saldo_lote ?? saldoPendienteLoteReal) }}</td>
                                    <td colspan="2" />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <!-- ============================================================== -->
                <!-- BLOQUE 2: APLICAR PAGO / ASIGNACIÓN MANUAL POR VEHÍCULO        -->
                <!-- ============================================================== -->
                <div v-if="saldoPendienteLoteReal > 0" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-3">
                        <div>
                            <h3 class="text-sm font-extrabold text-gray-900">
                                Aplicar Pago / Abono y Asignación Manual por Vehículo
                            </h3>
                            <p class="mt-0.5 text-xs text-gray-500">
                                Sube el comprobante privado, confirma el monto pagado y marca manualmente a qué vehículos aplicar el abono (sin reparto automático ni cascada).
                            </p>
                        </div>
                        <button
                            v-if="Math.abs(montoIngresadoPago - saldoPendienteLoteReal) > 0.01"
                            type="button"
                            class="rounded-md border border-slate-300 bg-slate-50 px-3 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-100"
                            @click="pagoForm.monto = saldoPendienteLoteReal"
                        >
                            Usar saldo completo ({{ formatoMoneda(saldoPendienteLoteReal) }})
                        </button>
                    </div>

                    <div v-if="Object.keys(pagoForm.errors).length" class="mt-3 rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-800">
                        <p v-for="(err, k) in pagoForm.errors" :key="k">{{ err }}</p>
                    </div>

                    <form class="mt-4 space-y-4" @submit.prevent="enviarPago">
                        <!-- Comprobante + Monto pagado -->
                        <LectorComprobanteForm
                            :form="pagoForm"
                            modulo="pagos_proveedores"
                            campo-monto="monto"
                            campo-archivo="comprobante"
                            :requerido="true"
                        />

                        <div
                            v-if="excedeSaldoLotePago"
                            role="alert"
                            class="rounded-lg border border-red-400 bg-red-50 px-3.5 py-2.5 text-xs font-bold text-red-800"
                        >
                            ⛔ El monto pagado ({{ formatoMoneda(montoIngresadoPago) }}) excede el saldo pendiente real del lote ({{ formatoMoneda(saldoPendienteLoteReal) }}).
                        </div>

                        <!-- Asignación manual por vehículo -->
                        <div
                            v-if="vehiculosDisponiblesPago.length > 0"
                            class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/40 p-4"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h4 class="text-xs font-extrabold uppercase tracking-wide text-indigo-950">
                                        Asignación manual a vehículos del lote
                                    </h4>
                                    <p class="text-[11px] text-indigo-900/80">
                                        Cada vehículo inicia desmarcado. Marca solo las unidades que deseas abonar; las no marcadas quedarán intactas.
                                    </p>
                                </div>
                                <button
                                    v-if="listaAsignacionesActivas.length > 0"
                                    type="button"
                                    class="rounded border border-gray-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-50"
                                    @click="limpiarAsignacionesManuales"
                                >
                                    Desmarcar todos
                                </button>
                            </div>

                            <!-- Barra en vivo: Monto pago | Asignado | Por asignar -->
                            <div class="grid grid-cols-1 gap-2 rounded-lg border border-indigo-200 bg-white p-3 text-xs sm:grid-cols-3">
                                <div>
                                    <span class="block text-[10px] font-bold uppercase text-gray-500">Monto pago</span>
                                    <span class="font-mono text-sm font-extrabold text-gray-900">
                                        {{ formatoMoneda(montoIngresadoPago) }}
                                    </span>
                                </div>
                                <div>
                                    <span class="block text-[10px] font-bold uppercase text-indigo-700">Asignado</span>
                                    <span
                                        class="font-mono text-sm font-extrabold"
                                        :class="totalAsignadoManual > montoIngresadoPago + 0.01 ? 'text-red-700' : 'text-indigo-900'"
                                    >
                                        {{ formatoMoneda(totalAsignadoManual) }}
                                    </span>
                                </div>
                                <div>
                                    <span class="block text-[10px] font-bold uppercase text-gray-500">Por asignar</span>
                                    <span
                                        class="font-mono text-sm font-extrabold"
                                        :class="
                                            porAsignarManual < -0.01
                                                ? 'text-red-700'
                                                : Math.abs(porAsignarManual) <= 0.01 && totalAsignadoManual > 0
                                                    ? 'text-emerald-700'
                                                    : 'text-amber-800'
                                        "
                                    >
                                        {{ formatoMoneda(porAsignarManual) }}
                                    </span>
                                </div>
                            </div>

                            <!-- Lista de vehículos con barra de progreso por unidad -->
                            <div class="space-y-2">
                                <div
                                    v-for="v in vehiculosDisponiblesPago"
                                    :key="`asig-${v.id_vehiculo}`"
                                    class="grid grid-cols-1 items-center gap-2.5 rounded-lg border bg-white p-3 text-xs sm:grid-cols-12"
                                    :class="obtenerEstadoAsignacion(v.id_vehiculo).seleccionado ? 'border-indigo-400 ring-1 ring-indigo-200' : 'border-gray-200'"
                                >
                                    <label class="flex cursor-pointer items-start gap-2.5 sm:col-span-5">
                                        <input
                                            type="checkbox"
                                            :checked="obtenerEstadoAsignacion(v.id_vehiculo).seleccionado"
                                            class="mt-0.5 h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                            @change="toggleVehiculoAsignacion(v)"
                                        />
                                        <div class="w-full min-w-0">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="rounded bg-gray-900 px-1.5 py-0.5 font-mono text-[11px] font-extrabold text-yellow-400">
                                                    {{ v.placa }}
                                                </span>
                                                <span class="font-semibold text-gray-800">{{ v.marca }} {{ v.modelo }}</span>
                                            </div>
                                            <div class="mt-1 flex items-center justify-between text-[10px] text-gray-500">
                                                <span>Pagado: <strong class="font-mono text-emerald-700">{{ formatoMoneda(v.monto_pagado) }}</strong></span>
                                                <span>Saldo: <strong class="font-mono text-red-700">{{ formatoMoneda(saldoVehiculoDinamico(v)) }}</strong></span>
                                            </div>
                                            <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-gray-200">
                                                <div
                                                    class="h-full rounded-full bg-indigo-600 transition-all"
                                                    :style="{ width: `${porcentajePagadoVehiculo(v)}%` }"
                                                />
                                            </div>
                                        </div>
                                    </label>

                                    <div class="sm:col-span-4">
                                        <input
                                            v-model="obtenerEstadoAsignacion(v.id_vehiculo).monto"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            :max="saldoVehiculoDinamico(v)"
                                            :disabled="!obtenerEstadoAsignacion(v.id_vehiculo).seleccionado"
                                            placeholder="Monto a aplicar ($)"
                                            class="block w-full rounded-md border-gray-300 font-mono text-xs shadow-2xs focus:border-indigo-500 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:bg-gray-100"
                                        />
                                    </div>

                                    <div class="flex justify-end sm:col-span-3">
                                        <button
                                            type="button"
                                            class="rounded-md border border-indigo-300 bg-indigo-50 px-2.5 py-1.5 text-[11px] font-bold text-indigo-800 transition hover:bg-indigo-100"
                                            @click="asignarSaldoTotalVehiculo(v)"
                                        >
                                            Saldo total ({{ formatoMoneda(saldoVehiculoDinamico(v)) }})
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <p
                                v-if="errorAsignacionesManuales"
                                role="alert"
                                class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-xs font-bold text-red-800"
                            >
                                ⛔ {{ errorAsignacionesManuales }}
                            </p>
                        </div>

                        <div class="flex justify-end">
                            <button
                                type="submit"
                                :disabled="!puedeGuardarPago"
                                class="rounded-lg bg-emerald-700 px-5 py-2.5 text-xs font-extrabold text-white shadow-xs transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {{ pagoForm.processing ? 'Registrando pago...' : 'Registrar pago y aplicar asignaciones' }}
                            </button>
                        </div>
                    </form>
                </div>

                <!-- ============================================================== -->
                <!-- BLOQUE 3: CUOTAS / CRÉDITOS PENDIENTES E HISTORIAL             -->
                <!-- ============================================================== -->
                <div class="space-y-5">
                    <!-- 3A. Registrar cuotas / saldos pendientes (sin fecha fija o con fecha) -->
                    <div v-if="saldoPendienteLoteReal > 0" class="rounded-xl border border-indigo-200 bg-white p-5 shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-3">
                            <div>
                                <h3 class="text-sm font-extrabold text-gray-900">
                                    Cuotas / Créditos pendientes (Remanente abierto o con fecha)
                                </h3>
                                <p class="mt-0.5 text-xs text-gray-500">
                                    Registra el saldo pendiente del lote o de una unidad como cuota abierta (sin fecha fija) o programada con fecha para subir su comprobante cuando el proveedor lo solicite.
                                </p>
                            </div>
                            <button
                                type="button"
                                class="rounded-md border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-900 hover:bg-indigo-100"
                                @click="usarRemanenteEnCuotaAbierta"
                            >
                                Usar remanente ({{ formatoMoneda(saldoSinProgramarLote > 0 ? saldoSinProgramarLote : saldoPendienteLoteReal) }})
                            </button>
                        </div>

                        <div v-if="Object.keys(cuotaForm.errors).length" class="mt-3 rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-800">
                            <p v-for="(err, k) in cuotaForm.errors" :key="k">{{ err }}</p>
                        </div>

                        <form class="mt-4 space-y-3" @submit.prevent="enviarCuotasPendientes">
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-indigo-200 bg-indigo-50/40 px-3.5 py-2.5 text-xs">
                                <div class="flex flex-wrap items-center gap-4">
                                    <span class="text-gray-600">
                                        Saldo pendiente lote:
                                        <strong class="font-mono text-gray-900">{{ formatoMoneda(saldoPendienteLoteReal) }}</strong>
                                    </span>
                                    <span class="text-gray-600">
                                        Total a registrar:
                                        <strong
                                            class="font-mono"
                                            :class="cuotasExcedenSaldo ? 'text-red-700' : 'text-indigo-900'"
                                        >
                                            {{ formatoMoneda(sumaCuotasProgramadas) }}
                                        </strong>
                                    </span>
                                    <span class="text-gray-600">
                                        Restante:
                                        <strong class="font-mono text-gray-800">{{ formatoMoneda(saldoRestanteParaCuotas) }}</strong>
                                    </span>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        class="rounded-md border border-indigo-300 bg-white px-2.5 py-1 text-xs font-bold text-indigo-900 hover:bg-indigo-50"
                                        @click="agregarCuotaPendiente(true)"
                                    >
                                        + Saldo abierto (sin fecha)
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-md bg-gray-900 px-2.5 py-1 text-xs font-bold text-yellow-400 hover:bg-gray-800"
                                        @click="agregarCuotaPendiente(false)"
                                    >
                                        + Cuota con fecha
                                    </button>
                                </div>
                            </div>

                            <div class="space-y-2">
                                <div
                                    v-for="(cuota, idx) in cuotaForm.cuotas"
                                    :key="`cuota-prog-${idx}`"
                                    class="grid grid-cols-1 items-end gap-3 rounded-lg border border-gray-200 bg-gray-50/50 p-3 sm:grid-cols-12"
                                >
                                    <div class="sm:col-span-2">
                                        <span class="inline-flex rounded bg-indigo-100 px-2.5 py-1 text-xs font-bold text-indigo-900">
                                            Cuota #{{ idx + 1 }}
                                        </span>
                                    </div>
                                    <div class="sm:col-span-3">
                                        <label class="block text-xs font-medium text-gray-700">Monto ($) *</label>
                                        <input
                                            v-model="cuota.monto"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            required
                                            placeholder="0.00"
                                            class="mt-1 block w-full rounded-md border-gray-300 bg-white font-mono text-sm shadow-2xs"
                                        />
                                    </div>
                                    <div class="sm:col-span-3">
                                        <label class="block text-xs font-medium text-gray-700">Fecha vencimiento (opcional)</label>
                                        <input
                                            v-model="cuota.fecha_vencimiento"
                                            type="date"
                                            :disabled="cuota.es_cuota_abierta"
                                            class="mt-1 block w-full rounded-md border-gray-300 bg-white text-xs shadow-2xs disabled:cursor-not-allowed disabled:bg-gray-100"
                                        />
                                    </div>
                                    <div class="sm:col-span-3">
                                        <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-indigo-200 bg-white px-2.5 py-2 text-[11px] font-bold text-indigo-900">
                                            <input
                                                v-model="cuota.es_cuota_abierta"
                                                type="checkbox"
                                                class="h-3.5 w-3.5 rounded border-indigo-400 text-indigo-600 focus:ring-indigo-500"
                                                @change="toggleCuotaAbierta(cuota)"
                                            />
                                            <span>Sin fecha fija</span>
                                        </label>
                                    </div>
                                    <div class="flex justify-end sm:col-span-1">
                                        <button
                                            v-if="cuotaForm.cuotas.length > 1"
                                            type="button"
                                            class="rounded bg-red-100 px-2.5 py-1.5 text-xs font-bold text-red-700 hover:bg-red-200"
                                            @click="eliminarCuotaPendiente(idx)"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <p v-if="cuotasExcedenSaldo" role="alert" class="text-xs font-bold text-red-700">
                                ⛔ La suma de las cuotas ({{ formatoMoneda(sumaCuotasProgramadas) }}) excede el saldo pendiente del lote ({{ formatoMoneda(saldoPendienteLoteReal) }}).
                            </p>

                            <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                                <div class="flex items-center gap-2 text-xs">
                                    <label for="cuota-vehiculo-opcional" class="font-semibold text-gray-600">Vincular a vehículo (opcional):</label>
                                    <select
                                        id="cuota-vehiculo-opcional"
                                        v-model="cuotaForm.id_vehiculo"
                                        class="rounded-md border-gray-300 text-xs shadow-2xs"
                                    >
                                        <option value="">A nivel de lote (asignar al pagar)</option>
                                        <option v-for="v in vehiculosDisponiblesPago" :key="`cv-${v.id_vehiculo}`" :value="v.id_vehiculo">
                                            {{ v.placa }} — Saldo {{ formatoMoneda(saldoVehiculoDinamico(v)) }}
                                        </option>
                                    </select>
                                </div>
                                <button
                                    type="submit"
                                    :disabled="!puedeGuardarCuotas"
                                    class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {{ cuotaForm.processing ? 'Guardando...' : 'Registrar cuota(s) pendiente(s)' }}
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- 3B. Historial Unificado de Comprobantes Aplicados y Cuotas Pendientes -->
                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
                            <h3 class="text-sm font-extrabold text-gray-900">
                                Historial de Comprobantes y Cuotas del Lote
                            </h3>
                            <div class="flex items-center gap-2 text-[11px] font-bold">
                                <span class="rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-emerald-800">
                                    Pagos aplicados: {{ pagosAplicados.length }}
                                </span>
                                <span class="rounded-full border border-indigo-300 bg-indigo-50 px-2.5 py-0.5 text-indigo-800">
                                    Cuotas abiertas / pendientes: {{ cuotasPendientesLista.length }}
                                </span>
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-900 text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                                    <tr>
                                        <th class="px-3 py-2.5 text-left">Registro</th>
                                        <th class="px-3 py-2.5 text-left">Vehículos asignados</th>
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
                                                {{ p.estado === 'pagado' ? `Pago #${p.id}` : `Cuota #${p.numero_cuota || p.id}` }}
                                            </p>
                                            <p v-if="p.nombre_pagador" class="text-[11px] text-gray-500">
                                                Pagador: {{ p.nombre_pagador }}
                                            </p>
                                        </td>
                                        <td class="px-3 py-2.5">
                                            <div v-if="(p.asignaciones || []).length > 0" class="flex flex-wrap gap-1">
                                                <span
                                                    v-for="asig in p.asignaciones"
                                                    :key="`${p.id}-${asig.vehiculo_id}`"
                                                    class="inline-flex items-center gap-1 rounded bg-gray-900 px-2 py-0.5 font-mono text-[10px] font-bold text-yellow-400"
                                                >
                                                    {{ asig.vehiculo_id }}: {{ formatoMoneda(asig.monto) }}
                                                </span>
                                                <span
                                                    v-if="Number(p.monto_sin_asignar || 0) > 0.01"
                                                    class="inline-flex items-center rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900"
                                                >
                                                    Sin asignar: {{ formatoMoneda(p.monto_sin_asignar) }}
                                                </span>
                                            </div>
                                            <span
                                                v-else-if="p.id_vehiculo"
                                                class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400"
                                            >
                                                {{ p.id_vehiculo }}
                                            </span>
                                            <span v-else class="text-gray-500">Pendiente asignar al pagar</span>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                            {{ formatoMoneda(p.monto) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-gray-700">
                                            <span v-if="p.fecha_vencimiento_texto">{{ p.fecha_vencimiento_texto }}</span>
                                            <span
                                                v-else-if="p.es_cuota_abierta"
                                                class="inline-flex rounded-full border border-indigo-300 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-800"
                                            >
                                                Sin fecha fija
                                            </span>
                                            <span v-else class="text-gray-400">—</span>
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
                                                    Saldar / Subir comprobante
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
        </div>

        <!-- Modal Saldar Cuota Existente con Comprobante Privado + Asignación Manual -->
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
                            Lote {{ lote.numero_lote }} · Vencimiento: {{ cuotaASaldar.fecha_vencimiento_texto || 'Sin fecha fija' }}
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalSaldarCuota">
                        &times;
                    </button>
                </div>

                <form class="flex-1 space-y-4 overflow-y-auto p-5" @submit.prevent="confirmarSaldarCuota">
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs">
                        <p class="font-extrabold text-slate-900">
                            Saldo pendiente de esta cuota:
                            <span class="font-mono text-sm text-red-700">{{ formatoMoneda(saldoCuotaObjetivo) }}</span>
                        </p>
                    </div>

                    <LectorComprobanteForm
                        :form="saldarCuotaForm"
                        modulo="pagos_proveedores"
                        campo-monto="monto"
                        campo-archivo="comprobante"
                        :requerido="true"
                    />

                    <div
                        v-if="excedeSaldoCuota"
                        role="alert"
                        class="rounded-lg border border-red-400 bg-red-50 px-3.5 py-2.5 text-xs font-bold text-red-800"
                    >
                        ⛔ El monto excede el saldo pendiente de la cuota ({{ formatoMoneda(saldoCuotaObjetivo) }}).
                    </div>
                    <div
                        v-else-if="esPagoParcialCuota"
                        class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs font-semibold text-amber-900"
                    >
                        ⚠ Pago parcial: quedará un saldo pendiente de <strong>{{ formatoMoneda(saldoRestanteTrasCuota) }}</strong> en esta cuota.
                    </div>

                    <!-- Asignación manual por vehículo al saldar cuota de lote -->
                    <div
                        v-if="mostrarAsignacionManualCuota"
                        class="space-y-2.5 rounded-xl border border-indigo-200 bg-indigo-50/40 p-3.5"
                    >
                        <div>
                            <h4 class="text-xs font-extrabold uppercase tracking-wide text-indigo-950">
                                Asignación manual por vehículo
                            </h4>
                            <p class="text-[11px] text-indigo-900/80">
                                Marca los vehículos a los que aplicas este pago. Las unidades no marcadas permanecerán intactas.
                            </p>
                        </div>

                        <div class="grid grid-cols-3 gap-2 rounded-lg border border-indigo-200 bg-white p-2.5 text-xs">
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-gray-500">Monto pago</span>
                                <span class="font-mono font-extrabold text-gray-900">{{ formatoMoneda(montoIngresadoCuota) }}</span>
                            </div>
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-indigo-700">Asignado</span>
                                <span class="font-mono font-extrabold" :class="totalAsignadoCuota > montoIngresadoCuota + 0.01 ? 'text-red-700' : 'text-indigo-900'">
                                    {{ formatoMoneda(totalAsignadoCuota) }}
                                </span>
                            </div>
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-gray-500">Por asignar</span>
                                <span class="font-mono font-extrabold" :class="porAsignarCuota < -0.01 ? 'text-red-700' : 'text-amber-800'">
                                    {{ formatoMoneda(porAsignarCuota) }}
                                </span>
                            </div>
                        </div>

                        <div class="max-h-48 space-y-1.5 overflow-y-auto pr-1">
                            <div
                                v-for="v in vehiculosDisponiblesPago"
                                :key="`cuota-asig-${v.id_vehiculo}`"
                                class="grid grid-cols-1 items-center gap-2 rounded-md border bg-white p-2 text-xs sm:grid-cols-12"
                                :class="obtenerEstadoAsignacionCuota(v.id_vehiculo).seleccionado ? 'border-indigo-400' : 'border-gray-200'"
                            >
                                <label class="flex cursor-pointer items-center gap-2 sm:col-span-5">
                                    <input
                                        type="checkbox"
                                        :checked="obtenerEstadoAsignacionCuota(v.id_vehiculo).seleccionado"
                                        class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                        @change="toggleVehiculoAsignacionCuota(v)"
                                    />
                                    <div>
                                        <span class="font-mono font-extrabold text-gray-900">{{ v.placa }}</span>
                                        <span class="block text-[10px] text-red-700">Saldo: {{ formatoMoneda(saldoVehiculoDinamico(v)) }}</span>
                                    </div>
                                </label>
                                <div class="sm:col-span-4">
                                    <input
                                        v-model="obtenerEstadoAsignacionCuota(v.id_vehiculo).monto"
                                        type="number"
                                        step="0.01"
                                        min="0.01"
                                        :max="saldoVehiculoDinamico(v)"
                                        :disabled="!obtenerEstadoAsignacionCuota(v.id_vehiculo).seleccionado"
                                        placeholder="0.00"
                                        class="block w-full rounded border-gray-300 font-mono text-xs disabled:bg-gray-100"
                                    />
                                </div>
                                <div class="flex justify-end sm:col-span-3">
                                    <button
                                        type="button"
                                        class="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-[10px] font-bold text-indigo-800 hover:bg-indigo-100"
                                        @click="asignarSaldoTotalVehiculoCuota(v)"
                                    >
                                        Saldo total
                                    </button>
                                </div>
                            </div>
                        </div>

                        <p v-if="errorAsignacionesCuota" role="alert" class="text-xs font-bold text-red-700">
                            ⛔ {{ errorAsignacionesCuota }}
                        </p>
                    </div>

                    <p v-if="saldarCuotaForm.errors.asignaciones" class="text-xs font-bold text-red-600">
                        {{ saldarCuotaForm.errors.asignaciones }}
                    </p>
                    <p v-if="saldarCuotaForm.errors.monto" class="text-xs font-bold text-red-600">
                        {{ saldarCuotaForm.errors.monto }}
                    </p>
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
                            :disabled="!puedeConfirmarCuota"
                            class="rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ saldarCuotaForm.processing ? 'Saldando...' : 'Confirmar pago de cuota' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Historial de Pagos / Cuotas Asignadas al Vehículo -->
        <div
            v-if="vehiculoHistorialActivo"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarHistorialVehiculo"
        >
            <div class="flex max-h-[88vh] w-full max-w-2xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-yellow-400">
                            Historial de Pagos — {{ vehiculoHistorialActivo.placa }}
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            {{ vehiculoHistorialActivo.marca }} {{ vehiculoHistorialActivo.modelo }} · Total: {{ formatoMoneda(vehiculoHistorialActivo.total_neto) }} · Pagado: {{ formatoMoneda(vehiculoHistorialActivo.monto_pagado) }} · Saldo: {{ formatoMoneda(saldoVehiculoDinamico(vehiculoHistorialActivo)) }}
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarHistorialVehiculo">
                        &times;
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto p-5">
                    <table class="min-w-full divide-y divide-gray-200 text-xs">
                        <thead class="bg-gray-100 text-[10px] font-bold uppercase text-gray-600">
                            <tr>
                                <th class="px-2.5 py-2 text-left">Pago / Cuota</th>
                                <th class="px-2.5 py-2 text-right">Asignado</th>
                                <th class="px-2.5 py-2 text-left">Fecha / Venc.</th>
                                <th class="px-2.5 py-2 text-center">Estado</th>
                                <th class="px-2.5 py-2 text-right">Comprobante</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="(h, i) in vehiculoHistorialActivo.historial_pagos" :key="`hv-${h.pago_id}-${i}`">
                                <td class="px-2.5 py-2">
                                    <p class="font-bold text-gray-900">
                                        {{ h.estado === 'pagado' ? `Pago #${h.pago_id}` : `Cuota #${h.numero_cuota || h.pago_id}` }}
                                    </p>
                                    <p v-if="h.numero_comprobante" class="font-mono text-[10px] text-gray-500">
                                        Comp.: {{ h.numero_comprobante }}
                                    </p>
                                </td>
                                <td class="whitespace-nowrap px-2.5 py-2 text-right font-mono font-extrabold text-emerald-800">
                                    {{ formatoMoneda(h.monto_asignado) }}
                                </td>
                                <td class="whitespace-nowrap px-2.5 py-2 text-gray-700">
                                    <span v-if="h.fecha_pago_texto">Pagado: {{ h.fecha_pago_texto }}</span>
                                    <span v-else-if="h.fecha_vencimiento_texto">Vence: {{ h.fecha_vencimiento_texto }}</span>
                                    <span v-else class="italic text-indigo-700">Sin fecha fija</span>
                                </td>
                                <td class="whitespace-nowrap px-2.5 py-2 text-center">
                                    <span
                                        class="inline-flex rounded-full border px-2 py-0.5 text-[10px] font-bold"
                                        :class="claseBadgeEstado(h.estado)"
                                    >
                                        {{ etiquetaEstado(h.estado) }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-2.5 py-2 text-right">
                                    <a
                                        v-if="h.comprobante_url"
                                        :href="h.comprobante_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="rounded border border-indigo-300 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-800 hover:bg-indigo-100"
                                    >
                                        Ver
                                    </a>
                                    <span v-else class="text-gray-400">—</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end border-t border-gray-100 px-5 py-3">
                    <button
                        type="button"
                        class="rounded-md bg-gray-900 px-4 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800"
                        @click="cerrarHistorialVehiculo"
                    >
                        Cerrar
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
