<script setup>
import { valorTexto } from '@/Composables/useValidacionDocumentoHelpers';
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const props = defineProps({
    datosDocumento: {
        type: Object,
        default: () => ({}),
    },
    datosOficiales: {
        type: Object,
        default: () => ({}),
    },
    validacionId: {
        type: [Number, String],
        default: null,
    },
    placaExpediente: {
        type: String,
        default: '',
    },
    editable: {
        type: Boolean,
        default: false,
    },
});

const editandoLectura = ref(false);

const normalizarPlacaPosicional = (valor) => {
    const limpia = String(valor || '')
        .toUpperCase()
        .replace(/[^A-Z0-9]/g, '');

    if (limpia.length === 0) return '';

    const mapaLetras = { '0': 'O', '1': 'I', '8': 'B', '5': 'S', '2': 'Z' };
    const mapaNumeros = { O: '0', D: '0', Q: '0', I: '1', L: '1', B: '8', S: '5', Z: '2' };

    const parteLetras = limpia
        .slice(0, 3)
        .split('')
        .map((c) => mapaLetras[c] ?? c)
        .join('');
    const parteNumeros = limpia
        .slice(3)
        .split('')
        .map((c) => mapaNumeros[c] ?? c)
        .join('');

    return (parteLetras + parteNumeros).slice(0, 10);
};

const formLectura = useForm({
    placa: normalizarPlacaPosicional(props.datosDocumento?.placa || props.placaExpediente || ''),
    chasis: props.datosDocumento?.chasis || '',
    motor: props.datosDocumento?.motor || '',
});

watch(
    () => props.datosDocumento,
    (nuevo) => {
        if (!editandoLectura.value) {
            formLectura.placa = normalizarPlacaPosicional(nuevo?.placa || props.placaExpediente || '');
            formLectura.chasis = nuevo?.chasis || '';
            formLectura.motor = nuevo?.motor || '';
        }
    },
    { deep: true },
);

const onInputPlaca = (event) => {
    formLectura.placa = normalizarPlacaPosicional(event.target.value);
};

const abrirEdicion = () => {
    formLectura.clearErrors();
    formLectura.placa = normalizarPlacaPosicional(props.datosDocumento?.placa || props.placaExpediente || '');
    formLectura.chasis = props.datosDocumento?.chasis || '';
    formLectura.motor = props.datosDocumento?.motor || '';
    editandoLectura.value = true;
};

const enviarCorreccion = (placaPersonalizada = null) => {
    if (!props.validacionId || formLectura.processing) return;
    if (placaPersonalizada !== null) {
        formLectura.placa = normalizarPlacaPosicional(placaPersonalizada);
    } else {
        formLectura.placa = normalizarPlacaPosicional(formLectura.placa);
    }

    formLectura.patch(route('validacion-documentos.corregir-lectura-ia', props.validacionId), {
        preserveScroll: true,
        onSuccess: () => {
            editandoLectura.value = false;
        },
    });
};
</script>

