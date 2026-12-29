<script setup>
import { fechaTexto } from '@/Composables/useValidacionDocumentoHelpers';
import { useForm, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    validacion: {
        type: Object,
        required: true,
    },
    tiposContrato: {
        type: Array,
        default: () => [],
    },
    numeroBloque: {
        type: [Number, String],
        default: null,
    },
    matriculaSubida: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['cuv-actualizado']);

const page = usePage();

const puedeAprobarORechazar = computed(() => {
    if (typeof props.validacion.puede_aprobar_rechazar === 'boolean') {
        return props.validacion.puede_aprobar_rechazar;
    }

    const roles = page.props.auth?.roles || [];
    const permissions = page.props.auth?.permissions || [];

    return roles.includes('Administracion')
        || roles.includes('Administrador')
        || permissions.includes('aprobar o rechazar solicitudes de compra');
});

const esEmpresa = computed(() => props.validacion.categoria_ingreso === 'empresa');
const esParticular = computed(
    () => String(props.validacion.categoria_ingreso || 'particular').trim().toLowerCase() === 'particular',
);
const tieneDiscrepanciaPlaca = computed(
    () => esEmpresa.value && Boolean(props.validacion.placa_discrepancia?.hay_discrepancia),
);

const tipoContratoCompraVenta = computed(() =>
    (props.tiposContrato || []).find(
        (t) => String(t.nombre || '').trim().toLowerCase() === 'contrato de compra y venta',
    ) || null,
);

const form = useForm({
    decision: '',
    id_tipo_contrato:
        props.validacion.categoria_ingreso === 'empresa'
            ? (tipoContratoCompraVenta.value?.id_tipo_contrato || props.validacion.id_tipo_contrato || '')
            : (props.validacion.id_tipo_contrato || ''),
    comentario_revision: '',
    comentario_reenvio: '',
    documento_cuv: null,
});

const archivoCuv = ref(null);
const escaneandoCuv = ref(false);
const errorCuv = ref('');
const cuvIaError = ref(
    props.validacion.resumen_auditoria?.cuv?.ia_disponible === false
        ? (props.validacion.resumen_auditoria?.cuv?.mensaje_ia || 'El archivo del CUV se guardó correctamente, pero el escáner automático con IA no está disponible en este momento.')
        : '',
);
const erroresValidacionCuv = ref([]);
const resultadoCuv = ref(props.validacion.resumen_auditoria?.cuv || null);
const cuvSubido = ref(Boolean(props.validacion.cuv_url));
const errorTipoContratoLocal = ref('');

watch(
    () => props.validacion.cuv_url,
    (nuevaUrl) => {
        if (nuevaUrl) {
            cuvSubido.value = true;
        }
    },
);

const tieneCuvSubido = computed(() => Boolean(cuvSubido.value || props.validacion.cuv_url || resultadoCuv.value?.cuv_url));
const esProveedorBanco = computed(() =>
    Boolean(props.validacion.proveedor?.es_tipo_banco || props.validacion.proveedor_es_tipo_banco),
);
const faltaCuvObligatorio = computed(() => esParticular.value && !tieneCuvSubido.value);
const tieneMatriculaSubida = computed(() => props.matriculaSubida || Boolean(props.validacion.documento_url));
const faltaMatriculaEmpresa = computed(() => esEmpresa.value && !esProveedorBanco.value && !tieneMatriculaSubida.value);

const irABloqueCuv = () => {
    const el = document.getElementById('bloque-cuv-ia');
    if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
};

const puedeReenviar = computed(() => form.comentario_reenvio.trim().length > 0);

const seleccionarCuv = (event) => {
    const archivo = event.target.files[0] || null;
    errorCuv.value = '';
    erroresValidacionCuv.value = [];

    if (!archivo) {
        archivoCuv.value = null;
        form.documento_cuv = null;
        return;
    }

    const extensionValida = /\.(pdf|jpe?g|png|webp)$/i.test(archivo.name || '');
    const mimeValido = /^(application\/(pdf|x-pdf|acrobat|octet-stream)|image\/(jpeg|png|webp))$/i.test(archivo.type || '');
    if (!extensionValida && !mimeValido) {
        archivoCuv.value = null;
        form.documento_cuv = null;
        errorCuv.value = 'El CUV debe ser un archivo PDF o imagen (.pdf, .jpg, .jpeg, .png, .webp).';
        event.target.value = '';
        return;
    }

    archivoCuv.value = archivo;
    form.documento_cuv = archivo;
};

