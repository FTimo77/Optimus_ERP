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
    notariasAnticipos: {
        type: Array,
        default: () => [],
    },
    ivaVigente: {
        type: Number,
        default: 15,
    },
    retencionesIr: {
        type: Array,
        default: () => [],
    },
    retencionesIva: {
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
    porcentaje_iva: props.ivaVigente,
    valor_iva: 0,
    total_factura: 0,
    retencion_ir_id: null,
    retencion_iva_id: null,
    actualizar_retencion_proveedor: false,
    datos_ocr_json: '',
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
    pagoForm.porcentaje_iva = props.ivaVigente;
    pagoForm.retencion_ir_id = orden.proveedor_retencion_ir_id ? Number(orden.proveedor_retencion_ir_id) : null;
    pagoForm.retencion_iva_id = orden.proveedor_retencion_iva_id ? Number(orden.proveedor_retencion_iva_id) : null;
    pagoForm.razon_social_emisor = orden.proveedor_nombre || '';
    pagoForm.monto_pago = Number(orden.monto || 0) > 0 ? Number(orden.monto).toFixed(2) : '';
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

const ordenEditarMontoActiva = ref(null);
const editarMontoForm = useForm({
    monto: '',
    observaciones: '',
});

const abrirModalEditarMonto = (orden) => {
    if (orden.estado !== 'pendiente') return;
    ordenEditarMontoActiva.value = orden;
    editarMontoForm.reset();
    editarMontoForm.clearErrors();
    editarMontoForm.monto = Number(orden.monto || 0).toFixed(2);
    editarMontoForm.observaciones = '';
};

const cerrarModalEditarMonto = () => {
    if (editarMontoForm.processing) return;
    ordenEditarMontoActiva.value = null;
    editarMontoForm.clearErrors();
};

const confirmarEditarMonto = () => {
    if (!ordenEditarMontoActiva.value) return;
    editarMontoForm.patch(route('pagos-proveedores.monto.update', ordenEditarMontoActiva.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            ordenEditarMontoActiva.value = null;
            editarMontoForm.reset();
        },
    });
};

const tieneReferenciaDistinta = (orden) =>
    orden.monto_referencia !== null
    && orden.monto_referencia !== undefined
    && Math.abs(Number(orden.monto_referencia) - Number(orden.monto || 0)) > 0.009;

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

// ============================================================
// Pago por Lote de Notaría (múltiples órdenes de la misma notaría)
// ============================================================
const ordenesSeleccionadasIds = ref([]);

const ordenesSeleccionadasObjects = computed(() =>
    ordenesOperativas.value.filter(
        (o) => ordenesSeleccionadasIds.value.includes(o.id)
            && o.estado === 'pendiente'
            && o.notaria_id !== null,
    ),
);

const notariaSeleccionadaId = computed(() =>
    ordenesSeleccionadasObjects.value.length > 0
        ? Number(ordenesSeleccionadasObjects.value[0].notaria_id)
        : null,
);

const notariaSeleccionadaInfo = computed(() => {
    if (notariaSeleccionadaId.value === null) return null;
    return (props.notariasAnticipos || []).find((n) => Number(n.id) === notariaSeleccionadaId.value) || null;
});

const totalLoteNotariaSeleccionado = computed(() =>
    Number(
        ordenesSeleccionadasObjects.value
            .reduce((acc, o) => acc + Number(o.monto || 0), 0)
            .toFixed(2),
    ),
);

const saldoFavorNotariaSeleccionada = computed(() =>
    Number(notariaSeleccionadaInfo.value?.saldo_disponible || 0),
);

const puedeSeleccionarOrdenNotaria = (orden) => {
    if (orden.estado !== 'pendiente' || !orden.notaria_id) return false;
    if (notariaSeleccionadaId.value === null) return true;
    return Number(orden.notaria_id) === notariaSeleccionadaId.value;
};

const toggleSeleccionOrden = (orden) => {
    if (!puedeSeleccionarOrdenNotaria(orden)) return;
    const idx = ordenesSeleccionadasIds.value.indexOf(orden.id);
    if (idx === -1) {
        ordenesSeleccionadasIds.value.push(orden.id);
    } else {
        ordenesSeleccionadasIds.value.splice(idx, 1);
    }
};

