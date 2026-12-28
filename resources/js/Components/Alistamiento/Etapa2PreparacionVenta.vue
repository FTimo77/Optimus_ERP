<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    proveedoresLavanderia: {
        type: Array,
        default: () => [],
    },
    proveedoresPintura: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits(['ir-cierre', 'ir-etapa1']);

const metaBloques = [
    {
        tipo: 'lavanderia',
        titulo: '1. Lavandería (Opcional)',
        icono: '🧼',
        subtitulo: 'Lavado completo, detailing y limpieza general.',
        placeholderDetalle: 'Ej. Lavado completo de motor, chasis y tapicería...',
    },
    {
        tipo: 'pintura',
        titulo: '2. Pintura (Opcional)',
        icono: '🎨',
        subtitulo: 'Enderezada, pintura y retoques de carrocería.',
        placeholderDetalle: 'Ej. Guardachoque delantero y puerta derecha...',
    },
    {
        tipo: 'electronica',
        titulo: '3. Electrónica (Opcional)',
        icono: '⚡',
        subtitulo: 'Diagnóstico eléctrico / electrónico (arrastra fallos del Conductor).',
        placeholderDetalle: 'Ej. Diagnóstico con escáner, cambio de fusible / sensor...',
    },
    {
        tipo: 'mecanica',
        titulo: '4. Mecánica (Opcional)',
        icono: '🔧',
        subtitulo: 'Trabajos de mecánica general (arrastra novedades del Conductor).',
        placeholderDetalle: 'Ej. Revisión de frenos, rulimanes y bandas...',
    },
];

const construirEstadoInicial = (vehiculo) => {
    const mapa = {};
    for (const b of metaBloques) {
        const srv = vehiculo?.etapa2_servicios?.[b.tipo] || {};
        mapa[b.tipo] = {
            requiere: srv.estado === 'pendiente' || srv.estado === 'en_proceso' || srv.estado === 'saldado',
            descripcion_trabajo: srv.descripcion_trabajo || '',
        };
    }
    return mapa;
};

const etapa2Form = useForm({
    servicios: construirEstadoInicial(props.vehiculo),
});

watch(
    () => props.vehiculo,
    (nuevo) => {
        etapa2Form.servicios = construirEstadoInicial(nuevo);
        etapa2Form.clearErrors();
    },
    { deep: true },
);

const servicioActual = (tipo) => props.vehiculo?.etapa2_servicios?.[tipo] || {};

const serviciosSeleccionadosPendientesCount = computed(() =>
    metaBloques.filter((b) => {
        const srv = servicioActual(b.tipo);
        return srv.estado !== 'saldado' && Boolean(etapa2Form.servicios[b.tipo]?.requiere);
    }).length,
);

const resumenEtapa2 = computed(() => {
    let liquidados = 0;
    let solicitados = 0;

    for (const b of metaBloques) {
        const srv = servicioActual(b.tipo);
        if (srv.estado === 'saldado') {
            liquidados += 1;
        } else if (etapa2Form.servicios[b.tipo]?.requiere) {
            solicitados += 1;
        }
    }

    return { liquidados, solicitados };
});

const textoBotonGuardar = computed(() => {
    if (etapa2Form.processing) {
        return 'Guardando y enviando...';
    }
    if (serviciosSeleccionadosPendientesCount.value > 0) {
        return `Guardar Etapa 2 y Enviar a Servicios (${serviciosSeleccionadosPendientesCount.value})`;
    }
    return 'Guardar Etapa 2 (Sin servicios)';
});

const guardarEtapa2 = (avanzarEtapa3 = false) => {
    if (!props.vehiculo?.id_vehiculo || etapa2Form.processing) {
        return;
    }

    etapa2Form.post(route('alistamiento.etapa2.guardar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            if (avanzarEtapa3) {
                emit('ir-cierre');
            }
        },
    });
};

defineExpose({
    guardarYContinuar: () => guardarEtapa2(true),
    guardando: computed(() => etapa2Form.processing),
});

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;
</script>

