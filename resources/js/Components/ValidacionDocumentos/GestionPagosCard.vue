<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import { formatearMoneda } from '@/Composables/useValidacionDocumentoHelpers';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    validacion: {
        type: Object,
        required: true,
    },
});

const hoyIso = new Date().toISOString().slice(0, 10);

const esParticular = computed(
    () => String(props.validacion.categoria_ingreso || 'particular').trim().toLowerCase() === 'particular',
);
const esEmpresa = computed(
    () => String(props.validacion.categoria_ingreso || '').trim().toLowerCase() === 'empresa',
);

const normalizarFormaPagoInicial = (valor) => {
    const limpio = String(valor || '').trim().toLowerCase();
    if (limpio === 'cuotas' || limpio === 'cuotas_contado') return 'cuotas_contado';
    if (limpio === 'credito') return 'credito';
    if (limpio === 'contado') return 'contado';
    return '';
};

const formaPagoPredefinida = computed(() =>
    normalizarFormaPagoInicial(props.validacion.forma_pago || props.validacion.datos_ingreso?.forma_pago || ''),
);
const tieneFormaPagoPredefinidaParticular = computed(
    () => esParticular.value && formaPagoPredefinida.value !== '',
);
const tieneFormaPagoPredefinidaEmpresa = computed(
    () => esEmpresa.value && formaPagoPredefinida.value !== '',
);
const editandoFormaPago = ref(false);

const etiquetaFormaPago = (valor) => {
    if (valor === 'credito') return esEmpresa.value ? 'A crédito' : 'Crédito';
    if (valor === 'cuotas_contado' || valor === 'cuotas') return esEmpresa.value ? 'Por cuotas' : 'Cuotas de contado';
    return 'De contado';
};

const costoAdquisicion = computed(() =>
    Number(props.validacion.costo_adquisicion ?? props.validacion.datos_ingreso?.costo_adquisicion ?? 0),
);

const crearCuotaVacia = () => ({
    comprobante: null,
    monto: '',
    fecha_pago: hoyIso,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});

const sumarMesesSinDesborde = (fechaIso, meses) => {
    const [anio, mes, dia] = String(fechaIso || '').split('-').map(Number);
    if (!anio || !mes || !dia) return '';
    const total = (mes - 1) + meses;
    const nuevoAnio = anio + Math.floor(total / 12);
    const nuevoMes = (total % 12) + 1;
    const ultimoDia = new Date(nuevoAnio, nuevoMes, 0).getDate();
    return `${String(nuevoAnio).padStart(4, '0')}-${String(nuevoMes).padStart(2, '0')}-${String(Math.min(dia, ultimoDia)).padStart(2, '0')}`;
};

const pagoForm = useForm({
    forma_pago: formaPagoPredefinida.value || 'contado',
    modalidad_credito: 'abierto',
    monto_inicial: '',
    comprobante_inicial: null,
    cuotas_credito: [{ monto: '', fecha_vencimiento: hoyIso }],
    cuota_mensual: '',
    meses_credito: 7,
    fecha_siguiente_pago: hoyIso,
    fecha_vencimiento: '',
    observaciones: '',
    fecha_pago: hoyIso,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    monto_contado: costoAdquisicion.value > 0 ? costoAdquisicion.value : '',
    documento_comprobante: null,
    cuotas: [crearCuotaVacia()],
});

const decisionCreditoForm = useForm({
    decision: '',
    comentario_aprobacion_credito: '',
});

const decidirCredito = (decision) => {
    decisionCreditoForm.decision = decision;
    decisionCreditoForm.patch(route('validacion-documentos.credito.decidir', props.validacion.id), {
        preserveScroll: true,
        onSuccess: () => decisionCreditoForm.reset(),
    });
};

const montoInicialNum = computed(() => Math.max(0, Number(pagoForm.monto_inicial || 0)));
const montoFinanciadoCredito = computed(() =>
    Math.max(0, Number((costoAdquisicion.value - montoInicialNum.value).toFixed(2))),
);
const sumaCuotasCreditoAbierto = computed(() =>
    Number(pagoForm.cuotas_credito.reduce((acc, i) => acc + (Number(i.monto) || 0), 0).toFixed(2)),
);
const saldoRestanteCreditoAbierto = computed(() =>
    Number((montoFinanciadoCredito.value - sumaCuotasCreditoAbierto.value).toFixed(2)),
);
const creditoAbiertoCoincideTotal = computed(() =>
    montoFinanciadoCredito.value > 0
    && Math.abs(sumaCuotasCreditoAbierto.value - montoFinanciadoCredito.value) < 0.01,
);
const creditoAbiertoExcedeTotal = computed(() =>
    montoFinanciadoCredito.value > 0
    && sumaCuotasCreditoAbierto.value > montoFinanciadoCredito.value + 0.009,
);

const agregarCuotaCredito = () => {
    const ultima = pagoForm.cuotas_credito[pagoForm.cuotas_credito.length - 1]?.fecha_vencimiento || hoyIso;
    pagoForm.cuotas_credito.push({
        monto: saldoRestanteCreditoAbierto.value > 0 ? String(saldoRestanteCreditoAbierto.value) : '',
        fecha_vencimiento: sumarMesesSinDesborde(ultima, 1) || hoyIso,
    });
};
const eliminarCuotaCredito = (index) => {
    if (pagoForm.cuotas_credito.length <= 1) return;
    pagoForm.cuotas_credito.splice(index, 1);
};