const limpiarSeleccionNotaria = () => {
    ordenesSeleccionadasIds.value = [];
};

const modalPagoLoteNotariaAbierto = ref(false);
const loteNotariaForm = useForm({
    orden_ids: [],
    aplicar_anticipo: false,
    comprobante_pago: null,
    archivo_factura: null,
    numero_factura: '',
    clave_acceso_sri: '',
    fecha_emision_factura: '',
    ruc_emisor: '',
    razon_social_emisor: '',
    subtotal_0: 0,
    subtotal_iva: 0,
    porcentaje_iva: props.ivaVigente,
    valor_iva: 0,
    total_factura: 0,
    retencion_ir_id: null,
    retencion_iva_id: null,
    actualizar_retencion_proveedor: false,
    datos_ocr_json: '',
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

const porcentajeIrLoteNotaria = computed(() => {
    const id = Number(loteNotariaForm.retencion_ir_id || 0);
    if (!id) return 0;
    const f = (props.retencionesIr || []).find((r) => Number(r.id) === id);
    return f ? Number(f.porcentaje || 0) : 0;
});

const porcentajeIvaRetLoteNotaria = computed(() => {
    const id = Number(loteNotariaForm.retencion_iva_id || 0);
    if (!id) return 0;
    const f = (props.retencionesIva || []).find((r) => Number(r.id) === id);
    return f ? Number(f.porcentaje || 0) : 0;
});

const baseTotalLoteNotariaConFactura = computed(() => {
    const totalFac = Number(loteNotariaForm.total_factura || 0);
    if (totalFac > 0) {
        const baseIr = Math.max(0, Number(loteNotariaForm.subtotal_0 || 0)) + Math.max(0, Number(loteNotariaForm.subtotal_iva || 0));
        const valIr = Number(((baseIr * porcentajeIrLoteNotaria.value) / 100).toFixed(2));
        const valRetIva = Number(((Math.max(0, Number(loteNotariaForm.valor_iva || 0)) * porcentajeIvaRetLoteNotaria.value) / 100).toFixed(2));
        return Math.max(0, Number((totalFac - valIr - valRetIva).toFixed(2)));
    }
    return totalLoteNotariaSeleccionado.value;
});

const anticipoAAplicarLoteNotaria = computed(() => {
    if (!loteNotariaForm.aplicar_anticipo) return 0;
    return Number(
        Math.min(saldoFavorNotariaSeleccionada.value, baseTotalLoteNotariaConFactura.value).toFixed(2),
    );
});

const netoTransferirLoteNotaria = computed(() =>
    Math.max(0, Number((baseTotalLoteNotariaConFactura.value - anticipoAAplicarLoteNotaria.value).toFixed(2))),
);

const abrirModalPagoLoteNotaria = () => {
    if (!ordenesSeleccionadasObjects.value.length) return;
    loteNotariaForm.reset();
    loteNotariaForm.clearErrors();
    loteNotariaForm.porcentaje_iva = props.ivaVigente;
    loteNotariaForm.retencion_ir_id = notariaSeleccionadaInfo.value?.retencion_ir_id
        ? Number(notariaSeleccionadaInfo.value.retencion_ir_id)
        : null;
    loteNotariaForm.retencion_iva_id = notariaSeleccionadaInfo.value?.retencion_iva_id
        ? Number(notariaSeleccionadaInfo.value.retencion_iva_id)
        : null;
    loteNotariaForm.razon_social_emisor = notariaSeleccionadaInfo.value?.nombre
        || ordenesSeleccionadasObjects.value[0]?.proveedor_nombre
        || '';
    loteNotariaForm.orden_ids = ordenesSeleccionadasObjects.value.map((o) => o.id);
    loteNotariaForm.aplicar_anticipo = saldoFavorNotariaSeleccionada.value > 0;
    loteNotariaForm.monto_pago = netoTransferirLoteNotaria.value.toFixed(2);
    modalPagoLoteNotariaAbierto.value = true;
};

const cerrarModalPagoLoteNotaria = () => {
    if (loteNotariaForm.processing) return;
    modalPagoLoteNotariaAbierto.value = false;
    loteNotariaForm.clearErrors();
};

const confirmarPagoLoteNotaria = () => {
    loteNotariaForm.orden_ids = ordenesSeleccionadasObjects.value.map((o) => o.id);
    loteNotariaForm.post(route('pagos-proveedores.notarias.pagar-lote'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            modalPagoLoteNotariaAbierto.value = false;
            ordenesSeleccionadasIds.value = [];
            loteNotariaForm.reset();
        },
    });
};

// ============================================================
// Valor a favor (Anticipos) para Notarías
// ============================================================
const notariasConSaldoFavor = computed(() =>
    (props.notariasAnticipos || []).filter((n) => Number(n.saldo_disponible || 0) > 0),
);

const modalAnticipoAbierto = ref(false);
const inputComprobanteAnticipo = ref(null);
const anticipoForm = useForm({
    notaria_id: '',
    monto: '',
    descripcion: '',
    comprobante: null,
});

const abrirModalAnticipo = (notariaIdPreseleccionada = '') => {
    anticipoForm.reset();
    anticipoForm.clearErrors();
    anticipoForm.notaria_id = notariaIdPreseleccionada ? String(notariaIdPreseleccionada) : (props.notariasAnticipos[0]?.id ? String(props.notariasAnticipos[0].id) : '');
    if (inputComprobanteAnticipo.value) inputComprobanteAnticipo.value.value = '';
    modalAnticipoAbierto.value = true;
};

const cerrarModalAnticipo = () => {
    if (anticipoForm.processing) return;
    modalAnticipoAbierto.value = false;
    anticipoForm.clearErrors();
};

const guardarAnticipoNotaria = () => {
    anticipoForm.post(route('pagos-proveedores.notarias.anticipos.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            modalAnticipoAbierto.value = false;
            anticipoForm.reset();
            if (inputComprobanteAnticipo.value) inputComprobanteAnticipo.value.value = '';
        },
    });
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
                                        <th class="px-3 py-2.5 text-right">IVA</th>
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
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono">
                                            <span
                                                v-if="!lote.tiene_alguna_factura"
                                                class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 font-sans text-[10px] font-bold text-amber-900"
                                            >
                                                Factura no subida
                                            </span>
                                            <div v-else class="inline-flex flex-col items-end">
                                                <span class="font-semibold text-indigo-800">
                                                    {{ formatoMoneda(lote.total_iva_lote ?? 0) }}
                                                </span>
                                                <span
                                                    v-if="!lote.tiene_facturas_completas"
                                                    class="mt-0.5 rounded bg-amber-100 px-1.5 py-0.2 font-sans text-[9px] font-bold text-amber-900"
                                                >
                                                    Falta factura
                                                </span>
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold text-gray-900">
                                            {{ formatoMoneda(lote.total_lote ?? lote.monto_total) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-semibold text-emerald-700">
                                            {{ formatoMoneda(lote.monto_pagado) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold" :class="(lote.total_saldo_lote ?? lote.saldo_pendiente) > 0 ? 'text-red-700' : 'text-emerald-700'">
                                            {{ formatoMoneda(lote.total_saldo_lote ?? lote.saldo_pendiente) }}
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
                                        <td colspan="10" class="px-4 py-10 text-center text-xs text-gray-500">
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

                <!-- Aviso informativo + Saldos a favor de notarías -->
                <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-950 shadow-2xs">
                    <div class="space-y-1.5">
                        <p class="font-semibold">
                            ℹ️ <strong>El valor mostrado de la notaría es una tarifa de referencia.</strong> El monto a pagar es editable antes de registrar el pago. También puedes seleccionar <strong>varias órdenes pendientes de la misma notaría</strong> para saldarlas en un solo pago por lote.
                        </p>
                        <div v-if="notariasConSaldoFavor.length" class="flex flex-wrap items-center gap-1.5">
                            <span class="text-[11px] font-bold text-emerald-900">Saldos a favor disponibles:</span>
                            <span
                                v-for="n in notariasConSaldoFavor"
                                :key="n.id"
                                class="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-900"
                            >
                                {{ n.nombre }}: <span class="font-mono">{{ formatoMoneda(n.saldo_disponible) }}</span>
                            </span>
                        </div>
                    </div>
                    <button
                        v-if="notariasAnticipos.length"
                        type="button"
                        class="shrink-0 rounded-lg bg-emerald-700 px-3 py-1.5 text-[11px] font-bold text-white shadow-xs transition hover:bg-emerald-800"
                        @click="abrirModalAnticipo()"
                    >
                        + Registrar saldo a favor (Notaría)
                    </button>
                </div>

                <!-- Barra contextual de Pago por Lote de Notaría -->
                <div
                    v-if="ordenesSeleccionadasObjects.length > 0"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border-2 border-indigo-400 bg-indigo-50 px-4 py-3 text-xs text-indigo-950 shadow-sm"
                >
                    <div class="space-y-0.5">
                        <p class="font-extrabold">
                            {{ ordenesSeleccionadasObjects.length }} orden(es) seleccionada(s) — {{ notariaSeleccionadaInfo?.nombre || ordenesSeleccionadasObjects[0]?.proveedor_nombre }}
                        </p>
                        <p>
                            Total a pagar en lote:
                            <strong class="font-mono text-sm text-indigo-900">{{ formatoMoneda(totalLoteNotariaSeleccionado) }}</strong>
                            <span v-if="saldoFavorNotariaSeleccionada > 0" class="ms-2 font-bold text-emerald-800">
                                · Saldo a favor disponible: {{ formatoMoneda(saldoFavorNotariaSeleccionada) }}
                            </span>
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-[11px] font-semibold text-gray-700 hover:bg-gray-50"
                            @click="limpiarSeleccionNotaria"
                        >
                            Limpiar selección
                        </button>
                        <button
                            type="button"
                            class="rounded-lg bg-gray-900 px-3.5 py-1.5 text-[11px] font-extrabold text-yellow-400 shadow-xs hover:bg-gray-800"
                            @click="abrirModalPagoLoteNotaria"
                        >
                            Pagar lote seleccionado ({{ ordenesSeleccionadasObjects.length }}) →
                        </button>
                    </div>
                </div>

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
                                    <th class="px-2 py-2.5 text-center" title="Selecciona varias órdenes pendientes de la misma notaría para pagarlas en lote">
                                        Lote
                                    </th>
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
                                <tr
                                    v-for="orden in ordenesOperativas"
                                    :key="orden.id"
                                    class="hover:bg-gray-50/80"
                                    :class="ordenesSeleccionadasIds.includes(orden.id) ? 'bg-indigo-50/60' : ''"
                                >
                                    <td class="whitespace-nowrap px-2 py-2.5 text-center">
                                        <input
                                            v-if="orden.estado === 'pendiente' && orden.notaria_id"
                                            type="checkbox"
                                            :checked="ordenesSeleccionadasIds.includes(orden.id)"
                                            :disabled="!puedeSeleccionarOrdenNotaria(orden)"
                                            :title="
                                                puedeSeleccionarOrdenNotaria(orden)
                                                    ? 'Seleccionar para pago en lote de esta notaría'
                                                    : 'Solo puedes agrupar órdenes pendientes de la misma notaría'
                                            "
                                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-40"
                                            @change="toggleSeleccionOrden(orden)"
                                        />
                                        <span v-else class="text-gray-300">—</span>
                                    </td>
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
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <p class="font-semibold text-gray-900">{{ orden.concepto }}</p>
                                            <span
                                                v-if="orden.categoria_pago === 'matricula'"
                                                class="inline-flex items-center rounded-full border border-sky-300 bg-sky-50 px-2 py-0.2 text-[9px] font-extrabold uppercase text-sky-800"
                                            >
                                                🪪 Matrícula
                                            </span>
                                        </div>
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
                                        <div>{{ formatoMoneda(orden.subtotal) }}</div>
                                        <div
                                            v-if="orden.tiene_factura_subida && (Number(orden.subtotal_0 || 0) > 0 && Number(orden.subtotal_iva || 0) > 0)"
                                            class="text-[10px] text-gray-400"
                                        >
                                            0%: {{ formatoMoneda(orden.subtotal_0) }} · Grav.: {{ formatoMoneda(orden.subtotal_iva) }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono">
                                        <span
                                            v-if="!orden.tiene_factura_subida"
                                            class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 font-sans text-[10px] font-bold text-amber-900"
                                        >
                                            Factura no subida
                                        </span>
                                        <span v-else class="text-indigo-800">
                                            {{ formatoMoneda(orden.iva) }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-amber-800">
                                        {{ formatoMoneda(orden.retencion) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                        <div class="inline-flex flex-col items-end">
                                            <div class="inline-flex items-center gap-1.5">
                                                <span>{{ formatoMoneda(orden.monto) }}</span>
                                                <button
                                                    v-if="orden.estado === 'pendiente'"
                                                    type="button"
                                                    title="Editar monto a pagar según factura de notaría / cantidad de hojas"
                                                    class="inline-flex items-center gap-1 rounded border border-amber-300 bg-amber-50 px-1.5 py-0.5 font-sans text-[10px] font-bold text-amber-900 transition hover:bg-amber-100"
                                                    @click="abrirModalEditarMonto(orden)"
                                                >
                                                    <span>✏️</span>
                                                    <span>Editar monto</span>
                                                </button>
                                            </div>
                                            <span
                                                v-if="tieneReferenciaDistinta(orden)"
                                                class="mt-0.5 font-mono text-[10px] font-normal text-gray-500"
                                            >
                                                Ref.: {{ formatoMoneda(orden.monto_referencia) }}
                                            </span>
                                        </div>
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
                                                v-if="orden.factura_url"
                                                :href="orden.factura_url"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="rounded border border-purple-300 bg-purple-50 px-2.5 py-1 text-[11px] font-bold text-purple-800 hover:bg-purple-100"
                                            >
                                                Ver factura
                                            </a>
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
                                    <td colspan="12" class="px-4 py-10 text-center text-xs text-gray-500">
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
            <div class="w-full max-w-2xl overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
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

                <form class="max-h-[82vh] space-y-4 overflow-y-auto p-5" @submit.prevent="confirmarPago">
                    <LectorFacturaIA
                        :form="pagoForm"
                        :iva-vigente="ivaVigente"
                        :retenciones-ir="retencionesIr"
                        :retenciones-iva="retencionesIva"
                        campo-total="monto_pago"
                        modulo="pagos_proveedores"
                    />
                    <p v-if="pagoForm.errors.archivo_factura" class="text-xs font-bold text-red-600">
                        {{ pagoForm.errors.archivo_factura }}
                    </p>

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

        <!-- Modal Editar Monto de Orden -->
        <div
            v-if="ordenEditarMontoActiva"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalEditarMonto"
        >
            <div class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-yellow-400">
                            ✏️ Editar monto — {{ ordenEditarMontoActiva.numero_orden }}
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            {{ ordenEditarMontoActiva.proveedor_nombre }}
                            <span v-if="ordenEditarMontoActiva.placa"> · {{ ordenEditarMontoActiva.placa }}</span>
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalEditarMonto">
                        &times;
                    </button>
                </div>

                <form class="space-y-4 p-5" @submit.prevent="confirmarEditarMonto">
                    <div class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs text-blue-950">
                        <p>
                            Tarifa de referencia:
                            <strong class="font-mono">
                                {{ formatoMoneda(ordenEditarMontoActiva.monto_referencia ?? ordenEditarMontoActiva.monto) }}
                            </strong>
                        </p>
                        <p class="mt-0.5 text-[11px] text-blue-800">
                            Ajusta el valor final según la factura de la notaría y la cantidad de hojas.
                        </p>
                    </div>

                    <div>
                        <label for="pp-edit-monto" class="block text-xs font-bold text-gray-700">
                            Monto final a pagar ($) *
                        </label>
                        <input
                            id="pp-edit-monto"
                            v-model="editarMontoForm.monto"
                            type="number"
                            step="0.01"
                            min="0.01"
                            required
                            class="mt-1 block w-full rounded-md border-gray-300 font-mono text-sm font-bold shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                        <p v-if="editarMontoForm.errors.monto" class="mt-1 text-xs font-bold text-red-600">
                            {{ editarMontoForm.errors.monto }}
                        </p>
                    </div>

                    <div>
                        <label for="pp-edit-obs" class="block text-xs font-bold text-gray-700">
                            Detalle / Motivo del ajuste (opcional)
                        </label>
                        <input
                            id="pp-edit-obs"
                            v-model="editarMontoForm.observaciones"
                            type="text"
                            maxlength="1000"
                            placeholder="Ej. N.º de hojas (6) / Factura notaría #001-002-004521"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                        <p v-if="editarMontoForm.errors.observaciones" class="mt-1 text-xs font-bold text-red-600">
                            {{ editarMontoForm.errors.observaciones }}
                        </p>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalEditarMonto"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="editarMontoForm.processing || Number(editarMontoForm.monto) <= 0"
                            class="rounded-md bg-gray-900 px-4 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                        >
                            {{ editarMontoForm.processing ? 'Guardando...' : 'Guardar monto' }}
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

        <!-- Modal Pagar Lote de Notaría -->
        <div
            v-if="modalPagoLoteNotariaAbierto"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalPagoLoteNotaria"
        >
            <div class="w-full max-w-2xl overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-yellow-400">
                            Pagar lote de notaría ({{ ordenesSeleccionadasObjects.length }} órdenes)
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            {{ notariaSeleccionadaInfo?.nombre || ordenesSeleccionadasObjects[0]?.proveedor_nombre }} · Total órdenes: {{ formatoMoneda(totalLoteNotariaSeleccionado) }}
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalPagoLoteNotaria">
                        &times;
                    </button>
                </div>

                <form class="max-h-[82vh] space-y-4 overflow-y-auto p-5" @submit.prevent="confirmarPagoLoteNotaria">
                    <div class="max-h-36 space-y-1 overflow-y-auto rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs">
                        <div
                            v-for="ord in ordenesSeleccionadasObjects"
                            :key="ord.id"
                            class="flex items-center justify-between gap-2"
                        >
                            <span class="font-mono font-bold text-gray-800">
                                {{ ord.numero_orden }} <span v-if="ord.placa" class="text-gray-500">({{ ord.placa }})</span>
                            </span>
                            <span class="font-mono font-semibold text-gray-900">{{ formatoMoneda(ord.monto) }}</span>
                        </div>
                    </div>

                    <LectorFacturaIA
                        :form="loteNotariaForm"
                        :iva-vigente="ivaVigente"
                        :retenciones-ir="retencionesIr"
                        :retenciones-iva="retencionesIva"
                        campo-total="monto_pago"
                        modulo="pagos_proveedores"
                    />
                    <p v-if="loteNotariaForm.errors.archivo_factura" class="text-xs font-bold text-red-600">
                        {{ loteNotariaForm.errors.archivo_factura }}
                    </p>

                    <div
                        v-if="saldoFavorNotariaSeleccionada > 0"
                        class="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-950"
                    >
                        <label class="flex cursor-pointer items-start gap-2.5">
                            <input
                                v-model="loteNotariaForm.aplicar_anticipo"
                                type="checkbox"
                                class="mt-0.5 h-4 w-4 rounded border-emerald-400 text-emerald-700 focus:ring-emerald-600"
                            />
                            <div>
                                <p class="font-extrabold">
                                    Aplicar saldo a favor disponible ({{ formatoMoneda(saldoFavorNotariaSeleccionada) }})
                                </p>
                                <p class="mt-0.5 text-[11px]">
                                    Se descontará <strong>{{ formatoMoneda(anticipoAAplicarLoteNotaria) }}</strong> · Neto a transferir:
                                    <strong class="font-mono">{{ formatoMoneda(netoTransferirLoteNotaria) }}</strong>
                                </p>
                            </div>
                        </label>
                    </div>

                    <div class="rounded-lg border border-indigo-200 bg-indigo-50/70 px-3 py-2 text-xs text-indigo-950">
                        <span class="font-semibold">Neto a cubrir con comprobante:</span>
                        <strong class="ms-1 font-mono text-sm">{{ formatoMoneda(netoTransferirLoteNotaria) }}</strong>
                    </div>

                    <LectorComprobanteForm
                        :form="loteNotariaForm"
                        modulo="pagos_proveedores"
                        campo-monto="monto_pago"
                        campo-archivo="comprobante_pago"
                        :requerido="netoTransferirLoteNotaria > 0.009"
                    />
                    <p v-if="loteNotariaForm.errors.comprobante_pago" class="text-xs font-bold text-red-600">
                        {{ loteNotariaForm.errors.comprobante_pago }}
                    </p>
                    <p v-if="loteNotariaForm.errors.orden_ids" class="text-xs font-bold text-red-600">
                        {{ loteNotariaForm.errors.orden_ids }}
                    </p>

                    <div>
                        <label for="pp-lote-not-obs" class="block text-xs font-bold text-gray-700">
                            Observaciones (opcional)
                        </label>
                        <textarea
                            id="pp-lote-not-obs"
                            v-model="loteNotariaForm.observaciones"
                            rows="2"
                            maxlength="2000"
                            placeholder="Ej. Transferencia única consolidada para trámites notariales de la semana"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalPagoLoteNotaria"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="loteNotariaForm.processing || (netoTransferirLoteNotaria > 0.009 && !loteNotariaForm.comprobante_pago)"
                            class="rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ loteNotariaForm.processing ? 'Procesando lote...' : 'Confirmar pago de lote' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Registrar Saldo a Favor / Anticipo (Notaría) -->
        <div
            v-if="modalAnticipoAbierto"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalAnticipo"
        >
            <div class="w-full max-w-md overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-emerald-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-emerald-300">
                            Registrar saldo a favor (Anticipo a Notaría)
                        </h3>
                        <p class="text-[11px] text-gray-300">
                            Se acredita al proveedor independiente de la notaría para descontar en futuros pagos.
                        </p>
                    </div>
                    <button type="button" class="text-lg text-gray-300 hover:text-white" @click="cerrarModalAnticipo">
                        &times;
                    </button>
                </div>

                <form class="space-y-4 p-5" @submit.prevent="guardarAnticipoNotaria">
                    <div>
                        <label for="ant-notaria" class="block text-xs font-bold text-gray-700">
                            Notaría *
                        </label>
                        <select
                            id="ant-notaria"
                            v-model="anticipoForm.notaria_id"
                            required
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        >
                            <option value="" disabled>Seleccione una notaría...</option>
                            <option v-for="n in notariasAnticipos" :key="n.id" :value="String(n.id)">
                                {{ n.nombre }}{{ n.numero_notaria ? ` (${n.numero_notaria})` : '' }} — Saldo actual: {{ formatoMoneda(n.saldo_disponible) }}
                            </option>
                        </select>
                        <p v-if="anticipoForm.errors.notaria_id" class="mt-1 text-xs font-bold text-red-600">
                            {{ anticipoForm.errors.notaria_id }}
                        </p>
                    </div>

                    <div>
                        <label for="ant-monto" class="block text-xs font-bold text-gray-700">
                            Monto del anticipo ($) *
                        </label>
                        <input
                            id="ant-monto"
                            v-model="anticipoForm.monto"
                            type="number"
                            step="0.01"
                            min="0.01"
                            required
                            placeholder="0.00"
                            class="mt-1 block w-full rounded-md border-gray-300 font-mono text-sm font-bold shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                        <p v-if="anticipoForm.errors.monto" class="mt-1 text-xs font-bold text-red-600">
                            {{ anticipoForm.errors.monto }}
                        </p>
                    </div>

                    <div>
                        <label for="ant-desc" class="block text-xs font-bold text-gray-700">
                            Descripción / Referencia (opcional)
                        </label>
                        <input
                            id="ant-desc"
                            v-model="anticipoForm.descripcion"
                            type="text"
                            maxlength="255"
                            placeholder="Ej. Fondo rotativo para escrituras / Pago adelantado"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>

                    <div>
                        <label for="ant-comprobante" class="block text-xs font-bold text-gray-700">
                            Comprobante de respaldo (opcional, almacenamiento privado)
                        </label>
                        <input
                            id="ant-comprobante"
                            ref="inputComprobanteAnticipo"
                            type="file"
                            accept="image/jpeg,image/png,image/webp,.pdf"
                            class="mt-1 block w-full text-xs text-gray-600 file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2.5 file:py-1.5 file:text-[11px] file:font-semibold file:text-yellow-400"
                            @change="anticipoForm.comprobante = $event.target.files?.[0] || null"
                        />
                        <p v-if="anticipoForm.errors.comprobante" class="mt-1 text-xs font-bold text-red-600">
                            {{ anticipoForm.errors.comprobante }}
                        </p>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalAnticipo"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="anticipoForm.processing"
                            class="rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ anticipoForm.processing ? 'Guardando...' : 'Guardar saldo a favor' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