<template>
    <section class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <details open class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <summary class="flex cursor-pointer items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-5 py-3 text-sm font-semibold text-gray-900">
                <span>Datos leídos de la matrícula (IA)</span>
                <button
                    v-if="editable && validacionId && !editandoLectura"
                    type="button"
                    class="rounded-md border border-indigo-300 bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-800 transition hover:bg-indigo-100"
                    @click.prevent="abrirEdicion"
                >
                    ✏️ Corregir lectura IA
                </button>
            </summary>

            <!-- Formulario inline de corrección manual de lectura IA -->
            <form
                v-if="editandoLectura && editable && validacionId"
                class="space-y-3 border-b border-indigo-200 bg-indigo-50/70 p-4 text-xs"
                @submit.prevent="enviarCorreccion()"
            >
                <div class="flex items-center justify-between gap-2">
                    <p class="font-extrabold text-indigo-950">
                        ✏️ Corregir lectura de Gemini y re-auditar
                    </p>
                    <button
                        type="button"
                        class="text-[11px] font-semibold text-gray-500 hover:text-gray-800"
                        @click="editandoLectura = false"
                    >
                        Cancelar
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                    <div>
                        <label class="block text-[10px] font-bold uppercase text-indigo-900">
                            Placa real *
                        </label>
                        <input
                            :value="formLectura.placa"
                            type="text"
                            maxlength="10"
                            required
                            placeholder="Ej. POA1234"
                            class="mt-0.5 w-full rounded-md border-indigo-300 bg-white px-2.5 py-1.5 font-mono text-sm font-extrabold uppercase text-gray-900 shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                            @input="onInputPlaca"
                        />
                        <p class="mt-0.5 text-[10px] text-indigo-700">
                            3 letras (0→O) + números (O→0)
                        </p>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold uppercase text-gray-600">
                            Chasis (opcional)
                        </label>
                        <input
                            v-model="formLectura.chasis"
                            type="text"
                            maxlength="50"
                            class="mt-0.5 w-full rounded-md border-gray-300 bg-white px-2.5 py-1.5 font-mono text-xs uppercase text-gray-900"
                        />
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold uppercase text-gray-600">
                            Motor (opcional)
                        </label>
                        <input
                            v-model="formLectura.motor"
                            type="text"
                            maxlength="50"
                            class="mt-0.5 w-full rounded-md border-gray-300 bg-white px-2.5 py-1.5 font-mono text-xs uppercase text-gray-900"
                        />
                    </div>
                </div>

                <p v-if="formLectura.errors.placa" class="text-xs font-bold text-red-700">
                    {{ formLectura.errors.placa }}
                </p>

                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <button
                        type="submit"
                        :disabled="formLectura.processing"
                        class="rounded-md bg-indigo-700 px-3 py-1.5 text-xs font-bold text-white shadow-xs hover:bg-indigo-800 disabled:opacity-50"
                    >
                        {{ formLectura.processing ? 'Re-auditando...' : 'Guardar corrección y re-auditar' }}
                    </button>
                    <button
                        v-if="placaExpediente"
                        type="button"
                        :disabled="formLectura.processing"
                        class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-800 hover:bg-gray-100 disabled:opacity-50"
                        @click="enviarCorreccion(placaExpediente)"
                    >
                        Usar placa ingresada ({{ placaExpediente }})
                    </button>
                </div>
            </form>

            <dl v-if="Object.keys(datosDocumento || {}).length" class="divide-y divide-gray-100 px-5">
                <div v-for="(valor, campo) in datosDocumento" :key="campo" class="grid grid-cols-2 items-center gap-3 py-3 text-sm">
                    <dt class="break-words font-medium text-gray-600">{{ campo.replaceAll('_', ' ') }}</dt>
                    <dd class="flex flex-wrap items-center justify-between gap-2 break-words text-gray-900">
                        <span :class="campo === 'placa' ? 'font-mono font-extrabold' : ''">
                            {{ valorTexto(valor) }}
                        </span>
                        <button
                            v-if="campo === 'placa' && editable && validacionId && !editandoLectura"
                            type="button"
                            class="rounded border border-gray-300 bg-gray-50 px-2 py-0.5 text-[10px] font-bold text-gray-700 hover:bg-indigo-50 hover:text-indigo-800"
                            @click="abrirEdicion"
                        >
                            ✏️ Editar
                        </button>
                    </dd>
                </div>
            </dl>
            <p v-else class="p-5 text-sm text-gray-500">
                Aún no se han extraído datos de la matrícula con IA.
            </p>
        </details>

        <details open class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <summary class="cursor-pointer border-b border-gray-200 bg-gray-50 px-5 py-3 text-sm font-semibold text-gray-900">
                Datos oficiales de AxisCloud
            </summary>
            <dl v-if="Object.keys(datosOficiales || {}).length" class="divide-y divide-gray-100 px-5">
                <div v-for="(valor, campo) in datosOficiales" :key="campo" class="grid grid-cols-2 gap-3 py-3 text-sm">
                    <dt class="break-words font-medium text-gray-600">{{ campo.replaceAll('_', ' ') }}</dt>
                    <dd class="break-words text-gray-900">{{ valorTexto(valor) }}</dd>
                </div>
            </dl>
            <p v-else class="p-5 text-sm text-gray-500">
                AxisCloud no devolvió datos oficiales para esta consulta.
            </p>
        </details>
    </section>
</template>