const escanearYCompararCuv = async (reintentarSinArchivo = false) => {
    const usarArchivoGuardado = Boolean(reintentarSinArchivo) && !archivoCuv.value && tieneCuvSubido.value;
    if (!archivoCuv.value && !usarArchivoGuardado) {
        errorCuv.value = 'Selecciona primero un archivo PDF o imagen del CUV.';
        erroresValidacionCuv.value = [];
        return;
    }

    escaneandoCuv.value = true;
    errorCuv.value = '';
    cuvIaError.value = '';
    erroresValidacionCuv.value = [];

    const formData = new FormData();
    if (archivoCuv.value) {
        formData.append('documento_cuv', archivoCuv.value);
    } else {
        formData.append('reintentar_ia', '1');
    }

    const mostrarError = (respuesta, mensajeAlternativo) => {
        errorCuv.value = respuesta?.message || mensajeAlternativo;
        erroresValidacionCuv.value = Object.values(respuesta?.errors || {})
            .flat()
            .filter((mensaje) => typeof mensaje === 'string');
    };

    try {
        const res = await axios.post(
            route('validacion-documentos.escanear.cuv', props.validacion.id),
            formData,
            {
                headers: { 'Content-Type': 'multipart/form-data' },
            },
        );

        if (res.data && (res.data.success || res.data.ok)) {
            if (res.data.cuv_url) {
                cuvSubido.value = true;
                emit('cuv-actualizado', res.data.cuv_url);
            }
            form.documento_cuv = null;

            if (res.data.ia_disponible === false) {
                cuvIaError.value = res.data.mensaje_ia
                    || 'El archivo del CUV se guardó correctamente, pero el escáner automático con IA no está disponible en este momento. Puedes continuar y aprobar o rechazar la solicitud revisando el archivo manualmente (o reintentar el escaneo IA más tarde).';
            } else {
                cuvIaError.value = '';
                resultadoCuv.value = res.data;
            }
        } else {
            mostrarError(res.data, 'El servidor no devolvió una respuesta válida al analizar el CUV.');
        }
    } catch (error) {
        const status = error.response?.status;
        const fallbackMsg = status === 413
            ? 'El archivo CUV excede el tamaño máximo permitido por el servidor (máximo 20 MB).'
            : (error.message || 'Error al escanear el CUV.');
        mostrarError(error.response?.data, fallbackMsg);
    } finally {
        escaneandoCuv.value = false;
    }
};

const decidir = (decision) => {
    if (!puedeAprobarORechazar.value || faltaCuvObligatorio.value || faltaMatriculaEmpresa.value) {
        return;
    }

    if (!form.id_tipo_contrato) {
        errorTipoContratoLocal.value = 'Debes seleccionar un Tipo de Contrato antes de aprobar o rechazar.';
        return;
    }

    errorTipoContratoLocal.value = '';
    form.decision = decision;
    form.transform((data) => ({ ...data, _method: 'patch' })).post(
        route('validacion-documentos.decidir', props.validacion.id),
        {
            preserveScroll: true,
            onFinish: () => form.transform((data) => data),
        },
    );
};

const reenviar = () => {
    form.post(route('validacion-documentos.reenviar', props.validacion.id), {
        preserveScroll: true,
    });
};

// Sticky inferior inteligente con IntersectionObserver sobre el centinela
const esBarraSticky = computed(
    () => props.validacion.estado_revision === 'pendiente' && puedeAprobarORechazar.value,
);
const sentinelBottom = ref(null);
const estaFlotando = ref(false);
let observerSentinel = null;

const configurarObserverSentinel = async () => {
    if (observerSentinel) {
        observerSentinel.disconnect();
        observerSentinel = null;
    }

    await nextTick();

    if (!esBarraSticky.value || !sentinelBottom.value) {
        estaFlotando.value = false;
        return;
    }

    if (typeof window === 'undefined' || !('IntersectionObserver' in window)) {
        estaFlotando.value = false;
        return;
    }

    observerSentinel = new IntersectionObserver(
        (entries) => {
            const entry = entries[0];
            if (!entry) {
                return;
            }
            // Flota únicamente cuando el centinela todavía está por debajo del viewport
            estaFlotando.value = !entry.isIntersecting && entry.boundingClientRect.top > 0;
        },
        { threshold: 0 },
    );

    observerSentinel.observe(sentinelBottom.value);
};

