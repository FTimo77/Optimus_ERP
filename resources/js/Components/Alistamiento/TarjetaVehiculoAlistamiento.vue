<script setup>
import { computed } from 'vue';

const props = defineProps({
    auto: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['abrir-etapa']);

const esPendienteValidacion = computed(
    () => props.auto.estado_alistamiento === 'pendiente_validacion_documental',
);
const esListoParaRetirar = computed(
    () => props.auto.estado_alistamiento === 'listo_para_retirar',
);
const esPendienteRetiro = computed(
    () => props.auto.estado_alistamiento === 'pendiente_retiro',
);
const esSoloLectura = computed(
    () => esPendienteValidacion.value || esPendienteRetiro.value,
);
const etapasHabilitadas = computed(
    () => !esSoloLectura.value && !esListoParaRetirar.value,
);

const progreso = computed(() => {
    const p = props.auto.progreso_etapas;
    if (p && Array.isArray(p.etapas)) {
        return p;
    }

    return {
        porcentaje_global: 0,
        tiene_pendientes_compras_o_servicios: false,
        listo_para_etapa4: false,
        compras_total: 0,
        compras_saldadas: 0,
        compras_pendientes: 0,
        etapas: [
            { clave: 'etapa1', numero: 1, titulo: 'Inspección y Compras', estado: 'pendiente', items: [] },
            { clave: 'etapa2', numero: 2, titulo: 'Preparación Venta', estado: 'pendiente', items: [] },
            { clave: 'etapa3', numero: 3, titulo: 'Acabado y Combustible', estado: 'pendiente', items: [] },
            { clave: 'etapa4', numero: 4, titulo: 'Asignación de Patio', estado: 'pendiente', items: [] },
        ],
    };
});

const porcentaje = computed(() =>
    Math.min(100, Math.max(0, Number(progreso.value.porcentaje_global || 0))),
);

const claseBarraProgreso = computed(() => {
    if (progreso.value.listo_para_etapa4 || porcentaje.value >= 85) {
        return 'bg-emerald-500';
    }
    if (porcentaje.value >= 50) {
        return 'bg-blue-600';
    }
    return 'bg-amber-500';
});

const textoPorcentajeClase = computed(() => {
    if (progreso.value.listo_para_etapa4 || porcentaje.value >= 85) {
        return 'text-emerald-700';
    }
    if (porcentaje.value >= 50) {
        return 'text-blue-700';
    }
    return 'text-amber-700';
});

const badgePrioridad = computed(() => {
    if (props.auto.prioridad === 'alta') {
        return { texto: '🔴 Prioridad Alta', clase: 'border-red-300 bg-red-50 text-red-900' };
    }
    if (props.auto.prioridad === 'baja') {
        return { texto: '🔵 Prioridad Baja', clase: 'border-sky-300 bg-sky-50 text-sky-900' };
    }
    return { texto: '🟡 Prioridad Media', clase: 'border-amber-300 bg-amber-50 text-amber-900' };
});

const badgeEstadoPrincipal = computed(() => {
    if (esPendienteValidacion.value) {
        return { texto: '🔒 Pend. validación documental', clase: 'border-amber-300 bg-amber-50 text-amber-900' };
    }
    if (esPendienteRetiro.value) {
        return { texto: '⏳ En retiro con Conductor', clase: 'border-sky-300 bg-sky-100 text-sky-900' };
    }
    if (esListoParaRetirar.value) {
        return { texto: '🚚 Listo para asignar Conductor', clase: 'border-violet-300 bg-violet-100 text-violet-900' };
    }
    if (progreso.value.listo_para_etapa4) {
        return { texto: '✅ Listo para Asignar Patio', clase: 'border-emerald-300 bg-emerald-100 text-emerald-900' };
    }
    if (props.auto.estado_alistamiento === 'en_proceso') {
        return { texto: '🔧 En preparación', clase: 'border-blue-300 bg-blue-100 text-blue-900' };
    }
    return { texto: '⏳ Pendiente de iniciar', clase: 'border-amber-300 bg-amber-100 text-amber-900' };
});

const claseTarjetaEtapa = (estado) => {
    if (!etapasHabilitadas.value) {
        return 'border-gray-200 bg-gray-50/80 opacity-75 cursor-not-allowed';
    }
    if (estado === 'completado') {
        return 'border-emerald-300 bg-emerald-50/40 hover:border-emerald-500 hover:bg-emerald-50/70 hover:shadow-sm cursor-pointer';
    }
    if (estado === 'en_progreso') {
        return 'border-amber-300 bg-amber-50/40 hover:border-amber-500 hover:bg-amber-50/70 hover:shadow-sm cursor-pointer';
    }
    return 'border-gray-200 bg-white hover:border-gray-400 hover:bg-gray-50 hover:shadow-sm cursor-pointer';
};

const iconoEtapa = (estado) => {
    if (!etapasHabilitadas.value) {
        return { simbolo: '🔒', clase: 'bg-gray-200 text-gray-500' };
    }
    if (estado === 'completado') {
        return { simbolo: '✓', clase: 'bg-emerald-600 text-white' };
    }
    if (estado === 'en_progreso') {
        return { simbolo: '⏳', clase: 'bg-amber-500 text-white' };
    }
    return { simbolo: '○', clase: 'bg-gray-200 text-gray-600' };
};

const estiloItemChecklist = (estadoItem) => {
    if (estadoItem === 'ok') {
        return { icono: '✓', clase: 'text-emerald-800 bg-emerald-50/90 border-emerald-200' };
    }
    if (estadoItem === 'alerta') {
        return { icono: '⚠', clase: 'text-red-800 bg-red-50 border-red-200 font-bold' };
    }
    if (estadoItem === 'pendiente') {
        return { icono: '⏳', clase: 'text-amber-900 bg-amber-50/90 border-amber-200' };
    }
    return { icono: '—', clase: 'text-gray-500 bg-gray-100/70 border-gray-200' };
};

const clicTarjetaCabecera = () => {
    if (esSoloLectura.value) return;
    emit('abrir-etapa', props.auto, progreso.value.listo_para_etapa4 ? 'etapa4' : 'etapa1');
};

const clicEtapa = (claveEtapa) => {
    if (!etapasHabilitadas.value) {
        if (esListoParaRetirar.value) {
            emit('abrir-etapa', props.auto, 'etapa1');
        }
        return;
    }
    emit('abrir-etapa', props.auto, claveEtapa);
};
</script>

<template>
    <article
        class="overflow-hidden rounded-2xl border bg-white shadow-sm transition-all duration-200"
        :class="[
            !esSoloLectura ? 'cursor-pointer hover:border-blue-400 hover:shadow-md' : '',
            auto.prioridad === 'alta' && !esPendienteValidacion
                ? 'border-l-4 border-gray-200 border-l-red-500'
                : progreso.listo_para_etapa4
                  ? 'border-emerald-300'
                  : 'border-gray-200',
        ]"
        @click="clicTarjetaCabecera"
    >
        <!-- 1. CABECERA DE IDENTIFICACIÓN -->
        <div class="flex flex-col gap-4 border-b border-gray-100 p-4 lg:flex-row lg:items-center lg:justify-between">
            <div class="flex flex-col gap-3.5 sm:flex-row sm:items-center">
                <!-- Miniatura de foto -->
                <div class="relative shrink-0">
                    <img
                        v-if="auto.imagen_url"
                        :src="auto.imagen_url"
                        :alt="auto.placa"
                        class="h-18 w-26 rounded-xl border border-gray-200 object-cover shadow-2xs"
                    />
                    <div
                        v-else
                        class="flex h-18 w-26 items-center justify-center rounded-xl border border-gray-200 bg-gray-100 text-2xl text-gray-400"
                    >
                        🚗
                    </div>
                </div>

                <!-- Placa estilo matrícula ecuatoriana + Datos del vehículo -->
                <div class="min-w-0 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <!-- Placa estilo Ecuador -->
                        <div class="inline-flex flex-col overflow-hidden rounded-md border-2 border-gray-900 bg-white shadow-2xs">
                            <span class="bg-blue-900 px-2 py-[1px] text-center text-[7px] font-black tracking-[0.2em] text-yellow-300 uppercase">
                                ECUADOR
                            </span>
                            <span class="px-2.5 py-0.5 text-center font-mono text-sm font-black tracking-widest text-gray-950">
                                {{ auto.placa }}
                            </span>
                        </div>

                        <!-- Badge de categoría -->
                        <span
                            v-if="auto.categoria_ingreso === 'particular'"
                            class="inline-flex items-center rounded-full border border-sky-300 bg-sky-50 px-2.5 py-0.5 text-[11px] font-bold text-sky-900"
                        >
                            {{ auto.ya_en_concesionario ? '🏠 Particular · En concesionario' : '🚗 Particular' }}
                        </span>
                        <span
                            v-else-if="auto.categoria_ingreso === 'nuevos'"
                            class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-900"
                        >
                            ✨ Nuevo
                        </span>
                        <span
                            v-else
                            class="inline-flex items-center rounded-full border border-slate-300 bg-slate-100 px-2.5 py-0.5 text-[11px] font-bold text-slate-800"
                        >
                            🏢 Empresa
                        </span>

                        <!-- Prioridad -->
                        <span
                            class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-bold"
                            :class="badgePrioridad.clase"
                        >
                            {{ badgePrioridad.texto }}
                        </span>

                        <!-- Tiempo en alistamiento -->
                        <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-gray-600">
                            ⏱ {{ auto.tiempo_en_alistamiento }}
                        </span>
                    </div>

                    <div>
                        <h3 class="text-base font-extrabold text-gray-900">
                            {{ auto.marca }} {{ auto.modelo }}
                            <span v-if="auto.anio" class="font-bold text-gray-600">({{ auto.anio }})</span>
                        </h3>
                        <div class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500">
                            <span>{{ auto.tipo_vehiculo }} · {{ auto.color }}</span>
                            <span v-if="auto.conductor_nombre" class="font-semibold text-gray-700">
                                🚚 {{ esPendienteRetiro ? 'Conductor:' : 'Entregó:' }} {{ auto.conductor_nombre }}
                            </span>
                            <span v-else-if="auto.lugar_retiro && (esListoParaRetirar || esPendienteValidacion || esPendienteRetiro)" class="font-semibold text-violet-900">
                                📍 {{ auto.lugar_retiro }}
                            </span>
                            <span v-if="auto.proveedor_nombre">Prov.: {{ auto.proveedor_nombre }}</span>
                            <span v-if="(auto.fotos_recepcion?.length || 0) > 0" class="font-semibold text-gray-700">
                                📷 {{ auto.fotos_recepcion.length }} foto(s)
                            </span>
                            <span
                                v-if="auto.tipo_checklist === 'simplificado'"
                                class="rounded-full border border-amber-400 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-950"
                            >
                                ⚠️ Checklist Simplificado
                            </span>
                        </div>
                        <div
                            v-if="auto.recomendacion_patio?.patio_recomendado_id"
                            class="mt-1.5 inline-flex flex-wrap items-center gap-x-2 gap-y-0.5 rounded-lg border border-emerald-200 bg-emerald-50/80 px-2.5 py-1 text-[11px] text-emerald-950"
                        >
                            <span class="font-extrabold">
                                ★ Patio sugerido: {{ auto.recomendacion_patio.patio_recomendado_nombre }}
                            </span>
                            <span
                                v-if="auto.recomendacion_patio.modelo_base_detectado"
                                class="rounded border border-emerald-200 bg-white/90 px-1.5 py-0.2 font-mono text-[10px] font-bold text-emerald-800"
                            >
                                {{ auto.recomendacion_patio.modelo_base_detectado }}
                            </span>
                            <span class="text-emerald-900/80">
                                {{ auto.recomendacion_patio.motivo }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Estado actual + Botón de acción -->
            <div class="flex flex-wrap items-center justify-between gap-2.5 lg:flex-col lg:items-end">
                <span
                    class="inline-flex items-center rounded-full border px-3 py-1 text-xs font-extrabold"
                    :class="badgeEstadoPrincipal.clase"
                >
                    {{ badgeEstadoPrincipal.texto }}
                </span>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="esPendienteValidacion"
                        class="inline-flex items-center rounded-lg border border-gray-200 bg-gray-100 px-3 py-1.5 text-xs font-semibold text-gray-500"
                    >
                        Esperando Validación Documental
                    </span>
                    <span
                        v-else-if="esPendienteRetiro"
                        class="inline-flex items-center rounded-lg border border-sky-200 bg-sky-50 px-3 py-1.5 text-xs font-semibold text-sky-800"
                    >
                        🚚 En camino con Conductor
                    </span>
                    <button
                        v-else
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg px-4 py-2 text-xs font-extrabold shadow-xs transition"
                        :class="
                            esListoParaRetirar
                                ? 'bg-violet-700 text-white hover:bg-violet-800'
                                : progreso.listo_para_etapa4
                                  ? 'bg-emerald-600 text-white hover:bg-emerald-700'
                                  : 'bg-gray-900 text-yellow-400 hover:bg-gray-800'
                        "
                        @click.stop="clicTarjetaCabecera"
                    >
                        {{
                            esListoParaRetirar
                                ? '🚚 Asignar Conductor'
                                : progreso.listo_para_etapa4
                                  ? '✅ Ir a Etapa 4 · Asignar Patio'
                                  : '🔧 Gestionar Alistamiento'
                        }}
                    </button>
                </div>
            </div>
        </div>

        <!-- 2. BARRA DE PROGRESO GLOBAL ANIMADA -->
        <div class="bg-gray-50/70 px-4 py-3">
            <div class="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-extrabold uppercase tracking-wide text-gray-600">
                        Avance Global de Alistamiento
                    </span>
                    <span
                        v-if="progreso.compras_pendientes > 0"
                        class="inline-flex items-center rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700"
                    >
                        🛒 {{ progreso.compras_pendientes }} req. pendiente(s) en Compras
                    </span>
                </div>
                <span class="text-sm font-black" :class="textoPorcentajeClase">
                    {{ porcentaje }}% completado
                </span>
            </div>
            <div class="h-3 w-full overflow-hidden rounded-full bg-gray-200/90 shadow-inner">
                <div
                    class="h-full rounded-full transition-all duration-500 ease-out"
                    :class="claseBarraProgreso"
                    :style="{ width: `${porcentaje}%` }"
                />
            </div>
        </div>

        <!-- 3. STEPPER VISUAL INTERACTIVO DE LAS 4 ETAPAS -->
        <div class="p-4 pt-3">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <button
                    v-for="etapa in progreso.etapas"
                    :key="etapa.clave"
                    type="button"
                    :disabled="esSoloLectura"
                    class="group flex flex-col justify-between rounded-xl border p-3 text-left transition-all duration-200"
                    :class="claseTarjetaEtapa(etapa.estado)"
                    :title="
                        etapasHabilitadas
                            ? `Abrir directamente Etapa ${etapa.numero}: ${etapa.titulo}`
                            : esListoParaRetirar
                              ? 'Primero asigna un Conductor para el retiro'
                              : 'Disponible cuando el vehículo llegue a instalaciones'
                    "
                    @click.stop="clicEtapa(etapa.clave)"
                >
                    <div class="w-full space-y-2.5">
                        <!-- Encabezado de etapa -->
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span
                                    class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-black"
                                    :class="iconoEtapa(etapa.estado).clase"
                                >
                                    {{ iconoEtapa(etapa.estado).simbolo }}
                                </span>
                                <div class="min-w-0">
                                    <span class="block text-[10px] font-extrabold uppercase tracking-wider text-gray-400">
                                        Etapa {{ etapa.numero }}
                                    </span>
                                    <h4 class="truncate text-xs font-extrabold text-gray-900 group-hover:text-black">
                                        {{ etapa.titulo }}
                                    </h4>
                                </div>
                            </div>
                            <span
                                v-if="etapasHabilitadas"
                                class="text-xs font-bold text-gray-400 transition group-hover:translate-x-0.5 group-hover:text-gray-900"
                            >
                                →
                            </span>
                        </div>

                        <!-- Checklist visual compacto de ítems cumplidos vs pendientes -->
                        <ul class="space-y-1">
                            <li
                                v-for="(item, idx) in etapa.items"
                                :key="idx"
                                class="flex items-start gap-1.5 rounded-md border px-2 py-1 text-[11px] leading-tight font-medium"
                                :class="estiloItemChecklist(item.estado).clase"
                            >
                                <span class="shrink-0 font-bold">{{ estiloItemChecklist(item.estado).icono }}</span>
                                <span class="break-words">{{ item.texto }}</span>
                            </li>
                        </ul>
                    </div>
                </button>
            </div>
        </div>
    </article>
</template>
