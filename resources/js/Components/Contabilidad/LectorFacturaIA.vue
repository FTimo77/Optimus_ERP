<script setup>
import axios from 'axios';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    form: {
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
    modulo: {
        type: String,
        default: 'contabilidad',
    },
    campoTotal: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['archivo-seleccionado', 'ocr-completado', 'ocr-fallido']);

const MENSAJE_FALLO_IA = '⚠ La IA no respondió o falló la lectura. Puedes continuar subiendo la factura manualmente.';

const analizando = ref(false);
const mensajeOcr = ref('');
const requiereRevision = ref(false);
const falloIa = ref(false);
const camposDudosos = ref([]);
const nombreArchivo = ref('');
const avisoRetencionProveedor = ref('');
const proveedorDetectadoSinRetencion = ref(false);
const nombreProveedorDetectado = ref('');
let abortControllerOcr = null;

const esDudoso = (campo) => camposDudosos.value.includes(campo);

const recalcularTotales = () => {
    const sub0 = Math.max(0, Number(props.form.subtotal_0 || 0));
    const subIva = Math.max(0, Number(props.form.subtotal_iva || 0));
    const porcIva = Math.max(0, Number(props.form.porcentaje_iva ?? props.ivaVigente));
    const valorIva = Number(((subIva * porcIva) / 100).toFixed(2));
    const totalFactura = Number((sub0 + subIva + valorIva).toFixed(2));

    props.form.valor_iva = valorIva;
    props.form.total_factura = totalFactura;
    if (props.campoTotal && totalFactura > 0 && (!props.form[props.campoTotal] || Number(props.form[props.campoTotal]) <= 0)) {
        props.form[props.campoTotal] = totalFactura;
    }
};

watch(
    () => [props.form.subtotal_0, props.form.subtotal_iva, props.form.porcentaje_iva],
    () => {
        recalcularTotales();
    },
);

const porcentajeIrSeleccionado = computed(() => {
    const id = Number(props.form.retencion_ir_id || 0);
    if (!id) return 0;
    const found = props.retencionesIr.find((r) => Number(r.id) === id);
    return found ? Number(found.porcentaje || 0) : 0;
});

const porcentajeIvaRetSeleccionado = computed(() => {
    const id = Number(props.form.retencion_iva_id || 0);
    if (!id) return 0;
    const found = props.retencionesIva.find((r) => Number(r.id) === id);
    return found ? Number(found.porcentaje || 0) : 0;
});

const valorRetencionIr = computed(() => {
    const baseIr = Math.max(0, Number(props.form.subtotal_0 || 0)) + Math.max(0, Number(props.form.subtotal_iva || 0));
    return Number(((baseIr * porcentajeIrSeleccionado.value) / 100).toFixed(2));
});

const valorRetencionIva = computed(() => {
    const baseIva = Math.max(0, Number(props.form.valor_iva || 0));
    return Number(((baseIva * porcentajeIvaRetSeleccionado.value) / 100).toFixed(2));
});

const totalNetoAPagar = computed(() => {
    const total = Math.max(0, Number(props.form.total_factura || 0));
    return Math.max(0, Number((total - valorRetencionIr.value - valorRetencionIva.value).toFixed(2)));
});

const activarModoManualRespaldo = (archivo, motivo = MENSAJE_FALLO_IA) => {
    if (archivo) {
        nombreArchivo.value = archivo.name;
        props.form.archivo_factura = archivo;
        emit('archivo-seleccionado', archivo);
    }
    falloIa.value = true;
    requiereRevision.value = true;
    mensajeOcr.value = motivo;
    props.form.datos_ocr_json = JSON.stringify({
        success: false,
        ocr_fallido: true,
        requiere_revision_manual: true,
        motivo,
    });
    emit('ocr-fallido', { motivo, archivo: props.form.archivo_factura });
};

const cancelarEscaneoYContinuarManual = () => {
    if (abortControllerOcr) {
        abortControllerOcr.abort();
        abortControllerOcr = null;
    }
    analizando.value = false;
    activarModoManualRespaldo(
        props.form.archivo_factura,
        '⚠ Escaneo IA omitido. El archivo se conservó y puedes subir la factura manualmente.',
    );
};

const onSeleccionarSinEscanear = (event) => {
    const archivo = event.target.files?.[0] || null;
    if (!archivo) return;

    if (abortControllerOcr) {
        abortControllerOcr.abort();
        abortControllerOcr = null;
    }
    analizando.value = false;
    camposDudosos.value = [];
    avisoRetencionProveedor.value = '';
    proveedorDetectadoSinRetencion.value = false;
    nombreProveedorDetectado.value = '';
    props.form.actualizar_retencion_proveedor = false;

    activarModoManualRespaldo(
        archivo,
        '⚠ Factura adjuntada sin escaneo IA. Puedes subir la factura y completar o dejar los campos opcionales.',
    );
};

