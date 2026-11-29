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

const confirmadasForm = useForm({
    cantidad_llaves_confirmadas: Number(props.vehiculo.cantidad_llaves_confirmadas || 0),
    observacion_llaves: props.vehiculo.observacion_llaves || '',
});

const recepcionForm = useForm({
    cantidad_llaves_fisicas: Number(props.vehiculo.cantidad_llaves_fisicas || props.vehiculo.cantidad_llaves_confirmadas || 1),
    observacion_llaves: props.vehiculo.observacion_llaves || '',
});

watch(
    () => props.vehiculo,
    (v) => {
        confirmadasForm.cantidad_llaves_confirmadas = Number(v.cantidad_llaves_confirmadas || 0);
        confirmadasForm.observacion_llaves = v.observacion_llaves || '';
        recepcionForm.cantidad_llaves_fisicas = Number(v.cantidad_llaves_fisicas || v.cantidad_llaves_confirmadas || 1);
        recepcionForm.observacion_llaves = v.observacion_llaves || '';
    },
    { deep: true },
);

const enPosesion = computed(() => Boolean(props.vehiculo.llaves_en_posesion));
const llavesConfirmadas = computed(() => Number(props.vehiculo.cantidad_llaves_confirmadas || 0));
const llavesFisicas = computed(() => Number(props.vehiculo.cantidad_llaves_fisicas || 0));

const guardarLlavesConfirmadas = () => {
    mensajeExito.value = '';
    confirmadasForm.patch(route('vehiculos.llaves.confirmadas.update', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            mensajeExito.value = 'Cantidad de llaves confirmadas por el proveedor actualizada.';
        },
    });
};

const confirmarRecepcionFisica = () => {
    mensajeExito.value = '';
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
                    Gestión y Custodia de Llaves
                </h4>
                <p class="mt-0.5 text-xs text-gray-600">
                    Diferencia entre las llaves declaradas por el proveedor y la posesión física real en la empresa.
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

        <div class="grid grid-cols-1 gap-4 p-4 md:grid-cols-2">
            <!-- 1. Declaración del Proveedor -->
            <div class="rounded-lg border border-gray-200 bg-gray-50 p-3.5">
                <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                    1. Llaves Confirmadas por el Proveedor
                </p>
                <p class="mt-1 text-base font-extrabold text-gray-900">
                    {{ llavesConfirmadas }} {{ llavesConfirmadas === 1 ? 'llave confirmada' : 'llaves confirmadas' }}
                </p>
                <p v-if="vehiculo.lugar_retiro" class="mt-1 text-xs text-gray-600">
                    Lugar de retiro: <strong class="text-gray-900">{{ vehiculo.lugar_retiro }}</strong>
                </p>

                <form class="mt-3 flex flex-wrap items-end gap-2 border-t border-gray-200 pt-2.5" @submit.prevent="guardarLlavesConfirmadas">
                    <div class="w-32">
                        <label class="block text-[11px] font-semibold text-gray-700">Cantidad confirmada</label>
                        <input
                            v-model.number="confirmadasForm.cantidad_llaves_confirmadas"
                            type="number"
                            min="0"
                            max="10"
                            required
                            class="mt-0.5 block w-full rounded-md border-gray-300 bg-white px-2 py-1 text-xs shadow-xs"
                        />
                    </div>
                    <button
                        type="submit"
                        :disabled="confirmadasForm.processing"
                        class="rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 transition hover:bg-gray-800 disabled:opacity-50"
                    >
                        {{ confirmadasForm.processing ? 'Guardando...' : 'Guardar cantidad' }}
                    </button>
                </form>
            </div>

            <!-- 2. Custodia Física en Empresa -->
            <div
                class="rounded-lg border p-3.5"
                :class="enPosesion ? 'border-emerald-200 bg-emerald-50/40' : 'border-red-200 bg-red-50/50'"
            >
                <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                    2. Custodia Física en Empresa
                </p>
                <p
                    class="mt-1 text-base font-extrabold"
                    :class="enPosesion ? 'text-emerald-800' : 'text-red-800'"
                >
                    {{ enPosesion
                        ? `En posesión de la empresa (${llavesFisicas} física${llavesFisicas === 1 ? '' : 's'})`
                        : 'Pendientes de recepción física' }}
                </p>

                <div v-if="enPosesion" class="mt-2 space-y-1 text-xs text-gray-700">
                    <p v-if="vehiculo.fecha_recepcion_llaves">
                        Recibidas físicamente: <strong class="text-emerald-800">{{ formatearFecha(vehiculo.fecha_recepcion_llaves) }}</strong>
                    </p>
                    <p v-if="vehiculo.observacion_llaves" class="italic text-gray-600">
                        Nota: "{{ vehiculo.observacion_llaves }}"
                    </p>
                </div>

                <form v-else class="mt-3 space-y-2 border-t border-red-200/80 pt-2.5" @submit.prevent="confirmarRecepcionFisica">
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <div>
                            <label class="block text-[11px] font-semibold text-gray-700">Llaves recibidas *</label>
                            <input
                                v-model.number="recepcionForm.cantidad_llaves_fisicas"
                                type="number"
                                min="1"
                                max="10"
                                required
                                class="mt-0.5 block w-full rounded-md border-gray-300 bg-white px-2 py-1 text-xs shadow-xs"
                            />
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-gray-700">Observación (opcional)</label>
                            <input
                                v-model="recepcionForm.observacion_llaves"
                                type="text"
                                maxlength="500"
                                placeholder="Ej. 2 llaves originales"
                                class="mt-0.5 block w-full rounded-md border-gray-300 bg-white px-2 py-1 text-xs shadow-xs"
                            />
                        </div>
                    </div>
                    <button
                        type="submit"
                        :disabled="recepcionForm.processing"
                        class="w-full rounded-md bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-800 disabled:opacity-50"
                    >
                        {{ recepcionForm.processing ? 'Confirmando...' : '✅ Confirmar recepción de llaves' }}
                    </button>
                </form>
            </div>
        </div>
    </section>
</template>
