<script setup>
import { formatearFecha } from '@/Composables/useInventarioVehiculos';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    patios: {
        type: Array,
        default: () => [],
    },
    usuarios: {
        type: Array,
        default: () => [],
    },
    usuarioActual: {
        type: Object,
        default: () => ({}),
    },
});

const info = computed(() => props.vehiculo?.herramientas_bodega ?? {
    estado_resumen: 'sin_herramientas',
    total_elementos: 0,
    en_bodega_count: 0,
    solicitudes_pendientes_bodega_count: 0,
    elementos: [],
    custodia_activa: null,
});

const elementos = computed(() => info.value.elementos ?? []);
const elementosEnBodega = computed(() => elementos.value.filter((el) => el.en_custodia));
const custodiaActiva = computed(() => info.value.custodia_activa ?? null);
const hayPendiente = computed(() => custodiaActiva.value?.estado === 'pendiente_recepcion');

const elementosEnSolicitudPendiente = computed(() => {
    if (!hayPendiente.value) return [];
    const ids = (custodiaActiva.value?.elementos_ids ?? []).map(Number);
    return elementos.value.filter((el) => ids.includes(Number(el.id)));
});

const mensajeExito = ref('');

// Formulario de solicitud desde Bodega -> Patio
const solicitudForm = useForm({
    elementos_ids: [],
    usuario_recepcion_id: '',
    patio_destino_id: props.vehiculo?.id_patio ?? '',
    observacion: '',
});

// Formulario de confirmación de recepción física en Patio (checklist individual)
const recepcionForm = useForm({
    elementos_recibidos_ids: [],
    observacion_recepcion: '',
});

watch(
    () => [props.vehiculo?.id_vehiculo, elementosEnBodega.value.map((e) => e.id).join(',')],
    () => {
        solicitudForm.elementos_ids = elementosEnBodega.value.map((e) => e.id);
        solicitudForm.patio_destino_id = props.vehiculo?.id_patio ?? props.usuarioActual?.id_patio ?? '';
    },
    { immediate: true },
);

watch(
    () => [custodiaActiva.value?.id, custodiaActiva.value?.estado],
    () => {
        if (hayPendiente.value) {
            recepcionForm.elementos_recibidos_ids = elementosEnSolicitudPendiente.value.map((e) => e.id);
            recepcionForm.observacion_recepcion = '';
        }
    },
    { immediate: true },
);

const puedeConfirmarRecepcion = computed(() => {
    if (!hayPendiente.value) return false;
    const receptorId = custodiaActiva.value?.usuario_recepcion_id;
    if (!receptorId) return true;
    return (
        Number(receptorId) === Number(props.usuarioActual?.id)
        || Boolean(props.usuarioActual?.es_admin)
        || Boolean(props.usuarioActual?.es_jefe_patio)
        || Boolean(props.usuarioActual?.es_administrativo)
        || Boolean(props.usuarioActual?.puede_gestionar_patio)
    );
});

const seleccionarTodasDisponibles = () => {
    solicitudForm.elementos_ids = elementosEnBodega.value.map((e) => e.id);
};

const enviarSolicitud = () => {
    if (solicitudForm.processing || solicitudForm.elementos_ids.length === 0) return;

    mensajeExito.value = '';
    solicitudForm.post(route('vehiculos.herramientas.solicitar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            solicitudForm.observacion = '';
            solicitudForm.clearErrors();
            mensajeExito.value = 'Solicitud de entrega-recepción de herramientas enviada correctamente.';
        },
    });
};

const confirmarRecepcion = () => {
    if (
        recepcionForm.processing
        || !custodiaActiva.value?.id
        || recepcionForm.elementos_recibidos_ids.length === 0
    ) {
        return;
    }

    mensajeExito.value = '';
    recepcionForm.patch(
        route('vehiculos.herramientas.recibir', [props.vehiculo.id_vehiculo, custodiaActiva.value.id]),
        {
            preserveScroll: true,
            onSuccess: () => {
                recepcionForm.clearErrors();
                mensajeExito.value = 'Recepción física de herramientas confirmada en Patio y asentada en Bodega y Kardex.';
            },
        },
    );
};

const badgeResumen = computed(() => {
    const map = {
        sin_herramientas: {
            texto: 'Sin herramientas en Bodega',
            clases: 'bg-gray-100 text-gray-600 border border-gray-300',
        },
        sin_solicitar: {
            texto: 'Sin solicitar (En Bodega)',
            clases: 'bg-sky-50 text-sky-900 border border-sky-300',
        },
        pendiente_recepcion: {
            texto: 'Pendiente de recepción en Patio',
            clases: 'bg-amber-100 text-amber-900 border border-amber-300',
        },
        recibido: {
            texto: 'Recibido / Confirmado en Patio',
            clases: 'bg-emerald-100 text-emerald-800 border border-emerald-300',
        },
    };
    return map[info.value.estado_resumen] || map.sin_herramientas;
});

