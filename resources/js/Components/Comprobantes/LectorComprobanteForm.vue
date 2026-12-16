<script setup>
import axios from 'axios';
import { computed, ref } from 'vue';

const props = defineProps({
    form: {
        type: Object,
        required: true,
    },
    modulo: {
        type: String,
        default: 'general',
    },
    campoMonto: {
        type: String,
        default: 'monto_final',
    },
    campoArchivo: {
        type: String,
        default: 'archivo_comprobante',
    },
    requerido: {
        type: Boolean,
        default: true,
    },
});

const emit = defineEmits(['datos-extraidos']);

const escaneando = ref(false);
const escaneoCompletado = ref(false);
const requiereRevisionManual = ref(false);
const camposDudosos = ref([]);
const mensajeAlerta = ref('');
const errorRed = ref('');

const esDudoso = (claveCampo) => camposDudosos.value.includes(claveCampo);

const claseInput = (claveCampo) =>
    esDudoso(claveCampo)
        ? 'border-amber-400 bg-amber-50/70 ring-1 ring-amber-300 focus:border-amber-500 focus:ring-amber-500'
        : 'border-gray-300 bg-white focus:border-yellow-500 focus:ring-yellow-500';

const onSeleccionarArchivo = async (event) => {
    const archivo = event.target.files?.[0] || null;
    props.form[props.campoArchivo] = archivo;

    if (!archivo) {
        return;
    }

    escaneando.value = true;
    escaneoCompletado.value = false;
    requiereRevisionManual.value = false;
    camposDudosos.value = [];
    mensajeAlerta.value = '';
    errorRed.value = '';

    try {
        const fd = new FormData();
        fd.append('comprobante', archivo);
        fd.append('modulo', props.modulo);

        const { data } = await axios.post(route('ocr.comprobante'), fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });

        const d = data?.datos ?? {};
        if (d.fecha_comprobante) {
            props.form.fecha_comprobante = d.fecha_comprobante;
        }
        if (d.nombre_pagador) {
            props.form.nombre_pagador = d.nombre_pagador;
        }
        if (d.beneficiario) {
            props.form.beneficiario = d.beneficiario;
        }
        if (d.numero_comprobante) {
            props.form.numero_comprobante = d.numero_comprobante;
        }
        if (d.monto !== null && d.monto !== undefined) {
            props.form[props.campoMonto] = d.monto;
        }
        if (d.banco_entidad) {
            props.form.banco_comprobante = d.banco_entidad;
        }

        requiereRevisionManual.value = Boolean(data?.requiere_revision_manual);
        camposDudosos.value = Array.isArray(data?.campos_dudosos) ? data.campos_dudosos : [];
        mensajeAlerta.value = data?.mensaje_alerta || '';

        props.form.lectura_manual_forzada = requiereRevisionManual.value;
        props.form.datos_ocr_comprobante = JSON.stringify({
            confianza: data?.confianza ?? {},
            campos_dudosos: camposDudosos.value,
            observacion_legibilidad: data?.observacion_legibilidad ?? '',
        });

        escaneoCompletado.value = true;
        emit('datos-extraidos', data);
    } catch {
        requiereRevisionManual.value = true;
        camposDudosos.value = ['fecha_comprobante', 'nombre_pagador', 'beneficiario', 'numero_comprobante', 'monto'];
        props.form.lectura_manual_forzada = true;
        errorRed.value = 'No se pudo analizar automáticamente el comprobante. Completa los campos manualmente.';
        escaneoCompletado.value = true;
    } finally {
        escaneando.value = false;
    }
};

const textoEstadoOk = computed(
    () => escaneoCompletado.value && !requiereRevisionManual.value && !errorRed.value,
);
</script>

