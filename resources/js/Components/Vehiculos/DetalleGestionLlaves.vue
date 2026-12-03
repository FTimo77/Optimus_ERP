<script setup>
import { formatearFecha } from '@/Composables/useInventarioVehiculos';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
});

const mensajeExito = ref('');

const enPosesion = computed(() => Boolean(props.vehiculo.llaves_en_posesion));
const llavesConfirmadas = computed(() => Number(props.vehiculo.cantidad_llaves_confirmadas || 0));
const llavesFisicas = computed(() => Number(props.vehiculo.cantidad_llaves_fisicas || 0));

const recepcionForm = useForm({
    cantidad_llaves_fisicas: Math.max(1, Number(props.vehiculo.cantidad_llaves_confirmadas || 0)),
    observacion_llaves: props.vehiculo.observacion_llaves || '',
});

watch(
    () => props.vehiculo,
    (v) => {
        recepcionForm.cantidad_llaves_fisicas = Math.max(1, Number(v.cantidad_llaves_confirmadas || 0));
        recepcionForm.observacion_llaves = v.observacion_llaves || '';
    },
    { deep: true },
);

const confirmarRecepcionFisica = () => {
    mensajeExito.value = '';
    recepcionForm.cantidad_llaves_fisicas = Math.max(1, llavesConfirmadas.value);
    recepcionForm.patch(route('vehiculos.llaves.recibir', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            mensajeExito.value = 'Recepción física confirmada. Las llaves ya figuran en posesión de la empresa.';
        },
    });
};
</script>

<template>
    <section
        class="overflow-hidden rounded-lg border bg-white"
        :class="enPosesion ? 'border-emerald-200' : 'border-amber-300'"
    >
        <div
            class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3"
            :class="enPosesion ? 'border-emerald-200 bg-emerald-50/70' : 'border-amber-200 bg-amber-50'"
        >
            <div>
                <h4 class="text-sm font-bold uppercase tracking-wide text-gray-900">
                    Recepción Física de Llaves
                </h4>
                <p class="mt-0.5 text-xs text-gray-600">
                    Confirma la recepción física en empresa de las llaves declaradas por el proveedor en Validación de Documentos.
                </p>
            </div>
            <span
                class="rounded-full px-3 py-1 text-xs font-extrabold"
                :class="enPosesion ? 'bg-emerald-600 text-white' : 'bg-red-600 text-white'"
            >
                {{ enPosesion
                    ? `🔑 En posesión (${llavesFisicas || 1} llave${(llavesFisicas || 1) === 1 ? '' : 's'})`
                    : '⚠️ Sin posesión física en empresa' }}
            </span>
        </div>

        <div
            v-if="mensajeExito"
            role="status"
            class="mx-4 mt-3 flex items-center justify-between gap-2 rounded-md border border-green-200 bg-green-50 px-3 py-2 text-xs font-semibold text-green-800"
        >
            <span>✅ {{ mensajeExito }}</span>
            <button type="button" class="text-green-700 hover:text-green-900" @click="mensajeExito = ''">✕</button>
        </div>

        <div class="p-4">
            <div
                class="rounded-lg border p-4"
                :class="enPosesion ? 'border-emerald-200 bg-emerald-50/40' : 'border-red-200 bg-red-50/50'"
            >
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Confirmación desde Validación de Documentos
                        </p>
                        <p class="mt-1 text-base font-extrabold text-gray-900">
                            El proveedor confirmó {{ llavesConfirmadas }} {{ llavesConfirmadas === 1 ? 'llave' : 'llaves' }}
                        </p>
                        <p v-if="vehiculo.lugar_retiro" class="mt-0.5 text-xs text-gray-600">
                            Lugar de retiro: <strong class="text-gray-900">{{ vehiculo.lugar_retiro }}</strong>
                        </p>
                    </div>

                    <div v-if="enPosesion" class="text-xs text-gray-700 sm:text-right">
                        <p class="font-bold text-emerald-800">
                            En posesión física ({{ llavesFisicas || 1 }} {{ (llavesFisicas || 1) === 1 ? 'llave' : 'llaves' }})
                        </p>
                        <p v-if="vehiculo.fecha_recepcion_llaves" class="mt-0.5">
                            Recibidas: <strong>{{ formatearFecha(vehiculo.fecha_recepcion_llaves) }}</strong>
                        </p>
                        <p v-if="vehiculo.observacion_llaves" class="mt-0.5 italic text-gray-600">
                            "{{ vehiculo.observacion_llaves }}"
                        </p>
                    </div>
                </div>

                <form
                    v-if="!enPosesion"
                    class="mt-4 flex flex-col gap-3 border-t border-red-200/80 pt-3 sm:flex-row sm:items-end"
                    @submit.prevent="confirmarRecepcionFisica"
                >
                    <div class="flex-1">
                        <label class="block text-[11px] font-semibold text-gray-700">
                            Observación de recepción (opcional)
                        </label>
                        <input
                            v-model="recepcionForm.observacion_llaves"
                            type="text"
                            maxlength="500"
                            placeholder="Ej. Recibidas completas en patio matriz"
                            class="mt-0.5 block w-full rounded-md border-gray-300 bg-white px-2.5 py-1.5 text-xs shadow-xs focus:border-emerald-500 focus:ring-emerald-500"
                        />
                    </div>
                    <button
                        type="submit"
                        :disabled="recepcionForm.processing"
                        class="shrink-0 rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-800 disabled:opacity-50"
                    >
                        {{ recepcionForm.processing ? 'Confirmando...' : '✅ Confirmar recepción de llaves' }}
                    </button>
                </form>
            </div>
        </div>
    </section>
</template>
