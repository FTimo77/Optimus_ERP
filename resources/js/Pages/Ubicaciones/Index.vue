<script setup>
import Modal from '@/Components/Modal.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    movimientos: {
        type: Array,
        default: () => [],
    },
    vehiculos: {
        type: Array,
        default: () => [],
    },
    patios: {
        type: Array,
        default: () => [],
    },
    responsablesTraslado: {
        type: Array,
        default: () => [],
    },
    permisosUsuario: {
        type: Object,
        default: () => ({
            es_gestor: false,
            es_admin: false,
            es_jefe_alistamiento: false,
            es_jefe_patio: false,
            patios_a_cargo_ids: [],
        }),
    },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success ?? null);
const erroresGlobales = computed(() => page.props.errors ?? {});

const pestanaEstado = ref('pendiente_aprobacion');
const busqueda = ref('');
const procesandoId = ref(null);

// Modal Solicitar Movimiento
const modalSolicitudAbierto = ref(false);
const modoDestino = ref('patio_bodega'); // 'patio_bodega' | 'proveedor_servicio'

const formSolicitud = useForm({
    vehiculo_id: '',
    ubicacion_destino_tipo: 'patio',
    ubicacion_destino_id: '',
    ubicacion_destino_nombre: '',
    proveedor_nombre: '',
    tipo_servicio: '',
    responsable_traslado_id: '',
    motivo: '',
    observaciones: '',
});

// Modal Rechazar Movimiento
const movimientoRechazar = ref(null);
const formRechazo = useForm({
    observaciones: '',
});

const contadores = computed(() => {
    const lista = props.movimientos || [];
    return {
        pendiente_aprobacion: lista.filter((m) => m.estado === 'pendiente_aprobacion').length,
        autorizado_en_traslado: lista.filter((m) => m.estado === 'autorizado_en_traslado').length,
        completado: lista.filter((m) => m.estado === 'completado').length,
        todos: lista.length,
    };
});

const movimientosFiltrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return (props.movimientos || []).filter((mov) => {
        if (pestanaEstado.value !== 'todos' && mov.estado !== pestanaEstado.value) {
            return false;
        }
        if (!q) return true;

        const texto = [
            mov.vehiculo_id,
            mov.marca,
            mov.modelo,
            mov.ubicacion_origen_nombre,
            mov.ubicacion_destino_nombre,
            mov.responsable_traslado_nombre,
            mov.solicitante_nombre,
            mov.motivo,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return texto.includes(q);
    });
});

const vehiculoSeleccionado = computed(
    () => props.vehiculos.find((v) => v.id_vehiculo === formSolicitud.vehiculo_id) ?? null,
);

const vistaPreviaDestinoProveedor = computed(() => {
    const prov = String(formSolicitud.proveedor_nombre || '').trim();
    const srv = String(formSolicitud.tipo_servicio || '').trim();
    if (prov && srv) return `${prov} - ${srv}`;
    return String(formSolicitud.ubicacion_destino_nombre || '').trim();
});

const abrirModalSolicitud = () => {
    formSolicitud.reset();
    formSolicitud.clearErrors();
    modoDestino.value = 'patio_bodega';
    formSolicitud.ubicacion_destino_tipo = 'patio';
    modalSolicitudAbierto.value = true;
};

const cerrarModalSolicitud = () => {
    if (formSolicitud.processing) return;
    modalSolicitudAbierto.value = false;
};

const enviarSolicitud = () => {
    if (modoDestino.value === 'patio_bodega') {
        const patioSel = props.patios.find((p) => Number(p.id_patio) === Number(formSolicitud.ubicacion_destino_id));
        formSolicitud.ubicacion_destino_tipo = patioSel?.tipo === 'bodega' ? 'bodega' : 'patio';
        formSolicitud.ubicacion_destino_nombre = patioSel?.nombre || '';
        formSolicitud.proveedor_nombre = '';
        formSolicitud.tipo_servicio = '';
    } else {
        formSolicitud.ubicacion_destino_tipo = 'proveedor_servicio';
        formSolicitud.ubicacion_destino_id = '';
        formSolicitud.ubicacion_destino_nombre = vistaPreviaDestinoProveedor.value;
    }

    formSolicitud.post(route('ubicaciones.movimientos.store'), {
        preserveScroll: true,
        onSuccess: () => {
            modalSolicitudAbierto.value = false;
            pestanaEstado.value = 'pendiente_aprobacion';
        },
    });
};

