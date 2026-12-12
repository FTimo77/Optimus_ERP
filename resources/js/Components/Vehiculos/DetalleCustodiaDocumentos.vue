<script setup>
import { formatearFecha, ITEMS_CUSTODIA } from '@/Composables/useInventarioVehiculos';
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

const entregaForm = useForm({
    items: [],
    usuario_recepcion_id: '',
    patio_destino_id: '',
    observacion: '',
    es_autosolicitud: false,
});

const recepcionForm = useForm({});
const custodiaProcesandoId = ref(null);
const mensajeExito = ref('');

watch(
    () => entregaForm.es_autosolicitud,
    (esAuto) => {
        if (esAuto) {
            entregaForm.usuario_recepcion_id = props.usuarioActual?.id ?? '';
            if (!entregaForm.patio_destino_id && props.usuarioActual?.id_patio) {
                entregaForm.patio_destino_id = props.usuarioActual.id_patio;
            }
        } else if (String(entregaForm.usuario_recepcion_id) === String(props.usuarioActual?.id ?? '')) {
            entregaForm.usuario_recepcion_id = '';
        }
    },
);

const todosDocumentosRecibidos = computed(() => {
    const lista = props.vehiculo?.custodia_actual || [];
    return lista.length > 0 && lista.every((registro) => registro.estado === 'recibido');
});

const controlFirmas = computed(() => props.vehiculo?.control_firmas_contrato ?? {
    tipo_contrato_nombre: props.vehiculo?.tipo_contrato_nombre || null,
    requiere_contrato_fisico: true,
    firma_nosotros: false,
    firma_proveedor: false,
    contrato_en_oficina: false,
    observacion_firmas: '',
    completo: false,
    faltantes: ['Firma de nosotros', 'Firma del proveedor', 'Posesión en oficina'],
});

const seleccionarPaqueteCompleto = () => {
    const disponibles = (props.vehiculo?.custodia_actual || [])
        .filter((c) => c.estado !== 'pendiente_recepcion')
        .map((c) => c.item);
    entregaForm.items = disponibles;
};

const enviarSolicitudEntrega = () => {
    if (entregaForm.processing || entregaForm.items.length === 0 || !entregaForm.patio_destino_id) {
        return;
    }

    mensajeExito.value = '';
    const fueAuto = entregaForm.es_autosolicitud;

    entregaForm.post(route('vehiculos.custodia.solicitar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            entregaForm.reset();
            entregaForm.clearErrors();
            mensajeExito.value = fueAuto
                ? 'Autosolicitud registrada y recibida directamente por ti.'
                : 'Solicitud de entrega-recepción enviada correctamente.';
        },
    });
};

const puedeConfirmarRecepcion = (registro) => {
    if (registro.estado !== 'pendiente_recepcion' || !registro.id_custodia) {
        return false;
    }
    if (!registro.usuario_recepcion_id) {
        return true;
    }
    return (
        Number(registro.usuario_recepcion_id) === Number(props.usuarioActual?.id)
        || Boolean(props.usuarioActual?.es_admin)
        || Boolean(props.usuarioActual?.es_administrativo)
    );
};

const marcarComoRecibido = (idCustodia) => {
    if (recepcionForm.processing || custodiaProcesandoId.value !== null) {
        return;
    }

    mensajeExito.value = '';
    custodiaProcesandoId.value = idCustodia;
    recepcionForm.clearErrors();

    recepcionForm.patch(route('vehiculos.custodia.recibir', [props.vehiculo.id_vehiculo, idCustodia]), {
        preserveScroll: true,
        onSuccess: () => {
            mensajeExito.value = 'Recepción confirmada correctamente.';
        },
        onFinish: () => {
            custodiaProcesandoId.value = null;
        },
    });
};

const estadoCustodiaTexto = (estado) => ({
    sin_asignar: 'Sin asignar',
    pendiente_recepcion: 'Pendiente de recepción',
    recibido: 'Recibido',
}[estado] || estado);

const estadoCustodiaClases = (estado) => ({
    sin_asignar: 'bg-gray-100 text-gray-600',
    pendiente_recepcion: 'bg-amber-100 text-amber-900 border border-amber-300',
    recibido: 'bg-green-100 text-green-800 border border-green-300',
}[estado] || 'bg-gray-100 text-gray-700');
</script>

