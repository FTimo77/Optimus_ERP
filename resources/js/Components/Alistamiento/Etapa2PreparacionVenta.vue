<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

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

const emit = defineEmits(['ir-cierre']);

const metaBloques = [
    {
        tipo: 'lavanderia',
        titulo: '1. Lavandería',
        icono: '🧼',
        subtitulo: 'Lavado completo, pulido, detallado y limpieza interior.',
        placeholderDetalle: 'Ej. Lavado completo, pulido, lavado de tapicería...',
    },
    {
        tipo: 'pintura',
        titulo: '2. Pintura (Opcional)',
        icono: '🎨',
        subtitulo: 'Enderezada y pintura (preparado para cálculo automático por piezas).',
        placeholderDetalle: 'Ej. Guardachoque delantero y puerta derecha...',
    },
    {
        tipo: 'electronica',
        titulo: '3. Electrónica (Opcional)',
        icono: '⚡',
        subtitulo: 'Arrastra automáticamente fallos del Sistema Eléctrico del Conductor.',
        placeholderDetalle: 'Ej. Diagnóstico con escáner, cambio de fusible / sensor...',
    },
    {
        tipo: 'mecanica',
        titulo: '4. Mecánica (Opcional)',
        icono: '🔧',
        subtitulo: 'Arrastra automáticamente novedades del Sistema Mecánico del Conductor.',
        placeholderDetalle: 'Ej. Cambio de pastillas, revisión de rulimanes y bandas...',
    },
];

const crearBorrador = (srv) => ({
    estado: srv?.estado || 'pendiente',
    proveedor_lavanderia_id: srv?.proveedor_lavanderia_id ?? '',
    proveedor_pintura_id: srv?.proveedor_pintura_id ?? '',
    proveedor_nombre: srv?.proveedor_nombre ?? '',
    cantidad_piezas: srv?.cantidad_piezas ?? '',
    descripcion_trabajo: srv?.descripcion_trabajo ?? '',
});

const borradores = reactive({
    lavanderia: crearBorrador(props.vehiculo?.etapa2_servicios?.lavanderia),
    pintura: crearBorrador(props.vehiculo?.etapa2_servicios?.pintura),
    electronica: crearBorrador(props.vehiculo?.etapa2_servicios?.electronica),
    mecanica: crearBorrador(props.vehiculo?.etapa2_servicios?.mecanica),
});

watch(
    () => props.vehiculo,
    (nuevo) => {
        for (const b of metaBloques) {
            Object.assign(borradores[b.tipo], crearBorrador(nuevo?.etapa2_servicios?.[b.tipo]));
        }
    },
    { deep: true },
);

const servicioActual = (tipo) => props.vehiculo?.etapa2_servicios?.[tipo] || {};

const proveedorLavanderiaSeleccionado = computed(() =>
    props.proveedoresLavanderia.find(
        (p) => Number(p.id) === Number(borradores.lavanderia.proveedor_lavanderia_id),
    ) || null,
);

const proveedorPinturaSeleccionado = computed(() =>
    props.proveedoresPintura.find(
        (p) => Number(p.id) === Number(borradores.pintura.proveedor_pintura_id),
    ) || null,
);

const estimadoPintura = computed(() => {
    const tarifa = Number(proveedorPinturaSeleccionado.value?.tarifa_por_pieza || 0);
    const piezas = Number(borradores.pintura.cantidad_piezas || 0);
    if (tarifa > 0 && piezas > 0) {
        return Number((tarifa * piezas).toFixed(2));
    }
    return null;
});

const resumenEtapa2 = computed(() => {
    let saldados = 0;
    let pendientes = 0;
    let totalInvertido = 0;

    for (const b of metaBloques) {
        const srv = servicioActual(b.tipo);
        if (srv.estado === 'saldado') {
            saldados += 1;
            totalInvertido += Number(srv.monto_final || 0);
        } else if (srv.estado === 'pendiente' || srv.estado === 'en_proceso') {
            pendientes += 1;
        }
    }

    return {
        saldados,
        pendientes,
        totalInvertido: Number(totalInvertido.toFixed(2)),
    };
});

const guardandoTipo = ref(null);

