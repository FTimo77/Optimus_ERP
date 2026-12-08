<script setup>
const props = defineProps({
    sencillo: {
        type: Object,
        required: true,
    },
    requierePalancas: {
        type: Boolean,
        default: false,
    },
});

const opcionesLlantaEmergencia = [
    {
        valor: 'buen_estado',
        titulo: 'Buen estado',
        subtitulo: 'Lista para uso',
        icono: '🟢',
        claseActiva: 'border-emerald-500 bg-emerald-50 text-emerald-900 ring-2 ring-emerald-200',
    },
    {
        valor: 'desgastada',
        titulo: 'Desgastada / Media vida',
        subtitulo: 'Uso temporal',
        icono: '🟡',
        claseActiva: 'border-amber-500 bg-amber-50 text-amber-900 ring-2 ring-amber-200',
    },
    {
        valor: 'mal_estado',
        titulo: 'En mal estado / Pinchada',
        subtitulo: 'Alerta a Compras',
        icono: '🟠',
        claseActiva: 'border-orange-500 bg-orange-50 text-orange-900 ring-2 ring-orange-200',
    },
    {
        valor: 'no_tiene',
        titulo: 'No tiene / Faltante',
        subtitulo: 'Alerta a Compras',
        icono: '🔴',
        claseActiva: 'border-red-500 bg-red-50 text-red-900 ring-2 ring-red-200',
    },
];

const catalogoFallosElectricos = [
    'Luces',
    'Batería',
    'Elevavidrios',
    'Alertas tablero',
    'Aire acondicionado',
    'Sistema de arranque',
];

const catalogoFallosMecanicos = [
    'Aceite',
    'Rulimanes',
    'Pastillas de frenos',
    'Bandas',
    'Embrague',
    'Caja',
];

const toggleFalloElectrico = (nombreFallo) => {
    const lista = props.sencillo.fallos_electricos;
    const idx = lista.indexOf(nombreFallo);
    if (idx === -1) {
        lista.push(nombreFallo);
    } else {
        lista.splice(idx, 1);
    }
};

const onChangeTodoElectrico = () => {
    if (props.sencillo.todo_electrico_ok) {
        props.sencillo.fallos_electricos = [];
    }
};

const toggleFalloMecanico = (nombreFallo) => {
    const lista = props.sencillo.fallos_mecanicos;
    const idx = lista.indexOf(nombreFallo);
    if (idx === -1) {
        lista.push(nombreFallo);
    } else {
        lista.splice(idx, 1);
    }
};

