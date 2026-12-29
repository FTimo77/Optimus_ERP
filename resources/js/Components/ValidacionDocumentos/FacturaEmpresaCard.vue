<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import LectorFacturaIA from '@/Components/Contabilidad/LectorFacturaIA.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    validacion: {
        type: Object,
        required: true,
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
});

const form = useForm({
    archivo_factura: null,
    id_proveedor: null,
    numero_factura: '',
    clave_acceso_sri: '',
    fecha_emision_factura: '',
    ruc_emisor: '',
    razon_social_emisor: '',
    subtotal_0: 0,
    subtotal_iva: 0,
    porcentaje_iva: props.ivaVigente,
    valor_iva: 0,
    total_factura: Number(props.validacion.costo_adquisicion || 0),
    retencion_ir_id: null,
    retencion_iva_id: null,
    actualizar_retencion_proveedor: false,
    datos_ocr_json: '',
});

const esIngresoLote = computed(() =>
    props.validacion.categoria_ingreso !== 'empresa'
        ? true
        : (props.validacion.es_ingreso_lote ?? true),
);

const puedeSubirFactura = computed(() =>
    ['pendiente_comprobante', 'aprobada'].includes(props.validacion.estado_revision),
);

const tieneFacturaSubida = computed(() =>
    Boolean(props.validacion.tiene_factura || props.validacion.factura_url),
);

const tieneComprobanteSubido = computed(() =>
    Boolean(props.validacion.comprobante_url),
);

const facturaPendiente = computed(() =>
    !esIngresoLote.value && !tieneFacturaSubida.value && (Boolean(props.validacion.factura_pendiente) || tieneComprobanteSubido.value),
);

const tabDocumentoPago = ref(
    Boolean(props.validacion.tiene_factura || props.validacion.factura_url) && !props.validacion.comprobante_url
        ? 'factura'
        : 'comprobante',
);

const hoyIso = new Date().toISOString().slice(0, 10);

const pagoEmpresaIndividual = computed(() => {
    const lista = Array.isArray(props.validacion.pagos) ? props.validacion.pagos : [];
    return lista.find((p) => p.tipo_pago === 'empresa_individual') || lista[0] || null;
});

const comprobanteForm = useForm({
    documento_comprobante: null,
    monto: pagoEmpresaIndividual.value?.monto
        ?? (Number(props.validacion.costo_adquisicion || 0) > 0 ? Number(props.validacion.costo_adquisicion) : ''),
    fecha_comprobante: pagoEmpresaIndividual.value?.fecha_comprobante
        || pagoEmpresaIndividual.value?.fecha_pago
        || hoyIso,
    nombre_pagador: pagoEmpresaIndividual.value?.nombre_pagador || '',
    beneficiario: pagoEmpresaIndividual.value?.beneficiario || '',
    numero_comprobante: pagoEmpresaIndividual.value?.numero_comprobante || '',
    banco_comprobante: pagoEmpresaIndividual.value?.banco_comprobante || '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    observaciones: '',
});

const subirComprobanteNoLote = () => {
    if (!comprobanteForm.documento_comprobante) return;
    comprobanteForm.post(route('validacion-documentos.comprobante.store', props.validacion.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            comprobanteForm.documento_comprobante = null;
            comprobanteForm.observaciones = '';
        },
    });
};

const urlPagoProveedores = computed(() =>
    props.validacion.lote_proveedor?.id
        ? route('pagos-proveedores.lotes.show', props.validacion.lote_proveedor.id)
        : route('pagos-proveedores.index', { tab: 'lotes' }),
);

const subirFactura = () => {
    if (!form.archivo_factura) return;
    form.post(route('validacion-documentos.factura.store', props.validacion.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.porcentaje_iva = props.ivaVigente;
        },
    });
};

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
</script>

