<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    patios: {
        type: Array,
        default: () => [],
    },
    form: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['ir-etapa']);

const recomendacion = computed(() => {
    const r = props.vehiculo?.recomendacion_patio;
    return r && r.patio_recomendado_id ? r : null;
});

const rankingPatios = computed(() => recomendacion.value?.ranking_patios || []);
const mostrarDesglose = ref(false);

const recomendacionAplicada = computed(
    () => recomendacion.value !== null && Number(props.form.id_patio) === Number(recomendacion.value.patio_recomendado_id),
);

const aplicarRecomendacion = () => {
    if (recomendacion.value) {
        props.form.id_patio = recomendacion.value.patio_recomendado_id;
    }
};

const etiquetaCriterio = (criterio) =>
    ({
        menor_coincidencia_modelo: 'Menor cantidad del mismo modelo en el patio',
        desempate_inventario_total: 'Empate en modelo → menor inventario total disponible',
        desempate_nombre: 'Empate total → orden alfabético',
    })[criterio] || criterio;

const etiquetaPatioSelect = (patio) => {
    const fila = rankingPatios.value.find((p) => Number(p.id_patio) === Number(patio.id_patio));
    if (!fila) return patio.nombre;
    const modelo = recomendacion.value?.modelo_base_detectado || 'mismo modelo';
    const estrella = Number(recomendacion.value?.patio_recomendado_id) === Number(patio.id_patio) ? '★ ' : '';
    return `${estrella}${patio.nombre} — ${fila.coincidencias_modelo} ${modelo} | ${fila.total_disponibles} disp.`;
};

const resumenEtapa2 = computed(() => {
    const servicios = Object.values(props.vehiculo?.etapa2_servicios || {});
    let pendientes = 0;
    let saldados = 0;
    for (const s of servicios) {
        if (s?.estado === 'saldado') saldados += 1;
        else if (s?.estado === 'pendiente' || s?.estado === 'en_proceso') pendientes += 1;
    }
    return { pendientes, saldados };
});

const resumenEtapa3 = computed(() => {
    const servicios = Object.values(props.vehiculo?.etapa3_servicios || {});
    let pendientes = 0;
    let saldados = 0;
    for (const s of servicios) {
        if (s?.estado === 'saldado') saldados += 1;
        else if (s?.estado === 'pendiente' || s?.estado === 'en_proceso') pendientes += 1;
    }
    const nivel = props.vehiculo?.nivel_combustible || null;
    const combustibleBajo = ['reserva', '1/4', 'menos_1/2'].includes(nivel);
    return { pendientes, saldados, nivel, combustibleBajo };
});

const etiquetaCombustible = computed(() => {
    const mapa = {
        reserva: 'Reserva',
        '1/4': '1/4 de tanque',
        'menos_1/2': '< 1/2 tanque',
        '1/2': '1/2 tanque',
        '3/4': '3/4 de tanque',
        lleno: 'Tanque lleno',
    };
    return mapa[resumenEtapa3.value.nivel] || 'Sin registrar';
});

const esCamioneta = computed(() => {
    const texto = `${props.vehiculo?.clase || ''} ${props.vehiculo?.tipo_vehiculo || ''}`
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');
    return texto.includes('camioneta') || texto.includes('pickup') || texto.includes('pick up');
});
</script>

