<script setup>
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['placa-actualizada']);

const esVehiculoNuevo = computed(
    () => String(props.vehiculo.metodo_ingreso || '').trim().toLowerCase() === 'nuevos',
);
const autocompletarConIa = ref(true);
const escaneandoMatriculaNuevo = ref(false);
const advertenciaOcrNuevo = ref('');

const documentosExpediente = computed(() =>
    Array.isArray(props.vehiculo.documentos_expediente)
        ? props.vehiculo.documentos_expediente
        : [],
);

const documentosNuevo = computed(() => {
    if (Array.isArray(props.vehiculo.documentos_nuevo) && props.vehiculo.documentos_nuevo.length > 0) {
        return props.vehiculo.documentos_nuevo;
    }

    return [
        { clave: 'matricula', nombre: 'Matrícula', disponible: false, ver_url: null, descargar_url: null },
        { clave: 'revision', nombre: 'Revisión (RTV / Inspección)', disponible: false, ver_url: null, descargar_url: null },
        { clave: 'factura', nombre: 'Factura', disponible: false, ver_url: null, descargar_url: null },
    ];
});

const archivosSeleccionados = reactive({
    matricula: null,
    revision: null,
    factura: null,
});

const inputsArchivo = reactive({
    matricula: null,
    revision: null,
    factura: null,
});

const tipoSubiendo = ref('');
const mensajeExito = ref('');
const errorPorTipo = reactive({
    matricula: '',
    revision: '',
    factura: '',
});

const etiquetasDocumento = {
    matricula: 'Matrícula',
    revision: 'Revisión (RTV / Inspección)',
    factura: 'Factura',
};

const subirForm = useForm({
    tipo: '',
    archivo: null,
});

const matriculaActualizadaInput = ref(null);
const matriculaActualizadaForm = useForm({
    archivo: null,
});
const mensajeMatriculaActualizada = ref('');

const seleccionarMatriculaActualizada = (event) => {
    matriculaActualizadaForm.archivo = event.target.files?.[0] || null;
    matriculaActualizadaForm.clearErrors();
    mensajeMatriculaActualizada.value = '';
};

const subirMatriculaActualizada = () => {
    if (!matriculaActualizadaForm.archivo || matriculaActualizadaForm.processing) {
        return;
    }

    matriculaActualizadaForm.post(route('vehiculos.matricula-actualizada.store', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            matriculaActualizadaForm.reset();
            if (matriculaActualizadaInput.value) {
                matriculaActualizadaInput.value.value = '';
            }
            mensajeMatriculaActualizada.value = 'Matrícula actualizada guardada correctamente en almacenamiento privado.';
        },
    });
};

const seleccionarArchivo = (clave, event) => {
    archivosSeleccionados[clave] = event.target.files?.[0] || null;
    errorPorTipo[clave] = '';
    mensajeExito.value = '';
};

const subirDocumentoNuevo = async (clave) => {
    const archivo = archivosSeleccionados[clave];
    if (!archivo || subirForm.processing || escaneandoMatriculaNuevo.value) {
        return;
    }

    // Flujo exclusivo para Matrícula de vehículos Nuevos: subir en privado + OCR IA + autocompletar ficha y placa
    if (esVehiculoNuevo.value && clave === 'matricula') {
        errorPorTipo.matricula = '';
        mensajeExito.value = '';
        advertenciaOcrNuevo.value = '';
        escaneandoMatriculaNuevo.value = true;
        tipoSubiendo.value = 'matricula';

        try {
            const fd = new FormData();
            fd.append('archivo', archivo);
            fd.append('autocompletar_ia', autocompletarConIa.value ? '1' : '0');

            const { data } = await axios.post(
                route('vehiculos.matricula-nuevo.store', props.vehiculo.id_vehiculo),
                fd,
                {
                    headers: {
                        'Content-Type': 'multipart/form-data',
                        Accept: 'application/json',
                    },
                },
            );

            archivosSeleccionados.matricula = null;
            if (inputsArchivo.matricula) {
                inputsArchivo.matricula.value = '';
            }

            mensajeExito.value = data?.mensaje || 'Matrícula guardada correctamente.';
            if (data?.ocr_warning) {
                advertenciaOcrNuevo.value = data.ocr_warning;
            }

            const nuevaPlaca = data?.placa_actualizada ? data.placa_final : null;
            router.reload({
                only: ['vehiculos'],
                preserveScroll: true,
                onSuccess: () => {
                    if (nuevaPlaca) {
                        emit('placa-actualizada', nuevaPlaca);
                    }
                },
            });
        } catch (err) {
            errorPorTipo.matricula =
                err?.response?.data?.errors?.archivo?.[0]
                || err?.response?.data?.message
                || 'No se pudo procesar la matrícula.';
        } finally {
            escaneandoMatriculaNuevo.value = false;
            tipoSubiendo.value = '';
        }

        return;
    }

    errorPorTipo[clave] = '';
    mensajeExito.value = '';
    tipoSubiendo.value = clave;
    subirForm.tipo = clave;
    subirForm.archivo = archivo;

    subirForm.post(route('vehiculos.documentos.nuevo.store', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            archivosSeleccionados[clave] = null;
            if (inputsArchivo[clave]) {
                inputsArchivo[clave].value = '';
            }
            subirForm.reset();
            mensajeExito.value = `${etiquetasDocumento[clave] || 'Documento'} guardada correctamente en almacenamiento privado.`;
        },
        onError: (errors) => {
            errorPorTipo[clave] = errors.archivo || errors.tipo || 'No se pudo subir el archivo.';
        },
        onFinish: () => {
            tipoSubiendo.value = '';
        },
    });
};