const guardarConfiguracion = (tipo, estadoForzado = null) => {
    if (!props.vehiculo?.id_vehiculo || guardandoTipo.value) {
        return;
    }

    const b = borradores[tipo];
    const estadoEnviar = estadoForzado ?? (b.estado === 'no_aplica' ? 'pendiente' : b.estado);
    guardandoTipo.value = tipo;

    router.post(
        route('alistamiento.etapa2.configurar', props.vehiculo.id_vehiculo),
        {
            tipo_servicio: tipo,
            estado: estadoEnviar,
            proveedor_lavanderia_id: tipo === 'lavanderia' ? (b.proveedor_lavanderia_id || null) : null,
            proveedor_pintura_id: tipo === 'pintura' ? (b.proveedor_pintura_id || null) : null,
            proveedor_nombre: b.proveedor_nombre || null,
            cantidad_piezas: tipo === 'pintura' && b.cantidad_piezas ? Number(b.cantidad_piezas) : null,
            descripcion_trabajo: b.descripcion_trabajo || null,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                guardandoTipo.value = null;
            },
        },
    );
};

// Modal de Saldado (Factura + Comprobante OCR)
const tipoModalSaldar = ref(null);
const lectorKey = ref(0);

const saldarForm = useForm({
    tipo_servicio: '',
    proveedor_lavanderia_id: '',
    proveedor_pintura_id: '',
    proveedor_nombre: '',
    cantidad_piezas: '',
    descripcion_trabajo: '',
    monto_final: '',
    numero_factura: '',
    archivo_factura: null,
    archivo_comprobante: null,
    fecha_comprobante: new Date().toISOString().slice(0, 10),
    nombre_pagador: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});

const abrirModalSaldar = (tipo) => {
    const b = borradores[tipo];
    tipoModalSaldar.value = tipo;
    saldarForm.reset();
    saldarForm.clearErrors();
    saldarForm.tipo_servicio = tipo;
    saldarForm.proveedor_lavanderia_id = tipo === 'lavanderia' ? (b.proveedor_lavanderia_id || '') : '';
    saldarForm.proveedor_pintura_id = tipo === 'pintura' ? (b.proveedor_pintura_id || '') : '';
    saldarForm.proveedor_nombre = b.proveedor_nombre || '';
    saldarForm.cantidad_piezas = tipo === 'pintura' ? (b.cantidad_piezas || '') : '';
    saldarForm.descripcion_trabajo = b.descripcion_trabajo || '';
    saldarForm.fecha_comprobante = new Date().toISOString().slice(0, 10);

    // Prellenar monto sugerido si existe tarifa referencial o tarifa por pieza
    if (tipo === 'lavanderia' && proveedorLavanderiaSeleccionado.value?.tarifa_referencial) {
        saldarForm.monto_final = proveedorLavanderiaSeleccionado.value.tarifa_referencial;
    } else if (tipo === 'pintura' && estimadoPintura.value !== null) {
        saldarForm.monto_final = estimadoPintura.value;
    }

    lectorKey.value += 1;
};

const cerrarModalSaldar = () => {
    if (saldarForm.processing) return;
    tipoModalSaldar.value = null;
};

const onFacturaChange = (event) => {
    saldarForm.archivo_factura = event.target.files?.[0] || null;
};

const enviarSaldado = () => {
    if (!props.vehiculo?.id_vehiculo || !tipoModalSaldar.value || saldarForm.processing) {
        return;
    }

    saldarForm.post(route('alistamiento.etapa2.saldar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            tipoModalSaldar.value = null;
            saldarForm.reset();
        },
    });
};

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;

const badgeEstado = (estado) => {
    if (estado === 'saldado') {
        return { texto: '✓ Saldado', clase: 'border-emerald-300 bg-emerald-100 text-emerald-800' };
    }
    if (estado === 'no_aplica') {
        return { texto: 'No requiere / Omitido', clase: 'border-gray-300 bg-gray-100 text-gray-600' };
    }
    return { texto: '⏳ Pendiente', clase: 'border-amber-300 bg-amber-100 text-amber-900' };
};

const etiquetaModalActual = computed(
    () => metaBloques.find((b) => b.tipo === tipoModalSaldar.value)?.titulo || '',
);
</script>

