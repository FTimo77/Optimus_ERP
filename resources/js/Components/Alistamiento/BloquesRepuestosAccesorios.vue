<script setup>
import axios from 'axios';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    repuestos: {
        type: Array,
        required: true,
    },
    accesorios: {
        type: Array,
        required: true,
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
    abiertoPorDefecto: {
        type: Boolean,
        default: true,
    },
});

const repuestosCatalogoLocal = ref([...props.catalogoRepuestos]);
const accesoriosCatalogoLocal = ref([...props.catalogoAccesorios]);

watch(
    () => props.catalogoRepuestos,
    (nuevos) => {
        repuestosCatalogoLocal.value = [...nuevos];
    },
);
watch(
    () => props.catalogoAccesorios,
    (nuevos) => {
        accesoriosCatalogoLocal.value = [...nuevos];
    },
);

const bloquesAbiertos = reactive({
    c: props.abiertoPorDefecto,
    d: props.abiertoPorDefecto,
});

// Bloque C — Repuestos
const busquedaRepuesto = ref('');
const menuRepuestoAbierto = ref(false);
const creandoRepuesto = ref(false);

const repuestosFiltrados = computed(() => {
    const q = busquedaRepuesto.value.trim().toLowerCase();
    const yaAgregados = new Set(props.repuestos.map((r) => String(r.nombre || '').toLowerCase()));
    return repuestosCatalogoLocal.value
        .filter((item) => !yaAgregados.has(String(item.nombre || '').toLowerCase()))
        .filter((item) => !q || String(item.nombre || '').toLowerCase().includes(q))
        .slice(0, 14);
});

const existeExactoRepuesto = computed(() => {
    const q = busquedaRepuesto.value.trim().toLowerCase();
    if (!q) return true;
    return repuestosCatalogoLocal.value.some((i) => String(i.nombre || '').toLowerCase() === q);
});

const agregarRepuestoDeCatalogo = (item) => {
    const esLlanta = Boolean(item.requiere_estado_llanta)
        || String(item.nombre || '').toLowerCase().includes('llanta');

    props.repuestos.push({
        catalogo_id: item.id ?? null,
        nombre: item.nombre,
        cantidad: 1,
        requiere_estado_llanta: esLlanta,
        estado_llanta: esLlanta ? 'desgastada_lisa' : null,
        observacion: '',
    });
    busquedaRepuesto.value = '';
    menuRepuestoAbierto.value = false;
};

const crearYAgregarRepuesto = async () => {
    const nombre = busquedaRepuesto.value.trim();
    if (!nombre || creandoRepuesto.value) return;

    creandoRepuesto.value = true;
    try {
        const { data } = await axios.post(route('alistamiento.catalogo-repuestos.store'), {
            nombre,
            categoria: 'repuesto',
        });
        if (data?.item) {
            if (!repuestosCatalogoLocal.value.some((i) => i.id === data.item.id)) {
                repuestosCatalogoLocal.value.push(data.item);
            }
            agregarRepuestoDeCatalogo(data.item);
        }
    } finally {
        creandoRepuesto.value = false;
    }
};

const quitarRepuesto = (idx) => {
    props.repuestos.splice(idx, 1);
};

// Bloque D — Accesorios
const busquedaAccesorio = ref('');
const menuAccesorioAbierto = ref(false);
const creandoAccesorio = ref(false);

const accesoriosFiltrados = computed(() => {
    const q = busquedaAccesorio.value.trim().toLowerCase();
    const yaAgregados = new Set(props.accesorios.map((a) => String(a.nombre || '').toLowerCase()));
    return accesoriosCatalogoLocal.value
        .filter((item) => !yaAgregados.has(String(item.nombre || '').toLowerCase()))
        .filter((item) => !q || String(item.nombre || '').toLowerCase().includes(q))
        .slice(0, 14);
});

const existeExactoAccesorio = computed(() => {
    const q = busquedaAccesorio.value.trim().toLowerCase();
    if (!q) return true;
    return accesoriosCatalogoLocal.value.some((i) => String(i.nombre || '').toLowerCase() === q);
});

const agregarAccesorioDeCatalogo = (item) => {
    props.accesorios.push({
        catalogo_id: item.id ?? null,
        nombre: item.nombre,
        cantidad: 1,
        observacion: '',
    });
    busquedaAccesorio.value = '';
    menuAccesorioAbierto.value = false;
};

const crearYAgregarAccesorio = async () => {
    const nombre = busquedaAccesorio.value.trim();
    if (!nombre || creandoAccesorio.value) return;

    creandoAccesorio.value = true;
    try {
        const { data } = await axios.post(route('alistamiento.catalogo-repuestos.store'), {
            nombre,
            categoria: 'accesorio',
        });
        if (data?.item) {
            if (!accesoriosCatalogoLocal.value.some((i) => i.id === data.item.id)) {
                accesoriosCatalogoLocal.value.push(data.item);
            }
            agregarAccesorioDeCatalogo(data.item);
        }
    } finally {
        creandoAccesorio.value = false;
    }
};