<template>
    <div class="space-y-4">
        <!-- Barra resumen Etapa 2 -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-900 px-4 py-3 text-white">
            <div>
                <h4 class="text-sm font-extrabold text-yellow-400">
                    🧼 Etapa 2 — Solicitud de Servicios de Preparación (Placa {{ vehiculo.placa }})
                </h4>
                <p class="mt-0.5 text-[11px] text-gray-300">
                    Marca los servicios opcionales requeridos y añade observaciones. Al guardar, se enviarán directamente a la pestaña <strong>Servicios</strong> para asignar proveedor, verificar el Sistema Eléctrico y liquidar.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-full bg-amber-500/20 px-2.5 py-1 font-bold text-amber-300">
                    {{ resumenEtapa2.solicitados }} marcado(s)
                </span>
                <span
                    v-if="resumenEtapa2.liquidados > 0"
                    class="rounded-full bg-emerald-500/20 px-2.5 py-1 font-bold text-emerald-300"
                >
                    ✓ {{ resumenEtapa2.liquidados }} liquidado(s)
                </span>
            </div>
        </div>

        <!-- 4 Tarjetas de Servicios Opcionales -->
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div
                v-for="bloque in metaBloques"
                :key="bloque.tipo"
                class="flex flex-col justify-between rounded-xl border bg-white p-4 shadow-xs transition"
                :class="
                    servicioActual(bloque.tipo).estado === 'saldado'
                        ? 'border-emerald-300 bg-emerald-50/30'
                        : etapa2Form.servicios[bloque.tipo]?.requiere
                          ? 'border-indigo-400 bg-indigo-50/20 ring-1 ring-indigo-200'
                          : 'border-gray-200'
                "
            >
                <div class="space-y-3">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <h5 class="text-sm font-extrabold text-gray-900">
                                {{ bloque.icono }} {{ bloque.titulo }}
                            </h5>
                            <p class="mt-0.5 text-[11px] text-gray-500">
                                {{ bloque.subtitulo }}
                            </p>
                        </div>

                        <span
                            v-if="servicioActual(bloque.tipo).estado === 'saldado'"
                            class="inline-flex shrink-0 items-center rounded-full border border-emerald-300 bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                        >
                            ✓ Liquidado ({{ formatoMoneda(servicioActual(bloque.tipo).monto_final) }})
                        </span>
                        <label
                            v-else
                            class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-full border px-3 py-1 text-xs font-bold transition"
                            :class="
                                etapa2Form.servicios[bloque.tipo]?.requiere
                                    ? 'border-indigo-500 bg-indigo-600 text-white'
                                    : 'border-gray-300 bg-gray-50 text-gray-700 hover:bg-gray-100'
                            "
                        >
                            <input
                                v-model="etapa2Form.servicios[bloque.tipo].requiere"
                                type="checkbox"
                                class="h-3.5 w-3.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            />
                            <span>{{ etapa2Form.servicios[bloque.tipo]?.requiere ? 'Solicitado' : 'Solicitar' }}</span>
                        </label>
                    </div>

                    <!-- Alertas arrastradas del Conductor (Electrónica / Mecánica) -->
                    <div
                        v-if="(servicioActual(bloque.tipo).items_arrastrados_conductor || []).length > 0"
                        class="rounded-lg border border-red-200 bg-red-50/70 px-3 py-2 text-[11px] text-red-900"
                    >
                        <p class="font-bold">⚠️ Novedades reportadas por el Conductor:</p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-4">
                            <li v-for="(item, idx) in servicioActual(bloque.tipo).items_arrastrados_conductor" :key="idx">
                                {{ item }}
                            </li>
                        </ul>
                    </div>

                    <!-- Observación / detalle del servicio -->
                    <div v-if="servicioActual(bloque.tipo).estado === 'saldado'" class="rounded-lg border border-emerald-200 bg-white px-3 py-2 text-xs text-gray-700">
                        <p><strong>Proveedor:</strong> {{ servicioActual(bloque.tipo).proveedor_nombre || 'Registrado en Servicios' }}</p>
                        <p v-if="servicioActual(bloque.tipo).descripcion_trabajo" class="mt-0.5 text-[11px] text-gray-600">
                            {{ servicioActual(bloque.tipo).descripcion_trabajo }}
                        </p>
                        <p class="mt-1 text-[10px] font-semibold text-emerald-700">
                            Gestionado y liquidado en la pestaña Servicios.
                        </p>
                    </div>

                    <div v-else-if="etapa2Form.servicios[bloque.tipo]?.requiere">
                        <label class="block text-[11px] font-bold text-gray-700">
                            Detalle / observación del trabajo requerido (opcional)
                        </label>
                        <textarea
                            v-model="etapa2Form.servicios[bloque.tipo].descripcion_trabajo"
                            rows="2"
                            maxlength="2000"
                            :placeholder="bloque.placeholderDetalle"
                            class="mt-1 block w-full rounded-lg border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                        />
                    </div>

                    <p v-else class="text-[11px] italic text-gray-400">
                        Opcional — Activa el check si este vehículo requiere {{ bloque.titulo.toLowerCase() }}.
                    </p>
                </div>
            </div>
        </div>

        <!-- Barra de acciones inferiores -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50 px-4 py-3">
            <p class="text-xs text-gray-600">
                La carga de proveedor, factura y comprobante se realiza exclusivamente desde la pestaña <strong>🛠️ Servicios Externos / Pendientes</strong>.
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    :disabled="etapa2Form.processing"
                    @click="emit('ir-etapa1')"
                    class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-600 transition hover:bg-gray-100 disabled:opacity-50"
                >
                    ← Volver a Etapa 1
                </button>
                <button
                    type="button"
                    :disabled="etapa2Form.processing"
                    @click="guardarEtapa2(false)"
                    class="rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-xs font-bold text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {{ etapa2Form.processing ? 'Guardando...' : 'Solo guardar borrador' }}
                </button>
                <button
                    type="button"
                    :disabled="etapa2Form.processing"
                    @click="guardarEtapa2(true)"
                    class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {{ etapa2Form.processing ? 'Guardando...' : 'Guardar y continuar a Etapa 3 →' }}
                </button>
            </div>
        </div>
    </div>
</template>
