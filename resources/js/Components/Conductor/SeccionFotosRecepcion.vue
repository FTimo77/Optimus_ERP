<script setup>
import { ref } from 'vue';

defineProps({
    fotosGuardadas: {
        type: Array,
        default: () => [],
    },
    previewsNuevas: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits(['seleccionar-fotos', 'quitar-foto-nueva']);

const inputRef = ref(null);

const onChange = (event) => {
    const archivos = Array.from(event.target.files ?? []);
    if (archivos.length > 0) {
        emit('seleccionar-fotos', archivos);
    }
    if (inputRef.value) {
        inputRef.value.value = '';
    }
};
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <div class="flex items-center gap-2">
                <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">
                    1
                </span>
                <div>
                    <h4 class="text-sm font-bold text-gray-900">
                        📷 Evidencia Fotográfica del Estado del Vehículo
                    </h4>
                    <p class="text-[11px] text-gray-500">
                        Documenta golpes, rayones, daños o fallas visibles al recibir el vehículo (máx. 15 fotos, 5 MB c/u).
                    </p>
                </div>
            </div>

            <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-yellow-500 px-3 py-1.5 text-xs font-bold text-gray-950 shadow-sm hover:bg-yellow-400">
                <span>+ Subir fotos</span>
                <input
                    ref="inputRef"
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    multiple
                    class="sr-only"
                    @change="onChange"
                />
            </label>
        </div>

        <div class="p-4">
            <div
                v-if="fotosGuardadas.length > 0 || previewsNuevas.length > 0"
                class="grid grid-cols-2 gap-2.5 sm:grid-cols-4 md:grid-cols-5"
            >
                <a
                    v-for="foto in fotosGuardadas"
                    :key="`saved-${foto.indice}`"
                    :href="foto.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="relative overflow-hidden rounded-lg border border-gray-300 bg-white"
                >
                    <img :src="foto.url" alt="Evidencia guardada" class="h-20 w-full object-cover" />
                    <span class="absolute inset-x-0 bottom-0 bg-black/60 px-1 py-0.5 text-center text-[10px] font-semibold text-white">
                        Guardada
                    </span>
                </a>
                <div
                    v-for="(preview, idx) in previewsNuevas"
                    :key="`new-${idx}`"
                    class="relative overflow-hidden rounded-lg border-2 border-yellow-400 bg-white"
                >
                    <img :src="preview" alt="Nueva evidencia" class="h-20 w-full object-cover" />
                    <button
                        type="button"
                        @click="emit('quitar-foto-nueva', idx)"
                        class="absolute right-1 top-1 flex h-5 w-5 items-center justify-center rounded-full bg-red-600 text-[10px] font-bold text-white shadow hover:bg-red-700"
                    >
                        ✕
                    </button>
                    <span class="absolute inset-x-0 bottom-0 bg-yellow-500/90 px-1 py-0.5 text-center text-[10px] font-bold text-gray-950">
                        Por subir
                    </span>
                </div>
            </div>
            <p v-else class="text-xs italic text-gray-400">
                Aún no se han cargado fotografías de recepción.
            </p>
        </div>
    </div>
</template>
