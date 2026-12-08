<script setup>
import { computed } from 'vue';

const props = defineProps({
    completo: {
        type: Object,
        required: true,
    },
    checklistCatalogo: {
        type: Array,
        default: () => [],
    },
    observaciones: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['update:observaciones']);

const itemsMarcadosCount = computed(() =>
    props.checklistCatalogo.filter((item) => Boolean(props.completo.items[item.clave])).length,
);
const totalItems = computed(() => props.checklistCatalogo.length);

const marcarTodos = () => {
    for (const item of props.checklistCatalogo) {
        props.completo.items[item.clave] = true;
    }
};
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <div class="flex items-center gap-2">
                <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">
                    4
                </span>
                <div>
                    <h4 class="text-sm font-bold text-gray-900">
                        🔧 Checklist Completo y Observaciones Generales
                    </h4>
                    <p class="text-[11px] text-gray-500">
                        {{ itemsMarcadosCount }} de {{ totalItems }} puntos revisados.
                    </p>
                </div>
            </div>
            <button
                type="button"
                @click="marcarTodos"
                class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-800 hover:bg-emerald-100"
            >
                ✓ Marcar todos
            </button>
        </div>

        <div class="space-y-3.5 p-4">
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <label
                    v-for="item in checklistCatalogo"
                    :key="item.clave"
                    class="flex cursor-pointer items-center gap-2.5 rounded-lg border p-2.5 text-xs font-semibold transition"
                    :class="completo.items[item.clave] ? 'border-emerald-300 bg-emerald-50/70 text-emerald-900' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                >
                    <input
                        v-model="completo.items[item.clave]"
                        type="checkbox"
                        class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                    />
                    <span>{{ item.etiqueta }}</span>
                </label>
            </div>

            <div>
                <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-600">
                    Repuestos / Insumos Requeridos (notifica automáticamente a Compras)
                </label>
                <textarea
                    v-model="completo.repuestos_requeridos"
                    rows="2"
                    maxlength="2000"
                    placeholder="Ej. Pastillas de freno, plumillas, foco delantero..."
                    class="w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
            </div>

            <div>
                <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-600">
                    Observaciones del Conductor
                </label>
                <textarea
                    :value="observaciones"
                    rows="2"
                    maxlength="2000"
                    placeholder="Novedades del retiro o traslado..."
                    class="w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    @input="emit('update:observaciones', $event.target.value)"
                />
            </div>
        </div>
    </div>
</template>
