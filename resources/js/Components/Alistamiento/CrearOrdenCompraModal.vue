<script setup>
import BloquesRepuestosAccesorios from '@/Components/Alistamiento/BloquesRepuestosAccesorios.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    vehiculos: {
        type: Array,
        default: () => [],
    },
    catalogoRepuestos: {
        type: Array,
        default: () => [],
    },
    catalogoAccesorios: {
        type: Array,
        default: () => [],
    },
    estadosLlantaCatalogo: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits(['close']);

const busquedaVehiculo = ref('');
const form = useForm({
    vehiculo_id: '',
    repuestos: [],
    accesorios: [],
    observacion_general: '',
});

watch(
    () => props.show,
    (abierto) => {
        if (abierto) {
            busquedaVehiculo.value = '';
            form.reset();
            form.clearErrors();
            form.repuestos = [];
            form.accesorios = [];
        }
    },
);

const vehiculosFiltrados = computed(() => {
    const q = busquedaVehiculo.value.trim().toLowerCase();
    if (!q) return props.vehiculos.slice(0, 50);
    return props.vehiculos
        .filter((v) =>
            [v.placa, v.marca, v.modelo, v.anio, v.color, v.estado]
                .filter(Boolean)
                .join(' ')
                .toLowerCase()
                .includes(q),
        )
        .slice(0, 50);
});

const vehiculoSeleccionado = computed(
    () => props.vehiculos.find((v) => v.id_vehiculo === form.vehiculo_id) ?? null,
);

const totalItems = computed(() => form.repuestos.length + form.accesorios.length);
const faltaEstadoLlanta = computed(() =>
    form.repuestos.some((r) => Boolean(r.requiere_estado_llanta) && !r.estado_llanta),
);

const cerrar = () => {
    if (form.processing) return;
    emit('close');
};

const enviarOrden = () => {
    if (!form.vehiculo_id || totalItems.value === 0 || faltaEstadoLlanta.value || form.processing) {
        return;
    }

    form.post(route('alistamiento.ordenes-compra.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.repuestos = [];
            form.accesorios = [];
            emit('close');
        },
    });
};
</script>

<template>
    <div
        v-if="show"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/65 p-4 backdrop-blur-xs"
        @click.self="cerrar"
    >
        <div class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="flex items-start justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-4 text-white">
                <div>
                    <h3 class="text-base font-extrabold text-yellow-400">
                        🛒 Crear Orden de Compras Adicional
                    </h3>
                    <p class="mt-0.5 text-xs text-gray-300">
                        Solicita repuestos o accesorios adicionales para cualquier vehículo activo (incluso si ya superó la Etapa 1).
                    </p>
                </div>
                <button type="button" class="text-gray-400 hover:text-white" @click="cerrar">✕</button>
            </div>

            <form class="flex-1 space-y-4 overflow-y-auto p-5" @submit.prevent="enviarOrden">
                <div
                    v-if="Object.keys(form.errors).length > 0"
                    class="rounded-lg border border-red-300 bg-red-50 p-3 text-xs text-red-800"
                >
                    <ul class="list-inside list-disc">
                        <li v-for="(err, k) in form.errors" :key="k">{{ err }}</li>
                    </ul>
                </div>

                <!-- Selector obligatorio de Vehículo / Placa -->
                <div class="space-y-2 rounded-xl border border-indigo-200 bg-indigo-50/40 p-4">
                    <label class="block text-xs font-extrabold uppercase tracking-wide text-indigo-950">
                        1. Seleccionar Vehículo / Placa *
                    </label>
                    <input
                        v-model="busquedaVehiculo"
                        type="text"
                        placeholder="Buscar por placa, marca, modelo o año..."
                        class="w-full rounded-lg border-gray-300 bg-white text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                    />
                    <select
                        v-model="form.vehiculo_id"
                        required
                        class="w-full rounded-lg border-gray-300 bg-white text-xs font-semibold shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                    >
                        <option value="" disabled>Seleccione una placa...</option>
                        <option v-for="v in vehiculosFiltrados" :key="v.id_vehiculo" :value="v.id_vehiculo">
                            {{ v.placa }} — {{ v.marca }} {{ v.modelo }}{{ v.anio ? ` (${v.anio})` : '' }}{{ v.color ? ` · ${v.color}` : '' }} [{{ v.estado }}]
                        </option>
                    </select>
                    <div
                        v-if="vehiculoSeleccionado"
                        class="flex flex-wrap items-center gap-2 rounded-lg border border-indigo-200 bg-white px-3 py-2 text-xs"
                    >
                        <span class="rounded bg-gray-900 px-2 py-0.5 font-mono font-extrabold text-yellow-400">
                            {{ vehiculoSeleccionado.placa }}
                        </span>
                        <span class="font-bold text-gray-900">
                            {{ vehiculoSeleccionado.marca }} {{ vehiculoSeleccionado.modelo }}
                            <span v-if="vehiculoSeleccionado.anio">({{ vehiculoSeleccionado.anio }})</span>
                        </span>
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-700">
                            {{ vehiculoSeleccionado.estado }}
                        </span>
                    </div>
                </div>

                <!-- Bloques C y D reciclados de Etapa 1 -->
                <BloquesRepuestosAccesorios
                    :repuestos="form.repuestos"
                    :accesorios="form.accesorios"
                    :catalogo-repuestos="catalogoRepuestos"
                    :catalogo-accesorios="catalogoAccesorios"
                    :estados-llanta-catalogo="estadosLlantaCatalogo"
                    :abierto-por-defecto="true"
                />

                <div>
                    <label class="block text-xs font-bold text-gray-700">Observación general (opcional)</label>
                    <input
                        v-model="form.observacion_general"
                        type="text"
                        maxlength="500"
                        placeholder="Ej. Novedad detectada durante prueba de ruta posterior a Etapa 1..."
                        class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                    />
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 pt-3">
                    <span class="text-xs font-semibold text-gray-600">
                        Total a enviar: <strong>{{ form.repuestos.length }}</strong> repuesto(s) · <strong>{{ form.accesorios.length }}</strong> accesorio(s)
                    </span>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            :disabled="form.processing"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                            @click="cerrar"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing || !form.vehiculo_id || totalItems === 0 || faltaEstadoLlanta"
                            class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-sm hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {{ form.processing ? 'Enviando...' : '🛒 Enviar orden a Compras' }}
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</template>
