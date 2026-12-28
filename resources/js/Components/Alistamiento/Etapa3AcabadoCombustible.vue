<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    proveedoresPulido: {
        type: Array,
        default: () => [],
    },
    proveedoresLimpiezaInteriores: {
        type: Array,
        default: () => [],
    },
    proveedoresGenerales: {
        type: Array,
        default: () => [],
    },
});

const opcionesServicioEtapa3 = [
    { valor: 'pulido', etiqueta: 'Pulido' },
    { valor: 'limpieza_interiores', etiqueta: 'Limpieza de Interiores' },
    { valor: 'lavanderia', etiqueta: 'Lavandería' },
    { valor: 'pintura', etiqueta: 'Pintura' },
    { valor: 'enderezada', etiqueta: 'Enderezada' },
    { valor: 'mecanica', etiqueta: 'Mecánica' },
    { valor: 'electronica', etiqueta: 'Electrónica' },
    { valor: 'tapiceria', etiqueta: 'Tapicería' },
    { valor: 'volante', etiqueta: 'Volante' },
    { valor: 'placa', etiqueta: 'Placas' },
    { valor: 'plasticos', etiqueta: 'Plásticos' },
];

const solicitudEtapa3Form = useForm({
    tipo_servicio: 'pulido',
    proveedor_id: '',
    descripcion_trabajo: '',
});

const enviarSolicitudServicioEtapa3 = () => {
    if (!props.vehiculo?.id_vehiculo || !solicitudEtapa3Form.proveedor_id || solicitudEtapa3Form.processing) {
        return;
    }

    solicitudEtapa3Form.post(route('alistamiento.etapa3.solicitar-servicio', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            solicitudEtapa3Form.descripcion_trabajo = '';
        },
    });
};

const metaBloques = [
    {
        tipo: 'pulido',
        titulo: '1. Orden de Pulido (Opcional)',
        icono: '✨',
        subtitulo: 'Pulido general, corrección de barniz, detallado exterior o pulido de faros.',
        textoNoRequiere: 'No requiere pulido',
        textoRequiere: 'Requiere pulido',
        placeholderDetalle: 'Ej. Pulido general, corrección de barniz, pulido de faros...',
    },
    {
        tipo: 'limpieza_interiores',
        titulo: '2. Orden de Limpieza de Interiores (Opcional)',
        icono: '🧽',
        subtitulo: 'Lavado de techo, desinfección de ductos y limpieza profunda de asientos.',
        textoNoRequiere: 'No requiere limpieza de interiores',
        textoRequiere: 'Requiere limpieza de interiores',
        placeholderDetalle: 'Ej. Lavado de techo, desinfección de ductos, limpieza profunda de asientos...',
    },
];

const nivelesCombustible = [
    {
        valor: 'reserva',
        etiqueta: 'Reserva',
        subtitulo: 'Alerta Compras',
        alerta: true,
        claseActiva: 'border-red-500 bg-red-600 text-white shadow-xs',
    },
    {
        valor: '1/4',
        etiqueta: '1/4 de tanque',
        subtitulo: 'Alerta Compras',
        alerta: true,
        claseActiva: 'border-amber-500 bg-amber-500 text-white shadow-xs',
    },
    {
        valor: '1/2',
        etiqueta: '1/2 tanque',
        subtitulo: 'OK',
        alerta: false,
        claseActiva: 'border-emerald-500 bg-emerald-600 text-white shadow-xs',
    },
    {
        valor: '3/4',
        etiqueta: '3/4 de tanque',
        subtitulo: 'OK',
        alerta: false,
        claseActiva: 'border-emerald-500 bg-emerald-600 text-white shadow-xs',
    },
    {
        valor: 'lleno',
        etiqueta: 'Tanque lleno',
        subtitulo: 'OK',
        alerta: false,
        claseActiva: 'border-emerald-600 bg-emerald-700 text-white shadow-xs',
    },
];

const crearBorrador = (srv) => ({
    estado: srv?.estado || 'no_aplica',
    proveedor_pulido_id: srv?.proveedor_pulido_id ?? '',
    proveedor_limpieza_interiores_id: srv?.proveedor_limpieza_interiores_id ?? '',
    proveedor_nombre: srv?.proveedor_nombre ?? '',
    descripcion_trabajo: srv?.descripcion_trabajo ?? '',
});

const borradores = reactive({
    pulido: crearBorrador(props.vehiculo?.etapa3_servicios?.pulido),
    limpieza_interiores: crearBorrador(props.vehiculo?.etapa3_servicios?.limpieza_interiores),
});

const nivelCombustible = ref(props.vehiculo?.nivel_combustible || '');
const guardandoCombustible = ref(false);