onMounted(() => {
    configurarObserverSentinel();
});

onBeforeUnmount(() => {
    if (observerSentinel) {
        observerSentinel.disconnect();
        observerSentinel = null;
    }
});

watch(esBarraSticky, () => {
    configurarObserverSentinel();
});
</script>

<template>
    <!-- BLOQUE PREVIO EN FLUJO NORMAL: CUV / MOTIVO RECHAZO ANTERIOR (CUANDO APLICA EN MODO PENDIENTE) -->
    <section
        v-if="esBarraSticky && ((!esEmpresa) || validacion.comentario_revision)"
        class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm"
    >
        <div
            v-if="validacion.comentario_revision"
            class="mb-4 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-900"
        >
            <p class="font-semibold">Motivo del rechazo anterior</p>
            <p class="mt-1 whitespace-pre-wrap">{{ validacion.comentario_revision }}</p>
        </div>

        <div v-if="!esEmpresa" id="bloque-cuv-ia" class="scroll-mt-8 space-y-4">
            <!-- Subida y análisis de CUV (Obligatorio para Particular; opcional para Nuevos) -->
            <div
                class="rounded-lg border p-4"
                :class="
                    faltaCuvObligatorio
                        ? 'border-amber-300 bg-amber-50/60'
                        : tieneCuvSubido && esParticular
                          ? 'border-emerald-200 bg-emerald-50/40'
                          : 'border-gray-200 bg-white'
                "
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <label for="documento-cuv" class="block text-sm font-bold text-gray-800">
                        Certificado Único Vehicular (CUV) y Comparación con IA
                    </label>
                    <span
                        v-if="esParticular && !tieneCuvSubido"
                        class="inline-flex items-center gap-1 rounded-full border border-red-300 bg-red-50 px-2.5 py-0.5 text-[11px] font-extrabold text-red-800"
                    >
                        ⚠️ Obligatorio para Particular
                    </span>
                    <span
                        v-else-if="esParticular && tieneCuvSubido"
                        class="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-100 px-2.5 py-0.5 text-[11px] font-extrabold text-emerald-800"
                    >
                        ✓ CUV Cargado
                    </span>
                    <span
                        v-else
                        class="rounded-full bg-gray-100 px-2.5 py-0.5 text-[11px] font-semibold text-gray-600"
                    >
                        Opcional
                    </span>
                </div>
                <div class="mt-1 flex flex-col gap-3 sm:flex-row sm:items-center">
                    <input
                        id="documento-cuv"
                        type="file"
                        :disabled="escaneandoCuv"
                        accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/*"
                        class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-700 file:px-3 file:py-2 file:text-white hover:file:bg-indigo-600"
                        @input="seleccionarCuv"
                    />
                    <button
                        type="button"
                        :disabled="escaneandoCuv || !archivoCuv"
                        class="whitespace-nowrap rounded-md bg-yellow-500 px-4 py-2 text-xs font-bold text-gray-900 shadow-sm hover:bg-yellow-400 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="escanearYCompararCuv(false)"
                    >
                        {{ escaneandoCuv ? 'Subiendo y analizando CUV...' : 'Subir y analizar CUV con IA' }}
                    </button>
                </div>
                <p class="mt-1 text-xs text-gray-500">
                    PDF o imagen, máximo 20 MB. El archivo se guarda primero de forma segura; si la IA no está disponible podrás revisar manualmente y continuar.
                </p>
                <div
                    v-if="escaneandoCuv"
                    role="progressbar"
                    aria-label="Analizando CUV con Gemini"
                    class="mt-3 h-1.5 overflow-hidden rounded-full bg-gray-200"
                >
                    <div class="h-full w-1/3 animate-pulse rounded-full bg-indigo-600" />
                </div>
                <div
                    v-if="cuvIaError"
                    role="status"
                    class="mt-3 flex flex-col justify-between gap-2.5 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950 sm:flex-row sm:items-center"
                >
                    <div class="space-y-0.5">
                        <p class="font-bold">⚠️ {{ cuvIaError }}</p>
                    </div>
                    <button
                        type="button"
                        :disabled="escaneandoCuv"
                        class="shrink-0 rounded-md border border-amber-400 bg-white px-3 py-1.5 text-xs font-bold text-amber-900 shadow-2xs transition hover:bg-amber-100 disabled:opacity-50"
                        @click="escanearYCompararCuv(true)"
                    >
                        ↻ Reintentar análisis con IA
                    </button>
                </div>
                <div
                    v-if="errorCuv"
                    role="alert"
                    class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-xs text-red-700"
                >
                    <p class="font-semibold">{{ errorCuv }}</p>
                    <ul
                        v-if="erroresValidacionCuv.length"
                        class="mt-1 list-inside list-disc space-y-1"
                    >
                        <li v-for="(error, index) in erroresValidacionCuv" :key="index">
                            {{ error }}
                        </li>
                    </ul>
                </div>
                <p
                    v-if="form.errors.documento_cuv"
                    class="mt-1 text-sm text-red-600"
                    role="alert"
                >
                    {{ form.errors.documento_cuv }}
                </p>
            </div>

            <!-- Resultado de comparación CUV (visible si ya fue escaneado) -->
            <div
                v-if="resultadoCuv && resultadoCuv.comparacion?.length"
                class="overflow-hidden rounded-lg border border-gray-200 bg-gray-50 shadow-sm"
            >
                <div class="flex flex-col justify-between gap-2 border-b border-gray-200 bg-gray-900 px-4 py-3 text-xs text-white sm:flex-row sm:items-center">
                    <span
                        class="font-bold uppercase tracking-wider"
                        :class="resultadoCuv.alertas_criticas > 0
                            ? 'text-red-400'
                            : resultadoCuv.comparacion.some((item) => item.estado !== 'coincide')
                                ? 'text-amber-300'
                                : 'text-green-400'"
                    >
                        {{ resultadoCuv.alertas_criticas > 0
                            ? `¡Atención! Se detectaron ${resultadoCuv.alertas_criticas} alerta(s) crítica(s) en la verificación del CUV`
                            : resultadoCuv.comparacion.some((item) => item.estado !== 'coincide')
                                ? 'Comparación Matrícula / Formulario vs CUV: hay campos diferentes o no verificables'
                                : 'Verificación exitosa: los datos del CUV coinciden con la matrícula y el formulario' }}
                    </span>
                    <div v-if="resultadoCuv.propietario_comparacion" class="text-[11px] text-gray-300">
                        <span>
                            Matrícula:
                            <strong class="text-white">
                                {{ resultadoCuv.propietario_comparacion.nombre_matricula || 'No visible' }}
                                ({{ resultadoCuv.propietario_comparacion.cedula_matricula || 'S/N' }})
                            </strong>
                        </span>
                        <span class="mx-1">·</span>
                        <span>
                            CUV:
                            <strong class="text-yellow-300">
                                {{ resultadoCuv.propietario_comparacion.nombre_cuv || 'No visible' }}
                                ({{ resultadoCuv.propietario_comparacion.cedula_cuv || 'S/N' }})
                            </strong>
                        </span>
                    </div>
                </div>

                <!-- DATO INFORMATIVO: LUGAR DE EMISIÓN DEL CUV (SIN ALERTA) -->
                <div
                    v-if="resultadoCuv.lugar_emision_cuv || resultadoCuv.datos_cuv?.lugar_emision_cuv || validacion.lugar_emision_cuv"
                    class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-4 py-2.5 text-xs text-slate-700"
                >
                    <span class="inline-flex items-center gap-1.5 font-semibold text-slate-800">
                        📍 Lugar de emisión del CUV:
                        <strong class="font-bold text-slate-950">
                            {{ resultadoCuv.lugar_emision_cuv || resultadoCuv.datos_cuv?.lugar_emision_cuv || validacion.lugar_emision_cuv }}
                        </strong>
                    </span>
                    <span class="rounded-full bg-slate-200/80 px-2.5 py-0.5 text-[10px] font-semibold text-slate-600">
                        Dato informativo
                    </span>
                </div>

                <!-- TARJETAS DE ALERTAS LEGALES Y DE DOMINIO DEL CUV -->
                <div
                    v-if="resultadoCuv.alertas_cuv"
                    class="grid grid-cols-1 gap-3 border-b border-gray-200 bg-gray-100 p-4 md:grid-cols-3"
                >
                    <div
                        class="rounded-lg border p-3 text-xs"
                        :class="resultadoCuv.alertas_cuv.bloqueos?.tiene
                            ? 'border-red-300 bg-red-50 text-red-900'
                            : 'border-green-300 bg-green-50 text-green-900'"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="font-bold uppercase tracking-wide">
                                {{ resultadoCuv.alertas_cuv.bloqueos?.tiene
                                    ? '🚨 Bloqueos Vigentes'
                                    : '✅ Bloqueos Vigentes' }}
                            </p>
                            <span
                                class="rounded-full px-2 py-0.5 text-[11px] font-bold"
                                :class="resultadoCuv.alertas_cuv.bloqueos?.tiene
                                    ? 'bg-red-200 text-red-900'
                                    : 'bg-green-200 text-green-900'"
                            >
                                {{ resultadoCuv.alertas_cuv.bloqueos?.tiene ? 'CON BLOQUEO' : 'SIN BLOQUEOS' }}
                            </span>
                        </div>
                        <p class="mt-1.5 font-medium">
                            {{ resultadoCuv.alertas_cuv.bloqueos?.estado_texto || 'NO TIENE REGISTRADOS.' }}
                        </p>
                        <ul
                            v-if="resultadoCuv.alertas_cuv.bloqueos?.detalle?.length"
                            class="mt-2 list-inside list-disc space-y-1 border-t border-red-200 pt-1.5 text-[11px]"
                        >
                            <li v-for="(item, idx) in resultadoCuv.alertas_cuv.bloqueos.detalle" :key="`bloq-${idx}`">
                                {{ item }}
                            </li>
                        </ul>
                    </div>

                    <div
                        class="rounded-lg border p-3 text-xs"
                        :class="resultadoCuv.alertas_cuv.gravamenes?.tiene
                            ? 'border-red-300 bg-red-50 text-red-900'
                            : 'border-green-300 bg-green-50 text-green-900'"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="font-bold uppercase tracking-wide">
                                {{ resultadoCuv.alertas_cuv.gravamenes?.tiene
                                    ? '🚨 Gravámenes Vigentes'
                                    : '✅ Gravámenes Vigentes' }}
                            </p>
                            <span
                                class="rounded-full px-2 py-0.5 text-[11px] font-bold"
                                :class="resultadoCuv.alertas_cuv.gravamenes?.tiene
                                    ? 'bg-red-200 text-red-900'
                                    : 'bg-green-200 text-green-900'"
                            >
                                {{ resultadoCuv.alertas_cuv.gravamenes?.tiene ? 'CON GRAVAMEN' : 'SIN GRAVÁMENES' }}
                            </span>
                        </div>
                        <p class="mt-1.5 font-medium">
                            {{ resultadoCuv.alertas_cuv.gravamenes?.estado_texto || 'NO TIENE REGISTRADOS.' }}
                        </p>
                        <ul
                            v-if="resultadoCuv.alertas_cuv.gravamenes?.detalle?.length"
                            class="mt-2 list-inside list-disc space-y-1 border-t border-red-200 pt-1.5 text-[11px]"
                        >
                            <li v-for="(item, idx) in resultadoCuv.alertas_cuv.gravamenes.detalle" :key="`grav-${idx}`">
                                {{ item }}
                            </li>
                        </ul>
                    </div>

                    <div
                        class="rounded-lg border p-3 text-xs"
                        :class="resultadoCuv.alertas_cuv.propietarios?.tiene_mas_de_un_dueno
                            ? 'border-amber-300 bg-amber-50 text-amber-900'
                            : 'border-green-300 bg-green-50 text-green-900'"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="font-bold uppercase tracking-wide">
                                {{ resultadoCuv.alertas_cuv.propietarios?.tiene_mas_de_un_dueno
                                    ? '⚠️ Historia de Dominio'
                                    : '✅ Historia de Dominio' }}
                            </p>
                            <span
                                class="rounded-full px-2 py-0.5 text-[11px] font-bold"
                                :class="resultadoCuv.alertas_cuv.propietarios?.tiene_mas_de_un_dueno
                                    ? 'bg-amber-200 text-amber-900'
                                    : 'bg-green-200 text-green-900'"
                            >
                                {{ resultadoCuv.alertas_cuv.propietarios?.tiene_mas_de_un_dueno
                                    ? `${resultadoCuv.alertas_cuv.propietarios.cantidad} DUEÑOS`
                                    : '1 SOLO DUEÑO' }}
                            </span>
                        </div>
                        <p class="mt-1.5 font-medium">
                            {{ resultadoCuv.alertas_cuv.propietarios?.mensaje }}
                        </p>
                        <ul
                            v-if="resultadoCuv.alertas_cuv.propietarios?.listado?.length"
                            class="mt-2 space-y-1 border-t border-amber-200/80 pt-1.5 text-[11px]"
                        >
                            <li
                                v-for="(dueno, idx) in resultadoCuv.alertas_cuv.propietarios.listado"
                                :key="`dueno-${idx}`"
                                class="truncate"
                            >
                                <strong>{{ dueno.nombre }}</strong> ({{ dueno.documento_identidad }}) · {{ dueno.desde }} → {{ dueno.hasta }}
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="overflow-x-auto bg-white">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="px-4 py-2.5">Campo</th>
                                <th class="px-4 py-2.5">Matrícula / Formulario de ingreso</th>
                                <th class="px-4 py-2.5">Leído en CUV (IA)</th>
                                <th class="px-4 py-2.5">Estado</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr
                                v-for="(item, index) in resultadoCuv.comparacion"
                                :key="`cuv-${item.clave}-${index}`"
                                :class="item.estado === 'diferente' && item.critico
                                    ? 'bg-red-50/70'
                                    : item.estado === 'casi_coincide' && item.critico
                                        ? 'bg-amber-50/70'
                                        : ''"
                            >
                                <td class="px-4 py-2.5 font-medium text-gray-800">
                                    <div>{{ item.campo }}</div>
                                    <span
                                        v-if="item.origen === 'formulario_ingreso'"
                                        class="mt-0.5 inline-block rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700"
                                    >
                                        Enviado en formulario
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 font-mono text-xs text-gray-700">{{ item.documento }}</td>
                                <td class="px-4 py-2.5 font-mono text-xs text-gray-700">{{ item.cuv ?? item.sistema_web }}</td>
                                <td class="px-4 py-2.5">
                                    <span
                                        :class="{
                                            'bg-green-100 text-green-800': item.estado === 'coincide',
                                            'bg-amber-100 text-amber-800': item.estado === 'casi_coincide',
                                            'bg-gray-100 text-gray-700': item.estado === 'no_verificable',
                                            'bg-red-100 text-red-800': item.estado === 'diferente',
                                        }"
                                        class="rounded-full px-2.5 py-1 text-xs font-semibold"
                                    >
                                        {{ item.estado.replaceAll('_', ' ') }}
                                    </span>
                                    <p v-if="item.nota" class="mt-1 max-w-xs text-xs text-gray-500">
                                        {{ item.nota }}
                                    </p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <!-- BARRA DE APROBACIÓN / RECHAZO: STICKY INFERIOR INTELIGENTE CUANDO ESTÁ PENDIENTE -->
    <section
        v-if="esBarraSticky"
        id="sec-aprobacion"
        class="sticky bottom-0 z-30 scroll-mt-6 p-4 transition-all duration-200 sm:p-5"
        :class="
            estaFlotando
                ? 'rounded-t-xl border-x border-t border-gray-200 bg-white/95 shadow-[0_-8px_20px_-6px_rgba(0,0,0,0.12)] backdrop-blur-md'
                : 'rounded-xl border border-gray-200 bg-white shadow-sm'
        "
    >
        <div class="space-y-3">
            <!-- Cabecera + Tipo de contrato -->
            <div class="flex flex-col justify-between gap-2.5 sm:flex-row sm:items-center">
                <div class="flex items-center gap-2">
                    <span
                        v-if="numeroBloque !== null"
                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400"
                    >
                        {{ numeroBloque }}
                    </span>
                    <h3 class="text-sm font-bold text-gray-900">
                        {{ esEmpresa ? 'Aprobación del Expediente' : 'Decisión humana' }}
                    </h3>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <label for="tipo-contrato-decision" class="text-xs font-semibold text-gray-600">
                        Contrato *:
                    </label>
                    <div
                        v-if="esEmpresa"
                        class="inline-flex items-center gap-2 rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs text-indigo-950"
                    >
                        <span class="font-bold">
                            {{ tipoContratoCompraVenta?.nombre || validacion.tipo_contrato_nombre || 'Contrato de compra y venta' }}
                        </span>
                        <span class="hidden rounded-full bg-indigo-100 px-2 py-0.5 text-[10px] font-semibold text-indigo-800 sm:inline">
                            Empresa
                        </span>
                    </div>
                    <select
                        v-else
                        id="tipo-contrato-decision"
                        v-model="form.id_tipo_contrato"
                        required
                        class="rounded-md border-gray-300 py-1.5 pl-2.5 pr-8 text-xs font-medium shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        @change="errorTipoContratoLocal = ''"
                    >
                        <option value="" disabled>Seleccione el tipo de contrato...</option>
                        <option
                            v-for="tipo in tiposContrato"
                            :key="tipo.id_tipo_contrato"
                            :value="tipo.id_tipo_contrato"
                        >
                            {{ tipo.nombre }}{{ tipo.requiere_documento ? '' : ' (No requiere documento)' }}
                        </option>
                    </select>
                </div>
            </div>

            <p
                v-if="errorTipoContratoLocal || form.errors.id_tipo_contrato"
                role="alert"
                class="text-xs font-medium text-red-600"
            >
                {{ errorTipoContratoLocal || form.errors.id_tipo_contrato }}
            </p>

            <div
                v-if="Object.keys(form.errors).length"
                role="alert"
                class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700"
            >
                <p v-for="(error, campo) in form.errors" :key="campo">
                    {{ error }}
                </p>
            </div>

            <div
                v-if="faltaCuvObligatorio"
                class="flex flex-col justify-between gap-2 rounded-md border border-amber-400 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-950 sm:flex-row sm:items-center"
                role="alert"
            >
                <p class="font-semibold">
                    ⚠️ Documento obligatorio pendiente: Para solicitudes de categoría <strong>Particular</strong> debes subir y verificar el <strong>CUV</strong> antes de poder aprobar o rechazar el vehículo.
                </p>
                <button
                    type="button"
                    class="w-fit shrink-0 rounded-md bg-amber-600 px-3 py-1 text-[11px] font-bold text-white shadow-2xs hover:bg-amber-700"
                    @click="irABloqueCuv"
                >
                    Ir a subir CUV ↑
                </button>
            </div>

            <div
                v-if="faltaMatriculaEmpresa"
                class="rounded-md border border-amber-400 bg-amber-50 px-3.5 py-2.5 text-xs font-semibold text-amber-950"
                role="alert"
            >
                ⚠ Sube la matrícula en el Paso 1 para habilitar la aprobación o rechazo del expediente.
            </div>

            <div
                v-if="tieneDiscrepanciaPlaca"
                class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-xs font-semibold text-red-800"
                role="alert"
            >
                Aprobación bloqueada: {{ validacion.placa_discrepancia?.mensaje }}
            </div>

            <!-- Textarea de observación + Botones de Aprobar / Rechazar -->
            <div class="flex flex-col gap-3 md:flex-row md:items-end">
                <div class="flex-1">
                    <label for="comentario-revision" class="sr-only">
                        Comentario (opcional)
                    </label>
                    <textarea
                        id="comentario-revision"
                        v-model="form.comentario_revision"
                        :rows="estaFlotando ? 1 : 2"
                        maxlength="2000"
                        class="block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        placeholder="Observación de revisión (opcional)..."
                    />
                </div>

                <div class="flex shrink-0 flex-col gap-2 sm:flex-row">
                    <button
                        type="button"
                        :disabled="form.processing || !form.id_tipo_contrato || tieneDiscrepanciaPlaca || faltaCuvObligatorio || faltaMatriculaEmpresa"
                        class="rounded-md bg-green-700 px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="decidir('aprobada')"
                    >
                        Aprobar documento
                    </button>
                    <button
                        type="button"
                        :disabled="form.processing || !form.id_tipo_contrato || faltaCuvObligatorio || faltaMatriculaEmpresa"
                        class="rounded-md bg-red-700 px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-red-800 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="decidir('rechazada')"
                    >
                        Rechazar documento
                    </button>
                </div>
            </div>
        </div>
    </section>

    <!-- CENTINELA PARA DETECTAR EL FONDO Y MIMETIZAR LA BARRA -->
    <div v-if="esBarraSticky" ref="sentinelBottom" class="h-1" aria-hidden="true" />

    <!-- ESTADOS NO-STICKY (YA APROBADO / PENDIENTE COMPROBANTE / RECHAZADO / SIN PERMISO DE DECISIÓN) -->
    <section
        v-else
        id="sec-aprobacion"
        class="scroll-mt-6 rounded-xl border border-gray-200 bg-white p-5 shadow-sm"
    >
        <div class="flex items-center gap-2">
            <span
                v-if="numeroBloque !== null"
                class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400"
            >
                {{ numeroBloque }}
            </span>
            <h3 class="text-sm font-bold text-gray-900">
                {{ esEmpresa ? 'Aprobación del Expediente' : 'Decisión humana' }}
            </h3>
        </div>

        <div
            v-if="validacion.estado_revision === 'pendiente'"
            class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
        >
            <p class="font-semibold">Acción restringida a Administración</p>
            <p class="mt-1 text-xs text-amber-800">
                Este expediente se encuentra pendiente de revisión. Únicamente los usuarios con rol de <strong>Administración</strong> pueden aprobar o rechazar documentos.
            </p>
        </div>

        <div
            v-else-if="validacion.estado_revision === 'pendiente_comprobante'"
            class="mt-4 space-y-3"
        >
            <div class="rounded-md border border-yellow-300 bg-yellow-50 p-4 text-sm text-yellow-900">
                <p class="font-semibold">Documentación aprobada · Pendiente subir comprobante de pago</p>
                <p class="mt-1">
                    El vehículo permanece en la tabla temporal de ingreso y todavía no entra al inventario.
                    Sube el comprobante de pago en la sección <strong>Gestión de Pagos</strong> superior para completar su ingreso al inventario.
                </p>
            </div>
            <div class="space-y-2 text-sm text-gray-700">
                <p>
                    Revisado por {{ validacion.revisado_por || 'Usuario no disponible' }}
                    el {{ fechaTexto(validacion.revisado_en) }}.
                </p>
                <p v-if="validacion.comentario_revision" class="whitespace-pre-wrap rounded-md bg-gray-50 p-3">
                    {{ validacion.comentario_revision }}
                </p>
            </div>
        </div>

        <div
            v-else-if="validacion.estado_revision === 'rechazada' && validacion.puede_reenviar"
            class="mt-4 space-y-4"
        >
            <div class="space-y-2 text-sm text-gray-700">
                <p>
                    Rechazado por {{ validacion.revisado_por || 'Usuario no disponible' }}
                    el {{ fechaTexto(validacion.revisado_en) }}.
                </p>
                <p v-if="validacion.comentario_revision" class="whitespace-pre-wrap rounded-md bg-red-50 p-3 text-red-900">
                    {{ validacion.comentario_revision }}
                </p>
                <p v-else class="text-gray-500">No se dejó un comentario de rechazo.</p>
            </div>
            <div>
                <label for="comentario-reenvio" class="block text-sm font-medium text-gray-700">
                    Comentario para solicitar una nueva revisión
                </label>
                <textarea
                    id="comentario-reenvio"
                    v-model="form.comentario_reenvio"
                    rows="3"
                    maxlength="2000"
                    required
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="Explica qué se corrigió o agrega la información solicitada..."
                />
                <p
                    v-if="form.errors.comentario_reenvio"
                    class="mt-1 text-sm text-red-600"
                    role="alert"
                >
                    {{ form.errors.comentario_reenvio }}
                </p>
            </div>
            <button
                type="button"
                :disabled="form.processing || !puedeReenviar"
                class="rounded-md bg-indigo-700 px-5 py-2 text-sm font-semibold text-white hover:bg-indigo-800 disabled:cursor-not-allowed disabled:opacity-50"
                @click="reenviar"
            >
                Enviar nuevamente a revisión
            </button>
        </div>

        <div v-else-if="validacion.estado_revision === 'registrada'" class="mt-3 space-y-2 text-sm text-blue-800">
            El vehículo fue registrado directamente en el inventario usando los datos oficiales de AxisCloud.
        </div>

        <div v-else class="mt-3 space-y-2 text-sm text-gray-700">
            <p>
                Revisado por {{ validacion.revisado_por || 'Usuario no disponible' }}
                el {{ fechaTexto(validacion.revisado_en) }}.
            </p>
            <p v-if="validacion.comentario_revision" class="whitespace-pre-wrap rounded-md bg-gray-50 p-3">
                {{ validacion.comentario_revision }}
            </p>
            <p v-else class="text-gray-500">No se dejó un comentario.</p>
        </div>
    </section>
</template>