<template>
    <div class="space-y-4">
        <!-- Barra resumen Etapa 2 -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-900 px-4 py-3 text-white">
            <div>
                <h4 class="text-sm font-extrabold text-yellow-400">
                    🧼 Etapa 2 — Preparación para la Venta (Placa {{ vehiculo.placa }})
                </h4>
                <p class="mt-0.5 text-[11px] text-gray-300">
                    Cada servicio saldado con Factura + Comprobante se suma automáticamente a los gastos acumulados y al Kardex del vehículo.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-full bg-emerald-500/20 px-2.5 py-1 font-bold text-emerald-300">
                    ✓ {{ resumenEtapa2.saldados }} saldado(s)
                </span>
                <span class="rounded-full bg-amber-500/20 px-2.5 py-1 font-bold text-amber-300">
                    ⏳ {{ resumenEtapa2.pendientes }} pendiente(s)
                </span>
                <span class="rounded-full bg-yellow-400 px-2.5 py-1 font-black text-gray-900">
                    Invertido: {{ formatoMoneda(resumenEtapa2.totalInvertido) }}
                </span>
            </div>
        </div>

        <div
            v-if="!vehiculo.id_vehiculo"
            class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs font-semibold text-amber-900"
        >
            ⚠️ Este expediente todavía no ha sido creado en la tabla de vehículos. Una vez que el Conductor entregue la unidad o se apruebe el ingreso, podrás liquidar los servicios de Etapa 2.
        </div>

        <!-- 4 Bloques de Etapa 2 -->
        <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div
                v-for="bloque in metaBloques"
                :key="bloque.tipo"
                class="flex flex-col justify-between rounded-xl border bg-white p-4 shadow-2xs transition"
                :class="
                    servicioActual(bloque.tipo).estado === 'saldado'
                        ? 'border-emerald-300 bg-emerald-50/20'
                        : servicioActual(bloque.tipo).estado === 'no_aplica'
                          ? 'border-gray-200 bg-gray-50/60'
                          : 'border-amber-200'
                "
            >
                <div class="space-y-3">
                    <!-- Cabecera del Bloque -->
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
                            class="shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-bold"
                            :class="badgeEstado(servicioActual(bloque.tipo).estado).clase"
                        >
                            {{ badgeEstado(servicioActual(bloque.tipo).estado).texto }}
                        </span>
                    </div>

                    <!-- Arrastre automático desde Conductor (Electrónica y Mecánica) -->
                    <div
                        v-if="['electronica', 'mecanica'].includes(bloque.tipo) && (servicioActual(bloque.tipo).items_arrastrados_conductor || []).length > 0"
                        class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950"
                    >
                        <p class="font-extrabold">
                            ⚠ {{ bloque.tipo === 'electronica' ? 'Fallos eléctricos reportados por Conductor:' : 'Novedades mecánicas reportadas por Conductor:' }}
                        </p>
                        <div class="mt-1.5 flex flex-wrap gap-1">
                            <span
                                v-for="(itemFallo, idx) in servicioActual(bloque.tipo).items_arrastrados_conductor"
                                :key="idx"
                                class="rounded-full border border-amber-400 bg-white px-2 py-0.5 text-[10px] font-bold text-amber-900"
                            >
                                {{ itemFallo }}
                            </span>
                        </div>
                    </div>

                    <!-- VISTA SALDADA -->
                    <div
                        v-if="servicioActual(bloque.tipo).estado === 'saldado'"
                        class="space-y-2 rounded-lg border border-emerald-200 bg-white p-3 text-xs"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-gray-700">
                                {{ servicioActual(bloque.tipo).proveedor_nombre || 'Proveedor / Taller' }}
                            </span>
                            <span class="text-sm font-black text-emerald-800">
                                {{ formatoMoneda(servicioActual(bloque.tipo).monto_final) }}
                            </span>
                        </div>
                        <p v-if="servicioActual(bloque.tipo).descripcion_trabajo" class="text-[11px] text-gray-600">
                            {{ servicioActual(bloque.tipo).descripcion_trabajo }}
                        </p>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[10px] text-gray-500">
                            <span v-if="servicioActual(bloque.tipo).cantidad_piezas">
                                Piezas: <strong>{{ servicioActual(bloque.tipo).cantidad_piezas }}</strong>
                            </span>
                            <span v-if="servicioActual(bloque.tipo).numero_factura">
                                Fact.: <strong class="font-mono">{{ servicioActual(bloque.tipo).numero_factura }}</strong>
                            </span>
                            <span v-if="servicioActual(bloque.tipo).numero_comprobante">
                                Comp.: <strong class="font-mono">{{ servicioActual(bloque.tipo).numero_comprobante }}</strong>
                            </span>
                            <span v-if="servicioActual(bloque.tipo).fecha_saldado">
                                Saldado por {{ servicioActual(bloque.tipo).saldado_por_nombre }} ({{ servicioActual(bloque.tipo).fecha_saldado }})
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 pt-1">
                            <a
                                v-if="servicioActual(bloque.tipo).factura_url"
                                :href="servicioActual(bloque.tipo).factura_url"
                                target="_blank"
                                rel="noopener"
                                class="rounded border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-bold text-emerald-800 hover:bg-emerald-100"
                            >
                                📄 Ver Factura
                            </a>
                            <a
                                v-if="servicioActual(bloque.tipo).comprobante_url"
                                :href="servicioActual(bloque.tipo).comprobante_url"
                                target="_blank"
                                rel="noopener"
                                class="rounded border border-indigo-300 bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100"
                            >
                                🧾 Ver Comprobante
                            </a>
                        </div>
                    </div>

                    <!-- VISTA NO APLICA (Con botón para activar si aplica) -->
                    <div
                        v-else-if="servicioActual(bloque.tipo).estado === 'no_aplica'"
                        class="rounded-lg border border-dashed border-gray-300 bg-white/80 p-3 text-xs text-gray-600"
                    >
                        <p>
                            {{
                                bloque.tipo === 'pintura'
                                    ? 'Sin trabajo de pintura requerido por el momento.'
                                    : bloque.tipo === 'lavanderia'
                                      ? 'Lavandería marcada como omitida.'
                                      : 'Sin novedades o resuelto internamente sin costo externo.'
                            }}
                        </p>
                        <button
                            type="button"
                            :disabled="guardandoTipo === bloque.tipo"
                            class="mt-2 rounded-md border border-gray-300 bg-white px-2.5 py-1 text-[11px] font-bold text-gray-800 hover:bg-gray-100"
                            @click="guardarConfiguracion(bloque.tipo, 'pendiente')"
                        >
                            + Activar servicio de {{ servicioActual(bloque.tipo).etiqueta || bloque.tipo }}
                        </button>
                    </div>

                    <!-- VISTA ACTIVA / PENDIENTE -->
                    <div v-else class="space-y-2.5 text-xs">
                        <!-- Selector Proveedor Lavandería -->
                        <div v-if="bloque.tipo === 'lavanderia'">
                            <label class="block text-[11px] font-bold text-gray-700">Proveedor de Lavandería</label>
                            <select
                                v-model="borradores.lavanderia.proveedor_lavanderia_id"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Seleccionar proveedor de lavandería...</option>
                                <option
                                    v-for="prov in proveedoresLavanderia"
                                    :key="prov.id"
                                    :value="prov.id"
                                >
                                    {{ prov.nombre }}{{ prov.tarifa_referencial ? ` (Ref. ${formatoMoneda(prov.tarifa_referencial)})` : '' }}
                                </option>
                            </select>
                            <p v-if="!proveedoresLavanderia.length" class="mt-1 text-[10px] text-amber-700">
                                Sin proveedores creados aún. Puedes crearlos en Administración → Catálogos.
                            </p>
                        </div>

                        <!-- Selector Proveedor Pintura + Cantidad de Piezas -->
                        <div v-else-if="bloque.tipo === 'pintura'" class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-bold text-gray-700">Proveedor de Pintura</label>
                                <select
                                    v-model="borradores.pintura.proveedor_pintura_id"
                                    class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Seleccionar taller de pintura...</option>
                                    <option
                                        v-for="prov in proveedoresPintura"
                                        :key="prov.id"
                                        :value="prov.id"
                                    >
                                        {{ prov.nombre }}{{ prov.tarifa_por_pieza ? ` (${formatoMoneda(prov.tarifa_por_pieza)}/pza)` : '' }}
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-gray-700">N.º Piezas</label>
                                <input
                                    v-model.number="borradores.pintura.cantidad_piezas"
                                    type="number"
                                    min="1"
                                    max="30"
                                    placeholder="Ej. 2"
                                    class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                            <p
                                v-if="estimadoPintura !== null"
                                class="sm:col-span-3 rounded bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-900"
                            >
                                💡 Sugerencia automática: {{ borradores.pintura.cantidad_piezas }} pieza(s) ×
                                {{ formatoMoneda(proveedorPinturaSeleccionado.tarifa_por_pieza) }} =
                                {{ formatoMoneda(estimadoPintura) }}
                            </p>
                        </div>

                        <!-- Taller / Técnico para Electrónica o Mecánica -->
                        <div v-else>
                            <label class="block text-[11px] font-bold text-gray-700">
                                {{ bloque.tipo === 'electronica' ? 'Taller / Técnico Electrónico' : 'Taller Mecánico / Especialista' }}
                            </label>
                            <input
                                v-model="borradores[bloque.tipo].proveedor_nombre"
                                type="text"
                                maxlength="180"
                                placeholder="Nombre del taller o especialista..."
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <!-- Detalle del servicio -->
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Detalle del trabajo</label>
                            <textarea
                                v-model="borradores[bloque.tipo].descripcion_trabajo"
                                rows="2"
                                maxlength="2000"
                                :placeholder="bloque.placeholderDetalle"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                    </div>
                </div>

                <!-- Botones de acción del bloque (cuando no está saldado ni no_aplica) -->
                <div
                    v-if="servicioActual(bloque.tipo).estado !== 'saldado' && servicioActual(bloque.tipo).estado !== 'no_aplica'"
                    class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3"
                >
                    <button
                        type="button"
                        :disabled="guardandoTipo === bloque.tipo"
                        class="rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-[11px] font-bold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                        @click="guardarConfiguracion(bloque.tipo, 'no_aplica')"
                    >
                        {{
                            bloque.tipo === 'pintura'
                                ? 'No requiere pintura'
                                : ['electronica', 'mecanica'].includes(bloque.tipo)
                                  ? 'Resuelto sin costo externo'
                                  : 'Omitir / No aplica'
                        }}
                    </button>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            :disabled="guardandoTipo === bloque.tipo"
                            class="rounded-md border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-[11px] font-bold text-amber-900 hover:bg-amber-100 disabled:opacity-50"
                            @click="guardarConfiguracion(bloque.tipo, 'en_proceso')"
                        >
                            Guardar borrador
                        </button>
                        <button
                            type="button"
                            class="rounded-md bg-gray-900 px-3 py-1.5 text-[11px] font-extrabold text-yellow-400 shadow-2xs hover:bg-gray-800"
                            @click="abrirModalSaldar(bloque.tipo)"
                        >
                            💳 Saldar (Factura + Comprobante)
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Reutilizable de Liquidación Etapa 2 (Factura + Comprobante con OCR) -->
        <div
            v-if="tipoModalSaldar"
            class="fixed inset-0 z-[60] flex items-center justify-center bg-black/75 p-3 backdrop-blur-xs"
            @click.self="cerrarModalSaldar"
        >
            <div class="flex max-h-[92vh] w-full max-w-2xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h4 class="text-sm font-extrabold text-yellow-400">
                            💳 Saldar Servicio Etapa 2 — {{ etiquetaModalActual }}
                        </h4>
                        <p class="mt-0.5 text-[11px] text-gray-300">
                            Vehículo {{ vehiculo.placa }} · Archivos almacenados en privado y costo sumado automáticamente al auto.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="flex h-7 w-7 items-center justify-center rounded bg-gray-800 text-lg font-bold text-gray-300 hover:bg-gray-700 hover:text-white"
                        @click="cerrarModalSaldar"
                    >
                        &times;
                    </button>
                </div>

                <form class="flex-1 space-y-4 overflow-y-auto p-5 text-xs" @submit.prevent="enviarSaldado">
                    <div
                        v-if="Object.keys(saldarForm.errors).length"
                        class="rounded-lg border border-red-300 bg-red-50 p-3 text-red-800"
                        role="alert"
                    >
                        <p v-for="(err, campo) in saldarForm.errors" :key="campo" class="font-semibold">
                            ⚠️ {{ err }}
                        </p>
                    </div>

                    <!-- Factura obligatoria -->
                    <div class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-gray-50/70 p-3.5 sm:grid-cols-2">
                        <div>
                            <label class="block font-bold text-gray-800">N.º de Factura (Opcional)</label>
                            <input
                                v-model="saldarForm.numero_factura"
                                type="text"
                                maxlength="80"
                                placeholder="001-001-000123"
                                class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-800">📄 Archivo de Factura (PDF o imagen) *</label>
                            <input
                                type="file"
                                required
                                accept=".pdf,.jpg,.jpeg,.png,.webp"
                                class="mt-1 block w-full text-xs text-gray-700 file:mr-2 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 py-1.5 file:text-xs file:font-bold file:text-yellow-400 hover:file:bg-gray-800"
                                @change="onFacturaChange"
                            />
                        </div>
                    </div>

                    <!-- Comprobante de Pago con Lector Inteligente Gemini Vision -->
                    <LectorComprobanteForm
                        :key="lectorKey"
                        :form="saldarForm"
                        modulo="alistamiento_etapa2"
                        campo-monto="monto_final"
                        campo-archivo="archivo_comprobante"
                        :requerido="true"
                    />

                    <div class="flex items-center justify-end gap-2 border-t border-gray-200 pt-3">
                        <button
                            type="button"
                            :disabled="saldarForm.processing"
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                            @click="cerrarModalSaldar"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="saldarForm.processing"
                            class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-extrabold text-white shadow-xs hover:bg-emerald-700 disabled:opacity-50"
                        >
                            {{ saldarForm.processing ? 'Liquidando...' : '✓ Confirmar Pago y Sumar al Costo del Vehículo' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
