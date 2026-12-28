<script setup>
import { computed } from 'vue';

const props = defineProps({
    documentacion: {
        type: Object,
        required: true,
    },
});

const seleccionarRecibioDuplicado = (si) => {
    props.documentacion.recibio_duplicado = si;
    props.documentacion.tiene_llaves = true;
    if (si) {
        props.documentacion.tiene_segunda_llave = true;
        if (!props.documentacion.cantidad_llaves_recibidas || Number(props.documentacion.cantidad_llaves_recibidas) < 2) {
            props.documentacion.cantidad_llaves_recibidas = 2;
        }
    } else {
        props.documentacion.cantidad_llaves_recibidas = 1;
    }
};

const seleccionarTieneSegundaLlave = (si) => {
    props.documentacion.tiene_segunda_llave = si;
    props.documentacion.tiene_llaves = true;
    props.documentacion.cantidad_llaves_recibidas = 1;
};

const resumenRecibidos = computed(() => {
    const lista = [];
    if (props.documentacion.tiene_matricula) lista.push('Matrícula');
    if (props.documentacion.tiene_rtv) lista.push('RTV');
    if (props.documentacion.recibio_duplicado) {
        lista.push(`Llaves (${Math.max(2, Number(props.documentacion.cantidad_llaves_recibidas || 2))} · con duplicado)`);
    } else if (props.documentacion.tiene_segunda_llave) {
        lista.push('Llaves (1 · duplicado pendiente)');
    } else {
        lista.push('Llaves (1 · sin duplicado)');
    }
    return lista;
});
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-indigo-200 bg-white shadow-sm">
        <div class="flex items-center gap-2 border-b border-indigo-200 bg-indigo-50/70 px-4 py-3">
            <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">
                2
            </span>
            <div>
                <h4 class="text-sm font-bold text-indigo-950">
                    📄 Documentación y Llaves Recibidas Físicamente
                </h4>
                <p class="text-[11px] text-indigo-800/80">
                    Marca lo que recibiste del proveedor. Solo los ítems marcados generarán solicitud pendiente de recepción para Administración en Inventario.
                </p>
            </div>
        </div>

        <div class="space-y-3 p-4">
            <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                <!-- 1. Matrícula -->
                <div class="rounded-lg border border-indigo-200/80 bg-indigo-50/20 p-3">
                    <span class="block text-xs font-bold text-gray-900">1. Matrícula física</span>
                    <div class="mt-2 flex gap-1.5">
                        <button
                            type="button"
                            @click="documentacion.tiene_matricula = true"
                            class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition"
                            :class="documentacion.tiene_matricula ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'"
                        >
                            ✓ Sí recibí
                        </button>
                        <button
                            type="button"
                            @click="documentacion.tiene_matricula = false"
                            class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition"
                            :class="!documentacion.tiene_matricula ? 'border-gray-500 bg-gray-100 text-gray-800' : 'border-gray-300 bg-white text-gray-600'"
                        >
                            ✕ No
                        </button>
                    </div>
                </div>

                <!-- 2. RTV -->
                <div class="rounded-lg border border-indigo-200/80 bg-indigo-50/20 p-3">
                    <span class="block text-xs font-bold text-gray-900">2. Certificado RTV</span>
                    <div class="mt-2 flex gap-1.5">
                        <button
                            type="button"
                            @click="documentacion.tiene_rtv = true"
                            class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition"
                            :class="documentacion.tiene_rtv ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'"
                        >
                            ✓ Sí recibí
                        </button>
                        <button
                            type="button"
                            @click="documentacion.tiene_rtv = false"
                            class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition"
                            :class="!documentacion.tiene_rtv ? 'border-gray-500 bg-gray-100 text-gray-800' : 'border-gray-300 bg-white text-gray-600'"
                        >
                            ✕ No
                        </button>
                    </div>
                </div>

                <!-- 3. Llaves y Duplicado -->
                <div class="rounded-lg border border-indigo-200/80 bg-indigo-50/20 p-3">
                    <span class="block text-xs font-bold text-gray-900">3. ¿Recibió el duplicado de llave?</span>
                    <div class="mt-2 flex gap-1.5">
                        <button
                            type="button"
                            @click="seleccionarRecibioDuplicado(true)"
                            class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition"
                            :class="documentacion.recibio_duplicado ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'"
                        >
                            ✓ Sí recibí
                        </button>
                        <button
                            type="button"
                            @click="seleccionarRecibioDuplicado(false)"
                            class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition"
                            :class="!documentacion.recibio_duplicado ? 'border-gray-500 bg-gray-100 text-gray-800' : 'border-gray-300 bg-white text-gray-600'"
                        >
                            ✕ No
                        </button>
                    </div>
                    <div v-if="documentacion.recibio_duplicado" class="mt-2 flex items-center gap-2">
                        <label class="text-[11px] font-semibold text-gray-600">Cantidad total:</label>
                        <input
                            v-model.number="documentacion.cantidad_llaves_recibidas"
                            type="number"
                            min="2"
                            max="10"
                            class="w-16 rounded-md border-gray-300 py-1 text-center text-xs font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div v-else class="mt-2.5 space-y-1.5 border-t border-indigo-100 pt-2">
                        <span class="block text-[11px] font-bold text-gray-800">
                            ¿Tiene segunda llave para pedir en el futuro?
                        </span>
                        <div class="flex flex-col gap-1">
                            <button
                                type="button"
                                @click="seleccionarTieneSegundaLlave(true)"
                                class="w-full rounded-md border px-2 py-1 text-left text-[11px] font-bold transition"
                                :class="documentacion.tiene_segunda_llave ? 'border-amber-500 bg-amber-100 text-amber-950' : 'border-gray-300 bg-white text-gray-600'"
                            >
                                ⏳ Sí, tiene 2da llave pendiente
                            </button>
                            <button
                                type="button"
                                @click="seleccionarTieneSegundaLlave(false)"
                                class="w-full rounded-md border px-2 py-1 text-left text-[11px] font-bold transition"
                                :class="!documentacion.tiene_segunda_llave ? 'border-slate-500 bg-slate-100 text-slate-900' : 'border-gray-300 bg-white text-gray-600'"
                            >
                                ✕ No tiene duplicado
                            </button>
                        </div>
                        <p
                            v-if="!documentacion.tiene_segunda_llave"
                            class="rounded bg-slate-100 px-2 py-1 text-[10px] leading-snug text-slate-600"
                        >
                            El vehículo se configurará con 1 llave por defecto y no generará alerta de duplicado.
                        </p>
                    </div>
                </div>
            </div>

            <input
                v-model="documentacion.observacion"
                type="text"
                maxlength="500"
                placeholder="Observación breve de documentación (ej. Proveedor enviará certificado RTV mañana)..."
                class="w-full rounded-md border-gray-300 bg-white text-xs shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
            />

            <div
                class="rounded-md px-3 py-1.5 text-[11px] font-semibold"
                :class="
                    resumenRecibidos.length > 0
                        ? 'border border-emerald-200 bg-emerald-50 text-emerald-900'
                        : 'border border-amber-200 bg-amber-50 text-amber-900'
                "
            >
                <span v-if="resumenRecibidos.length > 0">
                    📬 Al confirmar entrega, se enviará solicitud automática a Administración para recibir:
                    <strong>{{ resumenRecibidos.join(', ') }}</strong>.
                </span>
                <span v-else>
                    ℹ️ No has marcado documentos ni llaves físicas: al entregar se registrará en Kardex sin crear solicitud vacía en Administración.
                </span>
            </div>
        </div>
    </div>
</template>