const totalCargadosNuevo = computed(
    () => documentosNuevo.value.filter((doc) => doc.disponible).length,
);

const documentosFaltantesSubibles = computed(() => {
    if (esVehiculoNuevo.value) {
        return [];
    }

    const clavesDisponibles = new Set(documentosExpediente.value.map((doc) => doc.clave));
    const faltantes = [];

    if (!clavesDisponibles.has('matricula')) {
        faltantes.push({ clave: 'matricula', nombre: 'Matrícula' });
    }

    if (!clavesDisponibles.has('revision')) {
        faltantes.push({ clave: 'revision', nombre: 'Revisión (RTV / Inspección)' });
    }

    return faltantes;
});
</script>

<template>
    <section class="overflow-hidden rounded-lg border border-gray-200 bg-white">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <div>
                <h4 class="text-sm font-bold uppercase tracking-wide text-gray-800">
                    {{
                        esVehiculoNuevo
                            ? 'B. Documentación de Vehículo Nuevo'
                            : 'B. Expediente Documental del Vehículo'
                    }}
                </h4>
                <p class="mt-0.5 text-xs text-gray-500">
                    {{
                        esVehiculoNuevo
                            ? 'Sube, visualiza o descarga los 3 documentos privados correspondientes a un vehículo nuevo.'
                            : 'Visualiza o descarga de forma segura los documentos privados aprobados en el expediente.'
                    }}
                </p>
            </div>
            <span
                v-if="esVehiculoNuevo"
                :class="totalCargadosNuevo === 3 ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-900'"
                class="rounded-full px-2.5 py-0.5 text-xs font-bold"
            >
                {{ totalCargadosNuevo }}/3 cargados
            </span>
            <span
                v-else
                class="rounded-full bg-indigo-100 px-2.5 py-0.5 text-xs font-bold text-indigo-800"
            >
                {{ documentosExpediente.length }} {{ documentosExpediente.length === 1 ? 'documento' : 'documentos' }}
            </span>
        </div>

        <div
            v-if="mensajeExito"
            role="status"
            class="mx-4 mt-3 flex items-center justify-between gap-2 rounded-md border border-green-200 bg-green-50 px-3 py-2 text-xs font-semibold text-green-800"
        >
            <span>✅ {{ mensajeExito }}</span>
            <button
                type="button"
                class="shrink-0 text-green-700 hover:text-green-900"
                @click="mensajeExito = ''"
            >
                ✕
            </button>
        </div>

        <!-- MODO VEHÍCULO NUEVO: Subida y descarga de Matrícula, Revisión (RTV) y Factura -->
        <div v-if="esVehiculoNuevo" class="grid grid-cols-1 gap-3 p-4 md:grid-cols-3">
            <div
                v-for="doc in documentosNuevo"
                :key="doc.clave"
                class="flex flex-col justify-between gap-3 rounded-lg border p-3.5"
                :class="doc.disponible ? 'border-green-200 bg-green-50/40' : 'border-amber-200 bg-amber-50/40'"
            >
                <div class="space-y-2">
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-sm font-bold text-gray-900">
                            {{ doc.nombre }}
                        </p>
                        <span
                            :class="doc.disponible ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-900'"
                            class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-bold"
                        >
                            {{ doc.disponible ? '✅ Cargado' : '📄 Pendiente' }}
                        </span>
                    </div>

                    <div v-if="doc.disponible" class="flex flex-wrap items-center gap-2">
                        <a
                            :href="doc.ver_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center rounded-md bg-gray-900 px-2.5 py-1 text-xs font-semibold text-yellow-400 transition hover:bg-gray-800"
                        >
                            Ver
                        </a>
                        <a
                            :href="doc.descargar_url"
                            class="inline-flex items-center rounded-md bg-indigo-700 px-2.5 py-1 text-xs font-semibold text-white transition hover:bg-indigo-800"
                        >
                            Descargar
                        </a>
                    </div>
                </div>

                <form class="space-y-2 border-t border-gray-200/80 pt-2.5" @submit.prevent="subirDocumentoNuevo(doc.clave)">
                    <input
                        :ref="(el) => { inputsArchivo[doc.clave] = el; }"
                        type="file"
                        accept="image/jpeg,image/png,image/webp,.pdf"
                        class="block w-full text-[11px] text-gray-700 file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2.5 file:py-1 file:text-[11px] file:font-semibold file:text-white hover:file:bg-gray-700"
                        @change="seleccionarArchivo(doc.clave, $event)"
                    />
                    <label
                        v-if="doc.clave === 'matricula'"
                        class="flex cursor-pointer items-start gap-1.5 rounded bg-indigo-50/70 px-2 py-1.5 text-[10px] leading-snug text-indigo-950"
                    >
                        <input
                            v-model="autocompletarConIa"
                            type="checkbox"
                            class="mt-0.5 h-3.5 w-3.5 rounded border-indigo-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span>Rellenar datos técnicos faltantes y actualizar placa automáticamente</span>
                    </label>
                    <button
                        type="submit"
                        :disabled="subirForm.processing || escaneandoMatriculaNuevo || !archivosSeleccionados[doc.clave]"
                        class="w-full rounded-md px-3 py-1.5 text-xs font-bold text-white transition disabled:cursor-not-allowed disabled:opacity-50"
                        :class="doc.clave === 'matricula' && autocompletarConIa ? 'bg-gray-900 text-yellow-400 hover:bg-gray-800' : 'bg-emerald-700 hover:bg-emerald-800'"
                    >
                        {{
                            tipoSubiendo === doc.clave
                                ? (doc.clave === 'matricula' && autocompletarConIa ? 'Escaneando con IA...' : 'Subiendo...')
                                : doc.clave === 'matricula' && autocompletarConIa
                                    ? 'Subir y Autocompletar Ficha con IA'
                                    : doc.disponible
                                        ? `Reemplazar ${doc.nombre.split(' ')[0]}`
                                        : `Subir ${doc.nombre.split(' ')[0]}`
                        }}
                    </button>
                    <p
                        v-if="doc.clave === 'matricula' && advertenciaOcrNuevo"
                        class="text-[10px] font-medium text-amber-800"
                    >
                        ⚠ {{ advertenciaOcrNuevo }}
                    </p>
                    <p
                        v-if="errorPorTipo[doc.clave]"
                        role="alert"
                        class="text-[11px] font-medium text-red-600"
                    >
                        {{ errorPorTipo[doc.clave] }}
                    </p>
                </form>
            </div>
        </div>

        <!-- MODO VEHÍCULO APROBADO DESDE VALIDACIÓN: Visualización y descarga de respaldos existentes -->
        <div v-else class="space-y-4 p-4">
            <div v-if="documentosExpediente.length > 0" class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                <div
                    v-for="doc in documentosExpediente"
                    :key="doc.clave"
                    class="flex items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50/70 px-3 py-2.5"
                >
                    <div class="min-w-0">
                        <p class="truncate text-xs font-bold text-gray-900" :title="doc.nombre">
                            {{ doc.nombre }}
                        </p>
                        <p class="text-[11px] text-emerald-700">
                            Disponible (privado)
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <a
                            :href="doc.ver_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded bg-gray-900 px-2.5 py-1 text-[11px] font-semibold text-yellow-400 transition hover:bg-gray-800"
                        >
                            Ver
                        </a>
                        <a
                            :href="doc.descargar_url"
                            class="rounded bg-indigo-700 px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-indigo-800"
                        >
                            Descargar
                        </a>
                    </div>
                </div>
            </div>
            <p v-else class="text-xs italic text-gray-500">
                Este vehículo aún no registra documentos adjuntos en el almacenamiento privado.
            </p>

            <!-- Carga directa de Matrícula y/o RTV cuando aún no están subidos -->
            <div
                v-if="documentosFaltantesSubibles.length > 0"
                class="space-y-2.5 border-t border-gray-200 pt-3.5"
            >
                <p class="text-xs font-bold uppercase tracking-wide text-amber-800">
                    Documentación pendiente por subir
                </p>
                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                    <div
                        v-for="doc in documentosFaltantesSubibles"
                        :key="doc.clave"
                        class="flex flex-col justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50/50 p-3.5"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <p class="text-sm font-bold text-gray-900">
                                {{ doc.nombre }}
                            </p>
                            <span class="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-900">
                                📄 Pendiente
                            </span>
                        </div>

                        <form class="space-y-2 border-t border-amber-200/80 pt-2.5" @submit.prevent="subirDocumentoNuevo(doc.clave)">
                            <input
                                :ref="(el) => { inputsArchivo[doc.clave] = el; }"
                                type="file"
                                accept="image/jpeg,image/png,image/webp,.pdf"
                                class="block w-full text-[11px] text-gray-700 file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2.5 file:py-1 file:text-[11px] file:font-semibold file:text-white hover:file:bg-gray-700"
                                @change="seleccionarArchivo(doc.clave, $event)"
                            />
                            <button
                                type="submit"
                                :disabled="subirForm.processing || !archivosSeleccionados[doc.clave]"
                                class="w-full rounded-md bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {{
                                    tipoSubiendo === doc.clave
                                        ? 'Subiendo...'
                                        : `Subir ${doc.nombre.split(' ')[0]}`
                                }}
                            </button>
                            <p
                                v-if="errorPorTipo[doc.clave]"
                                role="alert"
                                class="text-[11px] font-medium text-red-600"
                            >
                                {{ errorPorTipo[doc.clave] }}
                            </p>
                        </form>
                    </div>
                </div>
            </div>

            <!-- SLOT OPCIONAL: MATRÍCULA ACTUALIZADA (GENERADA) — CUANDO ES PROPIO O SE SALDÓ GENERAR MATRÍCULA -->
            <div
                v-if="vehiculo.habilita_matricula_actualizada"
                class="mt-4 rounded-lg border p-4"
                :class="vehiculo.tiene_matricula_actualizada ? 'border-emerald-200 bg-emerald-50/40' : 'border-slate-200 bg-slate-50/70'"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="text-sm font-bold text-gray-900">
                            🪪 Matrícula Actualizada (Generada)
                            <span class="ml-1 rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-semibold text-slate-700">
                                Opcional
                            </span>
                        </p>
                        <p class="mt-0.5 text-xs text-gray-500">
                            Sube el PDF o imagen de la nueva matrícula emitida a nombre del concesionario (almacenamiento privado; no genera alerta si aún no se carga).
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span
                            v-if="vehiculo.tiene_matricula_actualizada"
                            class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                        >
                            ✓ Cargada
                        </span>
                        <a
                            v-if="vehiculo.matricula_actualizada_ver_url"
                            :href="vehiculo.matricula_actualizada_ver_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-md bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                        >
                            Ver
                        </a>
                        <a
                            v-if="vehiculo.matricula_actualizada_descargar_url"
                            :href="vehiculo.matricula_actualizada_descargar_url"
                            class="rounded-md bg-gray-900 px-2.5 py-1 text-xs font-semibold text-white hover:bg-gray-800"
                        >
                            Descargar
                        </a>
                    </div>
                </div>

                <form
                    class="mt-3 flex flex-col gap-2.5 sm:flex-row sm:items-center"
                    @submit.prevent="subirMatriculaActualizada"
                >
                    <input
                        ref="matriculaActualizadaInput"
                        type="file"
                        accept="image/jpeg,image/png,image/webp,.pdf"
                        class="block flex-1 text-xs text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-gray-700"
                        @change="seleccionarMatriculaActualizada"
                    />
                    <button
                        type="submit"
                        :disabled="matriculaActualizadaForm.processing || !matriculaActualizadaForm.archivo"
                        class="shrink-0 rounded-md bg-emerald-700 px-4 py-1.5 text-xs font-bold text-white shadow-sm hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{
                            matriculaActualizadaForm.processing
                                ? 'Subiendo...'
                                : vehiculo.tiene_matricula_actualizada
                                  ? 'Reemplazar matrícula'
                                  : 'Subir Matrícula Actualizada'
                        }}
                    </button>
                </form>

                <p v-if="mensajeMatriculaActualizada" class="mt-2 text-xs font-semibold text-emerald-700">
                    ✅ {{ mensajeMatriculaActualizada }}
                </p>
                <p v-if="matriculaActualizadaForm.errors.archivo" class="mt-2 text-xs font-semibold text-red-600">
                    {{ matriculaActualizadaForm.errors.archivo }}
                </p>
            </div>
        </div>
    </section>
</template>