const mesesCreditoNum = computed(() => Number.parseInt(pagoForm.meses_credito, 10) || 0);
const cuotaMensualNum = computed(() => Number(pagoForm.cuota_mensual) || 0);
const tablaCuotasMayor6Meses = computed(() => {
    const meses = mesesCreditoNum.value;
    const financiado = montoFinanciadoCredito.value;
    if (financiado <= 0 || meses < 7 || cuotaMensualNum.value <= 0 || !pagoForm.fecha_siguiente_pago) {
        return [];
    }
    const capitalBase = Number((financiado / meses).toFixed(2));
    return Array.from({ length: meses }, (_, i) => {
        const capital = i === meses - 1
            ? Math.max(0, Number((financiado - capitalBase * (meses - 1)).toFixed(2)))
            : capitalBase;
        return {
            numero: i + 1,
            monto_capital: capital,
            monto_interes: Math.max(0, Number((cuotaMensualNum.value - capital).toFixed(2))),
            monto: cuotaMensualNum.value,
            fecha_vencimiento: sumarMesesSinDesborde(pagoForm.fecha_siguiente_pago, i),
        };
    });
});
const totalProyectadoMayor6Meses = computed(() =>
    Number((cuotaMensualNum.value * mesesCreditoNum.value).toFixed(2)),
);
const totalInteresMayor6Meses = computed(() =>
    Number(tablaCuotasMayor6Meses.value.reduce((acc, f) => acc + f.monto_interes, 0).toFixed(2)),
);
const cuotaFijaNoCubreSaldo = computed(() =>
    cuotaMensualNum.value > 0
    && mesesCreditoNum.value >= 7
    && montoFinanciadoCredito.value > 0
    && totalProyectadoMayor6Meses.value < montoFinanciadoCredito.value - 0.009,
);

const abonoForm = useForm({
    comprobante: null,
    monto: '',
    fecha_pago: hoyIso,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    beneficiario: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});
const claveResetAbono = ref(0);

const sumaCuotas = computed(() =>
    pagoForm.cuotas.reduce((acc, item) => acc + (Number(item.monto) || 0), 0),
);
const excedeCostoAdquisicion = computed(() =>
    costoAdquisicion.value > 0 && sumaCuotas.value > costoAdquisicion.value + 0.009,
);
const puedeAgregarCuota = computed(() =>
    costoAdquisicion.value <= 0 || sumaCuotas.value < costoAdquisicion.value - 0.009,
);
const saldoRestanteCuotas = computed(() =>
    Math.max(0, costoAdquisicion.value - sumaCuotas.value),
);

const totalPagadoRegistrado = computed(() =>
    (props.validacion.pagos || []).reduce((acc, p) => acc + (Number(p.monto) || 0), 0),
);
const saldoPendienteRegistrado = computed(() =>
    Math.max(0, Number((costoAdquisicion.value - totalPagadoRegistrado.value).toFixed(2))),
);
const abonoExcedeSaldo = computed(() =>
    Number(abonoForm.monto || 0) > saldoPendienteRegistrado.value + 0.009,
);

const agregarCuota = () => {
    if (!puedeAgregarCuota.value) {
        return;
    }
    pagoForm.cuotas.push(crearCuotaVacia());
};

const eliminarCuota = (index) => {
    if (pagoForm.cuotas.length <= 1) {
        return;
    }
    pagoForm.cuotas.splice(index, 1);
};

const puedeEnviarFormaPago = computed(() => {
    if (pagoForm.processing) {
        return false;
    }
    if (pagoForm.forma_pago === 'credito') {
        if (montoInicialNum.value > 0 && costoAdquisicion.value > 0 && montoInicialNum.value >= costoAdquisicion.value - 0.009) {
            return false;
        }
        if (pagoForm.modalidad_credito === 'mayor_6_meses') {
            return montoFinanciadoCredito.value > 0
                && mesesCreditoNum.value >= 7
                && cuotaMensualNum.value > 0
                && !cuotaFijaNoCubreSaldo.value
                && Boolean(pagoForm.fecha_siguiente_pago)
                && pagoForm.fecha_siguiente_pago >= hoyIso;
        }
        return pagoForm.cuotas_credito.length > 0
            && creditoAbiertoCoincideTotal.value
            && pagoForm.cuotas_credito.every((c) => Number(c.monto) > 0 && Boolean(c.fecha_vencimiento));
    }
    if (pagoForm.forma_pago === 'contado') {
        return Boolean(pagoForm.documento_comprobante) && Number(pagoForm.monto_contado || costoAdquisicion.value) > 0;
    }
    if (pagoForm.forma_pago === 'cuotas' || pagoForm.forma_pago === 'cuotas_contado') {
        if (excedeCostoAdquisicion.value || pagoForm.cuotas.length === 0) {
            return false;
        }
        return pagoForm.cuotas.every((c) => Boolean(c.comprobante) && Number(c.monto) > 0);
    }
    return false;
});