const autorizarMovimiento = (mov) => {
    if (procesandoId.value) return;
    procesandoId.value = mov.id;

    router.post(
        route('ubicaciones.movimientos.autorizar', mov.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                procesandoId.value = null;
            },
        },
    );
};

const abrirModalRechazo = (mov) => {
    movimientoRechazar.value = mov;
    formRechazo.reset();
    formRechazo.clearErrors();
};

const confirmarRechazo = () => {
    if (!movimientoRechazar.value || formRechazo.processing) return;

    formRechazo.post(route('ubicaciones.movimientos.rechazar', movimientoRechazar.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            movimientoRechazar.value = null;
        },
    });
};

const confirmarLlegada = (mov) => {
    if (procesandoId.value) return;
    procesandoId.value = mov.id;

    router.post(
        route('ubicaciones.movimientos.completar', mov.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                procesandoId.value = null;
            },
        },
    );
};

const etiquetaEstado = (estado) =>
    ({
        pendiente_aprobacion: 'Pendiente aprobación',
        autorizado_en_traslado: 'Autorizado / En traslado',
        completado: 'Completado',
        rechazado: 'Rechazado',
    })[estado] || estado;

const claseBadgeEstado = (estado) => {
    if (estado === 'pendiente_aprobacion') return 'border-amber-300 bg-amber-100 text-amber-950';
    if (estado === 'autorizado_en_traslado') return 'border-sky-300 bg-sky-100 text-sky-950';
    if (estado === 'completado') return 'border-emerald-300 bg-emerald-100 text-emerald-950';
    return 'border-red-300 bg-red-100 text-red-950';
};

const etiquetaAutorizador = (rol) =>
    rol === 'jefe_patio' ? 'Jefe de Patio' : 'Jefe de Alistamiento';

const etiquetaTipoUbicacion = (tipo) =>
    ({
        patio: 'Patio',
        bodega: 'Bodega',
        proveedor_servicio: 'Proveedor',
    })[tipo] || tipo;
</script>

