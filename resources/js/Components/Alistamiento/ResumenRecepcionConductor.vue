<script setup>
import { computed } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    etiquetasLlanta: {
        type: Object,
        default: () => ({
            buen_estado: 'Buen estado',
            desgastada: 'Desgastada / Media vida',
            mal_estado: 'En mal estado / Pinchada',
            no_tiene: 'No tiene / Faltante',
        }),
    },
});

const doc = computed(() => props.vehiculo.checklist_documentacion ?? {});
const sencillo = computed(() => props.vehiculo.checklist_sencillo ?? {});

const novedadesAccesorios = computed(() => {
    const lista = [];
    const s = sencillo.value;

    if (s.gata === 'faltante') {
        lista.push({
            etiqueta: 'Falta: Gata',
            detalle: s.gata_observacion || '',
            critico: true,
        });
    }
    if (s.llave_ruedas === 'faltante') {
        lista.push({
            etiqueta: 'Falta: Llave de ruedas',
            detalle: s.llave_ruedas_observacion || '',
            critico: true,
        });
    }
    if (props.vehiculo.requiere_palancas && s.palancas === 'faltante') {
        lista.push({
            etiqueta: 'Falta: Palancas',
            detalle: s.palancas_observacion || '',
            critico: true,
        });
    }
    if (s.tapacubos === 'faltante') {
        lista.push({
            etiqueta: 'Faltan: Tapacubos',
            detalle: s.tapacubos_observacion || '',
            critico: true,
        });
    }
    if (s.estado_llanta_emergencia && s.estado_llanta_emergencia !== 'buen_estado') {
        const nombreEstado = props.etiquetasLlanta[s.estado_llanta_emergencia] || s.estado_llanta_emergencia;
        lista.push({
            etiqueta: `Llanta emergencia: ${nombreEstado}`,
            detalle: s.llanta_emergencia_observacion || '',
            critico: ['mal_estado', 'no_tiene'].includes(s.estado_llanta_emergencia),
        });
    }

    return lista;
});

const fallosElectricosTexto = computed(() => {
    const items = Array.isArray(sencillo.value.fallos_electricos) ? sencillo.value.fallos_electricos : [];
    const detalle = (sencillo.value.fallos_electricos_detalle || '').trim();
    const base = items.length > 0 ? items.join(', ') : 'Fallo reportado';
    return detalle ? `${base} — ${detalle}` : base;
});

const fallosMecanicosTexto = computed(() => {
    const items = Array.isArray(sencillo.value.fallos_mecanicos) ? sencillo.value.fallos_mecanicos : [];
    const detalle = (sencillo.value.fallos_mecanicos_detalle || '').trim();
    const base = items.length > 0 ? items.join(', ') : 'Fallo reportado';
    return detalle ? `${base} — ${detalle}` : base;
});

const fotos = computed(() => props.vehiculo.fotos_recepcion ?? []);
const observacionConductor = computed(() => (props.vehiculo.observaciones || '').trim());
</script>