const enviarFormaPago = () => {
    if (!puedeEnviarFormaPago.value) {
        return;
    }

    pagoForm
        .transform((data) => {
            if (data.forma_pago === 'credito') {
                const baseCredito = {
                    forma_pago: 'credito',
                    monto_inicial: data.monto_inicial || 0,
                    comprobante_inicial: data.comprobante_inicial,
                    observaciones: data.observaciones,
                };
                if (data.modalidad_credito === 'mayor_6_meses') {
                    return {
                        ...baseCredito,
                        modalidad_credito: 'mayor_6_meses',
                        cuota_mensual: data.cuota_mensual,
                        meses_credito: data.meses_credito,
                        fecha_siguiente_pago: data.fecha_siguiente_pago,
                    };
                }
                return {
                    ...baseCredito,
                    modalidad_credito: 'abierto',
                    cuotas_credito: data.cuotas_credito,
                };
            }
            if (data.forma_pago === 'contado') {
                return {
                    forma_pago: 'contado',
                    documento_comprobante: data.documento_comprobante,
                    monto: data.monto_contado || costoAdquisicion.value,
                    fecha_pago: data.fecha_comprobante || data.fecha_pago || hoyIso,
                    fecha_comprobante: data.fecha_comprobante || hoyIso,
                    nombre_pagador: data.nombre_pagador,
                    beneficiario: data.beneficiario,
                    numero_comprobante: data.numero_comprobante,
                    banco_comprobante: data.banco_comprobante,
                    lectura_manual_forzada: Boolean(data.lectura_manual_forzada),
                    datos_ocr_comprobante: data.datos_ocr_comprobante,
                };
            }
            return {
                forma_pago: 'cuotas_contado',
                cuotas: data.cuotas.map((c) => ({
                    comprobante: c.comprobante,
                    monto: c.monto,
                    fecha_pago: c.fecha_comprobante || c.fecha_pago || hoyIso,
                    fecha_comprobante: c.fecha_comprobante || hoyIso,
                    nombre_pagador: c.nombre_pagador,
                    beneficiario: c.beneficiario,
                    numero_comprobante: c.numero_comprobante,
                    banco_comprobante: c.banco_comprobante,
                    lectura_manual_forzada: Boolean(c.lectura_manual_forzada),
                    datos_ocr_comprobante: c.datos_ocr_comprobante,
                })),
            };
        })
        .post(route('validacion-documentos.pago.store', props.validacion.id), {
            preserveScroll: true,
            forceFormData: true,
            onFinish: () => pagoForm.transform((data) => data),
        });
};

const registrarAbonoAdicional = () => {
    if (!abonoForm.comprobante || Number(abonoForm.monto) <= 0 || abonoExcedeSaldo.value) {
        return;
    }
    abonoForm
        .transform((data) => ({
            ...data,
            fecha_pago: data.fecha_comprobante || data.fecha_pago || hoyIso,
            lectura_manual_forzada: Boolean(data.lectura_manual_forzada),
        }))
        .post(route('validacion-documentos.pago.abono', props.validacion.id), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                abonoForm.reset();
                abonoForm.fecha_pago = hoyIso;
                abonoForm.fecha_comprobante = hoyIso;
                claveResetAbono.value += 1;
            },
            onFinish: () => abonoForm.transform((data) => data),
        });
};
</script>