<template>
    <div class="space-y-4">
        <!-- Badge de modalidad de ingreso Empresa (Por lote vs Individual) -->
        <div class="flex flex-wrap items-center gap-2">
            <span
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-extrabold"
                :class="
                    esIngresoLote
                        ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                        : 'border-sky-300 bg-sky-50 text-sky-900'
                "
            >
                {{ esIngresoLote ? '📦 Ingreso por lote' : '🚗 Ingreso individual (No lote)' }}
            </span>
            <span
                v-if="facturaPendiente"
                class="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-extrabold text-amber-900"
            >
                ⏳ Factura pendiente — puede subirse después
            </span>
        </div>

        <!-- Aviso informativo para ingreso individual (No lote) -->
        <div
            v-if="!esIngresoLote"
            class="rounded-xl border border-sky-200 bg-sky-50/80 p-4 text-xs text-sky-950"
        >
            <p class="font-extrabold text-sky-950">
                Ingreso individual (No lote): puedes subir un comprobante de pago para habilitar el vehículo en inventario y subir la factura después.
            </p>
            <p class="mt-1 text-sky-900/90">
                Este vehículo no se agrupa en un lote de proveedor. Si aún no cuentas con la factura, adjunta el <strong>comprobante de pago</strong> abajo para avanzar; la factura quedará marcada como <strong>pendiente</strong> hasta que la cargues.
            </p>
        </div>

        <!-- Subpestañas para Ingreso Individual (No lote): Comprobante de pago | Factura -->
        <div
            v-if="!esIngresoLote"
            role="tablist"
            aria-label="Tipo de documento de pago"
            class="flex flex-wrap items-center gap-2 border-b border-gray-200 pb-2"
        >
            <button
                type="button"
                role="tab"
                :aria-selected="tabDocumentoPago === 'comprobante'"
                class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-extrabold transition"
                :class="
                    tabDocumentoPago === 'comprobante'
                        ? 'bg-gray-900 text-yellow-400 shadow-xs'
                        : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                "
                @click="tabDocumentoPago = 'comprobante'"
            >
                <span>Comprobante de pago</span>
                <span
                    v-if="tieneComprobanteSubido"
                    class="inline-flex h-4 min-w-[1rem] items-center justify-center rounded-full bg-emerald-600 px-1.5 text-[10px] font-extrabold text-white"
                >
                    ✓
                </span>
            </button>

            <button
                type="button"
                role="tab"
                :aria-selected="tabDocumentoPago === 'factura'"
                class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-extrabold transition"
                :class="
                    tabDocumentoPago === 'factura'
                        ? 'bg-gray-900 text-yellow-400 shadow-xs'
                        : 'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                "
                @click="tabDocumentoPago = 'factura'"
            >
                <span>Factura</span>
                <span
                    v-if="tieneFacturaSubida"
                    class="inline-flex h-4 min-w-[1rem] items-center justify-center rounded-full bg-emerald-600 px-1.5 text-[10px] font-extrabold text-white"
                >
                    ✓
                </span>
                <span
                    v-else-if="facturaPendiente"
                    class="rounded-full bg-amber-500 px-2 py-0.5 text-[10px] font-extrabold text-white"
                >
                    Pendiente
                </span>
            </button>
        </div>

        <!-- Bloque exclusivo para Ingreso Individual (No lote): Comprobante de Pago -->
        <div
            v-if="!esIngresoLote"
            v-show="tabDocumentoPago === 'comprobante'"
            class="rounded-xl border border-sky-200 bg-white p-4 shadow-2xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 class="text-sm font-extrabold text-gray-900">
                        Comprobante de Pago (Alternativa a la Factura para avanzar al Inventario)
                    </h4>
                    <p class="text-[11px] text-gray-500">
                        Formatos permitidos: PDF, JPG, PNG o WebP (máx. 10 MB). Almacenamiento privado.
                    </p>
                </div>
                <div v-if="tieneComprobanteSubido" class="flex items-center gap-2">
                    <span class="rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800">
                        ✓ Comprobante registrado
                    </span>
                    <a
                        :href="`${validacion.comprobante_url}?inline=1`"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded-md border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-800 hover:bg-indigo-100"
                    >
                        Ver comprobante
                    </a>
                    <a
                        :href="validacion.comprobante_url"
                        class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                    >
                        Descargar
                    </a>
                </div>
            </div>

            <div
                v-if="tieneComprobanteSubido && pagoEmpresaIndividual"
                class="mt-3 grid grid-cols-2 gap-2.5 rounded-lg border border-emerald-200 bg-emerald-50/60 p-3 text-xs sm:grid-cols-4"
            >
                <div>
                    <span class="block text-[10px] font-bold uppercase text-gray-500">Monto pagado</span>
                    <span class="font-mono font-extrabold text-emerald-900">
                        {{ formatoMoneda(pagoEmpresaIndividual.monto) }}
                    </span>
                </div>
                <div>
                    <span class="block text-[10px] font-bold uppercase text-gray-500">N.º Comprobante</span>
                    <span class="font-mono font-bold text-gray-900">
                        {{ pagoEmpresaIndividual.numero_comprobante || '—' }}
                    </span>
                </div>
                <div>
                    <span class="block text-[10px] font-bold uppercase text-gray-500">Fecha</span>
                    <span class="font-semibold text-gray-900">
                        {{ pagoEmpresaIndividual.fecha_comprobante || pagoEmpresaIndividual.fecha_pago || '—' }}
                    </span>
                </div>
                <div>
                    <span class="block text-[10px] font-bold uppercase text-gray-500">Banco / Ordenante</span>
                    <span class="font-semibold text-gray-900">
                        {{ pagoEmpresaIndividual.banco_comprobante || pagoEmpresaIndividual.nombre_pagador || '—' }}
                    </span>
                </div>
            </div>

            <div v-if="!puedeSubirFactura" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                Aprueba primero el expediente en el <strong>Paso 2</strong> para habilitar la subida del comprobante de pago.
            </div>

            <form v-else class="mt-4 space-y-3" @submit.prevent="subirComprobanteNoLote">
                <LectorComprobanteForm
                    :form="comprobanteForm"
                    modulo="validacion_documentos"
                    campo-monto="monto"
                    campo-archivo="documento_comprobante"
                    :requerido="true"
                />

                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    <div>
                        <label for="empresa-nolote-banco" class="block text-xs font-bold text-gray-700">
                            Banco / Método de pago (opcional)
                        </label>
                        <input
                            id="empresa-nolote-banco"
                            v-model="comprobanteForm.banco_comprobante"
                            type="text"
                            maxlength="120"
                            placeholder="Ej. Banco Pichincha / Transferencia"
                            class="mt-1 block w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div>
                        <label for="empresa-nolote-obs" class="block text-xs font-bold text-gray-700">
                            Observaciones (opcional)
                        </label>
                        <input
                            id="empresa-nolote-obs"
                            v-model="comprobanteForm.observaciones"
                            type="text"
                            maxlength="1000"
                            placeholder="Ej. Pago directo contra entrega, factura en trámite"
                            class="mt-1 block w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                </div>

                <p v-if="comprobanteForm.errors.documento_comprobante" class="text-xs font-bold text-red-600">
                    {{ comprobanteForm.errors.documento_comprobante }}
                </p>
                <p v-if="comprobanteForm.errors.monto" class="text-xs font-bold text-red-600">
                    {{ comprobanteForm.errors.monto }}
                </p>

                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="comprobanteForm.processing || !comprobanteForm.documento_comprobante || Number(comprobanteForm.monto) <= 0"
                        class="rounded-lg bg-sky-700 px-5 py-2.5 text-xs font-extrabold text-white shadow-xs transition hover:bg-sky-800 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{
                            comprobanteForm.processing
                                ? 'Guardando comprobante...'
                                : (tieneComprobanteSubido ? 'Actualizar comprobante y asiento contable' : 'Guardar comprobante y habilitar inventario')
                        }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Bloque de carga / visualización de factura con LectorFacturaIA -->
        <div
            v-show="esIngresoLote || tabDocumentoPago === 'factura'"
            class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="text-sm font-extrabold text-gray-900">
                            {{
                                esIngresoLote
                                    ? 'Factura del vehículo (Obligatoria para ingreso a inventario y Contabilidad)'
                                    : 'Factura del vehículo (Registro fiscal en Contabilidad)'
                            }}
                        </h4>
                        <span
                            v-if="!esIngresoLote && !tieneFacturaSubida"
                            class="rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[10px] font-extrabold text-amber-900"
                        >
                            Factura pendiente — puede subirse después
                        </span>
                    </div>
                    <p class="text-[11px] text-gray-500">
                        Formatos permitidos: PDF, JPG, PNG o WebP (máx. 10 MB). Almacenamiento privado.
                    </p>
                </div>
                <div v-if="validacion.tiene_factura && validacion.factura_url" class="flex items-center gap-2">
                    <a
                        :href="validacion.factura_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded-md border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-800 hover:bg-indigo-100"
                    >
                        Ver factura
                    </a>
                    <a
                        :href="`${validacion.factura_url}?download=1`"
                        class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                    >
                        Descargar
                    </a>
                </div>
            </div>

            <div v-if="!puedeSubirFactura" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                Aprueba primero el expediente en el <strong>Paso 2</strong> para habilitar la subida de la factura.
            </div>

            <form v-else class="mt-4 space-y-4" @submit.prevent="subirFactura">
                <LectorFacturaIA
                    :form="form"
                    :iva-vigente="ivaVigente"
                    :retenciones-ir="retencionesIr"
                    :retenciones-iva="retencionesIva"
                    modulo="validacion_documentos"
                />

                <p v-if="form.errors.archivo_factura || form.errors.documento_factura" class="text-xs font-bold text-red-600">
                    {{ form.errors.archivo_factura || form.errors.documento_factura }}
                </p>

                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="form.processing || !form.archivo_factura"
                        class="rounded-lg bg-emerald-700 px-5 py-2.5 text-xs font-extrabold text-white shadow-xs transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ form.processing ? 'Subiendo...' : (validacion.tiene_factura ? 'Actualizar factura y asiento contable' : 'Subir factura e ingresar vehículo') }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Enlace y resumen hacia Pago a Proveedores (ubicado después de Subir Factura) -->
        <div
            v-if="esIngresoLote"
            class="rounded-xl border border-indigo-200 bg-indigo-50/80 p-4 text-xs text-indigo-950"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="space-y-1">
                    <p class="font-extrabold text-indigo-950">
                        El pago de vehículos categoría Empresa / Nuevos ingresados por lote se gestiona en Pago a Proveedores.
                    </p>
                    <p class="text-indigo-900/85">
                        Sube la <strong>Factura</strong> del vehículo (PDF o imagen en almacenamiento privado) para ingresar la unidad al inventario y registrarla automáticamente en <strong>Contabilidad → Libro Central</strong> como cuenta por pagar pendiente.
                    </p>
                    <div
                        v-if="validacion.lote_proveedor"
                        class="mt-1.5 inline-flex flex-wrap items-center gap-2 rounded-md border border-indigo-200 bg-white px-2.5 py-1 text-[11px]"
                    >
                        <span class="font-mono font-extrabold text-gray-900">
                            {{ validacion.lote_proveedor.numero_lote }}
                        </span>
                        <span class="text-gray-500">· Fecha: {{ validacion.lote_proveedor.fecha_lote }}</span>
                        <span class="font-semibold text-gray-800">
                            · Total lote: {{ formatoMoneda(validacion.lote_proveedor.monto_total) }}
                        </span>
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold uppercase text-amber-900">
                            {{ validacion.lote_proveedor.estado }}
                        </span>
                    </div>
                </div>
                <div class="flex shrink-0 flex-col items-end gap-1">
                    <Link
                        v-if="tieneFacturaSubida"
                        :href="urlPagoProveedores"
                        class="rounded-lg bg-gray-900 px-3 py-1.5 text-[11px] font-bold text-yellow-400 transition hover:bg-gray-800"
                    >
                        Ir a Pago a Proveedores →
                    </Link>
                    <button
                        v-else
                        type="button"
                        disabled
                        title="Sube la factura para habilitar el envío a Pago a Proveedores"
                        class="cursor-not-allowed rounded-lg bg-gray-300 px-3 py-1.5 text-[11px] font-bold text-gray-600 opacity-80"
                    >
                        Ir a Pago a Proveedores →
                    </button>
                    <span v-if="!tieneFacturaSubida" class="text-right text-[10px] font-semibold text-amber-800">
                        Sube la factura para habilitar el envío a Pago a Proveedores
                    </span>
                </div>
            </div>
        </div>
    </div>
</template>