watch(
    () => props.vehiculo,
    (nuevo) => {
        for (const b of metaBloques) {
            Object.assign(borradores[b.tipo], crearBorrador(nuevo?.etapa3_servicios?.[b.tipo]));
        }
        nivelCombustible.value = nuevo?.nivel_combustible || '';
    },
    { deep: true },
);

const servicioActual = (tipo) => props.vehiculo?.etapa3_servicios?.[tipo] || {};

const proveedorPulidoSeleccionado = computed(() =>
    props.proveedoresPulido.find(
        (p) => Number(p.id) === Number(borradores.pulido.proveedor_pulido_id),
    ) || null,
);

const proveedorLimpiezaSeleccionado = computed(() =>
    props.proveedoresLimpiezaInteriores.find(
        (p) => Number(p.id) === Number(borradores.limpieza_interiores.proveedor_limpieza_interiores_id),
    ) || null,
);

const esNivelBajo = computed(() =>
    ['reserva', '1/4', 'menos_1/2'].includes(nivelCombustible.value),
);

const etiquetaCombustibleActual = computed(() => {
    const encontrado = nivelesCombustible.find((n) => n.valor === props.vehiculo?.nivel_combustible);
    return encontrado ? encontrado.etiqueta : 'Sin registrar';
});

const resumenEtapa3 = computed(() => {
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
        route('alistamiento.etapa3.configurar', props.vehiculo.id_vehiculo),
        {
            tipo_servicio: tipo,
            estado: estadoEnviar,
            proveedor_pulido_id: tipo === 'pulido' ? (b.proveedor_pulido_id || null) : null,
            proveedor_limpieza_interiores_id: tipo === 'limpieza_interiores'
                ? (b.proveedor_limpieza_interiores_id || null)
                : null,
            proveedor_nombre: b.proveedor_nombre || null,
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

const emit = defineEmits(['ir-etapa4']);

const guardarNivelCombustible = (avanzarEtapa4 = false) => {
    if (!props.vehiculo?.id_vehiculo || !nivelCombustible.value || guardandoCombustible.value) {
        if (avanzarEtapa4 && !guardandoCombustible.value) {
            emit('ir-etapa4');
        }
        return;
    }

    guardandoCombustible.value = true;
    router.post(
        route('alistamiento.etapa3.combustible', props.vehiculo.id_vehiculo),
        {
            nivel_combustible: nivelCombustible.value,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                if (avanzarEtapa4) {
                    emit('ir-etapa4');
                }
            },
            onFinish: () => {
                guardandoCombustible.value = false;
            },
        },
    );
};

const guardarYContinuarEtapa4 = () => {
    if (guardandoCombustible.value || guardandoTipo.value !== null) {
        return;
    }
    if (nivelCombustible.value && nivelCombustible.value !== (props.vehiculo?.nivel_combustible || '')) {
        guardarNivelCombustible(true);
        return;
    }
    emit('ir-etapa4');
};

defineExpose({
    guardarYContinuar: guardarYContinuarEtapa4,
    guardando: computed(() => guardandoCombustible.value || guardandoTipo.value !== null),
});

// Modal de Saldado (Factura + Comprobante OCR)
const tipoModalSaldar = ref(null);
const lectorKey = ref(0);

const saldarForm = useForm({
    tipo_servicio: '',
    proveedor_pulido_id: '',
    proveedor_limpieza_interiores_id: '',
    proveedor_nombre: '',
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
    saldarForm.proveedor_pulido_id = tipo === 'pulido' ? (b.proveedor_pulido_id || '') : '';
    saldarForm.proveedor_limpieza_interiores_id = tipo === 'limpieza_interiores'
        ? (b.proveedor_limpieza_interiores_id || '')
        : '';
    saldarForm.proveedor_nombre = b.proveedor_nombre || '';
    saldarForm.descripcion_trabajo = b.descripcion_trabajo || '';
    saldarForm.fecha_comprobante = new Date().toISOString().slice(0, 10);

    if (tipo === 'pulido' && proveedorPulidoSeleccionado.value?.tarifa_referencial) {
        saldarForm.monto_final = proveedorPulidoSeleccionado.value.tarifa_referencial;
    } else if (tipo === 'limpieza_interiores' && proveedorLimpiezaSeleccionado.value?.tarifa_referencial) {
        saldarForm.monto_final = proveedorLimpiezaSeleccionado.value.tarifa_referencial;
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

    saldarForm.post(route('alistamiento.etapa3.saldar', props.vehiculo.id_vehiculo), {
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
        return { texto: 'No requiere', clase: 'border-gray-300 bg-gray-100 text-gray-600' };
    }
    return { texto: '⏳ Pendiente', clase: 'border-amber-300 bg-amber-100 text-amber-900' };
};

const etiquetaModalActual = computed(
    () => metaBloques.find((b) => b.tipo === tipoModalSaldar.value)?.titulo || '',
);
</script>

<template>
    <div class="space-y-4">
        <!-- Barra resumen Etapa 3 -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-900 px-4 py-3 text-white">
            <div>
                <h4 class="text-sm font-extrabold text-yellow-400">
                    ✨ Etapa 3 — Acabado Final y Combustible (Placa {{ vehiculo.placa }})
                </h4>
                <p class="mt-0.5 text-[11px] text-gray-300">
                    Gestiona Pulido, Limpieza de Interiores (con Factura + Comprobante cargados al costo del auto) y verifica el nivel de combustible.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-full bg-emerald-500/20 px-2.5 py-1 font-bold text-emerald-300">
                    ✓ {{ resumenEtapa3.saldados }} saldado(s)
                </span>
                <span class="rounded-full bg-amber-500/20 px-2.5 py-1 font-bold text-amber-300">
                    ⏳ {{ resumenEtapa3.pendientes }} pendiente(s)
                </span>
                <span class="rounded-full bg-sky-500/20 px-2.5 py-1 font-bold text-sky-200">
                    ⛽ {{ etiquetaCombustibleActual }}
                </span>
                <span class="rounded-full bg-yellow-400 px-2.5 py-1 font-black text-gray-900">
                    Invertido: {{ formatoMoneda(resumenEtapa3.totalInvertido) }}
                </span>
            </div>
        </div>

        <div
            v-if="!vehiculo.id_vehiculo"
            class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs font-semibold text-amber-900"
        >
            ⚠️ Este expediente todavía no ha sido creado en la tabla de vehículos. Una vez que el Conductor entregue la unidad o se apruebe el ingreso, podrás registrar los acabados y el nivel de combustible de Etapa 3.
        </div>

        <template v-else>
            <!-- Solicitar Servicio Externo con Proveedor (permite múltiples solicitudes en estado Solicitado) -->
            <div class="rounded-xl border border-indigo-200 bg-indigo-50/40 p-4 shadow-2xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h5 class="text-xs font-extrabold uppercase tracking-wide text-indigo-950">
                            📋 Solicitar Servicio Externo con Proveedor (Subpestaña Servicios)
                        </h5>
                        <p class="mt-0.5 text-[11px] text-indigo-900/80">
                            Puedes enviar varias solicitudes de servicio para este vehículo; todas se registran como <strong>Solicitado</strong> y luego se inician una a la vez con traslado físico.
                        </p>
                    </div>
                </div>

                <form
                    class="mt-3 grid grid-cols-1 gap-2.5 sm:grid-cols-12"
                    @submit.prevent="enviarSolicitudServicioEtapa3"
                >
                    <div class="sm:col-span-3">
                        <label class="block text-[10px] font-extrabold uppercase text-gray-700">Servicio *</label>
                        <select
                            v-model="solicitudEtapa3Form.tipo_servicio"
                            required
                            class="mt-0.5 w-full rounded-lg border-gray-300 bg-white text-xs font-semibold"
                        >
                            <option
                                v-for="op in opcionesServicioEtapa3"
                                :key="op.valor"
                                :value="op.valor"
                            >
                                {{ op.etiqueta }}
                            </option>
                        </select>
                    </div>

                    <div class="sm:col-span-4">
                        <label class="block text-[10px] font-extrabold uppercase text-gray-700">Proveedor *</label>
                        <select
                            v-model="solicitudEtapa3Form.proveedor_id"
                            required
                            class="mt-0.5 w-full rounded-lg border-gray-300 bg-white text-xs font-semibold"
                        >
                            <option value="" disabled>Seleccione proveedor...</option>
                            <option
                                v-for="prov in proveedoresGenerales"
                                :key="prov.id_proveedor"
                                :value="prov.id_proveedor"
                            >
                                {{ prov.nombre }}<template v-if="prov.tipo"> ({{ prov.tipo }})</template>
                            </option>
                        </select>
                    </div>

                    <div class="sm:col-span-3">
                        <label class="block text-[10px] font-extrabold uppercase text-gray-700">Detalle (opcional)</label>
                        <input
                            v-model="solicitudEtapa3Form.descripcion_trabajo"
                            type="text"
                            placeholder="Trabajo solicitado..."
                            class="mt-0.5 w-full rounded-lg border-gray-300 bg-white text-xs"
                        />
                    </div>

                    <div class="flex items-end sm:col-span-2">
                        <button
                            type="submit"
                            :disabled="solicitudEtapa3Form.processing || !solicitudEtapa3Form.proveedor_id"
                            class="w-full rounded-lg bg-gray-900 px-3 py-2 text-xs font-extrabold text-yellow-400 shadow-2xs transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ solicitudEtapa3Form.processing ? 'Enviando...' : '+ Solicitar' }}
                        </button>
                    </div>
                </form>

                <p
                    v-if="solicitudEtapa3Form.errors.proveedor_id || solicitudEtapa3Form.errors.tipo_servicio"
                    class="mt-2 text-xs font-bold text-red-600"
                >
                    {{ solicitudEtapa3Form.errors.proveedor_id || solicitudEtapa3Form.errors.tipo_servicio }}
                </p>
            </div>

            <!-- Bloques 1 y 2: Pulido y Limpieza de Interiores -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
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

                        <!-- Selector rápido No requiere vs Requiere (solo cuando aún no está saldado) -->
                        <div
                            v-if="servicioActual(bloque.tipo).estado !== 'saldado'"
                            class="grid grid-cols-2 gap-1.5 rounded-lg border border-gray-200 bg-gray-100 p-1 text-[11px]"
                        >
                            <button
                                type="button"
                                :disabled="guardandoTipo === bloque.tipo"
                                class="rounded-md px-2.5 py-1.5 font-bold transition"
                                :class="
                                    servicioActual(bloque.tipo).estado === 'no_aplica'
                                        ? 'bg-white text-gray-900 shadow-2xs'
                                        : 'text-gray-600 hover:text-gray-900'
                                "
                                @click="guardarConfiguracion(bloque.tipo, 'no_aplica')"
                            >
                                {{ bloque.textoNoRequiere }}
                            </button>
                            <button
                                type="button"
                                :disabled="guardandoTipo === bloque.tipo"
                                class="rounded-md px-2.5 py-1.5 font-bold transition"
                                :class="
                                    servicioActual(bloque.tipo).estado !== 'no_aplica'
                                        ? 'bg-gray-900 text-yellow-400 shadow-2xs'
                                        : 'text-gray-600 hover:text-gray-900'
                                "
                                @click="guardarConfiguracion(bloque.tipo, 'pendiente')"
                            >
                                {{ bloque.textoRequiere }}
                            </button>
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

                        <!-- VISTA NO REQUIERE -->
                        <div
                            v-else-if="servicioActual(bloque.tipo).estado === 'no_aplica'"
                            class="rounded-lg border border-dashed border-gray-300 bg-white/80 p-3 text-xs text-gray-600"
                        >
                            Este servicio está marcado como opcional / no requerido. Activa <strong>«{{ bloque.textoRequiere }}»</strong> arriba si necesitas gestionarlo y liquidarlo.
                        </div>

                        <!-- VISTA ACTIVA / PENDIENTE -->
                        <div v-else class="space-y-2.5 text-xs">
                            <!-- Selector Proveedor de Pulido -->
                            <div v-if="bloque.tipo === 'pulido'">
                                <label class="block text-[11px] font-bold text-gray-700">Proveedor de Pulido</label>
                                <select
                                    v-model="borradores.pulido.proveedor_pulido_id"
                                    class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Seleccionar proveedor de pulido...</option>
                                    <option
                                        v-for="prov in proveedoresPulido"
                                        :key="prov.id"
                                        :value="prov.id"
                                    >
                                        {{ prov.nombre }}{{ prov.tarifa_referencial ? ` (Ref. ${formatoMoneda(prov.tarifa_referencial)})` : '' }}
                                    </option>
                                </select>
                                <p v-if="!proveedoresPulido.length" class="mt-1 text-[10px] text-amber-700">
                                    Sin proveedores de pulido creados aún. Puedes crearlos en Administración → Catálogos.
                                </p>
                            </div>

                            <!-- Selector Proveedor de Limpieza de Interiores -->
                            <div v-else>
                                <label class="block text-[11px] font-bold text-gray-700">Proveedor de Limpieza de Interiores</label>
                                <select
                                    v-model="borradores.limpieza_interiores.proveedor_limpieza_interiores_id"
                                    class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Seleccionar proveedor de limpieza de interiores...</option>
                                    <option
                                        v-for="prov in proveedoresLimpiezaInteriores"
                                        :key="prov.id"
                                        :value="prov.id"
                                    >
                                        {{ prov.nombre }}{{ prov.tarifa_referencial ? ` (Ref. ${formatoMoneda(prov.tarifa_referencial)})` : '' }}
                                    </option>
                                </select>
                                <p v-if="!proveedoresLimpiezaInteriores.length" class="mt-1 text-[10px] text-amber-700">
                                    Sin proveedores de limpieza de interiores creados aún. Puedes crearlos en Administración → Catálogos.
                                </p>
                            </div>

                            <!-- Detalle del trabajo -->
                            <div>
                                <label class="block text-[11px] font-bold text-gray-700">Detalle / Observación del trabajo</label>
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

                    <!-- Botones de acción del bloque activo -->
                    <div
                        v-if="servicioActual(bloque.tipo).estado !== 'saldado' && servicioActual(bloque.tipo).estado !== 'no_aplica'"
                        class="mt-3 flex flex-wrap items-center justify-end gap-2 border-t border-gray-100 pt-3"
                    >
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
                            💳 Saldar con Factura + Comprobante
                        </button>
                    </div>
                </div>
            </div>

            <!-- Bloque 3: Nivel de Combustible y Alerta Automática a Compras -->
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h5 class="text-sm font-extrabold text-gray-900">
                            ⛽ 3. Nivel de Combustible y Alerta Automática a Compras
                        </h5>
                        <p class="mt-0.5 text-[11px] text-gray-500">
                            Indica el nivel actual del tanque. Si está por debajo de <strong>1/2 tanque</strong> (Reserva o 1/4), se generará automáticamente una solicitud y notificación urgente en Compras.
                        </p>
                    </div>
                    <span
                        v-if="vehiculo.alerta_combustible_enviada"
                        class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold text-emerald-800"
                    >
                        ✓ Alerta de combustible enviada a Compras
                    </span>
                </div>

                <!-- Medidor segmentado interactivo -->
                <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-5">
                    <button
                        v-for="nivel in nivelesCombustible"
                        :key="nivel.valor"
                        type="button"
                        class="flex flex-col items-center justify-center rounded-lg border px-3 py-2.5 text-center transition"
                        :class="
                            nivelCombustible === nivel.valor
                                ? nivel.claseActiva
                                : nivel.alerta
                                  ? 'border-red-200 bg-red-50/40 text-red-900 hover:bg-red-50'
                                  : 'border-gray-200 bg-gray-50 text-gray-800 hover:bg-gray-100'
                        "
                        @click="nivelCombustible = nivel.valor"
                    >
                        <span class="text-xs font-extrabold">{{ nivel.etiqueta }}</span>
                        <span
                            class="mt-0.5 text-[10px] font-semibold"
                            :class="nivelCombustible === nivel.valor ? 'opacity-90' : nivel.alerta ? 'text-red-700' : 'text-emerald-700'"
                        >
                            {{ nivel.alerta ? '⚠ ' + nivel.subtitulo : '✓ ' + nivel.subtitulo }}
                        </span>
                    </button>
                </div>

                <!-- Aviso visual inmediato cuando el nivel es < 1/2 tanque -->
                <div
                    v-if="esNivelBajo"
                    class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs font-bold text-red-900"
                    role="alert"
                >
                    <template v-if="vehiculo.alerta_combustible_enviada">
                        ℹ️ Nivel bajo de combustible (&lt; 1/2 tanque). Ya existe una solicitud y alerta de abastecimiento enviada previamente al módulo de Compras (no se duplicará al guardar).
                    </template>
                    <template v-else>
                        ⚠️ Nivel bajo de combustible (&lt; 1/2 tanque): Al guardar se enviará una alerta y requerimiento de abastecimiento al módulo de Compras.
                    </template>
                </div>

                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3">
                    <span class="text-[11px] text-gray-500">
                        Nivel registrado en BD: <strong class="text-gray-800">{{ etiquetaCombustibleActual }}</strong>
                    </span>
                    <button
                        type="button"
                        :disabled="!nivelCombustible || guardandoCombustible"
                        class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-xs hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="guardarNivelCombustible(false)"
                    >
                        {{ guardandoCombustible ? 'Guardando...' : '⛽ Guardar Nivel de Combustible' }}
                    </button>
                </div>
            </div>
        </template>

        <!-- Modal de Liquidación Etapa 3 (Factura + Comprobante con OCR) -->
        <div
            v-if="tipoModalSaldar"
            class="fixed inset-0 z-[60] flex items-center justify-center bg-black/75 p-3 backdrop-blur-xs"
            @click.self="cerrarModalSaldar"
        >
            <div class="flex max-h-[92vh] w-full max-w-2xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h4 class="text-sm font-extrabold text-yellow-400">
                            💳 Saldar Servicio Etapa 3 — {{ etiquetaModalActual }}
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
                        modulo="alistamiento_etapa3"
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