const quitarAccesorio = (idx) => {
    props.accesorios.splice(idx, 1);
};
</script>

<template>
    <div class="space-y-3">
        <!-- BLOQUE C: CATÁLOGO DINÁMICO DE REPUESTOS -->
        <div class="rounded-xl border border-gray-200 bg-white shadow-xs">
            <button
                type="button"
                class="flex w-full items-center justify-between rounded-t-xl bg-gray-50 px-4 py-2.5 text-left transition hover:bg-gray-100"
                @click="bloquesAbiertos.c = !bloquesAbiertos.c"
            >
                <span class="text-xs font-extrabold uppercase tracking-wide text-gray-800">
                    🔩 Bloque C — Catálogo Dinámico de Repuestos
                </span>
                <div class="flex items-center gap-2">
                    <span
                        class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                        :class="repuestos.length > 0 ? 'bg-amber-100 text-amber-900' : 'bg-emerald-100 text-emerald-800'"
                    >
                        {{ repuestos.length > 0 ? `${repuestos.length} repuesto(s)` : '0 novedades' }}
                    </span>
                    <span class="text-xs text-gray-400">{{ bloquesAbiertos.c ? '▲' : '▼' }}</span>
                </div>
            </button>

            <div v-show="bloquesAbiertos.c" class="space-y-3 border-t border-gray-100 p-3.5 text-xs">
                <div class="relative">
                    <input
                        v-model="busquedaRepuesto"
                        type="text"
                        placeholder="＋ Buscar repuesto (ej. Faros, Guardachoque, Llantas...) o escribir uno nuevo..."
                        class="w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        @focus="menuRepuestoAbierto = true"
                        @keydown.esc="menuRepuestoAbierto = false"
                    />

                    <div
                        v-if="menuRepuestoAbierto && (repuestosFiltrados.length > 0 || !existeExactoRepuesto)"
                        class="absolute z-30 mt-1 max-h-52 w-full divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-xl"
                    >
                        <button
                            v-for="item in repuestosFiltrados"
                            :key="item.id"
                            type="button"
                            class="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-yellow-50"
                            @click="agregarRepuestoDeCatalogo(item)"
                        >
                            <span class="font-semibold text-gray-800">{{ item.nombre }}</span>
                            <span class="text-[10px] font-bold text-indigo-700">+ Agregar</span>
                        </button>

                        <button
                            v-if="!existeExactoRepuesto && busquedaRepuesto.trim()"
                            type="button"
                            :disabled="creandoRepuesto"
                            class="flex w-full items-center justify-between bg-indigo-50 px-3 py-2 text-left text-xs font-bold text-indigo-900 hover:bg-indigo-100"
                            @click="crearYAgregarRepuesto"
                        >
                            <span>＋ Crear «{{ busquedaRepuesto.trim() }}» en catálogo de BD y agregar</span>
                            <span class="text-[10px] uppercase">{{ creandoRepuesto ? 'Creando...' : 'Nuevo' }}</span>
                        </button>
                    </div>
                    <button
                        v-if="menuRepuestoAbierto"
                        type="button"
                        class="mt-1 text-[10px] font-semibold text-gray-400 hover:text-gray-600"
                        @click="menuRepuestoAbierto = false"
                    >
                        Cerrar lista
                    </button>
                </div>

                <div v-if="repuestos.length === 0" class="rounded-lg border border-dashed border-gray-200 py-3 text-center text-[11px] text-gray-400">
                    Sin repuestos requeridos. Usa el buscador superior para añadir del catálogo o crear uno nuevo.
                </div>

                <div v-else class="space-y-2">
                    <div
                        v-for="(rep, idx) in repuestos"
                        :key="idx"
                        class="rounded-lg border border-amber-200 bg-amber-50/40 p-2.5"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="min-w-[130px] flex-1 font-bold text-gray-900">{{ rep.nombre }}</span>
                            <input
                                v-model.number="rep.cantidad"
                                type="number"
                                min="1"
                                max="50"
                                title="Cantidad"
                                class="w-16 rounded border-gray-300 text-xs"
                            />
                            <input
                                v-model="rep.observacion"
                                type="text"
                                placeholder="Observación opcional..."
                                class="min-w-[150px] flex-1 rounded border-gray-300 text-xs"
                            />
                            <button
                                type="button"
                                class="rounded p-1 text-red-600 hover:bg-red-100"
                                title="Quitar repuesto"
                                @click="quitarRepuesto(idx)"
                            >
                                ✕
                            </button>
                        </div>

                        <div v-if="rep.requiere_estado_llanta" class="mt-2 flex flex-wrap items-center gap-2 border-t border-amber-200/80 pt-2">
                            <span class="text-[11px] font-extrabold text-red-800">🛞 Estado actual de la llanta *:</span>
                            <select
                                v-model="rep.estado_llanta"
                                required
                                class="rounded border-red-300 bg-white text-xs font-semibold text-gray-900 focus:border-red-500 focus:ring-red-500"
                            >
                                <option value="" disabled>Selecciona estado...</option>
                                <option v-for="est in estadosLlantaCatalogo" :key="est.clave" :value="est.clave">
                                    {{ est.etiqueta }}
                                </option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- BLOQUE D: CATÁLOGO DINÁMICO DE ACCESORIOS -->
        <div class="rounded-xl border border-gray-200 bg-white shadow-xs">
            <button
                type="button"
                class="flex w-full items-center justify-between rounded-t-xl bg-gray-50 px-4 py-2.5 text-left transition hover:bg-gray-100"
                @click="bloquesAbiertos.d = !bloquesAbiertos.d"
            >
                <span class="text-xs font-extrabold uppercase tracking-wide text-gray-800">
                    ✨ Bloque D — Catálogo Dinámico de Accesorios
                </span>
                <div class="flex items-center gap-2">
                    <span
                        class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                        :class="accesorios.length > 0 ? 'bg-amber-100 text-amber-900' : 'bg-emerald-100 text-emerald-800'"
                    >
                        {{ accesorios.length > 0 ? `${accesorios.length} accesorio(s)` : '0 novedades' }}
                    </span>
                    <span class="text-xs text-gray-400">{{ bloquesAbiertos.d ? '▲' : '▼' }}</span>
                </div>
            </button>

            <div v-show="bloquesAbiertos.d" class="space-y-3 border-t border-gray-100 p-3.5 text-xs">
                <div class="relative">
                    <input
                        v-model="busquedaAccesorio"
                        type="text"
                        placeholder="＋ Buscar accesorio (ej. Carpa, Estribos, Neblineros, Aros...) o crear nuevo..."
                        class="w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        @focus="menuAccesorioAbierto = true"
                        @keydown.esc="menuAccesorioAbierto = false"
                    />

                    <div
                        v-if="menuAccesorioAbierto && (accesoriosFiltrados.length > 0 || !existeExactoAccesorio)"
                        class="absolute z-30 mt-1 max-h-52 w-full divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-xl"
                    >
                        <button
                            v-for="item in accesoriosFiltrados"
                            :key="item.id"
                            type="button"
                            class="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-yellow-50"
                            @click="agregarAccesorioDeCatalogo(item)"
                        >
                            <span class="font-semibold text-gray-800">{{ item.nombre }}</span>
                            <span class="text-[10px] font-bold text-indigo-700">+ Agregar</span>
                        </button>

                        <button
                            v-if="!existeExactoAccesorio && busquedaAccesorio.trim()"
                            type="button"
                            :disabled="creandoAccesorio"
                            class="flex w-full items-center justify-between bg-indigo-50 px-3 py-2 text-left text-xs font-bold text-indigo-900 hover:bg-indigo-100"
                            @click="crearYAgregarAccesorio"
                        >
                            <span>＋ Crear «{{ busquedaAccesorio.trim() }}» en catálogo de BD y agregar</span>
                            <span class="text-[10px] uppercase">{{ creandoAccesorio ? 'Creando...' : 'Nuevo' }}</span>
                        </button>
                    </div>
                    <button
                        v-if="menuAccesorioAbierto"
                        type="button"
                        class="mt-1 text-[10px] font-semibold text-gray-400 hover:text-gray-600"
                        @click="menuAccesorioAbierto = false"
                    >
                        Cerrar lista
                    </button>
                </div>

                <div v-if="accesorios.length === 0" class="rounded-lg border border-dashed border-gray-200 py-3 text-center text-[11px] text-gray-400">
                    Sin accesorios adicionales requeridos.
                </div>

                <div v-else class="space-y-2">
                    <div
                        v-for="(acc, idx) in accesorios"
                        :key="idx"
                        class="flex flex-wrap items-center gap-2 rounded-lg border border-sky-200 bg-sky-50/40 p-2.5"
                    >
                        <span class="min-w-[130px] flex-1 font-bold text-gray-900">{{ acc.nombre }}</span>
                        <input
                            v-model.number="acc.cantidad"
                            type="number"
                            min="1"
                            max="50"
                            title="Cantidad"
                            class="w-16 rounded border-gray-300 text-xs"
                        />
                        <input
                            v-model="acc.observacion"
                            type="text"
                            placeholder="Observación opcional..."
                            class="min-w-[150px] flex-1 rounded border-gray-300 text-xs"
                        />
                        <button
                            type="button"
                            class="rounded p-1 text-red-600 hover:bg-red-100"
                            title="Quitar accesorio"
                            @click="quitarAccesorio(idx)"
                        >
                            ✕
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
