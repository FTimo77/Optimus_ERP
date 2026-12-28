<script setup>
import { formatearFecha } from '@/Composables/useInventarioVehiculos';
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
const modalEntregaAbierto = ref(false);

const itemsDisponiblesEntrega = computed(() =>
    (props.vehiculo?.custodia_actual || []).filter((c) => c.estado !== 'pendiente_recepcion'),
);

const itemsEnPoderAsesor = computed(() =>
    (props.vehiculo?.custodia_actual || []).filter((c) => c.estado === 'en_poder_asesor'),
);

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

const puedeIniciarEntregaFila = (registro) => registro.estado !== 'pendiente_recepcion';

const abrirModalEntrega = (claveItem = null) => {
    entregaForm.clearErrors();
    mensajeExito.value = '';

    if (claveItem) {
        entregaForm.items = [claveItem];
    } else if (itemsEnPoderAsesor.value.length > 0) {
        entregaForm.items = itemsEnPoderAsesor.value.map((c) => c.item);
    } else {
        entregaForm.items = itemsDisponiblesEntrega.value.map((c) => c.item);
    }

    if (!entregaForm.patio_destino_id && props.vehiculo?.id_patio) {
        entregaForm.patio_destino_id = props.vehiculo.id_patio;
    }

    modalEntregaAbierto.value = true;
};

const cerrarModalEntrega = () => {
    if (entregaForm.processing) return;
    modalEntregaAbierto.value = false;
    entregaForm.clearErrors();
};

const seleccionarPaqueteCompleto = () => {
    entregaForm.items = itemsDisponiblesEntrega.value.map((c) => c.item);
};