const ejecutarAnalisisOcr = async (archivo) => {
    if (!archivo) return;

    if (abortControllerOcr) {
        abortControllerOcr.abort();
    }
    abortControllerOcr = new AbortController();

    analizando.value = true;
    falloIa.value = false;
    mensajeOcr.value = '';
    requiereRevision.value = false;
    camposDudosos.value = [];
    avisoRetencionProveedor.value = '';
    proveedorDetectadoSinRetencion.value = false;
    nombreProveedorDetectado.value = '';
    props.form.actualizar_retencion_proveedor = false;

    try {
        const fd = new FormData();
        fd.append('factura', archivo);
        fd.append('modulo', props.modulo);

        const { data } = await axios.post(route('facturas.analizar-ocr'), fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
            timeout: 25000,
            signal: abortControllerOcr.signal,
        });

        const d = data?.datos || {};
        const tieneAlgunDato = Boolean(
            d.numero_factura
            || d.clave_acceso_sri
            || d.fecha_emision_factura
            || d.ruc_emisor
            || d.razon_social_emisor
            || (d.subtotal_0 !== null && d.subtotal_0 !== undefined && Number(d.subtotal_0) > 0)
            || (d.subtotal_iva !== null && d.subtotal_iva !== undefined && Number(d.subtotal_iva) > 0)
            || (d.total_factura !== null && d.total_factura !== undefined && Number(d.total_factura) > 0),
        );

        if (data?.success === false || data?.ocr_fallido === true || !tieneAlgunDato) {
            activarModoManualRespaldo(archivo, MENSAJE_FALLO_IA);
            return;
        }

        if (d.numero_factura) props.form.numero_factura = d.numero_factura;
        if (d.clave_acceso_sri) props.form.clave_acceso_sri = d.clave_acceso_sri;
        if (d.fecha_emision_factura) props.form.fecha_emision_factura = d.fecha_emision_factura;
        if (d.ruc_emisor) props.form.ruc_emisor = d.ruc_emisor;
        if (d.razon_social_emisor) props.form.razon_social_emisor = d.razon_social_emisor;
        if (d.subtotal_0 !== null && d.subtotal_0 !== undefined) props.form.subtotal_0 = Number(d.subtotal_0);
        if (d.subtotal_iva !== null && d.subtotal_iva !== undefined) props.form.subtotal_iva = Number(d.subtotal_iva);
        if (d.porcentaje_iva !== null && d.porcentaje_iva !== undefined) {
            props.form.porcentaje_iva = Number(d.porcentaje_iva);
        }
        recalcularTotales();

        // Autocompletado de proveedor y retenciones predeterminadas por RUC
        if (data?.proveedor_id) {
            props.form.id_proveedor = Number(data.proveedor_id);
            nombreProveedorDetectado.value = data.proveedor_nombre || '';

            const tieneIr = data.retencion_ir_id !== null && data.retencion_ir_id !== undefined;
            const tieneIva = data.retencion_iva_id !== null && data.retencion_iva_id !== undefined;

            if (tieneIr || tieneIva) {
                if (tieneIr) props.form.retencion_ir_id = Number(data.retencion_ir_id);
                if (tieneIva) props.form.retencion_iva_id = Number(data.retencion_iva_id);
                avisoRetencionProveedor.value = `Retenciones aplicadas automáticamente según el perfil del proveedor ${data.proveedor_nombre || ''}.`;
                proveedorDetectadoSinRetencion.value = false;
            } else {
                proveedorDetectadoSinRetencion.value = true;
            }
        }

        props.form.datos_ocr_json = JSON.stringify(data);
        requiereRevision.value = Boolean(data?.requiere_revision_manual);
        camposDudosos.value = Array.isArray(data?.campos_dudosos) ? data.campos_dudosos : [];
        mensajeOcr.value = data?.mensaje_alerta || 'Factura analizada.';
        emit('ocr-completado', data);
    } catch (err) {
        if (err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') {
            return;
        }
        activarModoManualRespaldo(archivo, MENSAJE_FALLO_IA);
    } finally {
        analizando.value = false;
        abortControllerOcr = null;
    }
};

const onSeleccionarFactura = async (event) => {
    const archivo = event.target.files?.[0] || null;
    if (!archivo) return;

    nombreArchivo.value = archivo.name;
    props.form.archivo_factura = archivo;
    emit('archivo-seleccionado', archivo);

    await ejecutarAnalisisOcr(archivo);
};
</script>