<template>
    <div class="space-y-3 rounded-xl border border-gray-200 bg-gray-50/70 p-3.5 text-xs">
        <!-- Input de comprobante -->
        <div>
            <label class="block font-bold text-gray-800">
                🧾 Comprobante de Pago / Transferencia (PDF o imagen) {{ requerido ? '*' : '' }}
            </label>
            <p class="mt-0.5 text-[11px] text-gray-500">
                Al subir el archivo, Gemini Vision extraerá automáticamente fecha, ordenante, beneficiario, referencia y monto.
            </p>
            <input
                type="file"
                :required="requerido"
                accept=".pdf,.jpg,.jpeg,.png,.webp"
                class="mt-1.5 block w-full text-xs text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 py-1.5 file:text-xs file:font-bold file:text-yellow-400 hover:file:bg-gray-800"
                @change="onSeleccionarArchivo"
            />
        </div>

        <!-- Estado: Escaneando -->
        <div
            v-if="escaneando"
            class="flex items-center gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 font-bold text-indigo-900"
        >
            <span class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-indigo-600 border-t-transparent" />
            <span>Escaneando fecha y valores del comprobante...</span>
        </div>

        <!-- Alerta de baja legibilidad / revisión manual -->
        <div
            v-else-if="escaneoCompletado && (requiereRevisionManual || errorRed)"
            role="alert"
            class="rounded-lg border-2 border-amber-400 bg-amber-50 px-3 py-2 text-amber-950 shadow-2xs"
        >
            <p class="font-extrabold">
                ⚠️ Comprobante parcialmente ilegible o con baja nitidez: por favor ingresa o verifica manualmente los campos marcados en amarillo.
            </p>
            <p v-if="errorRed || mensajeAlerta" class="mt-0.5 text-[11px] text-amber-900">
                {{ errorRed || mensajeAlerta }}
            </p>
        </div>

        <!-- Badge éxito confianza alta -->
        <div
            v-else-if="textoEstadoOk"
            role="status"
            class="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 font-bold text-emerald-800"
        >
            ✓ Datos leídos automáticamente del comprobante (verifica antes de guardar)
            <span v-if="form.banco_comprobante" class="ml-1 font-normal text-emerald-700">
                · Banco: {{ form.banco_comprobante }}
            </span>
        </div>

        <!-- Campos del Comprobante (autocompletables y editables) -->
        <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
            <!-- Fecha -->
            <div>
                <div class="flex items-center justify-between gap-1">
                    <label class="font-bold text-gray-700">Fecha del comprobante</label>
                    <span v-if="esDudoso('fecha_comprobante')" class="text-[10px] font-extrabold text-amber-800">
                        ⚠ Verificar / Llenar manual
                    </span>
                </div>
                <input
                    v-model="form.fecha_comprobante"
                    type="date"
                    class="mt-1 w-full rounded-lg text-xs shadow-2xs"
                    :class="claseInput('fecha_comprobante')"
                />
            </div>

            <!-- N.º de Comprobante / Referencia -->
            <div>
                <div class="flex items-center justify-between gap-1">
                    <label class="font-bold text-gray-700">N.º de Comprobante / Ref.</label>
                    <span v-if="esDudoso('numero_comprobante')" class="text-[10px] font-extrabold text-amber-800">
                        ⚠ Verificar / Llenar manual
                    </span>
                </div>
                <input
                    v-model="form.numero_comprobante"
                    type="text"
                    maxlength="100"
                    placeholder="Secuencial o referencia bancaria"
                    class="mt-1 w-full rounded-lg text-xs shadow-2xs"
                    :class="claseInput('numero_comprobante')"
                />
            </div>

            <!-- Realizado por / Ordenante -->
            <div>
                <div class="flex items-center justify-between gap-1">
                    <label class="font-bold text-gray-700">Realizado por / Ordenante</label>
                    <span v-if="esDudoso('nombre_pagador')" class="text-[10px] font-extrabold text-amber-800">
                        ⚠ Verificar / Llenar manual
                    </span>
                </div>
                <input
                    v-model="form.nombre_pagador"
                    type="text"
                    maxlength="180"
                    placeholder="Nombre de la persona o empresa que realizó el pago"
                    class="mt-1 w-full rounded-lg text-xs shadow-2xs"
                    :class="claseInput('nombre_pagador')"
                />
            </div>

            <!-- Beneficiario / Receptor -->
            <div>
                <div class="flex items-center justify-between gap-1">
                    <label class="font-bold text-gray-700">Beneficiario (Receptor del pago)</label>
                    <span v-if="esDudoso('beneficiario')" class="text-[10px] font-extrabold text-amber-800">
                        ⚠ Verificar / Llenar manual
                    </span>
                </div>
                <input
                    v-model="form.beneficiario"
                    type="text"
                    maxlength="180"
                    placeholder="Nombre completo o empresa que recibe el dinero"
                    class="mt-1 w-full rounded-lg text-xs shadow-2xs"
                    :class="claseInput('beneficiario')"
                />
            </div>

            <!-- Monto -->
            <div class="sm:col-span-2">
                <div class="flex items-center justify-between gap-1">
                    <label class="font-bold text-gray-700">Monto real pagado ($) *</label>
                    <span v-if="esDudoso('monto')" class="text-[10px] font-extrabold text-amber-800">
                        ⚠ Verificar / Llenar manual
                    </span>
                </div>
                <input
                    v-model="form[campoMonto]"
                    type="number"
                    step="0.01"
                    min="0.01"
                    required
                    placeholder="0.00"
                    class="mt-1 w-full rounded-lg text-xs shadow-2xs"
                    :class="claseInput('monto')"
                />
            </div>
        </div>
    </div>
</template>