const badgeEstadoFisico = (estado) => {
    if (estado === 'Bueno') return 'bg-emerald-50 text-emerald-800 border border-emerald-200';
    if (estado === 'Regular') return 'bg-amber-50 text-amber-800 border border-amber-200';
    return 'bg-red-50 text-red-800 border border-red-200';
};
</script>

<template>
    <section class="overflow-hidden rounded-lg border border-gray-200 bg-white">
        <!-- Cabecera -->
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <div>
                <h4 class="text-sm font-bold uppercase tracking-wide text-gray-800">
                    D. Entrega - Recepción de Herramientas y Accesorios (Bodega → Patio)
                </h4>
                <p class="text-xs text-gray-500">
                    Herramientas vinculadas a esta placa recibidas en <strong>Bodega</strong> desde el Conductor. Al confirmar recepción en Patio se actualiza Bodega y Kardex.
                </p>
            </div>
            <span
                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-bold"
                :class="badgeResumen.clases"
            >
                {{ badgeResumen.texto }}
            </span>
        </div>

        <!-- Flash local -->
        <div
            v-if="mensajeExito"
            role="status"
            class="flex items-center justify-between gap-2 border-b border-emerald-200 bg-emerald-50 px-4 py-2 text-xs font-semibold text-emerald-800"
        >
            <span>✅ {{ mensajeExito }}</span>
            <button type="button" class="text-emerald-700 hover:text-emerald-900" @click="mensajeExito = ''">✕</button>
        </div>

        <!-- Sin herramientas registradas en Bodega -->
        <div v-if="elementos.length === 0" class="px-4 py-5 text-center text-xs text-gray-500">
            <p class="font-semibold text-gray-700">
                Sin herramientas registradas en Bodega para esta placa.
            </p>
            <p v-if="info.solicitudes_pendientes_bodega_count > 0" class="mt-1 text-amber-700">
                ⏳ Existen {{ info.solicitudes_pendientes_bodega_count }} solicitud(es) del Conductor pendientes de ingreso en el módulo de <strong>Bodega</strong>.
            </p>
        </div>

        <template v-else>
            <!-- Tabla de herramientas de esta placa -->
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-xs">
                    <thead class="bg-gray-100 text-left font-semibold uppercase tracking-wide text-gray-600">
                        <tr>
                            <th class="px-4 py-2.5">Herramienta / Accesorio</th>
                            <th class="px-4 py-2.5">Cant.</th>
                            <th class="px-4 py-2.5">Estado Físico</th>
                            <th class="px-4 py-2.5">Ubicación Actual</th>
                            <th class="px-4 py-2.5">Custodia</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-for="el in elementos" :key="el.id">
                            <td class="px-4 py-2.5 font-semibold text-gray-900">
                                {{ el.nombre }}
                                <span v-if="el.ubicacion_bodega" class="block text-[11px] font-normal text-gray-500">
                                    Estante Bodega: {{ el.ubicacion_bodega }}
                                </span>
                            </td>
                            <td class="px-4 py-2.5 font-bold text-gray-800">x{{ el.cantidad }}</td>
                            <td class="px-4 py-2.5">
                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="badgeEstadoFisico(el.estado_fisico)">
                                    {{ el.estado_fisico }}
                                </span>
                            </td>
                            <td class="px-4 py-2.5 font-semibold text-gray-800">
                                {{ el.ubicacion_actual }}
                            </td>
                            <td class="px-4 py-2.5">
                                <span
                                    v-if="el.en_custodia"
                                    class="rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-800"
                                >
                                    📦 En Bodega
                                </span>
                                <span
                                    v-else
                                    class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-800"
                                >
                                    ✓ Recibido en Patio
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Estado 1: Solicitud pendiente de confirmación en Patio -->
            <div v-if="hayPendiente" class="space-y-3 border-t border-amber-200 bg-amber-50/60 p-4 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-bold uppercase tracking-wide text-amber-950">
                            ⏳ Solicitud Pendiente de Recepción Física en Patio
                        </p>
                        <p class="text-[11px] text-amber-900">
                            Solicitó: <strong>{{ custodiaActiva.usuario_entrega || 'Usuario' }}</strong>
                            · Receptor asignado: <strong>{{ custodiaActiva.usuario_recepcion || 'Cualquier Jefe de Patio' }}</strong>
                            <span v-if="custodiaActiva.patio_destino"> · Patio destino: <strong>{{ custodiaActiva.patio_destino }}</strong></span>
                            <span v-if="custodiaActiva.solicitado_en"> · {{ formatearFecha(custodiaActiva.solicitado_en) }}</span>
                        </p>
                        <p v-if="custodiaActiva.observacion" class="mt-0.5 italic text-amber-900">
                            "{{ custodiaActiva.observacion }}"
                        </p>
                    </div>
                </div>

                <form v-if="puedeConfirmarRecepcion" class="space-y-3" @submit.prevent="confirmarRecepcion">
                    <div
                        v-if="Object.keys(recepcionForm.errors).length > 0"
                        class="rounded border border-red-300 bg-red-50 px-3 py-2 text-red-700"
                    >
                        <p v-for="(err, k) in recepcionForm.errors" :key="k">{{ err }}</p>
                    </div>

                    <div>
                        <p class="mb-1.5 text-[11px] font-bold text-gray-800">
                            Checklist de recepción física (marca las herramientas que recibes conforme):
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <label
                                v-for="el in elementosEnSolicitudPendiente"
                                :key="el.id"
                                class="inline-flex cursor-pointer items-center gap-2 rounded-lg border bg-white px-3 py-1.5 text-xs font-semibold shadow-sm"
                                :class="recepcionForm.elementos_recibidos_ids.includes(el.id) ? 'border-emerald-400 text-emerald-900' : 'border-gray-300 text-gray-600'"
                            >
                                <input
                                    v-model="recepcionForm.elementos_recibidos_ids"
                                    type="checkbox"
                                    :value="el.id"
                                    class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                                />
                                <span>{{ el.nombre }} (x{{ el.cantidad }} · {{ el.estado_fisico }})</span>
                            </label>
                        </div>
                    </div>

                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <input
                            v-model="recepcionForm.observacion_recepcion"
                            type="text"
                            placeholder="Observación de recepción física en patio (opcional)..."
                            class="flex-1 rounded-md border-gray-300 text-xs shadow-sm focus:border-emerald-500 focus:ring-emerald-500"
                        />
                        <button
                            type="submit"
                            :disabled="recepcionForm.processing || recepcionForm.elementos_recibidos_ids.length === 0"
                            class="rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ recepcionForm.processing ? 'Confirmando...' : '✓ Confirmar Recepción Física en Patio' }}
                        </button>
                    </div>
                </form>
            </div>

            <!-- Estado 2: Todas las herramientas ya fueron recibidas en Patio -->
            <div
                v-else-if="elementosEnBodega.length === 0"
                class="border-t border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800"
            >
                ✅ Todas las herramientas de esta placa fueron entregadas y confirmadas en Patio.
                <span v-if="custodiaActiva?.recibido_en" class="font-normal text-emerald-700">
                    (Recibido por {{ custodiaActiva.usuario_recepcion || 'Patio' }} el {{ formatearFecha(custodiaActiva.recibido_en) }})
                </span>
            </div>

            <!-- Estado 3: Herramientas en Bodega listas para solicitar Entrega-Recepción -->
            <form
                v-else
                class="space-y-3 border-t border-gray-200 bg-gray-50 p-4 text-xs"
                @submit.prevent="enviarSolicitud"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="font-bold uppercase tracking-wide text-gray-800">
                        Solicitar Entrega - Recepción de Herramientas (Bodega → Patio)
                    </p>
                    <button
                        type="button"
                        class="font-semibold text-indigo-700 hover:text-indigo-900"
                        @click="seleccionarTodasDisponibles"
                    >
                        Seleccionar todas en Bodega
                    </button>
                </div>

                <div
                    v-if="Object.keys(solicitudForm.errors).length > 0"
                    class="rounded border border-red-300 bg-red-50 px-3 py-2 text-red-700"
                >
                    <p v-for="(err, k) in solicitudForm.errors" :key="k">{{ err }}</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <label
                        v-for="el in elementosEnBodega"
                        :key="el.id"
                        class="inline-flex cursor-pointer items-center gap-2 rounded-lg border bg-white px-3 py-1.5 font-semibold"
                        :class="solicitudForm.elementos_ids.includes(el.id) ? 'border-indigo-400 text-indigo-900' : 'border-gray-300 text-gray-700'"
                    >
                        <input
                            v-model="solicitudForm.elementos_ids"
                            type="checkbox"
                            :value="el.id"
                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span>{{ el.nombre }} (x{{ el.cantidad }} · {{ el.estado_fisico }})</span>
                    </label>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700">Usuario Receptor (Jefe de Patio)</label>
                        <select
                            v-model="solicitudForm.usuario_recepcion_id"
                            class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        >
                            <option value="">Cualquier Jefe de Patio / Receptor</option>
                            <option v-for="u in usuarios" :key="u.id" :value="u.id">
                                {{ u.name }}<span v-if="u.patio?.nombre"> ({{ u.patio.nombre }})</span>
                            </option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700">Patio Destino</label>
                        <select
                            v-model="solicitudForm.patio_destino_id"
                            class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        >
                            <option value="">Patio actual del vehículo</option>
                            <option v-for="p in patios" :key="p.id_patio" :value="p.id_patio">
                                {{ p.nombre }}
                            </option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700">Observación (opcional)</label>
                        <input
                            v-model="solicitudForm.observacion"
                            type="text"
                            placeholder="Ej. Entregar juego completo para exhibición"
                            class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                </div>

                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="solicitudForm.processing || solicitudForm.elementos_ids.length === 0"
                        class="rounded-md bg-gray-900 px-4 py-2 text-xs font-bold text-yellow-400 shadow-sm hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ solicitudForm.processing ? 'Enviando...' : 'Solicitar Entrega - Recepción de Herramientas' }}
                    </button>
                </div>
            </form>
        </template>
    </section>
</template>