<template>
    <div class="space-y-4">
        <!-- Cabecera uniforme Etapa 4 -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-900 px-4 py-3 text-white">
            <div>
                <h4 class="text-sm font-extrabold text-yellow-400">
                    ✅ Etapa 4 — Asignación de Patio (Placa {{ vehiculo.placa }})
                </h4>
                <p class="mt-0.5 text-[11px] text-gray-300">
                    Define el patio físico definitivo donde quedará exhibido el vehículo y finaliza el alistamiento para pasarlo a estado <strong>Disponible</strong> en Inventario.
                </p>
            </div>
        </div>

        <!-- Resumen Rápido de Estados Previos (Informativo, no bloqueante) -->
        <div class="rounded-xl border border-gray-200 bg-gray-50/80 p-3.5">
            <p class="mb-2 text-[11px] font-extrabold uppercase tracking-wide text-gray-600">
                Resumen informativo de etapas previas
            </p>
            <div class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-3">
                <button
                    type="button"
                    class="flex flex-col items-start rounded-lg border bg-white px-3 py-2 text-left transition hover:bg-gray-50"
                    :class="vehiculo.alertas_compras_activas_count > 0 ? 'border-amber-300' : 'border-gray-200'"
                    @click="emit('ir-etapa', 'etapa1')"
                >
                    <span class="text-[10px] font-bold uppercase text-gray-400">Etapa 1 · Inspección y Compras</span>
                    <span v-if="vehiculo.alertas_compras_activas_count > 0" class="mt-0.5 font-bold text-amber-800">
                        ⚠️ {{ vehiculo.alertas_compras_activas_count }} requerimiento(s) en Compras
                    </span>
                    <span v-else-if="vehiculo.etapa1_guardada_en" class="mt-0.5 font-bold text-emerald-700">
                        ✓ Inspección registrada
                    </span>
                    <span v-else class="mt-0.5 font-semibold text-gray-500">
                        Sin requerimientos pendientes
                    </span>
                </button>

                <button
                    type="button"
                    class="flex flex-col items-start rounded-lg border bg-white px-3 py-2 text-left transition hover:bg-gray-50"
                    :class="resumenEtapa2.pendientes > 0 ? 'border-amber-300' : 'border-gray-200'"
                    @click="emit('ir-etapa', 'etapa2')"
                >
                    <span class="text-[10px] font-bold uppercase text-gray-400">Etapa 2 · Preparación Venta</span>
                    <span v-if="resumenEtapa2.pendientes > 0" class="mt-0.5 font-bold text-amber-800">
                        ⏳ {{ resumenEtapa2.pendientes }} servicio(s) sin saldar
                    </span>
                    <span v-else class="mt-0.5 font-bold text-emerald-700">
                        ✓ Al día ({{ resumenEtapa2.saldados }} saldado(s))
                    </span>
                </button>

                <button
                    type="button"
                    class="flex flex-col items-start rounded-lg border bg-white px-3 py-2 text-left transition hover:bg-gray-50"
                    :class="resumenEtapa3.pendientes > 0 || resumenEtapa3.combustibleBajo ? 'border-amber-300' : 'border-gray-200'"
                    @click="emit('ir-etapa', 'etapa3')"
                >
                    <span class="text-[10px] font-bold uppercase text-gray-400">Etapa 3 · Acabado y Combustible</span>
                    <span v-if="resumenEtapa3.pendientes > 0" class="mt-0.5 font-bold text-amber-800">
                        ⏳ {{ resumenEtapa3.pendientes }} acabado(s) pendiente(s)
                    </span>
                    <span v-else-if="resumenEtapa3.combustibleBajo" class="mt-0.5 font-bold text-amber-800">
                        ⛽ Combustible bajo ({{ etiquetaCombustible }})
                    </span>
                    <span v-else class="mt-0.5 font-bold text-emerald-700">
                        ✓ Al día · ⛽ {{ etiquetaCombustible }}
                    </span>
                </button>
            </div>
        </div>

        <!-- Tarjeta Exclusiva de Asignación de Patio Destino y Kilometraje Actual -->
        <div class="space-y-4 rounded-xl border border-amber-300 bg-amber-50/50 p-4">
            <!-- Recomendación inteligente de patio (no bloqueante) -->
            <div
                v-if="recomendacion"
                class="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-950"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-sm font-extrabold">
                            ★ Patio Recomendado: {{ recomendacion.patio_recomendado_nombre }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-emerald-900/90">
                            Modelo base detectado:
                            <strong class="font-mono">{{ recomendacion.modelo_base_detectado || 'N/D' }}</strong>
                            · {{ recomendacion.motivo }}
                        </p>
                        <p class="text-[10px] text-emerald-800/80">
                            Criterio: {{ etiquetaCriterio(recomendacion.criterio_aplicado) }}. Es solo una sugerencia: puedes elegir otro patio.
                        </p>
                    </div>
                    <button
                        type="button"
                        :disabled="recomendacionAplicada"
                        class="shrink-0 rounded-lg bg-emerald-700 px-3 py-1.5 text-[11px] font-extrabold text-white shadow-xs transition hover:bg-emerald-800 disabled:cursor-default disabled:bg-emerald-300"
                        @click="aplicarRecomendacion"
                    >
                        {{ recomendacionAplicada ? '✓ Aplicada' : 'Aplicar recomendación' }}
                    </button>
                </div>

                <button
                    v-if="rankingPatios.length > 0"
                    type="button"
                    class="mt-2 text-[11px] font-bold text-emerald-800 underline"
                    @click="mostrarDesglose = !mostrarDesglose"
                >
                    {{ mostrarDesglose ? 'Ocultar desglose por patio' : 'Ver desglose por patio' }}
                </button>
                <div v-if="mostrarDesglose" class="mt-2 overflow-x-auto rounded-md border border-emerald-200 bg-white">
                    <table class="min-w-full text-[11px]">
                        <thead class="bg-emerald-100/60 font-extrabold uppercase text-emerald-900">
                            <tr>
                                <th class="px-2.5 py-1.5 text-left">Patio</th>
                                <th class="px-2.5 py-1.5 text-right">{{ recomendacion.modelo_base_detectado || 'Modelo' }}</th>
                                <th class="px-2.5 py-1.5 text-right">Total disp.</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-emerald-100">
                            <tr
                                v-for="fila in rankingPatios"
                                :key="fila.id_patio"
                                :class="fila.id_patio === recomendacion.patio_recomendado_id ? 'bg-emerald-50 font-bold' : ''"
                            >
                                <td class="px-2.5 py-1.5">
                                    <span v-if="fila.id_patio === recomendacion.patio_recomendado_id">★ </span>{{ fila.nombre }}
                                </td>
                                <td class="px-2.5 py-1.5 text-right font-mono">{{ fila.coincidencias_modelo }}</td>
                                <td class="px-2.5 py-1.5 text-right font-mono">{{ fila.total_disponibles }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="alistamiento-patio-destino" class="mb-1 block text-xs font-bold uppercase tracking-wide text-amber-950">
                        🏢 Patio Destino en Inventario *
                    </label>
                    <p class="mb-2 text-[11px] text-amber-900/80">
                        Selecciona el patio físico definitivo donde quedará <strong>Disponible</strong> para la venta.
                    </p>
                    <select
                        id="alistamiento-patio-destino"
                        v-model="form.id_patio"
                        required
                        class="w-full rounded-lg border-gray-300 bg-white text-sm font-semibold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    >
                        <option value="" disabled>Seleccione un patio destino...</option>
                        <option
                            v-for="patio in patios"
                            :key="patio.id_patio"
                            :value="patio.id_patio"
                        >
                            {{ etiquetaPatioSelect(patio) }}
                        </option>
                    </select>
                    <p v-if="form.errors.id_patio" class="mt-1.5 text-xs font-bold text-red-600">
                        ⚠️ {{ form.errors.id_patio }}
                    </p>
                </div>

                <div>
                    <label for="alistamiento-kilometraje-actual" class="mb-1 block text-xs font-bold uppercase tracking-wide text-amber-950">
                        🛣️ Kilometraje actual (km) *
                    </label>
                    <p class="mb-2 text-[11px] text-amber-900/80">
                        Lectura actual del odómetro al cierre de alistamiento
                        <span v-if="vehiculo.kilometraje !== null && vehiculo.kilometraje !== undefined">
                            (previo: <strong>{{ Number(vehiculo.kilometraje).toLocaleString('es-EC') }} km</strong>).
                        </span>
                        <span v-else>.</span>
                    </p>
                    <input
                        id="alistamiento-kilometraje-actual"
                        v-model.number="form.kilometraje"
                        type="number"
                        :min="Math.max(0, Number(vehiculo.kilometraje ?? 0))"
                        step="1"
                        required
                        placeholder="Ej: 45200"
                        class="w-full rounded-lg border-gray-300 bg-white font-mono text-sm font-semibold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    />
                    <p
                        v-if="form.kilometraje !== '' && form.kilometraje !== null && Number(form.kilometraje) < Number(vehiculo.kilometraje ?? 0)"
                        class="mt-1.5 text-xs font-bold text-red-600"
                    >
                        ⚠️ El kilometraje actual no puede ser menor al registrado previamente ({{ Number(vehiculo.kilometraje ?? 0).toLocaleString('es-EC') }} km).
                    </p>
                    <p v-if="form.errors.kilometraje" class="mt-1.5 text-xs font-bold text-red-600">
                        ⚠️ {{ form.errors.kilometraje }}
                    </p>
                </div>
            </div>

            <!-- Selector compacto: Pulir vs Solo pasar máquina (conectado a Alistamiento Externo) -->
            <div class="rounded-xl border border-indigo-200 bg-white p-3.5 shadow-2xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="text-xs font-extrabold uppercase tracking-wide text-indigo-950">
                            ✨ Acabado en Alistamiento Externo (Pulido)
                        </p>
                        <p class="mt-0.5 text-[11px] text-gray-600">
                            Confirma si esta unidad requiere pulido completo o únicamente pasar máquina para calcular su carga diaria en Alistamiento Externo.
                        </p>
                    </div>
                    <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-[10px] font-bold text-gray-700">
                        {{ esCamioneta ? '🚚 Clase detectada: Camioneta' : '🚗 Clase detectada: Vehículo estándar' }}
                    </span>
                </div>

                <div class="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <button
                        type="button"
                        class="flex items-center justify-between rounded-xl border p-3 text-left transition"
                        :class="
                            form.tipo_pulido_externo !== 'pasar_maquina'
                                ? 'border-gray-900 bg-gray-900 text-white ring-2 ring-yellow-400/70'
                                : 'border-gray-200 bg-gray-50 text-gray-800 hover:bg-white'
                        "
                        @click="form.tipo_pulido_externo = 'pulir'"
                    >
                        <div>
                            <span
                                class="block text-xs font-extrabold"
                                :class="form.tipo_pulido_externo !== 'pasar_maquina' ? 'text-yellow-400' : 'text-gray-900'"
                            >
                                ✨ Pulir (Pulido completo)
                            </span>
                            <span
                                class="mt-0.5 block text-[11px]"
                                :class="form.tipo_pulido_externo !== 'pasar_maquina' ? 'text-gray-200' : 'text-gray-600'"
                            >
                                3h vehículo / 4h camioneta
                            </span>
                        </div>
                        <span
                            class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-extrabold"
                            :class="
                                form.tipo_pulido_externo !== 'pasar_maquina'
                                    ? 'bg-yellow-400 text-gray-950'
                                    : 'bg-indigo-100 text-indigo-900'
                            "
                        >
                            {{ esCamioneta ? '240 min (4h)' : '180 min (3h)' }}
                        </span>
                    </button>

                    <button
                        type="button"
                        class="flex items-center justify-between rounded-xl border p-3 text-left transition"
                        :class="
                            form.tipo_pulido_externo === 'pasar_maquina'
                                ? 'border-gray-900 bg-gray-900 text-white ring-2 ring-yellow-400/70'
                                : 'border-gray-200 bg-gray-50 text-gray-800 hover:bg-white'
                        "
                        @click="form.tipo_pulido_externo = 'pasar_maquina'"
                    >
                        <div>
                            <span
                                class="block text-xs font-extrabold"
                                :class="form.tipo_pulido_externo === 'pasar_maquina' ? 'text-yellow-400' : 'text-gray-900'"
                            >
                                ⚡ Solo pasar máquina
                            </span>
                            <span
                                class="mt-0.5 block text-[11px]"
                                :class="form.tipo_pulido_externo === 'pasar_maquina' ? 'text-gray-200' : 'text-gray-600'"
                            >
                                Pulido sencillo rápido
                            </span>
                        </div>
                        <span
                            class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-extrabold"
                            :class="
                                form.tipo_pulido_externo === 'pasar_maquina'
                                    ? 'bg-yellow-400 text-gray-950'
                                    : 'bg-emerald-100 text-emerald-900'
                            "
                        >
                            30 min
                        </span>
                    </button>
                </div>
            </div>

            <div>
                <label for="alistamiento-observacion-patio" class="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-700">
                    Nota de ubicación / cierre (Opcional)
                </label>
                <textarea
                    id="alistamiento-observacion-patio"
                    v-model="form.observaciones"
                    rows="2"
                    maxlength="500"
                    placeholder="Ej. Ubicado en fila principal de exhibición, listo para entrega..."
                    class="w-full rounded-lg border-gray-300 bg-white text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
                <p v-if="form.errors.observaciones" class="mt-1 text-xs font-bold text-red-600">
                    ⚠️ {{ form.errors.observaciones }}
                </p>
            </div>
        </div>
    </div>
</template>
