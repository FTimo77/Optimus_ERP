<script setup>
import { formatearFecha, ITEMS_CUSTODIA } from '@/Composables/useInventarioVehiculos';
import { useForm } from '@inertiajs/vue3';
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
});

const recepcionForm = useForm({});
const custodiaProcesandoId = ref(null);
const mensajeExito = ref('');
const formEntregaRef = ref(null);
const receptorSelectRef = ref(null);

const itemsEnPoderAsesor = computed(() =>
    (props.vehiculo?.custodia_actual || []).filter((c) => c.estado === 'en_poder_asesor'),
);

const puedeIniciarEntregaFila = (registro) => {
    return registro.estado !== 'pendiente_recepcion';
};

const iniciarEntregaItem = (claveItem) => {
    if (!entregaForm.items.includes(claveItem)) {
        entregaForm.items = [...entregaForm.items, claveItem];
    }
    if (!entregaForm.patio_destino_id && props.vehiculo?.id_patio) {
        entregaForm.patio_destino_id = props.vehiculo.id_patio;
    }
    formEntregaRef.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    setTimeout(() => {
        receptorSelectRef.value?.focus();
    }, 150);
};

const seleccionarItemsEnPoderAsesor = () => {
    entregaForm.items = itemsEnPoderAsesor.value.map((c) => c.item);
    if (!entregaForm.patio_destino_id && props.vehiculo?.id_patio) {
        entregaForm.patio_destino_id = props.vehiculo.id_patio;
    }
};

const todosDocumentosRecibidos = computed(() => {
    const lista = props.vehiculo?.custodia_actual || [];
    return lista.length > 0 && lista.every((registro) => registro.estado === 'recibido');
});