<template>
    <div class="space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-4">
        <!-- Encabezado y badges de estado -->
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h4 class="text-xs font-bold uppercase tracking-wide text-gray-800">
                    🚚 Resumen de Entrega del Conductor
                </h4>
                <p v-if="vehiculo.conductor_nombre || vehiculo.entregado_alistamiento_en" class="text-[11px] text-gray-500">
                    <span v-if="vehiculo.conductor_nombre">{{ vehiculo.conductor_nombre }}</span>
                    <span v-if="vehiculo.conductor_nombre && vehiculo.entregado_alistamiento_en"> · </span>
                    <span v-if="vehiculo.entregado_alistamiento_en">{{ vehiculo.entregado_alistamiento_en }}</span>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                <span
                    v-if="vehiculo.tipo_checklist === 'completo'"
                    class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                >
                    ✓ Checklist Completo realizado por conductor
                </span>
                <span
                    v-if="vehiculo.alertas_compras_activas_count > 0"
                    class="inline-flex items-center rounded-full border border-red-200 bg-red-50 px-2.5 py-0.5 text-[11px] font-bold text-red-700"
                >
                    🛒 Alerta activa en Compras
                </span>
            </div>
        </div>

        <!-- Alerta destacada cuando el conductor realizó únicamente el Checklist Simplificado -->
        <div
            v-if="vehiculo.tipo_checklist === 'simplificado'"
            class="flex items-start gap-2 rounded-lg border-2 border-amber-400 bg-amber-50 px-3 py-2 text-xs font-bold text-amber-950 shadow-sm"
        >
            <span class="shrink-0 text-sm">⚠️</span>
            <span>
                Atención: El conductor realizó únicamente el Checklist Simplificado (No el Completo) — Verificar puntos técnicos faltantes en taller
            </span>
        </div>

        <!-- Lista ultra-compacta de 5 puntos -->
        <ul class="space-y-2 text-xs">
            <!-- 1. Documentación y Llaves -->
            <li class="flex flex-wrap items-center gap-1.5">
                <span class="font-bold text-gray-700">📄 Docs y Llaves:</span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-bold"
                    :class="doc.tiene_matricula ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-gray-300 bg-white text-gray-500'"
                >
                    {{ doc.tiene_matricula ? '✓ Matrícula' : '✕ Sin Matrícula' }}
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-bold"
                    :class="doc.tiene_rtv ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-gray-300 bg-white text-gray-500'"
                >
                    {{ doc.tiene_rtv ? '✓ RTV' : '✕ Sin RTV' }}
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-bold"
                    :class="doc.tiene_llaves ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-300 bg-red-50 text-red-700'"
                >
                    {{ doc.tiene_llaves ? `✓ Llaves (${doc.cantidad_llaves_recibidas || 1})` : '✕ Sin Llaves' }}
                </span>
                <span v-if="doc.observacion" class="text-[11px] italic text-gray-600">
                    ({{ doc.observacion }})
                </span>
            </li>

            <!-- 2. Accesorios / Herramientas -->
            <li class="flex flex-wrap items-center gap-1.5">
                <span class="font-bold text-gray-700">🧰 Accesorios:</span>
                <span
                    v-if="novedadesAccesorios.length === 0"
                    class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-bold text-emerald-800"
                >
                    ✓ Accesorios completos
                </span>
                <template v-else>
                    <span
                        v-for="(nov, idx) in novedadesAccesorios"
                        :key="idx"
                        class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-bold"
                        :class="nov.critico ? 'border-red-300 bg-red-50 text-red-800' : 'border-amber-300 bg-amber-50 text-amber-900'"
                    >
                        {{ nov.critico ? '✕' : '⚠' }} {{ nov.etiqueta }}<span v-if="nov.detalle" class="ml-1 font-normal">({{ nov.detalle }})</span>
                    </span>
                </template>
            </li>

            <!-- 3. Sistema Eléctrico -->
            <li class="flex flex-wrap items-center gap-1.5">
                <span class="font-bold text-gray-700">⚡ Eléctrico:</span>
                <span
                    v-if="sencillo.todo_electrico_ok !== false"
                    class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-bold text-emerald-800"
                >
                    ✓ Sin fallos eléctricos
                </span>
                <span
                    v-else
                    class="inline-flex items-center rounded-md border border-red-300 bg-red-50 px-2 py-0.5 text-[11px] font-bold text-red-800"
                >
                    ⚠ Fallo: {{ fallosElectricosTexto }}
                </span>
            </li>

            <!-- 4. Sistema Mecánico -->
            <li class="flex flex-wrap items-center gap-1.5">
                <span class="font-bold text-gray-700">🔧 Mecánico:</span>
                <span
                    v-if="sencillo.todo_mecanico_ok !== false"
                    class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-bold text-emerald-800"
                >
                    ✓ Sin novedades mecánicas
                </span>
                <span
                    v-else
                    class="inline-flex items-center rounded-md border border-red-300 bg-red-50 px-2 py-0.5 text-[11px] font-bold text-red-800"
                >
                    ⚠ Fallo: {{ fallosMecanicosTexto }}
                </span>
            </li>

            <!-- 5. Fotos y Observación breve -->
            <li class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold text-gray-700">📷 Evidencia:</span>
                    <span class="inline-flex items-center rounded-full border border-gray-300 bg-white px-2 py-0.5 text-[11px] font-bold text-gray-700">
                        {{ fotos.length }} foto(s) adjunta(s)
                    </span>
                    <span v-if="observacionConductor" class="text-[11px] text-gray-700">
                        <strong class="text-gray-800">Nota:</strong> {{ observacionConductor }}
                    </span>
                </div>
                <div v-if="fotos.length > 0" class="flex flex-wrap gap-1.5 pl-1">
                    <a
                        v-for="foto in fotos"
                        :key="foto.indice"
                        :href="foto.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="group overflow-hidden rounded-md border border-gray-300 bg-white shadow-sm transition hover:border-yellow-500"
                        title="Abrir foto de recepción"
                    >
                        <img :src="foto.url" alt="Foto recepción conductor" class="h-12 w-16 object-cover transition group-hover:scale-105" />
                    </a>
                </div>
            </li>
        </ul>
    </div>
</template>