const onChangeTodoMecanico = () => {
    if (props.sencillo.todo_mecanico_ok) {
        props.sencillo.fallos_mecanicos = [];
    }
};
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400">
                3
            </span>
            <div>
                <h4 class="text-sm font-bold text-gray-900">
                    🧰 Checklist Sencillo (Accesorios, Llanta, Sistema Eléctrico y Mecánico)
                </h4>
                <p class="text-[11px] text-gray-500">
                    Verifica herramientas básicas, llanta de emergencia, estado eléctrico y mecánico antes de entregar el vehículo.
                </p>
            </div>
        </div>

        <div class="space-y-4 p-4">
            <!-- Accesorios -->
            <div class="space-y-2">
                <!-- Gata -->
                <div class="grid grid-cols-1 items-center gap-2 rounded-lg border border-gray-100 bg-gray-50/70 p-2.5 sm:grid-cols-12">
                    <span class="text-xs font-bold text-gray-800 sm:col-span-3">1. Gata</span>
                    <div class="flex gap-2 sm:col-span-4">
                        <button type="button" @click="sencillo.gata = 'presente'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.gata === 'presente' ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'">✓ Presente</button>
                        <button type="button" @click="sencillo.gata = 'faltante'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.gata === 'faltante' ? 'border-red-500 bg-red-100 text-red-900' : 'border-gray-300 bg-white text-gray-600'">✕ Faltante</button>
                    </div>
                    <input v-model="sencillo.gata_observacion" type="text" placeholder="Observación opcional..." class="rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500 sm:col-span-5" />
                </div>

                <!-- Llave de ruedas -->
                <div class="grid grid-cols-1 items-center gap-2 rounded-lg border border-gray-100 bg-gray-50/70 p-2.5 sm:grid-cols-12">
                    <span class="text-xs font-bold text-gray-800 sm:col-span-3">2. Llave de ruedas</span>
                    <div class="flex gap-2 sm:col-span-4">
                        <button type="button" @click="sencillo.llave_ruedas = 'presente'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.llave_ruedas === 'presente' ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'">✓ Presente</button>
                        <button type="button" @click="sencillo.llave_ruedas = 'faltante'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.llave_ruedas === 'faltante' ? 'border-red-500 bg-red-100 text-red-900' : 'border-gray-300 bg-white text-gray-600'">✕ Faltante</button>
                    </div>
                    <input v-model="sencillo.llave_ruedas_observacion" type="text" placeholder="Observación opcional..." class="rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500 sm:col-span-5" />
                </div>

                <!-- Palancas (condicional Camioneta / Camión) -->
                <div v-if="requierePalancas" class="grid grid-cols-1 items-center gap-2 rounded-lg border border-amber-200 bg-amber-50/40 p-2.5 sm:grid-cols-12">
                    <div class="sm:col-span-3">
                        <span class="block text-xs font-bold text-gray-900">3. Palancas</span>
                        <span class="text-[10px] font-semibold text-amber-800">Camioneta / Camión</span>
                    </div>
                    <div class="flex gap-2 sm:col-span-4">
                        <button type="button" @click="sencillo.palancas = 'presente'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.palancas === 'presente' ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'">✓ Presente</button>
                        <button type="button" @click="sencillo.palancas = 'faltante'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.palancas === 'faltante' ? 'border-red-500 bg-red-100 text-red-900' : 'border-gray-300 bg-white text-gray-600'">✕ Faltante</button>
                    </div>
                    <input v-model="sencillo.palancas_observacion" type="text" placeholder="Observación de palancas..." class="rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500 sm:col-span-5" />
                </div>

                <!-- Tapacubos -->
                <div class="grid grid-cols-1 items-center gap-2 rounded-lg border border-gray-100 bg-gray-50/70 p-2.5 sm:grid-cols-12">
                    <span class="text-xs font-bold text-gray-800 sm:col-span-3">{{ requierePalancas ? '4.' : '3.' }} Tapacubos</span>
                    <div class="flex gap-1.5 sm:col-span-4">
                        <button type="button" @click="sencillo.tapacubos = 'presente'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.tapacubos === 'presente' ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'">✓ Sí</button>
                        <button type="button" @click="sencillo.tapacubos = 'faltante'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.tapacubos === 'faltante' ? 'border-red-500 bg-red-100 text-red-900' : 'border-gray-300 bg-white text-gray-600'">✕ Faltan</button>
                        <button type="button" @click="sencillo.tapacubos = 'no_aplica'" class="flex-1 rounded-md border px-2 py-1.5 text-xs font-bold transition" :class="sencillo.tapacubos === 'no_aplica' ? 'border-gray-600 bg-gray-200 text-gray-900' : 'border-gray-300 bg-white text-gray-600'">N/A</button>
                    </div>
                    <input v-model="sencillo.tapacubos_observacion" type="text" placeholder="Ej. Aros de aleación / faltan 2..." class="rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500 sm:col-span-5" />
                </div>
            </div>

            <!-- Llanta de emergencia -->
            <div class="border-t border-gray-100 pt-3.5">
                <h5 class="mb-2 text-xs font-bold uppercase tracking-wide text-gray-600">🛞 Estado de la Llanta de Emergencia</h5>
                <div class="grid grid-cols-2 gap-2 lg:grid-cols-4">
                    <button
                        v-for="op in opcionesLlantaEmergencia"
                        :key="op.valor"
                        type="button"
                        @click="sencillo.estado_llanta_emergencia = op.valor"
                        class="flex flex-col items-start rounded-xl border p-2.5 text-left transition"
                        :class="sencillo.estado_llanta_emergencia === op.valor ? op.claseActiva : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
                    >
                        <span class="text-base">{{ op.icono }}</span>
                        <span class="mt-0.5 text-xs font-bold">{{ op.titulo }}</span>
                        <span class="text-[10px] opacity-80">{{ op.subtitulo }}</span>
                    </button>
                </div>
                <input
                    v-model="sencillo.llanta_emergencia_observacion"
                    type="text"
                    placeholder="Observación de la llanta de emergencia..."
                    class="mt-2 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
            </div>

            <!-- Sistema eléctrico -->
            <div class="border-t border-gray-100 pt-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h5 class="text-xs font-bold uppercase tracking-wide text-gray-600">⚡ Sistema Eléctrico</h5>
                    <label
                        class="inline-flex cursor-pointer items-center gap-2 rounded-full border px-3 py-1 text-xs font-bold transition"
                        :class="sencillo.todo_electrico_ok ? 'border-emerald-400 bg-emerald-50 text-emerald-900' : 'border-red-300 bg-red-50 text-red-900'"
                    >
                        <input
                            v-model="sencillo.todo_electrico_ok"
                            @change="onChangeTodoElectrico"
                            type="checkbox"
                            class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                        />
                        <span>{{ sencillo.todo_electrico_ok ? '✅ Todo está bien' : '⚠️ Presenta fallos eléctricos' }}</span>
                    </label>
                </div>
                <div v-if="!sencillo.todo_electrico_ok" class="mt-2.5 space-y-2.5 rounded-lg border border-red-200 bg-red-50/40 p-3">
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="fallo in catalogoFallosElectricos"
                            :key="fallo"
                            type="button"
                            @click="toggleFalloElectrico(fallo)"
                            class="rounded-full border px-2.5 py-1 text-xs font-bold transition"
                            :class="sencillo.fallos_electricos.includes(fallo) ? 'border-red-500 bg-red-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-red-50'"
                        >
                            {{ fallo }}
                        </button>
                    </div>
                    <textarea
                        v-model="sencillo.fallos_electricos_detalle"
                        rows="2"
                        placeholder="Describe el fallo eléctrico detectado..."
                        class="w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-red-500 focus:ring-red-500"
                    />
                </div>
            </div>

            <!-- Sistema mecánico -->
            <div class="border-t border-gray-100 pt-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h5 class="text-xs font-bold uppercase tracking-wide text-gray-600">🔧 Sistema Mecánico</h5>
                    <label
                        class="inline-flex cursor-pointer items-center gap-2 rounded-full border px-3 py-1 text-xs font-bold transition"
                        :class="sencillo.todo_mecanico_ok ? 'border-emerald-400 bg-emerald-50 text-emerald-900' : 'border-red-300 bg-red-50 text-red-900'"
                    >
                        <input
                            v-model="sencillo.todo_mecanico_ok"
                            @change="onChangeTodoMecanico"
                            type="checkbox"
                            class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                        />
                        <span>{{ sencillo.todo_mecanico_ok ? '✅ Todo está bien' : '⚠️ Presenta fallos mecánicos' }}</span>
                    </label>
                </div>
                <div v-if="!sencillo.todo_mecanico_ok" class="mt-2.5 space-y-2.5 rounded-lg border border-red-200 bg-red-50/40 p-3">
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="fallo in catalogoFallosMecanicos"
                            :key="fallo"
                            type="button"
                            @click="toggleFalloMecanico(fallo)"
                            class="rounded-full border px-2.5 py-1 text-xs font-bold transition"
                            :class="sencillo.fallos_mecanicos.includes(fallo) ? 'border-red-500 bg-red-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-red-50'"
                        >
                            {{ fallo }}
                        </button>
                    </div>
                    <textarea
                        v-model="sencillo.fallos_mecanicos_detalle"
                        rows="2"
                        placeholder="Describe el fallo mecánico detectado..."
                        class="w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-red-500 focus:ring-red-500"
                    />
                </div>
            </div>
        </div>
    </div>
</template>