const controlFirmas = computed(() => props.vehiculo?.control_firmas_contrato ?? {
    tipo_contrato_nombre: props.vehiculo?.tipo_contrato_nombre || null,
    requiere_contrato_fisico: true,
    generacion_actas: false,
    firma_nosotros: false,
    firma_proveedor: false,
    contrato_en_oficina: false,
    contrato_en_posesion: false,
    contrato_posesion_fecha: null,
    contrato_posesion_usuario: null,
    observacion_firmas: '',
    completo: false,
    faltantes: [
        'Generación de actas',
        'Enviado al proveedor / En posesión de notaría',
        'Firma de nosotros',
        'Contrato en posesión de nosotros',
    ],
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

    entregaForm.post(route('vehiculos.custodia.solicitar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            entregaForm.reset();
            entregaForm.clearErrors();
            mensajeExito.value = 'Solicitud de entrega-recepción enviada correctamente.';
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
    en_poder_asesor: 'En poder del asesor',
    pendiente_recepcion: 'Pendiente de recepción',
    recibido: 'Recibido',
}[estado] || estado);

const estadoCustodiaClases = (estado) => ({
    sin_asignar: 'bg-gray-100 text-gray-600',
    en_poder_asesor: 'bg-indigo-100 text-indigo-900 border border-indigo-300',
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
                    Al confirmar como <strong>Recibido</strong>, la custodia queda ligada automáticamente al <strong>patio destino</strong> seleccionado.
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
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span>{{ registro.etiqueta }}</span>
                                <span
                                    v-if="registro.item === 'llaves' && registro.cantidad_llaves"
                                    class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-800"
                                >
                                    🔑 {{ registro.cantidad_llaves }} llave{{ registro.cantidad_llaves === 1 ? '' : 's' }}
                                </span>
                            </div>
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
                            <template v-if="registro.estado === 'en_poder_asesor'">
                                <span class="font-medium text-gray-900">
                                    {{ registro.usuario_recepcion || registro.usuario_entrega || 'Asesor / Vendedor' }}
                                </span>
                                <span class="block text-[10px] font-semibold text-indigo-700">
                                    En posesión · Pendiente entrega
                                </span>
                            </template>
                            <template v-else>
                                {{ registro.usuario_recepcion || (registro.estado === 'pendiente_recepcion' ? 'Cualquier receptor' : '—') }}
                            </template>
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
                            <button
                                v-else-if="puedeIniciarEntregaFila(registro)"
                                type="button"
                                class="rounded px-3 py-1.5 text-xs font-bold transition"
                                :class="entregaForm.items.includes(registro.item)
                                    ? 'bg-indigo-700 text-white hover:bg-indigo-800'
                                    : (registro.estado === 'recibido'
                                        ? 'border border-gray-300 bg-white text-gray-800 hover:bg-gray-100'
                                        : 'bg-gray-900 text-yellow-400 hover:bg-gray-800')"
                                @click="iniciarEntregaItem(registro.item)"
                            >
                                {{
                                    entregaForm.items.includes(registro.item)
                                        ? '✓ En solicitud'
                                        : (registro.estado === 'recibido' ? 'Transferir' : 'Entregar')
                                }}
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
                        v-else-if="controlFirmas.contrato_en_posesion || controlFirmas.contrato_en_oficina"
                        class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                    >
                        ✓ Contrato en posesión
                        <template v-if="controlFirmas.contrato_posesion_usuario || controlFirmas.contrato_posesion_fecha">
                            — Registrado
                            <template v-if="controlFirmas.contrato_posesion_usuario">
                                por {{ controlFirmas.contrato_posesion_usuario }}
                            </template>
                            <template v-if="controlFirmas.contrato_posesion_fecha">
                                el {{ controlFirmas.contrato_posesion_fecha }}
                            </template>
                        </template>
                    </span>
                    <span
                        v-else
                        class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-950"
                    >
                        ⚠ Falta contrato físico · Pendiente: {{ (controlFirmas.faltantes || []).join(', ') }}
                    </span>
                </div>
            </div>

            <div v-if="controlFirmas.requiere_contrato_fisico" class="mt-2 flex flex-wrap items-center gap-1.5">
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.generacion_actas ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.generacion_actas ? '✓' : '✕' }} Generación de actas
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.firma_proveedor ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.firma_proveedor ? '✓' : '✕' }} Enviado al proveedor / En posesión de notaría
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.firma_nosotros ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.firma_nosotros ? '✓' : '✕' }} Firma de nosotros (Concesionario)
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold"
                    :class="controlFirmas.contrato_en_posesion || controlFirmas.contrato_en_oficina ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                >
                    {{ controlFirmas.contrato_en_posesion || controlFirmas.contrato_en_oficina ? '✓' : '✕' }} Contrato en posesión de nosotros
                </span>
                <span v-if="controlFirmas.observacion_firmas" class="text-[11px] italic text-gray-600">
                    — {{ controlFirmas.observacion_firmas }}
                </span>
            </div>
        </div>

        <div
            v-if="todosDocumentosRecibidos"
            class="border-t border-green-200 bg-green-50 px-4 py-2.5 text-xs font-semibold text-green-800"
        >
            ✅ Todos los documentos y llaves figuran como recibidos en su patio correspondiente. Puedes generar una nueva transferencia abajo cuando necesites moverlos.
        </div>

        <form
            ref="formEntregaRef"
            class="space-y-4 border-t border-gray-200 bg-gray-50 p-4"
            @submit.prevent="enviarSolicitudEntrega"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-bold uppercase tracking-wide text-gray-800">
                    {{ todosDocumentosRecibidos ? 'Enviar nueva solicitud de transferencia / entrega' : 'Enviar solicitud de entrega' }}
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <button
                        v-if="itemsEnPoderAsesor.length > 0"
                        type="button"
                        class="text-xs font-semibold text-indigo-700 hover:text-indigo-900"
                        @click="seleccionarItemsEnPoderAsesor"
                    >
                        Seleccionar ítems en poder del asesor ({{ itemsEnPoderAsesor.length }})
                    </button>
                    <button
                        type="button"
                        class="text-xs font-semibold text-indigo-700 hover:text-indigo-900"
                        @click="seleccionarPaqueteCompleto"
                    >
                        Seleccionar paquete completo disponible
                    </button>
                </div>
            </div>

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
                        Usuario receptor (opcional)
                    </label>
                    <select
                        ref="receptorSelectRef"
                        v-model="entregaForm.usuario_recepcion_id"
                        class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm"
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
                    class="rounded-md bg-gray-900 px-4 py-2 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {{ entregaForm.processing ? 'Enviando solicitud...' : 'Enviar solicitud de entrega' }}
                </button>
            </div>
        </form>
    </section>
</template>
