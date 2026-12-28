<script setup>
import LectorFacturaIA from '@/Components/Contabilidad/LectorFacturaIA.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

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

const puedeSubirFactura = computed(() =>
    ['pendiente_comprobante', 'aprobada'].includes(props.validacion.estado_revision),
);

const tieneFacturaSubida = computed(() =>
    Boolean(props.validacion.tiene_factura || props.validacion.factura_url),
);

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
        <!-- Aviso informativo de gestión por lote -->
        <div class="rounded-xl border border-indigo-200 bg-indigo-50/80 p-4 text-xs text-indigo-950">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="space-y-1">
                    <p class="font-extrabold text-indigo-950">
                        El pago de vehículos categoría Empresa / Nuevos se gestiona por Lote en el módulo Pago a Proveedores.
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

        <!-- Bloque de carga / visualización de factura con LectorFacturaIA -->
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 class="text-sm font-extrabold text-gray-900">
                        Factura del vehículo (Obligatoria para ingreso a inventario y Contabilidad)
                    </h4>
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
    </div>
</template>