<template>
    <section class="overflow-hidden rounded-lg border border-gray-200 bg-white">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <div>
                <h4 class="text-sm font-bold uppercase tracking-wide text-gray-800">
                    C. Entrega - Recepción de Documentos y Llaves por Patio
                </h4>
                <p class="text-xs text-gray-500">
                    Al confirmar como <strong>Recibido</strong> (o registrar una <strong>Autosolicitud</strong>), la custodia queda ligada automáticamente al <strong>patio destino</strong> seleccionado.
                </p>
            </div>
        </div>

        <div
            v-if="mensajeExito"
            role="status"
            class="flex items-center justify-between gap-2 border-b border-emerald-200 bg-emerald-50 px-4 py-2 text-xs font-semibold text-emerald-800"
        >
            <span>✅ {{ mensajeExito }}</span>
            <button type="button" class="text-emerald-700 hover:text-emerald-900" @click="mensajeExito = ''">✕</button>
        </div>

        <div
            v-if="recepcionForm.errors.custodia"
            role="alert"
            class="border-b border-red-200 bg-red-50 px-4 py-2 text-xs font-medium text-red-700"
        >
            {{ recepcionForm.errors.custodia }}
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-xs">
                <thead class="bg-gray-100 text-left font-semibold uppercase tracking-wide text-gray-600">
                    <tr>
                        <th class="px-4 py-2.5">Ítem</th>
                        <th class="px-4 py-2.5">Estado actual</th>
                        <th class="px-4 py-2.5">Entregó</th>
                        <th class="px-4 py-2.5">Recibió / Destinatario</th>
                        <th class="px-4 py-2.5">Fecha / Hora</th>
                        <th class="px-4 py-2.5">Patio actual</th>
                        <th class="px-4 py-2.5 text-right">Acción</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr v-for="registro in vehiculo.custodia_actual" :key="registro.item">
                        <td class="px-4 py-3 font-semibold text-gray-900">
                            {{ registro.etiqueta }}
                            <p v-if="registro.observacion" class="mt-0.5 text-[11px] font-normal italic text-gray-500">
                                "{{ registro.observacion }}"
                            </p>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span
                                :class="estadoCustodiaClases(registro.estado)"
                                class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold"
                            >
                                {{ estadoCustodiaTexto(registro.estado) }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-gray-700">
                            {{ registro.usuario_entrega || '—' }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-gray-700">
                            {{ registro.usuario_recepcion || (registro.estado === 'pendiente_recepcion' ? 'Cualquier receptor' : '—') }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-gray-600">
                            {{ registro.recibido_en ? formatearFecha(registro.recibido_en) : (registro.solicitado_en ? formatearFecha(registro.solicitado_en) : '—') }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span class="font-semibold text-gray-900">{{ registro.patio_actual }}</span>
                            <span
                                v-if="registro.estado === 'pendiente_recepcion' && registro.patio_destino"
                                class="block text-[11px] text-amber-700"
                            >
                                Destino: {{ registro.patio_destino }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right">
                            <button
                                v-if="puedeConfirmarRecepcion(registro)"
                                type="button"
                                :disabled="recepcionForm.processing || custodiaProcesandoId !== null"
                                class="rounded bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                                @click="marcarComoRecibido(registro.id_custodia)"
                            >
                                {{ custodiaProcesandoId === registro.id_custodia ? 'Confirmando...' : 'Recibido' }}
                            </button>
                            <span v-else class="text-gray-400">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Estado informativo de solo lectura del Contrato (fuente única: Validación Documental) -->
        <div class="border-t border-gray-200 bg-slate-50/80 px-4 py-3 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold uppercase tracking-wide text-gray-700">
                        📄 Estado del Contrato (Validación Documental · Solo lectura):
                    </span>
                    <span
                        v-if="!controlFirmas.requiere_contrato_fisico"
                        class="inline-flex items-center rounded-full border border-sky-300 bg-sky-50 px-2.5 py-0.5 text-[11px] font-bold text-sky-900"
                    >
                        No requiere contrato físico ({{ controlFirmas.tipo_contrato_nombre || 'Firma directa / Propio' }})
                    </span>
                    <span
                        v-else-if="controlFirmas.completo"
                        class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                    >
                        ✓ Contrato Legalizado y en Posesión de Oficina
                    </span>
                    <span
                        v-else
                        class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-950"
                    >
                        ⚠ Contrato pendiente en Validación Documental: Falta {{ (controlFirmas.faltantes || []).join(', ') }}
                    </span>
                </div>
            </div>

            <div v-if="controlFirmas.requiere_contrato_fisico" class="mt-2 flex flex-wrap items-center gap-1.5">
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.firma_nosotros ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.firma_nosotros ? '✓' : '✕' }} Firma de nosotros (Concesionario)
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.firma_proveedor ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.firma_proveedor ? '✓' : '✕' }} Firma del proveedor
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.contrato_en_oficina ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.contrato_en_oficina ? '✓' : '✕' }} Posesión del contrato en oficina
                </span>
                <span v-if="controlFirmas.observacion_firmas" class="text-[11px] italic text-gray-600">
                    — {{ controlFirmas.observacion_firmas }}
                </span>
            </div>
        </div>

        <div
            v-if="todosDocumentosRecibidos"
            class="border-t border-green-200 bg-green-50 px-4 py-3 text-xs font-semibold text-green-800"
        >
            ✅ Todos los documentos y llaves fueron marcados como recibidos en su patio correspondiente.
        </div>

        <form
            v-else
            class="space-y-4 border-t border-gray-200 bg-gray-50 p-4"
            @submit.prevent="enviarSolicitudEntrega"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-bold uppercase tracking-wide text-gray-800">
                    Enviar solicitud de entrega o registrar autosolicitud
                </p>
                <button
                    type="button"
                    class="text-xs font-semibold text-indigo-700 hover:text-indigo-900"
                    @click="seleccionarPaqueteCompleto"
                >
                    Seleccionar paquete completo disponible
                </button>
            </div>

            <!-- Opción Autosolicitud (Yo solicito / Yo recibo) -->
            <label
                class="flex cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 text-xs transition"
                :class="entregaForm.es_autosolicitud
                    ? 'border-emerald-300 bg-emerald-50 text-emerald-950'
                    : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'"
            >
                <input
                    v-model="entregaForm.es_autosolicitud"
                    type="checkbox"
                    class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                />
                <span>
                    <strong class="block">Autosolicitud (Yo mismo recibo la custodia)</strong>
                    <span class="text-[11px] text-gray-500">
                        Te asigna como solicitante y receptor ({{ usuarioActual?.name || 'Usuario actual' }}) y marca los ítems seleccionados como <strong>Recibido</strong> de inmediato con trazabilidad en el Kardex.
                    </span>
                </span>
            </label>

            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                <label
                    v-for="item in ITEMS_CUSTODIA"
                    :key="item.key"
                    class="flex cursor-pointer items-center gap-2 rounded border border-gray-200 bg-white px-3 py-2 text-xs text-gray-800 hover:bg-yellow-50"
                >
                    <input
                        v-model="entregaForm.items"
                        type="checkbox"
                        :value="item.key"
                        class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                    />
                    <span>{{ item.label }}</span>
                </label>
            </div>

            <p v-if="entregaForm.errors.items" role="alert" class="text-xs font-medium text-red-600">
                {{ entregaForm.errors.items }}
            </p>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <label class="block text-xs font-medium text-gray-700">Patio destino *</label>
                    <select
                        v-model="entregaForm.patio_destino_id"
                        required
                        class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm"
                    >
                        <option value="" disabled>Seleccione patio destino...</option>
                        <option v-for="p in patios" :key="p.id_patio" :value="p.id_patio">
                            {{ p.nombre }}
                        </option>
                    </select>
                    <p v-if="entregaForm.errors.patio_destino_id" role="alert" class="mt-1 text-xs text-red-600">
                        {{ entregaForm.errors.patio_destino_id }}
                    </p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-700">
                        {{ entregaForm.es_autosolicitud ? 'Receptor (Autosolicitud)' : 'Usuario receptor (opcional)' }}
                    </label>
                    <select
                        v-model="entregaForm.usuario_recepcion_id"
                        :disabled="entregaForm.es_autosolicitud"
                        class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm disabled:bg-gray-100 disabled:text-gray-600"
                    >
                        <option value="">Cualquier receptor</option>
                        <option v-for="u in usuarios" :key="u.id" :value="u.id">
                            {{ u.name }}{{ Number(u.id) === Number(usuarioActual?.id) ? ' (Yo)' : '' }}
                        </option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-700">Observación (opcional)</label>
                    <input
                        v-model="entregaForm.observacion"
                        type="text"
                        maxlength="500"
                        placeholder="Ej. Entrega con 2 copias de llave..."
                        class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm"
                    />
                </div>
            </div>

            <div class="flex justify-end">
                <button
                    type="submit"
                    :disabled="entregaForm.processing || entregaForm.items.length === 0 || !entregaForm.patio_destino_id"
                    class="rounded-md px-4 py-2 text-xs font-bold shadow-sm transition disabled:cursor-not-allowed disabled:opacity-50"
                    :class="entregaForm.es_autosolicitud
                        ? 'bg-emerald-700 text-white hover:bg-emerald-800'
                        : 'bg-gray-900 text-yellow-400 hover:bg-gray-800'"
                >
                    <template v-if="entregaForm.processing">
                        {{ entregaForm.es_autosolicitud ? 'Registrando autosolicitud...' : 'Enviando solicitud...' }}
                    </template>
                    <template v-else>
                        {{ entregaForm.es_autosolicitud ? 'Registrar autosolicitud y recibir' : 'Enviar solicitud de entrega' }}
                    </template>
                </button>
            </div>
        </form>
    </section>
</template>