<template>
    <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
        <div class="flex flex-col justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white sm:flex-row sm:items-center">
            <div>
                <h3 class="text-sm font-bold uppercase tracking-wide text-yellow-400">
                    Gestión de Pagos e Ingreso a Inventario
                </h3>
                <p class="mt-0.5 text-xs text-gray-300">
                    Registra la forma de pago (contado, cuotas o crédito) con lectura inteligente IA de comprobantes. Se sincroniza automáticamente con Pagos y Costos y Kardex.
                </p>
            </div>
            <div class="shrink-0 rounded-md border border-yellow-500/40 bg-gray-800 px-4 py-2 text-right">
                <span class="block text-[10px] font-semibold uppercase tracking-wider text-gray-400">
                    Costo de Adquisición (Referencia)
                </span>
                <span class="font-mono text-lg font-extrabold text-yellow-400">
                    {{ formatearMoneda(costoAdquisicion) }}
                </span>
            </div>
        </div>

        <div v-if="validacion.estado_revision === 'pendiente'" class="p-5 text-sm text-gray-600">
            La gestión de pagos se habilitará automáticamente una vez que apruebes la validación documental.
        </div>

        <div v-else-if="validacion.estado_revision === 'rechazada'" class="p-5 text-sm text-gray-600">
            Este expediente fue rechazado. Debe reenviarse y aprobarse antes de registrar una forma de pago.
        </div>

        <div
            v-else-if="validacion.requiere_checklist_previo_pagos"
            role="alert"
            class="m-5 rounded-lg border-2 border-amber-300 bg-amber-50 p-4 text-xs text-amber-950"
        >
            <p class="font-extrabold">
                ⏳ Pendiente: El Vendedor debe completar primero el Checklist de Recepción del vehículo (herramientas y estado general) antes de habilitar la carga de comprobantes de pago.
            </p>
        </div>

        <!-- FORMULARIO ACTIVO DE FORMA DE PAGO -->
        <form
            v-else-if="validacion.estado_revision === 'pendiente_comprobante'"
            class="space-y-5 p-5"
            @submit.prevent="enviarFormaPago"
        >
            <div
                v-if="Object.keys(pagoForm.errors).length"
                role="alert"
                class="rounded-md border border-red-200 bg-red-50 p-3 text-xs text-red-700"
            >
                <p v-for="(err, key) in pagoForm.errors" :key="key">{{ err }}</p>
            </div>

            <!-- FORMA DE PAGO: PRECARGADA CON EDICIÓN DISCRETA EN PARTICULAR, BLOQUEADA EN EMPRESA, SELECTOR DIRECTO EN NUEVOS -->
            <div v-if="tieneFormaPagoPredefinidaEmpresa" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50/70 px-4 py-2.5">
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="font-semibold text-indigo-900">Definido en Ingreso:</span>
                    <span class="rounded-full bg-indigo-700 px-3 py-0.5 text-xs font-extrabold text-white">
                        {{ etiquetaFormaPago(pagoForm.forma_pago) }}
                    </span>
                </div>
            </div>

            <div v-else-if="tieneFormaPagoPredefinidaParticular" class="space-y-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50/70 px-4 py-2.5">
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="font-semibold text-indigo-900">Forma de pago definida en ingreso:</span>
                        <span class="rounded-full bg-indigo-700 px-3 py-0.5 text-xs font-extrabold text-white">
                            {{ etiquetaFormaPago(pagoForm.forma_pago) }}
                        </span>
                    </div>
                    <button
                        type="button"
                        class="text-[11px] font-semibold text-indigo-700 underline decoration-indigo-300 underline-offset-2 hover:text-indigo-900"
                        @click="editandoFormaPago = !editandoFormaPago"
                    >
                        {{ editandoFormaPago ? 'Cerrar cambio' : '✎ Cambiar' }}
                    </button>
                </div>

                <div
                    v-if="editandoFormaPago"
                    class="rounded-lg border border-dashed border-gray-300 bg-gray-50 p-3 sm:max-w-sm"
                >
                    <label for="forma-pago-select" class="block text-[11px] font-semibold text-gray-600">
                        Corregir forma de pago (solo si hubo error en el ingreso):
                    </label>
                    <select
                        id="forma-pago-select"
                        v-model="pagoForm.forma_pago"
                        class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                    >
                        <option value="contado">De contado</option>
                        <option value="credito">Crédito</option>
                        <option value="cuotas_contado">Cuotas de contado</option>
                    </select>
                </div>
            </div>

            <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="forma-pago-select" class="block text-sm font-semibold text-gray-800">
                        Forma de Pago *
                    </label>
                    <select
                        id="forma-pago-select"
                        v-model="pagoForm.forma_pago"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    >
                        <option value="contado">De contado</option>
                        <option value="credito">Crédito</option>
                        <option value="cuotas_contado">Cuotas de contado</option>
                    </select>
                </div>
            </div>

            <!-- OPCIÓN 1: CRÉDITO (misma estructura que Mis Ventas: personalizado y > 6 meses) -->
            <div
                v-if="pagoForm.forma_pago === 'credito'"
                class="space-y-4 rounded-lg border border-indigo-200 bg-indigo-50/50 p-4"
            >
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <button
                        type="button"
                        class="rounded-lg border-2 px-4 py-3 text-left transition"
                        :class="pagoForm.modalidad_credito === 'abierto'
                            ? 'border-indigo-600 bg-white shadow-sm'
                            : 'border-gray-200 bg-gray-50/70 hover:bg-white'"
                        @click="pagoForm.modalidad_credito = 'abierto'"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-xs font-bold uppercase tracking-wide text-indigo-900">
                                Crédito personalizado
                            </p>
                            <span class="rounded-full bg-purple-100 px-2 py-0.5 text-[10px] font-bold text-purple-800">
                                Requiere aprobación
                            </span>
                        </div>
                        <p class="mt-0.5 text-[11px] text-gray-600">
                            Define manualmente cada cuota y su fecha de vencimiento hasta completar el total.
                        </p>
                    </button>
                    <button
                        type="button"
                        class="rounded-lg border-2 px-4 py-3 text-left transition"
                        :class="pagoForm.modalidad_credito === 'mayor_6_meses'
                            ? 'border-purple-600 bg-white shadow-sm'
                            : 'border-gray-200 bg-gray-50/70 hover:bg-white'"
                        @click="pagoForm.modalidad_credito = 'mayor_6_meses'"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-xs font-bold uppercase tracking-wide text-purple-900">
                                Crédito &gt; 6 meses
                            </p>
                            <span class="rounded-full bg-purple-100 px-2 py-0.5 text-[10px] font-bold text-purple-800">
                                Requiere aprobación
                            </span>
                        </div>
                        <p class="mt-0.5 text-[11px] text-gray-600">
                            Valor mensual fijo por más de 6 meses, proyectado mes a mes.
                        </p>
                    </button>
                </div>

                <div class="rounded-md border border-purple-300 bg-purple-50 p-3 text-xs text-purple-950">
                    <strong>⏳ Flujo de aprobación obligatorio:</strong> el crédito quedará en estado
                    <strong>Pendiente de aprobación</strong> hasta ser autorizado por Administrativo / Administrador.
                </div>

                <div class="grid grid-cols-1 gap-3 rounded-md border border-indigo-200 bg-white p-3.5 sm:grid-cols-3">
                    <div>
                        <label class="block text-xs font-semibold text-gray-800">Monto total (costo de adquisición)</label>
                        <input
                            type="text"
                            :value="formatearMoneda(costoAdquisicion)"
                            disabled
                            class="mt-1 block w-full rounded-md border-gray-200 bg-gray-100 font-mono text-sm font-bold text-gray-700"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-800">Entrada / Monto inicial ($)</label>
                        <input
                            v-model="pagoForm.monto_inicial"
                            type="number"
                            step="0.01"
                            min="0"
                            placeholder="0.00"
                            class="mt-1 block w-full rounded-md border-gray-300 font-mono text-sm shadow-sm"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-800">Saldo a financiar</label>
                        <input
                            type="text"
                            :value="formatearMoneda(montoFinanciadoCredito)"
                            disabled
                            class="mt-1 block w-full rounded-md border-gray-200 bg-gray-100 font-mono text-sm font-bold text-indigo-900"
                        />
                    </div>
                    <div v-if="montoInicialNum > 0" class="sm:col-span-3">
                        <label class="block text-xs font-medium text-gray-700">Comprobante de entrada (opcional, privado)</label>
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp,.pdf"
                            class="mt-1 block w-full text-xs text-gray-600 file:mr-2 file:rounded file:border-0 file:bg-indigo-700 file:px-2.5 file:py-1 file:text-white"
                            @change="pagoForm.comprobante_inicial = $event.target.files[0] || null"
                        />
                    </div>
                </div>

                <!-- MODALIDAD 1: PERSONALIZADO -->
                <div v-if="pagoForm.modalidad_credito === 'abierto'" class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-indigo-200 bg-white px-3.5 py-2.5 text-xs">
                        <div class="flex flex-wrap items-center gap-4">
                            <span class="text-gray-600">
                                Total cuotas:
                                <strong
                                    class="font-mono"
                                    :class="creditoAbiertoCoincideTotal ? 'text-emerald-700' : creditoAbiertoExcedeTotal ? 'text-red-700' : 'text-amber-700'"
                                >
                                    {{ formatearMoneda(sumaCuotasCreditoAbierto) }}
                                </strong>
                            </span>
                            <span class="text-gray-600">
                                Saldo restante:
                                <strong
                                    class="font-mono"
                                    :class="creditoAbiertoCoincideTotal ? 'text-emerald-700' : creditoAbiertoExcedeTotal ? 'text-red-700' : 'text-gray-900'"
                                >
                                    {{ formatearMoneda(saldoRestanteCreditoAbierto) }}
                                </strong>
                            </span>
                        </div>
                        <button
                            type="button"
                            class="rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800"
                            @click="agregarCuotaCredito"
                        >
                            + Añadir cuota
                        </button>
                    </div>

                    <div class="space-y-2.5">
                        <div
                            v-for="(cuota, idx) in pagoForm.cuotas_credito"
                            :key="idx"
                            class="grid grid-cols-1 items-end gap-3 rounded-md border border-gray-200 bg-white p-3 sm:grid-cols-12"
                        >
                            <div class="sm:col-span-2">
                                <span class="inline-flex rounded bg-indigo-100 px-2.5 py-1 text-xs font-bold text-indigo-900">
                                    Cuota #{{ idx + 1 }}
                                </span>
                            </div>
                            <div class="sm:col-span-5">
                                <label class="block text-xs font-medium text-gray-700">Valor de la cuota ($) *</label>
                                <input
                                    v-model="cuota.monto"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    required
                                    placeholder="0.00"
                                    class="mt-1 block w-full rounded-md border-gray-300 font-mono text-sm shadow-sm"
                                />
                            </div>
                            <div class="sm:col-span-4">
                                <label class="block text-xs font-medium text-gray-700">Fecha de vencimiento *</label>
                                <input
                                    v-model="cuota.fecha_vencimiento"
                                    type="date"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm"
                                />
                            </div>
                            <div class="flex justify-end sm:col-span-1">
                                <button
                                    v-if="pagoForm.cuotas_credito.length > 1"
                                    type="button"
                                    class="rounded bg-red-100 px-2.5 py-1.5 text-xs font-bold text-red-700 hover:bg-red-200"
                                    @click="eliminarCuotaCredito(idx)"
                                >
                                    ✕
                                </button>
                            </div>
                        </div>
                    </div>

                    <p
                        v-if="!creditoAbiertoCoincideTotal && sumaCuotasCreditoAbierto > 0"
                        role="alert"
                        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900"
                    >
                        {{
                            creditoAbiertoExcedeTotal
                                ? `La suma de cuotas excede el saldo a financiar por ${formatearMoneda(Math.abs(saldoRestanteCreditoAbierto))}.`
                                : `Faltan ${formatearMoneda(saldoRestanteCreditoAbierto)} por asignar para completar el saldo a financiar.`
                        }}
                    </p>
                </div>

                <!-- MODALIDAD 2: CRÉDITO > 6 MESES -->
                <div v-else class="space-y-3">
                    <div class="grid grid-cols-1 gap-3 rounded-md border border-purple-200 bg-white p-3.5 sm:grid-cols-3">
                        <div>
                            <label class="block text-xs font-semibold text-gray-800">Valor mensual fijo ($) *</label>
                            <input
                                v-model="pagoForm.cuota_mensual"
                                type="number"
                                step="0.01"
                                min="0.01"
                                required
                                placeholder="0.00"
                                class="mt-1 block w-full rounded-md border-gray-300 font-mono text-sm shadow-sm"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-800">Número de meses (mín. 7) *</label>
                            <input
                                v-model="pagoForm.meses_credito"
                                type="number"
                                min="7"
                                max="120"
                                step="1"
                                required
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-800">Fecha del siguiente pago *</label>
                            <input
                                v-model="pagoForm.fecha_siguiente_pago"
                                type="date"
                                :min="hoyIso"
                                required
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            />
                        </div>
                    </div>

                    <p
                        v-if="mesesCreditoNum > 0 && mesesCreditoNum < 7"
                        role="alert"
                        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900"
                    >
                        El plazo debe ser mayor a 6 meses (mínimo 7).
                    </p>
                    <p
                        v-else-if="cuotaFijaNoCubreSaldo"
                        role="alert"
                        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900"
                    >
                        El valor mensual × meses ({{ formatearMoneda(totalProyectadoMayor6Meses) }}) no cubre el saldo a financiar ({{ formatearMoneda(montoFinanciadoCredito) }}).
                    </p>

                    <div v-if="tablaCuotasMayor6Meses.length" class="overflow-x-auto rounded-md border border-purple-200 bg-white">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-purple-50 text-left font-semibold uppercase tracking-wide text-purple-900">
                                <tr>
                                    <th class="px-3 py-2">Cuota</th>
                                    <th class="px-3 py-2">Vencimiento</th>
                                    <th class="px-3 py-2 text-right">Capital</th>
                                    <th class="px-3 py-2 text-right">Interés</th>
                                    <th class="px-3 py-2 text-right">Valor cuota</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="fila in tablaCuotasMayor6Meses" :key="fila.numero">
                                    <td class="px-3 py-1.5 font-bold">#{{ fila.numero }}</td>
                                    <td class="px-3 py-1.5">{{ fila.fecha_vencimiento }}</td>
                                    <td class="px-3 py-1.5 text-right font-mono">{{ formatearMoneda(fila.monto_capital) }}</td>
                                    <td class="px-3 py-1.5 text-right font-mono">{{ formatearMoneda(fila.monto_interes) }}</td>
                                    <td class="px-3 py-1.5 text-right font-mono font-bold">{{ formatearMoneda(fila.monto) }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-gray-50 font-bold">
                                <tr>
                                    <td colspan="3" class="px-3 py-2 text-right">Total proyectado</td>
                                    <td class="px-3 py-2 text-right font-mono">{{ formatearMoneda(totalInteresMayor6Meses) }}</td>
                                    <td class="px-3 py-2 text-right font-mono">{{ formatearMoneda(totalProyectadoMayor6Meses) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <div>
                    <label for="credito-observaciones" class="block text-xs font-semibold text-gray-800">
                        Observaciones del crédito (opcional)
                    </label>
                    <textarea
                        id="credito-observaciones"
                        v-model="pagoForm.observaciones"
                        rows="2"
                        maxlength="1000"
                        placeholder="Condiciones, entidad o notas del crédito..."
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    />
                </div>
            </div>

            <!-- OPCIÓN 2: CUOTAS DE CONTADO / ABONOS MÚLTIPLES CON LECTOR IA REUTILIZABLE -->
            <div
                v-else-if="pagoForm.forma_pago === 'cuotas' || pagoForm.forma_pago === 'cuotas_contado'"
                class="space-y-4 rounded-lg border border-amber-200 bg-amber-50/40 p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex flex-wrap items-center gap-4">
                        <span class="font-semibold text-gray-700">
                            Acumulado:
                            <strong
                                class="font-mono text-sm"
                                :class="excedeCostoAdquisicion ? 'text-red-700' : 'text-emerald-700'"
                            >
                                {{ formatearMoneda(sumaCuotas) }}
                            </strong>
                        </span>
                        <span class="font-semibold text-gray-700">
                            Saldo restante:
                            <strong class="font-mono text-sm text-gray-900">
                                {{ formatearMoneda(saldoRestanteCuotas) }}
                            </strong>
                        </span>
                    </div>
                    <button
                        type="button"
                        :disabled="!puedeAgregarCuota"
                        class="rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-40"
                        @click="agregarCuota"
                    >
                        + Agregar cuota/comprobante
                    </button>
                </div>

                <p
                    v-if="excedeCostoAdquisicion"
                    role="alert"
                    class="rounded border border-red-300 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700"
                >
                    La suma de las cuotas ({{ formatearMoneda(sumaCuotas) }}) excede el Costo de Adquisición ({{ formatearMoneda(costoAdquisicion) }}). Ajusta los montos para continuar.
                </p>

                <div class="space-y-3">
                    <div
                        v-for="(cuota, idx) in pagoForm.cuotas"
                        :key="idx"
                        class="space-y-2 rounded-xl border border-gray-200 bg-white p-3.5 shadow-2xs"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-extrabold uppercase tracking-wide text-gray-800">
                                Comprobante de Cuota #{{ idx + 1 }}
                            </span>
                            <button
                                v-if="pagoForm.cuotas.length > 1"
                                type="button"
                                class="rounded bg-red-100 px-2.5 py-1 text-xs font-bold text-red-700 hover:bg-red-200"
                                title="Quitar cuota"
                                @click="eliminarCuota(idx)"
                            >
                                ✕ Quitar
                            </button>
                        </div>

                        <LectorComprobanteForm
                            :form="cuota"
                            modulo="validacion_documentos"
                            campo-monto="monto"
                            campo-archivo="comprobante"
                        />
                    </div>
                </div>
            </div>

            <!-- OPCIÓN 3: CONTADO CON LECTOR IA REUTILIZABLE -->
            <div
                v-else
                class="space-y-3 rounded-lg border border-emerald-200 bg-emerald-50/40 p-4"
            >
                <p class="text-xs font-bold text-emerald-950">
                    Comprobante de pago de contado (Referencia adquisición: {{ formatearMoneda(costoAdquisicion) }})
                </p>

                <LectorComprobanteForm
                    :form="pagoForm"
                    modulo="validacion_documentos"
                    campo-monto="monto_contado"
                    campo-archivo="documento_comprobante"
                />
            </div>

            <div class="flex justify-end">
                <button
                    type="submit"
                    :disabled="!puedeEnviarFormaPago"
                    class="rounded-md bg-emerald-700 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {{ pagoForm.processing ? 'Registrando e ingresando...' : 'Registrar forma de pago e ingresar al inventario' }}
                </button>
            </div>
        </form>

        <!-- RESUMEN DE PAGO / CRÉDITO YA REGISTRADO -->
        <div v-else class="space-y-4 p-5 text-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-3">
                    <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold uppercase text-emerald-800">
                        Forma de pago: {{ etiquetaFormaPago(validacion.forma_pago || 'contado') }}
                    </span>
                    <span class="text-xs text-gray-600">
                        Total pagado: <strong class="font-mono text-gray-900">{{ formatearMoneda(totalPagadoRegistrado) }}</strong>
                        / {{ formatearMoneda(costoAdquisicion) }}
                    </span>
                </div>
                <span
                    v-if="saldoPendienteRegistrado <= 0.009"
                    class="rounded-full bg-green-100 px-3 py-1 text-xs font-bold text-green-800"
                >
                    ✅ Valor total cubierto (100%)
                </span>
                <span
                    v-else
                    class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-900"
                >
                    Saldo pendiente: {{ formatearMoneda(saldoPendienteRegistrado) }}
                </span>
            </div>

            <div v-if="validacion.credito" class="space-y-3 rounded-lg border border-indigo-200 bg-indigo-50 p-4 text-xs text-indigo-950">
                <p class="font-bold uppercase">Crédito registrado</p>
                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                    <span><strong>Monto total:</strong> {{ formatearMoneda(validacion.credito.monto_total) }}</span>
                    <span><strong>Vencimiento final:</strong> {{ validacion.credito.fecha_vencimiento }}</span>
                    <span><strong>Estado:</strong> {{ validacion.credito.pendiente_aprobacion ? 'Pendiente de aprobación' : validacion.credito.estado }}</span>
                    <span v-if="validacion.credito.numero_cuotas"><strong>Cuotas:</strong> {{ validacion.credito.numero_cuotas }}</span>
                    <span v-if="validacion.credito.monto_financiado"><strong>Financiado:</strong> {{ formatearMoneda(validacion.credito.monto_financiado) }}</span>
                </div>
                <p v-if="validacion.credito.observaciones" class="mt-2 italic text-indigo-800">
                    "{{ validacion.credito.observaciones }}"
                </p>

                <div
                    v-if="validacion.credito.pendiente_aprobacion"
                    role="alert"
                    class="space-y-2.5 rounded-md border-2 border-purple-300 bg-purple-50 p-3 text-purple-950"
                >
                    <p class="font-bold text-purple-900">⏳ Pendiente de aprobación de crédito (en revisión administrativa)</p>
                    <div v-if="validacion.puede_aprobar_credito" class="space-y-2.5 border-t border-purple-200 pt-3">
                        <p class="font-bold uppercase tracking-wide">Panel de Autorización (Administrativo / Administrador)</p>
                        <input
                            v-model="decisionCreditoForm.comentario_aprobacion_credito"
                            type="text"
                            maxlength="1000"
                            placeholder="Comentario u observación (opcional)..."
                            class="block w-full rounded-md border-purple-300 bg-white text-xs text-gray-900 shadow-sm"
                        />
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                :disabled="decisionCreditoForm.processing"
                                class="rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                                @click="decidirCredito('aprobado')"
                            >
                                Aprobar Crédito
                            </button>
                            <button
                                type="button"
                                :disabled="decisionCreditoForm.processing"
                                class="rounded-md bg-red-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-red-800 disabled:opacity-50"
                                @click="decidirCredito('rechazado')"
                            >
                                Rechazar Crédito
                            </button>
                        </div>
                    </div>
                </div>

                <div v-if="validacion.credito.cuotas && validacion.credito.cuotas.length" class="overflow-x-auto rounded-md border border-indigo-200 bg-white">
                    <table class="min-w-full divide-y divide-gray-200 text-xs">
                        <thead class="bg-indigo-50 text-left font-semibold uppercase text-indigo-900">
                            <tr>
                                <th class="px-3 py-2">Cuota</th>
                                <th class="px-3 py-2">Vencimiento</th>
                                <th class="px-3 py-2 text-right">Valor</th>
                                <th class="px-3 py-2">Estado</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="c in validacion.credito.cuotas" :key="c.id_cuota_credito">
                                <td class="px-3 py-1.5 font-bold">#{{ c.numero_cuota }}</td>
                                <td class="px-3 py-1.5">{{ c.fecha_vencimiento }}</td>
                                <td class="px-3 py-1.5 text-right font-mono">{{ formatearMoneda(c.valor_cuota) }}</td>
                                <td class="px-3 py-1.5">{{ c.estado }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div v-if="validacion.pagos && validacion.pagos.length" class="overflow-x-auto rounded-lg border border-gray-200">
                <table class="min-w-full divide-y divide-gray-200 text-xs">
                    <thead class="bg-gray-50 text-left font-semibold uppercase tracking-wide text-gray-600">
                        <tr>
                            <th class="px-4 py-2.5">Tipo</th>
                            <th class="px-4 py-2.5">Fecha</th>
                            <th class="px-4 py-2.5">Ordenante / Ref.</th>
                            <th class="px-4 py-2.5 text-right">Monto</th>
                            <th class="px-4 py-2.5">Registrado por</th>
                            <th class="px-4 py-2.5 text-right">Comprobante</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <tr v-for="pago in validacion.pagos" :key="pago.id_pago">
                            <td class="px-4 py-2.5 font-semibold uppercase text-gray-800">{{ pago.tipo_pago }}</td>
                            <td class="px-4 py-2.5 text-gray-600">{{ pago.fecha_comprobante || pago.fecha_pago }}</td>
                            <td class="px-4 py-2.5 text-gray-700">
                                <div v-if="pago.nombre_pagador" class="font-semibold text-gray-900">
                                    {{ pago.nombre_pagador }}
                                </div>
                                <div class="text-[11px] text-gray-500">
                                    <span v-if="pago.numero_comprobante" class="font-mono">Ref: {{ pago.numero_comprobante }}</span>
                                    <span v-if="pago.banco_comprobante"> · {{ pago.banco_comprobante }}</span>
                                    <span v-if="!pago.nombre_pagador && !pago.numero_comprobante">—</span>
                                </div>
                            </td>
                            <td class="px-4 py-2.5 text-right font-mono font-bold text-gray-900">{{ formatearMoneda(pago.monto) }}</td>
                            <td class="px-4 py-2.5 text-gray-600">{{ pago.registrado_por || 'N/D' }}</td>
                            <td class="px-4 py-2.5 text-right">
                                <a
                                    :href="pago.comprobante_url"
                                    class="font-semibold text-emerald-700 hover:text-emerald-900"
                                >
                                    Descargar comprobante
                                </a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- AÑADIR OTRO COMPROBANTE / CUOTA CON LECTOR IA MIENTRAS EXISTA SALDO PENDIENTE -->
            <form
                v-if="saldoPendienteRegistrado > 0.009"
                class="space-y-3 rounded-lg border border-amber-200 bg-amber-50/50 p-4"
                @submit.prevent="registrarAbonoAdicional"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs font-bold uppercase tracking-wide text-amber-900">
                        + Añadir otro comprobante / cuota (pendiente {{ formatearMoneda(saldoPendienteRegistrado) }})
                    </p>
                </div>
                <div
                    v-if="abonoForm.errors.monto || abonoForm.errors.comprobante"
                    role="alert"
                    class="rounded border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700"
                >
                    <p v-if="abonoForm.errors.monto">{{ abonoForm.errors.monto }}</p>
                    <p v-if="abonoForm.errors.comprobante">{{ abonoForm.errors.comprobante }}</p>
                </div>
                <p v-if="abonoExcedeSaldo" role="alert" class="text-xs font-semibold text-red-700">
                    El valor ingresado excede el saldo pendiente ({{ formatearMoneda(saldoPendienteRegistrado) }}).
                </p>

                <LectorComprobanteForm
                    :key="claveResetAbono"
                    :form="abonoForm"
                    modulo="validacion_documentos"
                    campo-monto="monto"
                    campo-archivo="comprobante"
                />

                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="abonoForm.processing || !abonoForm.comprobante || Number(abonoForm.monto) <= 0 || abonoExcedeSaldo"
                        class="rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ abonoForm.processing ? 'Guardando...' : 'Agregar cuota y sincronizar en Pagos y Costos' }}
                    </button>
                </div>
            </form>
        </div>
    </section>
</template>