<template>
    <div class="space-y-4 rounded-xl border border-indigo-200 bg-indigo-50/40 p-4">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h4 class="text-xs font-extrabold uppercase tracking-wider text-indigo-950">
                    📄 Lector Inteligente de Factura Electrónica (PDF / Imagen)
                </h4>
                <p class="text-[11px] text-indigo-800/80">
                    Sube el RIDE (PDF) o foto de la factura para autocompletar RUC, clave SRI, subtotales e IVA.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <label
                    class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800"
                >
                    <span>{{ analizando ? 'Analizando con IA...' : 'Subir Factura (PDF/Img)' }}</span>
                    <input
                        type="file"
                        accept=".pdf,image/jpeg,image/png,image/webp"
                        class="hidden"
                        :disabled="analizando"
                        @change="onSeleccionarFactura"
                    />
                </label>

                <button
                    v-if="analizando"
                    type="button"
                    class="rounded-lg border border-amber-400 bg-amber-100 px-3 py-2 text-xs font-extrabold text-amber-950 shadow-2xs transition hover:bg-amber-200"
                    @click="cancelarEscaneoYContinuarManual"
                >
                    Subir sin escanear / Continuar
                </button>

                <label
                    v-else
                    class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-bold text-gray-700 shadow-2xs transition hover:bg-gray-100"
                >
                    <span>Subir sin escanear</span>
                    <input
                        type="file"
                        accept=".pdf,image/jpeg,image/png,image/webp"
                        class="hidden"
                        @change="onSeleccionarSinEscanear"
                    />
                </label>
            </div>
        </div>

        <div
            v-if="nombreArchivo || mensajeOcr"
            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2 text-xs"
            :class="
                requiereRevision || falloIa
                    ? 'border-amber-300 bg-amber-50 text-amber-950'
                    : 'border-emerald-300 bg-emerald-50 text-emerald-900'
            "
        >
            <div>
                <p v-if="nombreArchivo" class="font-semibold">
                    Archivo listo para subir: {{ nombreArchivo }}
                </p>
                <p v-if="mensajeOcr" class="mt-0.5 font-medium">{{ mensajeOcr }}</p>
            </div>
            <button
                v-if="falloIa && form.archivo_factura && !analizando"
                type="button"
                class="shrink-0 rounded-md border border-amber-400 bg-white px-2.5 py-1 text-[11px] font-bold text-amber-900 hover:bg-amber-100"
                @click="ejecutarAnalisisOcr(form.archivo_factura)"
            >
                ↻ Reintentar lectura IA
            </button>
        </div>

        <!-- Datos de cabecera SRI -->
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div>
                <label class="block text-[11px] font-bold text-gray-700">N° Factura (001-001-000000001)</label>
                <input
                    v-model="form.numero_factura"
                    type="text"
                    maxlength="20"
                    placeholder="001-001-000012345"
                    class="mt-1 w-full rounded-md border text-xs font-mono shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    :class="esDudoso('numero_factura') ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white'"
                />
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-700">Fecha Emisión Factura</label>
                <input
                    v-model="form.fecha_emision_factura"
                    type="date"
                    class="mt-1 w-full rounded-md border text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    :class="esDudoso('fecha_emision_factura') ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white'"
                />
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-700">RUC Emisor (13 dígitos)</label>
                <input
                    v-model="form.ruc_emisor"
                    type="text"
                    maxlength="13"
                    placeholder="1790012345001"
                    class="mt-1 w-full rounded-md border text-xs font-mono shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    :class="esDudoso('ruc_emisor') ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white'"
                />
            </div>
            <div class="sm:col-span-2">
                <label class="block text-[11px] font-bold text-gray-700">Razón Social Emisor</label>
                <input
                    v-model="form.razon_social_emisor"
                    type="text"
                    maxlength="255"
                    placeholder="Nombre comercial o razón social"
                    class="mt-1 w-full rounded-md border text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    :class="esDudoso('razon_social_emisor') ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white'"
                />
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-700">Clave de Acceso SRI (49 díg.)</label>
                <input
                    v-model="form.clave_acceso_sri"
                    type="text"
                    maxlength="49"
                    placeholder="49 dígitos SRI"
                    class="mt-1 w-full rounded-md border text-xs font-mono shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    :class="esDudoso('clave_acceso_sri') ? 'border-amber-400 bg-amber-50' : 'border-gray-300 bg-white'"
                />
            </div>
        </div>

        <!-- Desglose IVA -->
        <div class="grid grid-cols-2 gap-3 border-t border-indigo-200/80 pt-3 sm:grid-cols-5">
            <div>
                <label class="block text-[11px] font-bold text-gray-700">Subtotal 0% ($)</label>
                <input
                    v-model.number="form.subtotal_0"
                    type="number"
                    step="0.01"
                    min="0"
                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-right font-mono text-xs font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-700">Subtotal IVA ($)</label>
                <input
                    v-model.number="form.subtotal_iva"
                    type="number"
                    step="0.01"
                    min="0"
                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-right font-mono text-xs font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-700">% IVA</label>
                <input
                    v-model.number="form.porcentaje_iva"
                    type="number"
                    step="0.01"
                    min="0"
                    max="100"
                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-right font-mono text-xs font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-700">Valor IVA ($)</label>
                <input
                    :value="Number(form.valor_iva || 0).toFixed(2)"
                    type="text"
                    readonly
                    class="mt-1 w-full rounded-md border-gray-200 bg-gray-100 text-right font-mono text-xs font-bold text-gray-800"
                />
            </div>
            <div class="col-span-2 sm:col-span-1">
                <label class="block text-[11px] font-bold text-gray-900">Total Factura ($)</label>
                <input
                    :value="Number(form.total_factura || 0).toFixed(2)"
                    type="text"
                    readonly
                    class="mt-1 w-full rounded-md border-indigo-300 bg-indigo-100 text-right font-mono text-xs font-extrabold text-indigo-950"
                />
            </div>
        </div>

        <!-- Retenciones IR e IVA + Total Neto en vivo -->
        <div
            v-if="avisoRetencionProveedor"
            class="rounded-md border border-indigo-200 bg-indigo-100/70 px-3 py-1.5 text-[11px] font-semibold text-indigo-900"
        >
            ✨ {{ avisoRetencionProveedor }}
        </div>

        <div
            v-if="retencionesIr.length > 0 || retencionesIva.length > 0"
            class="grid grid-cols-1 gap-3 border-t border-indigo-200/80 pt-3 sm:grid-cols-3"
        >
            <div>
                <label class="block text-[11px] font-bold text-gray-700">Retención IR (opcional)</label>
                <select
                    v-model="form.retencion_ir_id"
                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                >
                    <option :value="null">Sin retención IR (0%)</option>
                    <option v-for="r in retencionesIr" :key="r.id" :value="r.id">
                        [{{ r.codigo_sri || 'IR' }}] {{ r.porcentaje }}% — {{ r.nombre }}
                    </option>
                </select>
                <p class="mt-0.5 text-[10px] font-mono text-gray-600">
                    Retenido IR: <strong>${{ valorRetencionIr.toFixed(2) }}</strong>
                </p>
            </div>

            <div>
                <label class="block text-[11px] font-bold text-gray-700">Retención IVA (opcional)</label>
                <select
                    v-model="form.retencion_iva_id"
                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                >
                    <option :value="null">Sin retención IVA (0%)</option>
                    <option v-for="r in retencionesIva" :key="r.id" :value="r.id">
                        [{{ r.codigo_sri || 'IVA' }}] {{ r.porcentaje }}% — {{ r.nombre }}
                    </option>
                </select>
                <p class="mt-0.5 text-[10px] font-mono text-gray-600">
                    Retenido IVA: <strong>${{ valorRetencionIva.toFixed(2) }}</strong>
                </p>
            </div>

            <div class="flex flex-col justify-between rounded-lg border border-emerald-300 bg-emerald-50 p-3">
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-emerald-800">
                    Total Neto a Pagar (en vivo)
                </span>
                <span class="font-mono text-xl font-extrabold text-emerald-950">
                    ${{ totalNetoAPagar.toFixed(2) }}
                </span>
                <span class="text-[10px] text-emerald-800">
                    Total ${{ Number(form.total_factura || 0).toFixed(2) }} − Ret. ${{ (valorRetencionIr + valorRetencionIva).toFixed(2) }}
                </span>
            </div>
        </div>

        <!-- Opción para guardar las retenciones elegidas como predeterminadas del proveedor -->
        <label
            v-if="form.id_proveedor && (form.retencion_ir_id || form.retencion_iva_id) && (proveedorDetectadoSinRetencion || !avisoRetencionProveedor)"
            class="inline-flex cursor-pointer items-center gap-2 rounded-md border border-indigo-200 bg-white px-3 py-2 text-xs font-medium text-gray-700"
        >
            <input
                v-model="form.actualizar_retencion_proveedor"
                type="checkbox"
                class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
            />
            <span>
                Actualizar como retención predeterminada de este proveedor
                <strong v-if="nombreProveedorDetectado">({{ nombreProveedorDetectado }})</strong>
            </span>
        </label>
    </div>
</template>