const enviarSolicitudEntrega = () => {
    if (entregaForm.processing || entregaForm.items.length === 0 || !entregaForm.patio_destino_id) {
        return;
    }

    mensajeExito.value = '';

    entregaForm.post(route('vehiculos.custodia.solicitar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            modalEntregaAbierto.value = false;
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
        <!-- Cabecera unificada: Título + Acción rápida + Resumen compacto del Contrato -->
        <div class="space-y-2.5 border-b border-gray-200 bg-gray-50 px-4 py-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 class="text-sm font-bold uppercase tracking-wide text-gray-800">
                        C. Gestión de Documentos, Contrato y Llaves
                    </h4>
                    <p class="text-xs text-gray-500">
                        Al confirmar como <strong>Recibido</strong>, la custodia queda ligada automáticamente al <strong>patio destino</strong> seleccionado.
                    </p>
                </div>

                <button
                    v-if="itemsDisponiblesEntrega.length > 0"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-md bg-gray-900 px-3 py-1.5 text-xs font-semibold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                    @click="abrirModalEntrega()"
                >
                    <span>📦</span>
                    <span>Solicitar envío</span>
                </button>
            </div>

            <!-- Franja compacta en una línea: Estado del Contrato (Validación Documental · Solo lectura) -->
            <div class="flex flex-wrap items-center gap-1.5 rounded-md border border-gray-200/80 bg-white px-3 py-2 text-[11px]">
                <span class="font-bold text-gray-700">📄 Contrato:</span>

                <span
                    v-if="!controlFirmas.requiere_contrato_fisico"
                    class="inline-flex items-center rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 font-bold text-sky-900"
                >
                    No requiere contrato físico ({{ controlFirmas.tipo_contrato_nombre || 'Firma directa' }})
                </span>

                <template v-else>
                    <span
                        v-if="controlFirmas.contrato_en_posesion || controlFirmas.contrato_en_oficina"
                        class="inline-flex items-center rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 font-bold text-emerald-800"
                    >
                        ✓ En posesión
                        <template v-if="controlFirmas.contrato_posesion_usuario">
                            · {{ controlFirmas.contrato_posesion_usuario }}
                        </template>
                        <template v-if="controlFirmas.contrato_posesion_fecha">
                            ({{ controlFirmas.contrato_posesion_fecha }})
                        </template>
                    </span>
                    <span
                        v-else
                        class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 font-bold text-amber-950"
                    >
                        ⚠ Pendiente
                    </span>

                    <span class="text-gray-300">|</span>

                    <span
                        class="inline-flex items-center rounded-full border px-2 py-0.5 font-semibold"
                        :class="controlFirmas.generacion_actas ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                    >
                        {{ controlFirmas.generacion_actas ? '✓' : '✕' }} Actas
                    </span>
                    <span
                        class="inline-flex items-center rounded-full border px-2 py-0.5 font-semibold"
                        :class="controlFirmas.firma_proveedor ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                    >
                        {{ controlFirmas.firma_proveedor ? '✓' : '✕' }} Proveedor / Notaría
                    </span>
                    <span
                        class="inline-flex items-center rounded-full border px-2 py-0.5 font-semibold"
                        :class="controlFirmas.firma_nosotros ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                    >
                        {{ controlFirmas.firma_nosotros ? '✓' : '✕' }} Firma concesionario
                    </span>
                    <span
                        class="inline-flex items-center rounded-full border px-2 py-0.5 font-semibold"
                        :class="controlFirmas.contrato_en_posesion || controlFirmas.contrato_en_oficina ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'"
                    >
                        {{ controlFirmas.contrato_en_posesion || controlFirmas.contrato_en_oficina ? '✓' : '✕' }} En oficina
                    </span>

                    <span v-if="controlFirmas.observacion_firmas" class="italic text-gray-500">
                        — {{ controlFirmas.observacion_firmas }}
                    </span>
                </template>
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

        <div
            v-if="todosDocumentosRecibidos"
            class="border-b border-emerald-200 bg-emerald-50/70 px-4 py-2 text-xs font-semibold text-emerald-800"
        >
            ✅ Todos los documentos y llaves figuran como recibidos en su patio correspondiente.
        </div>

        <!-- Grid compacto de tarjetas por ítem (sin scroll horizontal) -->
        <div class="w-full p-4">
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <div
                    v-for="registro in vehiculo.custodia_actual"
                    :key="registro.item"
                    class="flex flex-col justify-between gap-3 rounded-lg border p-3.5 shadow-2xs transition"
                    :class="
                        registro.estado === 'recibido'
                            ? 'border-emerald-200 bg-emerald-50/30'
                            : registro.estado === 'pendiente_recepcion'
                                ? 'border-amber-300 bg-amber-50/40'
                                : registro.estado === 'en_poder_asesor'
                                    ? 'border-indigo-200 bg-indigo-50/30'
                                    : 'border-gray-200 bg-white'
                    "
                >
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <h5 class="text-xs font-extrabold text-gray-900">
                                    {{ registro.etiqueta }}
                                </h5>
                                <span
                                    v-if="registro.item === 'llaves' && registro.cantidad_llaves"
                                    class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-800"
                                >
                                    🔑 {{ registro.cantidad_llaves }} llave{{ registro.cantidad_llaves === 1 ? '' : 's' }}
                                </span>
                            </div>
                            <span
                                :class="estadoCustodiaClases(registro.estado)"
                                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[10px] font-bold"
                            >
                                {{ estadoCustodiaTexto(registro.estado) }}
                            </span>
                        </div>

                        <div class="shrink-0">
                            <button
                                v-if="puedeConfirmarRecepcion(registro)"
                                type="button"
                                :disabled="recepcionForm.processing || custodiaProcesandoId !== null"
                                class="inline-flex w-full items-center justify-center gap-1 rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50 sm:w-auto"
                                @click="marcarComoRecibido(registro.id_custodia)"
                            >
                                <span>✓</span>
                                <span>{{ custodiaProcesandoId === registro.id_custodia ? 'Confirmando...' : 'Recibir' }}</span>
                            </button>
                            <button
                                v-else-if="puedeIniciarEntregaFila(registro)"
                                type="button"
                                class="inline-flex w-full items-center justify-center gap-1 rounded-md px-3 py-1.5 text-xs font-semibold shadow-xs transition sm:w-auto"
                                :class="
                                    registro.estado === 'recibido'
                                        ? 'border border-indigo-300 bg-white text-indigo-700 hover:bg-indigo-50'
                                        : 'bg-indigo-600 text-white hover:bg-indigo-700'
                                "
                                @click="abrirModalEntrega(registro.item)"
                            >
                                <span>↗</span>
                                <span>{{ registro.estado === 'recibido' ? 'Transferir' : 'Entregar' }}</span>
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-x-3 gap-y-2 border-t border-gray-200/70 pt-2.5 text-[11px]">
                        <div class="min-w-0">
                            <span class="block text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                                Recibió / Destinatario
                            </span>
                            <template v-if="registro.estado === 'en_poder_asesor'">
                                <span class="block truncate font-semibold text-gray-900">
                                    {{ registro.usuario_recepcion || registro.usuario_entrega || 'Asesor / Vendedor' }}
                                </span>
                                <span class="block text-[10px] font-semibold text-indigo-700">
                                    En posesión · Pendiente entrega
                                </span>
                            </template>
                            <span v-else class="block truncate font-medium text-gray-800">
                                {{ registro.usuario_recepcion || (registro.estado === 'pendiente_recepcion' ? 'Cualquier receptor' : '—') }}
                            </span>
                        </div>

                        <div class="min-w-0">
                            <span class="block text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                                Patio actual
                            </span>
                            <span class="block truncate font-semibold text-gray-900">
                                {{ registro.patio_actual || '—' }}
                            </span>
                            <span
                                v-if="registro.estado === 'pendiente_recepcion' && registro.patio_destino"
                                class="block truncate text-[10px] font-semibold text-amber-700"
                            >
                                → Destino: {{ registro.patio_destino }}
                            </span>
                        </div>

                        <div class="min-w-0">
                            <span class="block text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                                Entregó
                            </span>
                            <span class="block truncate text-gray-700">
                                {{ registro.usuario_entrega || '—' }}
                            </span>
                        </div>

                        <div class="min-w-0">
                            <span class="block text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                                Fecha / Hora
                            </span>
                            <span class="block truncate text-gray-600">
                                {{ registro.recibido_en ? formatearFecha(registro.recibido_en) : (registro.solicitado_en ? formatearFecha(registro.solicitado_en) : '—') }}
                            </span>
                        </div>
                    </div>

                    <p
                        v-if="registro.observacion"
                        class="rounded bg-white/80 px-2.5 py-1.5 text-[11px] italic text-gray-600 ring-1 ring-gray-200/70"
                    >
                        "{{ registro.observacion }}"
                    </p>
                </div>
            </div>
        </div>

        <!-- Modal enfocado de Solicitud / Envío -->
        <div
            v-if="modalEntregaAbierto"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
            @click.self="cerrarModalEntrega"
        >
            <div class="w-full max-w-lg overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xl">
                <div class="flex items-center justify-between border-b border-gray-200 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h5 class="text-sm font-extrabold text-yellow-400">
                            📦 Solicitar envío de documentos / llaves
                        </h5>
                        <p class="text-[11px] text-gray-300">
                            Selecciona destinatario y patio destino para registrar la entrega.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="rounded p-1 text-gray-300 hover:bg-gray-800 hover:text-white"
                        @click="cerrarModalEntrega"
                    >
                        ✕
                    </button>
                </div>

                <form class="space-y-4 p-5" @submit.prevent="enviarSolicitudEntrega">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="block text-xs font-bold text-gray-700">
                                Ítems a enviar *
                            </label>
                            <button
                                v-if="itemsDisponiblesEntrega.length > 1"
                                type="button"
                                class="text-[11px] font-semibold text-indigo-700 hover:text-indigo-900"
                                @click="seleccionarPaqueteCompleto"
                            >
                                Seleccionar todos ({{ itemsDisponiblesEntrega.length }})
                            </button>
                        </div>
                        <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <label
                                v-for="item in itemsDisponiblesEntrega"
                                :key="item.item"
                                class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-xs transition"
                                :class="
                                    entregaForm.items.includes(item.item)
                                        ? 'border-indigo-400 bg-indigo-50/70 font-semibold text-indigo-950'
                                        : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                                "
                            >
                                <input
                                    v-model="entregaForm.items"
                                    type="checkbox"
                                    :value="item.item"
                                    class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                />
                                <span class="truncate">{{ item.etiqueta }}</span>
                            </label>
                        </div>
                        <p v-if="entregaForm.errors.items" role="alert" class="mt-1 text-xs font-medium text-red-600">
                            {{ entregaForm.errors.items }}
                        </p>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="block text-xs font-bold text-gray-700">
                                Usuario receptor
                            </label>
                            <select
                                v-model="entregaForm.usuario_recepcion_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            >
                                <option value="">Cualquier receptor</option>
                                <option v-for="u in usuarios" :key="u.id" :value="u.id">
                                    {{ u.name }}{{ Number(u.id) === Number(usuarioActual?.id) ? ' (Yo)' : '' }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700">
                                Patio destino *
                            </label>
                            <select
                                v-model="entregaForm.patio_destino_id"
                                required
                                class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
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
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700">
                            Observación (opcional)
                        </label>
                        <input
                            v-model="entregaForm.observacion"
                            type="text"
                            maxlength="500"
                            placeholder="Ej. Entrega con 2 copias de llave..."
                            class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        />
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3.5 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalEntrega"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="entregaForm.processing || entregaForm.items.length === 0 || !entregaForm.patio_destino_id"
                            class="rounded-md bg-gray-900 px-4 py-2 text-xs font-bold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ entregaForm.processing ? 'Enviando...' : 'Confirmar envío' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </section>
</template>
