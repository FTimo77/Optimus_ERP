<script setup>
import ResumenRecepcionConductor from '@/Components/Alistamiento/ResumenRecepcionConductor.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    vehiculos: {
        type: Array,
        default: () => [],
    },
    patios: {
        type: Array,
        default: () => [],
    },
    usuariosConductor: {
        type: Array,
        default: () => [],
    },
    checklistCatalogo: {
        type: Array,
        default: () => [],
    },
    resumen: {
        type: Object,
        default: () => ({ total: 0, listos_retiro: 0, pendientes: 0, en_proceso: 0 }),
    },
    success: {
        type: String,
        default: null,
    },
});

const etiquetasLlanta = {
    buen_estado: '🟢 Buen estado',
    desgastada: '🟡 Desgastada / Media vida',
    mal_estado: '🟠 En mal estado / Pinchada',
    no_tiene: '🔴 No tiene / Faltante',
};

const busqueda = ref('');
const filtroEstado = ref('todos');
const itemSeleccionadoKey = ref(null);

const obtenerKeyItem = (auto) =>
    auto.id_alistamiento ? `orden-${auto.id_alistamiento}` : `vehiculo-${auto.placa}`;

const vehiculosFiltrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return props.vehiculos.filter((auto) => {
        if (filtroEstado.value !== 'todos' && auto.estado_alistamiento !== filtroEstado.value) {
            return false;
        }
        if (!q) {
            return true;
        }

        const texto = [
            auto.placa,
            auto.marca,
            auto.modelo,
            auto.anio,
            auto.color,
            auto.patio,
            auto.conductor_nombre,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const vehiculoActivo = computed(
    () => props.vehiculos.find((v) => obtenerKeyItem(v) === itemSeleccionadoKey.value) ?? null,
);

const crearChecklistVacio = () => {
    const map = {};
    for (const item of props.checklistCatalogo) {
        map[item.clave] = false;
    }
    return map;
};

const form = useForm({
    checklist: crearChecklistVacio(),
    id_patio: '',
    observaciones: '',
});

const asignarConductorForm = useForm({
    conductor_user_id: '',
    prioridad: 'media',
});

const opcionesPrioridad = [
    {
        valor: 'alta',
        etiqueta: '🔴 Alta',
        subtitulo: 'Urgente',
        claseActiva: 'border-red-500 bg-red-50 text-red-900 ring-2 ring-red-200',
    },
    {
        valor: 'media',
        etiqueta: '🟡 Media',
        subtitulo: 'Normal',
        claseActiva: 'border-amber-500 bg-amber-50 text-amber-900 ring-2 ring-amber-200',
    },
    {
        valor: 'baja',
        etiqueta: '🔵 Baja',
        subtitulo: 'Programable',
        claseActiva: 'border-sky-500 bg-sky-50 text-sky-900 ring-2 ring-sky-200',
    },
];

const badgePrioridadClase = (prioridad) => {
    if (prioridad === 'alta') {
        return 'border-red-300 bg-red-100 text-red-900';
    }
    if (prioridad === 'baja') {
        return 'border-sky-300 bg-sky-100 text-sky-900';
    }

    return 'border-amber-300 bg-amber-100 text-amber-900';
};

const badgePrioridadTexto = (prioridad) => {
    if (prioridad === 'alta') {
        return '🔴 Prioridad Alta';
    }
    if (prioridad === 'baja') {
        return '🔵 Prioridad Baja';
    }

    return '🟡 Prioridad Media';
};

const sincronizarFormulario = (auto) => {
    const base = crearChecklistVacio();
    if (auto?.checklist) {
        for (const item of props.checklistCatalogo) {
            base[item.clave] = Boolean(auto.checklist[item.clave]);
        }
    }
    form.checklist = base;
    form.id_patio = auto?.id_patio ?? '';
    form.observaciones = auto?.observaciones ?? '';
    form.clearErrors();

    asignarConductorForm.conductor_user_id = '';
    asignarConductorForm.prioridad = auto?.prioridad || 'media';
    asignarConductorForm.clearErrors();
};

const esPendienteValidacion = (auto) =>
    auto?.estado_alistamiento === 'pendiente_validacion_documental';

const esPendienteRetiro = (auto) =>
    auto?.estado_alistamiento === 'pendiente_retiro';

const esSoloLecturaEnBandeja = (auto) =>
    esPendienteValidacion(auto) || esPendienteRetiro(auto);

const esListoParaRetirar = computed(
    () => vehiculoActivo.value?.estado_alistamiento === 'listo_para_retirar',
);

const asignarConductor = () => {
    if (!vehiculoActivo.value?.id_alistamiento || !asignarConductorForm.conductor_user_id || asignarConductorForm.processing) {
        return;
    }

    asignarConductorForm.post(route('alistamiento.asignar-conductor', vehiculoActivo.value.id_alistamiento), {
        preserveScroll: true,
        onSuccess: () => {
            itemSeleccionadoKey.value = null;
        },
    });
};

const abrirVerificacion = (auto) => {
    if (esSoloLecturaEnBandeja(auto)) {
        return;
    }
    itemSeleccionadoKey.value = obtenerKeyItem(auto);
    sincronizarFormulario(auto);
};

const cerrarModal = () => {
    if (form.processing) {
        return;
    }
    itemSeleccionadoKey.value = null;
};

watch(vehiculoActivo, (nuevo) => {
    if (nuevo) {
        sincronizarFormulario(nuevo);
    } else if (itemSeleccionadoKey.value !== null) {
        itemSeleccionadoKey.value = null;
    }
});

const itemsMarcadosCount = computed(() =>
    props.checklistCatalogo.filter((item) => Boolean(form.checklist[item.clave])).length,
);
const totalItems = computed(() => props.checklistCatalogo.length);

const marcarTodos = () => {
    const actualizado = {};
    for (const item of props.checklistCatalogo) {
        actualizado[item.clave] = true;
    }
    form.checklist = actualizado;
};

const guardarAvance = () => {
    if (!vehiculoActivo.value?.id_vehiculo || form.processing) {
        return;
    }

    form.post(route('alistamiento.guardar', vehiculoActivo.value.id_vehiculo), {
        preserveScroll: true,
    });
};

const finalizarAlistamiento = () => {
    if (!vehiculoActivo.value?.id_vehiculo || form.processing) {
        return;
    }

    form.post(route('alistamiento.finalizar', vehiculoActivo.value.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            itemSeleccionadoKey.value = null;
        },
    });
};
</script>

<template>
    <Head title="Alistamiento de Vehículos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-bold leading-tight text-gray-900">
                        🔧 Módulo de Alistamiento
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Preparación técnica y estética de los vehículos recibidos por el Conductor o aprobados en Validación, listos para pasar a Inventario.
                    </p>
                </div>
                <span class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800">
                    {{ resumen.total }} {{ resumen.total === 1 ? 'unidad en alistamiento' : 'unidades en alistamiento' }}
                </span>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800 shadow-sm"
                >
                    ✅ {{ success }}
                </div>

                <!-- KPIs clickeables -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-6">
                    <button
                        type="button"
                        @click="filtroEstado = 'todos'"
                        class="cursor-pointer rounded-xl border bg-white p-4 text-left shadow-sm transition hover:shadow-md"
                        :class="filtroEstado === 'todos' ? 'border-gray-900 ring-2 ring-gray-900/15' : 'border-gray-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-gray-400">
                            Total Activas
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-gray-900">
                            {{ resumen.total }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'pendiente_validacion_documental'"
                        class="cursor-pointer rounded-xl border bg-gray-50 p-4 text-left shadow-sm transition hover:bg-amber-50/40 hover:shadow-md"
                        :class="filtroEstado === 'pendiente_validacion_documental' ? 'border-amber-500 ring-2 ring-amber-400/20' : 'border-gray-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-gray-600">
                            🔒 Pend. Validación
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-gray-800">
                            {{ resumen.pendientes_validacion ?? 0 }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'listo_para_retirar'"
                        class="cursor-pointer rounded-xl border bg-violet-50/50 p-4 text-left shadow-sm transition hover:bg-violet-50 hover:shadow-md"
                        :class="filtroEstado === 'listo_para_retirar' ? 'border-violet-600 ring-2 ring-violet-500/20' : 'border-violet-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-violet-700">
                            🚚 Listos para Retirar
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-violet-900">
                            {{ resumen.listos_retiro ?? 0 }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'pendiente_retiro'"
                        class="cursor-pointer rounded-xl border bg-sky-50/60 p-4 text-left shadow-sm transition hover:bg-sky-50 hover:shadow-md"
                        :class="filtroEstado === 'pendiente_retiro' ? 'border-sky-600 ring-2 ring-sky-500/20' : 'border-sky-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-sky-700">
                            ⏳ Pend. de Retirar
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-sky-900">
                            {{ resumen.pendientes_retiro ?? 0 }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'pendiente'"
                        class="cursor-pointer rounded-xl border bg-amber-50/40 p-4 text-left shadow-sm transition hover:bg-amber-50 hover:shadow-md"
                        :class="filtroEstado === 'pendiente' ? 'border-amber-600 ring-2 ring-amber-500/20' : 'border-amber-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-amber-700">
                            Pendientes por iniciar
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-amber-800">
                            {{ resumen.pendientes }}
                        </p>
                    </button>
                    <button
                        type="button"
                        @click="filtroEstado = 'en_proceso'"
                        class="cursor-pointer rounded-xl border bg-blue-50/40 p-4 text-left shadow-sm transition hover:bg-blue-50 hover:shadow-md"
                        :class="filtroEstado === 'en_proceso' ? 'border-blue-600 ring-2 ring-blue-500/20' : 'border-blue-200'"
                    >
                        <span class="text-xs font-bold uppercase tracking-wide text-blue-700">
                            En proceso de preparación
                        </span>
                        <p class="mt-1 text-2xl font-extrabold text-blue-800">
                            {{ resumen.en_proceso }}
                        </p>
                    </button>
                </div>

                <!-- Filtros -->
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                    <div class="relative flex-1">
                        <input
                            v-model="busqueda"
                            type="text"
                            placeholder="Buscar por placa, marca, modelo, color, patio o conductor..."
                            class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-for="opcion in [
                                { valor: 'todos', etiqueta: 'Todos' },
                                { valor: 'pendiente_validacion_documental', etiqueta: '🔒 Pend. validación' },
                                { valor: 'listo_para_retirar', etiqueta: '🚚 Listos para retirar' },
                                { valor: 'pendiente_retiro', etiqueta: '⏳ Pendiente de retirar' },
                                { valor: 'pendiente', etiqueta: 'Pendientes' },
                                { valor: 'en_proceso', etiqueta: 'En proceso' },
                            ]"
                            :key="opcion.valor"
                            type="button"
                            @click="filtroEstado = opcion.valor"
                            class="rounded-lg px-3 py-1.5 text-xs font-bold transition"
                            :class="
                                filtroEstado === opcion.valor
                                    ? 'bg-gray-900 text-yellow-400 shadow-sm'
                                    : 'border border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100'
                            "
                        >
                            {{ opcion.etiqueta }}
                        </button>
                    </div>
                </div>

                <!-- Bandeja -->
                <div v-if="vehiculosFiltrados.length === 0" class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-14 text-center">
                    <p class="text-base font-bold text-gray-700">
                        No hay vehículos pendientes en Alistamiento
                    </p>
                    <p class="mt-1 text-xs text-gray-500">
                        Cuando el Conductor entregue una unidad en patio/taller o se apruebe un expediente particular en Validación de Documentos, aparecerá aquí automáticamente.
                    </p>
                </div>

                <div v-else class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-left text-sm">
                            <thead class="bg-gray-900 text-xs uppercase tracking-wider text-gray-200">
                                <tr>
                                    <th class="px-4 py-3 font-bold">Vehículo</th>
                                    <th class="px-4 py-3 font-bold">Ubicación / Entrega Conductor</th>
                                    <th class="px-4 py-3 font-bold">Evidencias / Compras</th>
                                    <th class="px-4 py-3 font-bold">Checklist Técnico</th>
                                    <th class="px-4 py-3 font-bold">Estado</th>
                                    <th class="px-4 py-3 text-right font-bold">Acción</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="auto in vehiculosFiltrados"
                                    :key="obtenerKeyItem(auto)"
                                    :role="esSoloLecturaEnBandeja(auto) ? undefined : 'button'"
                                    :tabindex="esSoloLecturaEnBandeja(auto) ? undefined : 0"
                                    @click="!esSoloLecturaEnBandeja(auto) && abrirVerificacion(auto)"
                                    @keydown.enter.prevent="!esSoloLecturaEnBandeja(auto) && abrirVerificacion(auto)"
                                    @keydown.space.prevent="!esSoloLecturaEnBandeja(auto) && abrirVerificacion(auto)"
                                    class="transition"
                                    :class="
                                        esPendienteValidacion(auto)
                                            ? 'cursor-default bg-gray-50/70'
                                            : esPendienteRetiro(auto)
                                              ? 'cursor-default bg-sky-50/30'
                                              : 'cursor-pointer hover:bg-amber-50/40'
                                    "
                                >
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-3">
                                            <img
                                                v-if="auto.imagen_url"
                                                :src="auto.imagen_url"
                                                :alt="auto.placa"
                                                class="h-11 w-14 rounded-md border border-gray-200 object-cover"
                                            />
                                            <div
                                                v-else
                                                class="flex h-11 w-14 items-center justify-center rounded-md border border-gray-200 bg-gray-100 text-lg text-gray-400"
                                            >
                                                🚗
                                            </div>
                                            <div>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="inline-block rounded bg-gray-900 px-2 py-0.5 font-mono text-xs font-bold tracking-wider text-yellow-400">
                                                        {{ auto.placa }}
                                                    </span>
                                                    <span
                                                        v-if="auto.categoria_ingreso === 'nuevos'"
                                                        class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-900"
                                                    >
                                                        ✨ Nuevo
                                                    </span>
                                                    <span
                                                        v-else-if="auto.categoria_ingreso === 'empresa'"
                                                        class="inline-flex items-center rounded-full border border-slate-300 bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-800"
                                                    >
                                                        🏢 Empresa
                                                    </span>
                                                </div>
                                                <p class="mt-0.5 text-sm font-bold text-gray-900">
                                                    {{ auto.marca }} {{ auto.modelo }}<span v-if="auto.anio"> ({{ auto.anio }})</span>
                                                </p>
                                                <p class="text-[11px] text-gray-500">
                                                    {{ auto.tipo_vehiculo }} · {{ auto.color }}
                                                </p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-700">
                                        <template v-if="esPendienteRetiro(auto)">
                                            <p class="font-bold text-sky-950">
                                                📍 {{ auto.lugar_retiro || 'Lugar por confirmar' }}
                                            </p>
                                            <p class="mt-0.5 text-[11px] font-semibold text-sky-800">
                                                🚚 Conductor: {{ auto.conductor_nombre || 'Por confirmar' }}
                                            </p>
                                            <p v-if="auto.proveedor_nombre" class="text-[11px] text-gray-500">
                                                Prov.: {{ auto.proveedor_nombre }}
                                            </p>
                                        </template>
                                        <template v-else-if="esPendienteValidacion(auto) || auto.estado_alistamiento === 'listo_para_retirar'">
                                            <p
                                                class="font-bold"
                                                :class="esPendienteValidacion(auto) ? 'text-gray-700' : 'text-violet-950'"
                                            >
                                                📍 {{ auto.lugar_retiro || 'Lugar por confirmar' }}
                                            </p>
                                            <p v-if="auto.proveedor_nombre" class="text-[11px] text-gray-500">
                                                Prov.: {{ auto.proveedor_nombre }}
                                            </p>
                                        </template>
                                        <template v-else>
                                            <p class="font-semibold text-gray-900">🏢 {{ auto.patio_destino_nombre || auto.patio }}</p>
                                            <p v-if="auto.conductor_nombre" class="text-[11px] text-gray-500">
                                                🚚 Entregó: {{ auto.conductor_nombre }}
                                            </p>
                                            <p v-if="auto.entregado_alistamiento_en" class="text-[11px] text-emerald-700">
                                                {{ auto.entregado_alistamiento_en }}
                                            </p>
                                        </template>
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <span v-if="esPendienteValidacion(auto)" class="text-[11px] italic text-gray-400">
                                            En espera de confirmación
                                        </span>
                                        <span v-else-if="esPendienteRetiro(auto)" class="text-[11px] italic text-sky-700">
                                            Esperando retiro y entrega del Conductor
                                        </span>
                                        <div v-else class="flex flex-col gap-1">
                                            <span class="font-semibold text-gray-700">
                                                📷 {{ auto.fotos_recepcion?.length || 0 }} foto(s)
                                            </span>
                                            <span
                                                v-if="auto.alertas_compras_activas_count > 0"
                                                class="inline-flex w-fit items-center rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700"
                                            >
                                                🛒 Alerta en Compras
                                            </span>
                                            <span
                                                v-if="auto.tipo_checklist === 'simplificado'"
                                                class="inline-flex w-fit items-center rounded-full border border-amber-400 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-950"
                                                title="El conductor realizó únicamente el Checklist Simplificado (No el Completo)"
                                            >
                                                ⚠️ Checklist Simplificado (No Completo)
                                            </span>
                                            <span
                                                v-else-if="auto.tipo_checklist === 'completo'"
                                                class="inline-flex w-fit items-center rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-800"
                                                title="El conductor realizó el Checklist Completo"
                                            >
                                                ✓ Checklist Completo
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span v-if="esSoloLecturaEnBandeja(auto)" class="text-[11px] italic text-gray-400">
                                            —
                                        </span>
                                        <div v-else class="w-28">
                                            <div class="mb-1 flex items-center justify-between text-[11px] font-bold text-gray-700">
                                                <span>{{ auto.completados_count }}/{{ auto.total_items }}</span>
                                                <span>{{ Math.round((auto.completados_count / Math.max(1, auto.total_items)) * 100) }}%</span>
                                            </div>
                                            <div class="h-2 w-full overflow-hidden rounded-full bg-gray-200">
                                                <div
                                                    class="h-full rounded-full transition-all"
                                                    :class="auto.completados_count === auto.total_items ? 'bg-emerald-500' : 'bg-amber-500'"
                                                    :style="{ width: `${Math.round((auto.completados_count / Math.max(1, auto.total_items)) * 100)}%` }"
                                                />
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-col items-start gap-1">
                                            <span
                                                class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold"
                                                :class="
                                                    esPendienteValidacion(auto)
                                                        ? 'border-amber-200 bg-amber-50 text-amber-800'
                                                        : esPendienteRetiro(auto)
                                                          ? 'border-sky-300 bg-sky-100 text-sky-900'
                                                          : auto.estado_alistamiento === 'listo_para_retirar'
                                                            ? 'border-violet-300 bg-violet-100 text-violet-900'
                                                            : auto.estado_alistamiento === 'en_proceso'
                                                              ? 'border-blue-200 bg-blue-100 text-blue-800'
                                                              : 'border-amber-200 bg-amber-100 text-amber-800'
                                                "
                                            >
                                                {{
                                                    esPendienteValidacion(auto)
                                                        ? '🔒 Pendiente validación documental'
                                                        : esPendienteRetiro(auto)
                                                          ? '⏳ Pendiente de retirar'
                                                          : auto.estado_alistamiento === 'listo_para_retirar'
                                                            ? '🚚 Listo para retirar'
                                                            : auto.estado_alistamiento === 'en_proceso'
                                                              ? '🔧 En proceso'
                                                              : '⏳ Pendiente'
                                                }}
                                            </span>
                                            <span
                                                v-if="esPendienteRetiro(auto)"
                                                class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-bold"
                                                :class="badgePrioridadClase(auto.prioridad)"
                                            >
                                                {{ badgePrioridadTexto(auto.prioridad) }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <span
                                            v-if="esPendienteValidacion(auto)"
                                            class="inline-flex items-center rounded-lg border border-gray-200 bg-gray-100 px-2.5 py-1 text-[11px] font-semibold text-gray-500"
                                            title="Esperando validación documental y confirmación manual de Listo para Retirar"
                                        >
                                            Solo lectura
                                        </span>
                                        <span
                                            v-else-if="esPendienteRetiro(auto)"
                                            class="inline-flex items-center rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-semibold text-sky-800"
                                            title="Esperando a que el Conductor retire y entregue el vehículo"
                                        >
                                            🚚 Con Conductor
                                        </span>
                                        <button
                                            v-else
                                            type="button"
                                            @click.stop="abrirVerificacion(auto)"
                                            class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800"
                                        >
                                            {{ auto.estado_alistamiento === 'listo_para_retirar' ? '🚚 Asignar Conductor' : '🔧 Preparar' }}
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal de Preparación de Alistamiento -->
        <div
            v-if="vehiculoActivo"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 backdrop-blur-sm sm:p-4"
            @click.self="cerrarModal"
        >
            <div class="flex max-h-[94vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-start justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                                {{ vehiculoActivo.placa }}
                            </span>
                            <span
                                v-if="vehiculoActivo.categoria_ingreso === 'nuevos'"
                                class="rounded-full bg-emerald-500/20 px-2 py-0.5 text-[10px] font-bold text-emerald-200"
                            >
                                ✨ Categoría Nuevos
                            </span>
                            <span class="text-xs font-semibold text-gray-300">
                                {{ vehiculoActivo.patio_destino_nombre || vehiculoActivo.patio }} · {{ vehiculoActivo.color }}
                            </span>
                        </div>
                        <h3 class="mt-1 text-lg font-bold">
                            {{ vehiculoActivo.marca }} {{ vehiculoActivo.modelo }}<span v-if="vehiculoActivo.anio"> ({{ vehiculoActivo.anio }})</span>
                        </h3>
                    </div>
                    <button type="button" @click="cerrarModal" class="rounded-md p-1 text-gray-400 hover:bg-gray-800 hover:text-white">
                        ✕
                    </button>
                </div>

                <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4">
                    <!-- MODO A: ASIGNAR CONDUCTOR PARA RETIRO (LISTO PARA RETIRAR DESDE VALIDACIÓN) -->
                    <div
                        v-if="esListoParaRetirar"
                        class="space-y-4 rounded-xl border border-violet-300 bg-violet-50/60 p-5"
                    >
                        <div>
                            <h4 class="text-base font-extrabold text-violet-950">
                                🚚 Listo para Retirar — Asignar Conductor
                            </h4>
                            <p class="mt-1 text-xs text-violet-900/80">
                                Administración habilitó esta unidad para retiro. Selecciona el usuario con rol <strong>Conductor</strong> encargado de recoger el vehículo, levantar el checklist/fotos y entregarlo en Alistamiento.
                            </p>
                        </div>

                        <div class="grid grid-cols-1 gap-2 rounded-lg border border-violet-200 bg-white p-3 text-xs sm:grid-cols-2">
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-gray-400">Lugar de Retiro</span>
                                <span class="font-bold text-gray-900">📍 {{ vehiculoActivo.lugar_retiro || 'No especificado' }}</span>
                            </div>
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-gray-400">Proveedor</span>
                                <span class="font-bold text-gray-900">{{ vehiculoActivo.proveedor_nombre || 'No registrado' }}</span>
                            </div>
                        </div>

                        <div>
                            <label for="alistamiento-conductor-select" class="mb-1 block text-xs font-bold uppercase tracking-wide text-violet-950">
                                Usuario Conductor responsable del retiro *
                            </label>
                            <select
                                id="alistamiento-conductor-select"
                                v-model="asignarConductorForm.conductor_user_id"
                                required
                                class="w-full rounded-lg border-gray-300 bg-white text-sm font-semibold shadow-sm focus:border-violet-500 focus:ring-violet-500"
                            >
                                <option value="" disabled>Seleccione un Conductor...</option>
                                <option
                                    v-for="usr in usuariosConductor"
                                    :key="usr.id"
                                    :value="usr.id"
                                >
                                    {{ usr.name }} ({{ usr.email }})
                                </option>
                            </select>
                            <p v-if="!usuariosConductor.length" class="mt-1.5 text-xs font-semibold text-amber-700">
                                No hay usuarios con rol Conductor registrados todavía.
                            </p>
                            <p v-if="asignarConductorForm.errors.conductor_user_id" class="mt-1.5 text-xs font-bold text-red-600">
                                ⚠️ {{ asignarConductorForm.errors.conductor_user_id }}
                            </p>
                        </div>

                        <div>
                            <span class="mb-1.5 block text-xs font-bold uppercase tracking-wide text-violet-950">
                                Prioridad del retiro *
                            </span>
                            <div class="grid grid-cols-3 gap-2.5">
                                <button
                                    v-for="op in opcionesPrioridad"
                                    :key="op.valor"
                                    type="button"
                                    @click="asignarConductorForm.prioridad = op.valor"
                                    class="flex flex-col items-center rounded-lg border px-3 py-2.5 text-center transition"
                                    :class="
                                        asignarConductorForm.prioridad === op.valor
                                            ? op.claseActiva
                                            : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                                    "
                                >
                                    <span class="text-xs font-extrabold">{{ op.etiqueta }}</span>
                                    <span class="mt-0.5 text-[10px] opacity-80">{{ op.subtitulo }}</span>
                                </button>
                            </div>
                            <p v-if="asignarConductorForm.errors.prioridad" class="mt-1.5 text-xs font-bold text-red-600">
                                ⚠️ {{ asignarConductorForm.errors.prioridad }}
                            </p>
                        </div>
                    </div>

                    <!-- MODO B: PREPARACIÓN TÉCNICA Y ASIGNACIÓN DE PATIO (YA ENTREGADO A ALISTAMIENTO) -->
                    <template v-else>
                    <!-- Resumen compacto de solo lectura de la entrega del Conductor -->
                    <ResumenRecepcionConductor
                        v-if="vehiculoActivo.conductor_nombre || (vehiculoActivo.fotos_recepcion?.length || 0) > 0 || vehiculoActivo.fecha_recepcion_fisica || vehiculoActivo.tipo_checklist"
                        :vehiculo="vehiculoActivo"
                        :etiquetas-llanta="etiquetasLlanta"
                    />

                    <!-- Asignación obligatoria de Patio Destino para Inventario -->
                    <div class="rounded-xl border border-amber-300 bg-amber-50/50 p-4">
                        <label for="alistamiento-patio-destino" class="mb-1 block text-xs font-bold uppercase tracking-wide text-amber-950">
                            🏢 Patio Destino en Inventario *
                        </label>
                        <p class="mb-2 text-[11px] text-amber-900/80">
                            Selecciona el patio físico definitivo al que se enviará el vehículo cuando quede <strong>Disponible</strong> para la venta.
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
                                {{ patio.nombre }}
                            </option>
                        </select>
                        <p v-if="form.errors.id_patio" class="mt-1.5 text-xs font-bold text-red-600">
                            ⚠️ {{ form.errors.id_patio }}
                        </p>
                    </div>

                    <!-- Checklist Técnico de Alistamiento -->
                    <div class="flex items-center justify-between">
                        <div>
                            <h4 class="text-sm font-bold text-gray-900">
                                Checklist de Preparación para la Venta
                            </h4>
                            <p class="text-xs text-gray-500">
                                {{ itemsMarcadosCount }} de {{ totalItems }} puntos verificados.
                            </p>
                        </div>
                        <button
                            type="button"
                            @click="marcarTodos"
                            class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-800 hover:bg-emerald-100"
                        >
                            ✓ Marcar todos
                        </button>
                    </div>

                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <label
                            v-for="item in checklistCatalogo"
                            :key="item.clave"
                            class="flex cursor-pointer items-center gap-2.5 rounded-lg border p-3 text-xs font-semibold transition"
                            :class="
                                form.checklist[item.clave]
                                    ? 'border-emerald-300 bg-emerald-50/70 text-emerald-900'
                                    : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                            "
                        >
                            <input
                                v-model="form.checklist[item.clave]"
                                type="checkbox"
                                class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                            />
                            <span>{{ item.etiqueta }}</span>
                        </label>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-600">
                            Observaciones de Alistamiento
                        </label>
                        <textarea
                            v-model="form.observaciones"
                            rows="3"
                            maxlength="2000"
                            placeholder="Registra trabajos de mecánica, pintura, lavado o detalles listos para exhibición..."
                            class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    </template>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                    <button
                        type="button"
                        @click="cerrarModal"
                        :disabled="form.processing || asignarConductorForm.processing"
                        class="rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                    >
                        Cerrar
                    </button>
                    <div v-if="esListoParaRetirar">
                        <button
                            type="button"
                            @click="asignarConductor"
                            :disabled="asignarConductorForm.processing || !asignarConductorForm.conductor_user_id"
                            class="rounded-lg bg-violet-700 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-violet-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ asignarConductorForm.processing ? 'Asignando...' : '🚚 Asignar Conductor para Retiro' }}
                        </button>
                    </div>
                    <div v-else class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            @click="guardarAvance"
                            :disabled="form.processing"
                            class="rounded-lg border border-amber-400 bg-amber-50 px-4 py-2 text-xs font-bold text-amber-900 shadow-sm hover:bg-amber-100 disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : '💾 Guardar avance' }}
                        </button>
                        <button
                            type="button"
                            @click="finalizarAlistamiento"
                            :disabled="form.processing || !form.id_patio"
                            :title="!form.id_patio ? 'Selecciona primero el patio destino para enviar a Inventario' : 'Finalizar alistamiento y enviar a Inventario'"
                            class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ form.processing ? 'Procesando...' : '✅ Aprobar y Enviar a Inventario' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