<template>
    <Head title="Ubicaciones y Movimientos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        📍 Gestión de Ubicación Física y Movimientos de Vehículos
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-600">
                        Trazabilidad completa (Origen → Destino), aprobaciones por rol y seguimiento de traslados entre Patios, Bodegas y Proveedores de Servicio.
                    </p>
                </div>

                <button
                    v-if="permisosUsuario.es_gestor"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                    @click="abrirModalSolicitud"
                >
                    <span>+ Solicitar Movimiento</span>
                </button>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <!-- Flash y Errores -->
                <div
                    v-if="flashSuccess"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 shadow-2xs"
                >
                    ✓ {{ flashSuccess }}
                </div>

                <div
                    v-if="Object.keys(erroresGlobales).length > 0 && !modalSolicitudAbierto && !movimientoRechazar"
                    class="rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-xs text-red-900 shadow-2xs"
                >
                    <p class="font-extrabold">Error al procesar la acción:</p>
                    <ul class="mt-1 list-inside list-disc font-semibold">
                        <li v-for="(err, k) in erroresGlobales" :key="k">{{ err }}</li>
                    </ul>
                </div>

                <!-- Pestañas de filtro rápido + Buscador -->
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-3 shadow-2xs">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-extrabold transition"
                            :class="
                                pestanaEstado === 'pendiente_aprobacion'
                                    ? 'bg-gray-900 text-yellow-400'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="pestanaEstado = 'pendiente_aprobacion'"
                        >
                            Pendientes de aprobación ({{ contadores.pendiente_aprobacion }})
                        </button>
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-extrabold transition"
                            :class="
                                pestanaEstado === 'autorizado_en_traslado'
                                    ? 'bg-gray-900 text-yellow-400'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="pestanaEstado = 'autorizado_en_traslado'"
                        >
                            En traslado ({{ contadores.autorizado_en_traslado }})
                        </button>
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-extrabold transition"
                            :class="
                                pestanaEstado === 'completado'
                                    ? 'bg-gray-900 text-yellow-400'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="pestanaEstado = 'completado'"
                        >
                            Completados ({{ contadores.completado }})
                        </button>
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 text-xs font-extrabold transition"
                            :class="
                                pestanaEstado === 'todos'
                                    ? 'bg-gray-900 text-yellow-400'
                                    : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                            "
                            @click="pestanaEstado = 'todos'"
                        >
                            Todos ({{ contadores.todos }})
                        </button>
                    </div>

                    <input
                        v-model="busqueda"
                        type="search"
                        placeholder="Buscar placa, origen, destino o responsable..."
                        class="w-full rounded-lg border-gray-300 py-1.5 text-xs sm:w-72"
                    />
                </div>

                <!-- Tabla Principal de Movimientos -->
                <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-xs">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-yellow-400">
                                <tr>
                                    <th class="px-4 py-3 text-left font-extrabold uppercase">Vehículo / Placa</th>
                                    <th class="px-4 py-3 text-left font-extrabold uppercase">Trayecto (Origen → Destino)</th>
                                    <th class="px-4 py-3 text-left font-extrabold uppercase">Responsable traslado</th>
                                    <th class="px-4 py-3 text-left font-extrabold uppercase">Autorizador requerido</th>
                                    <th class="px-4 py-3 text-center font-extrabold uppercase">Estado</th>
                                    <th class="px-4 py-3 text-left font-extrabold uppercase">Fecha</th>
                                    <th class="px-4 py-3 text-right font-extrabold uppercase">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr v-if="movimientosFiltrados.length === 0">
                                    <td colspan="7" class="px-4 py-10 text-center text-sm text-gray-500">
                                        No hay movimientos registrados en esta vista.
                                    </td>
                                </tr>

                                <tr
                                    v-for="mov in movimientosFiltrados"
                                    :key="mov.id"
                                    class="hover:bg-gray-50/70"
                                >
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <div class="flex items-center gap-2">
                                            <span class="rounded bg-gray-900 px-2 py-0.5 font-mono text-xs font-black text-yellow-400">
                                                {{ mov.vehiculo_id }}
                                            </span>
                                            <span class="font-bold text-gray-900">
                                                {{ mov.marca }} {{ mov.modelo }}
                                            </span>
                                        </div>
                                        <p class="mt-0.5 text-[11px] text-gray-500">
                                            Estado: {{ mov.estado_vehiculo }}
                                            <span v-if="mov.anio"> · {{ mov.anio }}</span>
                                        </p>
                                    </td>

                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5 font-bold text-gray-900">
                                            <span class="rounded bg-gray-100 px-2 py-0.5 text-[11px]">
                                                {{ mov.ubicacion_origen_nombre }}
                                            </span>
                                            <span class="text-gray-400">→</span>
                                            <span
                                                class="rounded px-2 py-0.5 text-[11px]"
                                                :class="
                                                    mov.ubicacion_destino_tipo === 'proveedor_servicio'
                                                        ? 'bg-indigo-100 text-indigo-950'
                                                        : mov.ubicacion_destino_tipo === 'bodega'
                                                          ? 'bg-amber-100 text-amber-950'
                                                          : 'bg-emerald-100 text-emerald-950'
                                                "
                                            >
                                                {{ mov.ubicacion_destino_nombre }}
                                            </span>
                                        </div>
                                        <p class="mt-0.5 text-[10px] text-gray-500">
                                            {{ etiquetaTipoUbicacion(mov.ubicacion_origen_tipo) }} → {{ etiquetaTipoUbicacion(mov.ubicacion_destino_tipo) }}
                                            <span v-if="mov.motivo"> · {{ mov.motivo }}</span>
                                        </p>
                                    </td>

                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span class="font-bold text-gray-900">
                                            {{ mov.responsable_traslado_nombre || 'Por asignar' }}
                                        </span>
                                        <p class="text-[10px] text-gray-500">
                                            Solicitó: {{ mov.solicitante_nombre || '—' }}
                                        </p>
                                    </td>

                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span
                                            class="inline-flex rounded-full border px-2 py-0.5 text-[10px] font-extrabold"
                                            :class="
                                                mov.rol_autorizador_requerido === 'jefe_patio'
                                                    ? 'border-yellow-300 bg-yellow-50 text-yellow-900'
                                                    : 'border-indigo-200 bg-indigo-50 text-indigo-900'
                                            "
                                        >
                                            {{ etiquetaAutorizador(mov.rol_autorizador_requerido) }}
                                        </span>
                                        <p v-if="mov.autorizador_nombre" class="mt-0.5 text-[10px] text-gray-500">
                                            {{ mov.estado === 'rechazado' ? 'Rechazó' : 'Autorizó' }}: {{ mov.autorizador_nombre }}
                                        </p>
                                    </td>

                                    <td class="whitespace-nowrap px-4 py-3 text-center">
                                        <span
                                            class="inline-flex rounded-full border px-2.5 py-0.5 text-[11px] font-extrabold"
                                            :class="claseBadgeEstado(mov.estado)"
                                        >
                                            {{ etiquetaEstado(mov.estado) }}
                                        </span>
                                        <p
                                            v-if="mov.estado === 'rechazado' && mov.observaciones"
                                            class="mt-1 max-w-[180px] truncate text-[10px] text-red-700"
                                            :title="mov.observaciones"
                                        >
                                            {{ mov.observaciones }}
                                        </p>
                                    </td>

                                    <td class="whitespace-nowrap px-4 py-3 text-[11px] text-gray-600">
                                        <div>Sol.: {{ mov.fecha_solicitud || '—' }}</div>
                                        <div v-if="mov.fecha_autorizacion" class="text-[10px] text-sky-700">
                                            Aut.: {{ mov.fecha_autorizacion }}
                                        </div>
                                        <div v-if="mov.fecha_entrega" class="text-[10px] font-bold text-emerald-700">
                                            Ent.: {{ mov.fecha_entrega }}
                                        </div>
                                    </td>

                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <div class="inline-flex items-center gap-1.5">
                                            <button
                                                v-if="mov.puede_autorizar"
                                                type="button"
                                                :disabled="procesandoId === mov.id"
                                                class="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-[11px] font-extrabold text-white shadow-2xs hover:bg-emerald-700 disabled:opacity-50"
                                                @click="autorizarMovimiento(mov)"
                                            >
                                                ✓ Autorizar
                                            </button>
                                            <button
                                                v-if="mov.puede_autorizar"
                                                type="button"
                                                :disabled="procesandoId === mov.id"
                                                class="rounded-lg border border-red-300 bg-red-50 px-2.5 py-1.5 text-[11px] font-extrabold text-red-800 hover:bg-red-100 disabled:opacity-50"
                                                @click="abrirModalRechazo(mov)"
                                            >
                                                ✕ Rechazar
                                            </button>
                                            <button
                                                v-if="mov.puede_completar"
                                                type="button"
                                                :disabled="procesandoId === mov.id"
                                                class="rounded-lg bg-gray-900 px-3 py-1.5 text-[11px] font-extrabold text-yellow-400 shadow-2xs hover:bg-gray-800 disabled:opacity-50"
                                                @click="confirmarLlegada(mov)"
                                            >
                                                📦 Confirmar llegada
                                            </button>
                                            <span
                                                v-if="!mov.puede_autorizar && !mov.puede_completar"
                                                class="text-[11px] text-gray-400"
                                            >
                                                —
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL: SOLICITAR MOVIMIENTO -->
        <Modal :show="modalSolicitudAbierto" max-width="lg" @close="cerrarModalSolicitud">
            <form class="p-5" @submit.prevent="enviarSolicitud">
                <div class="flex items-center justify-between border-b border-gray-200 pb-3">
                    <div>
                        <h3 class="text-base font-extrabold text-gray-900">
                            📍 Solicitar Movimiento de Vehículo
                        </h3>
                        <p class="text-xs text-gray-500">
                            El origen se detecta automáticamente desde la ubicación actual del vehículo.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        @click="cerrarModalSolicitud"
                    >
                        Cerrar
                    </button>
                </div>

                <div
                    v-if="Object.keys(formSolicitud.errors).length > 0"
                    class="mt-3 rounded-lg border border-red-300 bg-red-50 p-3 text-xs font-semibold text-red-800"
                >
                    <p v-for="(err, k) in formSolicitud.errors" :key="k">{{ err }}</p>
                </div>

                <div class="mt-4 space-y-3.5 text-xs">
                    <!-- Vehículo -->
                    <div>
                        <label class="block font-extrabold text-gray-700">Vehículo / Placa *</label>
                        <select
                            v-model="formSolicitud.vehiculo_id"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                        >
                            <option value="" disabled>Seleccione un vehículo...</option>
                            <option
                                v-for="v in vehiculos"
                                :key="v.id_vehiculo"
                                :value="v.id_vehiculo"
                            >
                                {{ v.id_vehiculo }} — {{ v.marca }} {{ v.modelo }} ({{ v.estado }}) · Actual: {{ v.ubicacion_actual_nombre }}
                            </option>
                        </select>
                    </div>

                    <!-- Ubicación Origen detectada automáticamente -->
                    <div
                        v-if="vehiculoSeleccionado"
                        class="rounded-xl border border-amber-200 bg-amber-50/70 p-3"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <span class="text-[10px] font-extrabold uppercase text-amber-900">
                                    Ubicación Actual (Origen)
                                </span>
                                <p class="text-sm font-black text-gray-900">
                                    {{ vehiculoSeleccionado.ubicacion_actual_nombre }}
                                    <span class="ms-1 text-xs font-semibold text-gray-600">
                                        ({{ etiquetaTipoUbicacion(vehiculoSeleccionado.ubicacion_actual_tipo) }})
                                    </span>
                                </p>
                            </div>
                            <span class="rounded-full bg-gray-900 px-2.5 py-0.5 text-[10px] font-extrabold text-yellow-400">
                                Autoriza: {{ vehiculoSeleccionado.estado === 'Disponible' ? 'Jefe de Patio (Origen)' : 'Jefe de Alistamiento' }}
                            </span>
                        </div>
                    </div>

                    <!-- Tipo de Destino -->
                    <div>
                        <label class="block font-extrabold text-gray-700">Tipo de Destino *</label>
                        <div class="mt-1 grid grid-cols-2 gap-2">
                            <button
                                type="button"
                                class="rounded-lg border px-3 py-2 text-xs font-extrabold transition"
                                :class="
                                    modoDestino === 'patio_bodega'
                                        ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                "
                                @click="modoDestino = 'patio_bodega'"
                            >
                                🏢 Patio / Bodega
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border px-3 py-2 text-xs font-extrabold transition"
                                :class="
                                    modoDestino === 'proveedor_servicio'
                                        ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                "
                                @click="modoDestino = 'proveedor_servicio'"
                            >
                                🔧 Proveedor de Servicio
                            </button>
                        </div>
                    </div>

                    <!-- Destino Patio / Bodega -->
                    <div v-if="modoDestino === 'patio_bodega'">
                        <label class="block font-extrabold text-gray-700">Patio o Bodega Destino *</label>
                        <select
                            v-model="formSolicitud.ubicacion_destino_id"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                        >
                            <option value="" disabled>Seleccione destino...</option>
                            <option
                                v-for="p in patios"
                                :key="p.id_patio"
                                :value="p.id_patio"
                            >
                                {{ p.nombre }} ({{ p.tipo === 'bodega' ? 'Bodega' : p.tipo === 'alistamiento' ? 'Alistamiento' : 'Patio' }})
                            </option>
                        </select>
                    </div>

                    <!-- Destino Dinámico de Proveedor -->
                    <div v-else class="space-y-2 rounded-xl border border-indigo-200 bg-indigo-50/40 p-3">
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <div>
                                <label class="block font-bold text-indigo-950">Nombre del Proveedor *</label>
                                <input
                                    v-model="formSolicitud.proveedor_nombre"
                                    type="text"
                                    required
                                    placeholder="Ej. Taller Pérez"
                                    class="mt-1 w-full rounded-lg border-gray-300 bg-white text-xs"
                                />
                            </div>
                            <div>
                                <label class="block font-bold text-indigo-950">Servicio *</label>
                                <input
                                    v-model="formSolicitud.tipo_servicio"
                                    type="text"
                                    required
                                    placeholder="Ej. Pintura, Lavandería, Mecánica"
                                    class="mt-1 w-full rounded-lg border-gray-300 bg-white text-xs"
                                />
                            </div>
                        </div>
                        <p v-if="vistaPreviaDestinoProveedor" class="text-[11px] font-bold text-indigo-900">
                            Destino generado: <span class="rounded bg-indigo-100 px-2 py-0.5">{{ vistaPreviaDestinoProveedor }}</span>
                        </p>
                    </div>

                    <!-- Responsable del Traslado -->
                    <div>
                        <label class="block font-extrabold text-gray-700">Responsable del traslado (Vendedor o Conductor) *</label>
                        <select
                            v-model="formSolicitud.responsable_traslado_id"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs font-semibold"
                        >
                            <option value="" disabled>Seleccione responsable...</option>
                            <option
                                v-for="resp in responsablesTraslado"
                                :key="resp.id"
                                :value="resp.id"
                            >
                                {{ resp.name }} ({{ (resp.roles || []).join(', ') }})
                            </option>
                        </select>
                    </div>

                    <!-- Motivo -->
                    <div>
                        <label class="block font-extrabold text-gray-700">Motivo / Observaciones (opcional)</label>
                        <textarea
                            v-model="formSolicitud.motivo"
                            rows="2"
                            placeholder="Ej. Traslado para exhibición en patio o ingreso a taller de pintura..."
                            class="mt-1 w-full rounded-lg border-gray-300 text-xs"
                        />
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2 border-t border-gray-200 pt-3">
                    <button
                        type="button"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        @click="cerrarModalSolicitud"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        :disabled="formSolicitud.processing"
                        class="rounded-lg bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-xs hover:bg-gray-800 disabled:opacity-50"
                    >
                        {{ formSolicitud.processing ? 'Enviando...' : 'Crear Solicitud de Movimiento' }}
                    </button>
                </div>
            </form>
        </Modal>

        <!-- MODAL: RECHAZAR MOVIMIENTO -->
        <Modal :show="movimientoRechazar !== null" max-width="md" @close="movimientoRechazar = null">
            <form class="p-5" @submit.prevent="confirmarRechazo">
                <h3 class="text-base font-extrabold text-gray-900">
                    ✕ Rechazar Solicitud de Movimiento
                </h3>
                <p v-if="movimientoRechazar" class="mt-1 text-xs text-gray-600">
                    Placa <strong>{{ movimientoRechazar.vehiculo_id }}</strong> ·
                    {{ movimientoRechazar.ubicacion_origen_nombre }} → {{ movimientoRechazar.ubicacion_destino_nombre }}
                </p>

                <div class="mt-3">
                    <label class="block text-xs font-extrabold text-gray-700">Motivo del rechazo *</label>
                    <textarea
                        v-model="formRechazo.observaciones"
                        rows="3"
                        required
                        placeholder="Indica por qué se rechaza este traslado..."
                        class="mt-1 w-full rounded-lg border-gray-300 text-xs"
                    />
                    <p v-if="formRechazo.errors.observaciones" class="mt-1 text-xs font-bold text-red-600">
                        {{ formRechazo.errors.observaciones }}
                    </p>
                </div>

                <div class="mt-4 flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        @click="movimientoRechazar = null"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        :disabled="formRechazo.processing"
                        class="rounded-lg bg-red-600 px-4 py-2 text-xs font-extrabold text-white hover:bg-red-700 disabled:opacity-50"
                    >
                        {{ formRechazo.processing ? 'Rechazando...' : 'Confirmar Rechazo' }}
                    </button>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
