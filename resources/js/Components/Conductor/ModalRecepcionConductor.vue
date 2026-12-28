<script setup>
import ChecklistCompletoConductor from '@/Components/Conductor/ChecklistCompletoConductor.vue';
import ChecklistDocumentacionLlaves from '@/Components/Conductor/ChecklistDocumentacionLlaves.vue';
import ChecklistSencilloConductor from '@/Components/Conductor/ChecklistSencilloConductor.vue';
import SeccionFotosRecepcion from '@/Components/Conductor/SeccionFotosRecepcion.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    orden: {
        type: Object,
        default: null,
    },
    patios: {
        type: Array,
        default: () => [],
    },
    checklistCatalogo: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits(['close']);

const pestanaActiva = ref('sencillo');
const previewsFotosNuevas = ref([]);
const ubicacionSeleccionKey = ref('');

const opcionesUbicacionEntrega = computed(() => {
    const lista = [];
    const sugerida = props.orden?.ubicacion_destino_sugerida;

    if (sugerida?.tipo === 'proveedor_servicio' && sugerida?.nombre) {
        lista.push({
            key: `proveedor:${sugerida.nombre}`,
            tipo: 'proveedor_servicio',
            id: null,
            nombre: sugerida.nombre,
            etiqueta: `🔧 ${sugerida.nombre} (Proveedor de servicio)`,
        });
    }

    for (const patio of props.patios || []) {
        const tipoPatio = patio.tipo || 'patio';
        const sufijo =
            tipoPatio === 'bodega'
                ? 'Bodega'
                : tipoPatio === 'alistamiento'
                  ? 'Alistamiento'
                  : 'Patio';
        lista.push({
            key: `patio:${patio.id_patio}`,
            tipo: tipoPatio === 'bodega' ? 'bodega' : 'patio',
            id: Number(patio.id_patio),
            nombre: patio.nombre,
            etiqueta: `${patio.nombre} (${sufijo})`,
        });
    }

    return lista;
});

const resolverKeyUbicacionPorDefecto = (orden) => {
    const sugerida = orden?.ubicacion_destino_sugerida;
    if (sugerida?.tipo === 'proveedor_servicio' && sugerida?.nombre) {
        return `proveedor:${sugerida.nombre}`;
    }
    if (sugerida?.id) {
        const existe = (props.patios || []).some((p) => Number(p.id_patio) === Number(sugerida.id));
        if (existe) return `patio:${Number(sugerida.id)}`;
    }
    const patioAlist = (props.patios || []).find(
        (p) => String(p.nombre || '').trim().toLowerCase() === 'alistamiento' || p.tipo === 'alistamiento',
    );
    if (patioAlist) return `patio:${Number(patioAlist.id_patio)}`;
    if ((props.patios || []).length > 0) return `patio:${Number(props.patios[0].id_patio)}`;
    return '';
};

const crearChecklistVacio = () => {
    const map = {};
    for (const item of props.checklistCatalogo) {
        map[item.clave] = false;
    }
    return map;
};

const construirChecklistCompleto = (orden) => {
    const baseItems = crearChecklistVacio();
    if (orden?.checklist_completo?.items) {
        for (const item of props.checklistCatalogo) {
            baseItems[item.clave] = Boolean(orden.checklist_completo.items[item.clave]);
        }
    }
    return {
        items: baseItems,
        repuestos_requeridos: orden?.checklist_completo?.repuestos_requeridos ?? '',
    };
};

const construirSencillo = (orden) => ({
    gata: orden?.checklist_sencillo?.gata ?? 'presente',
    gata_observacion: orden?.checklist_sencillo?.gata_observacion ?? '',
    llave_ruedas: orden?.checklist_sencillo?.llave_ruedas ?? 'presente',
    llave_ruedas_observacion: orden?.checklist_sencillo?.llave_ruedas_observacion ?? '',
    palancas: orden?.checklist_sencillo?.palancas ?? (orden?.requiere_palancas ? 'presente' : 'no_aplica'),
    palancas_observacion: orden?.checklist_sencillo?.palancas_observacion ?? '',
    tapacubos: orden?.checklist_sencillo?.tapacubos ?? 'presente',
    tapacubos_observacion: orden?.checklist_sencillo?.tapacubos_observacion ?? '',
    estado_llanta_emergencia: orden?.checklist_sencillo?.estado_llanta_emergencia ?? 'buen_estado',
    llanta_emergencia_observacion: orden?.checklist_sencillo?.llanta_emergencia_observacion ?? '',
    todo_electrico_ok: orden?.checklist_sencillo?.todo_electrico_ok ?? true,
    fallos_electricos: Array.isArray(orden?.checklist_sencillo?.fallos_electricos)
        ? [...orden.checklist_sencillo.fallos_electricos]
        : [],
    fallos_electricos_detalle: orden?.checklist_sencillo?.fallos_electricos_detalle ?? '',
    todo_mecanico_ok: orden?.checklist_sencillo?.todo_mecanico_ok ?? true,
    fallos_mecanicos: Array.isArray(orden?.checklist_sencillo?.fallos_mecanicos)
        ? [...orden.checklist_sencillo.fallos_mecanicos]
        : [],
    fallos_mecanicos_detalle: orden?.checklist_sencillo?.fallos_mecanicos_detalle ?? '',
});

const construirDocumentacion = (orden) => ({
    tiene_matricula: Boolean(orden?.checklist_documentacion?.tiene_matricula),
    tiene_rtv: Boolean(orden?.checklist_documentacion?.tiene_rtv),
    tiene_llaves: Boolean(orden?.checklist_documentacion?.tiene_llaves ?? true),
    cantidad_llaves_recibidas: Number(orden?.checklist_documentacion?.cantidad_llaves_recibidas || 1),
    recibio_duplicado: Boolean(orden?.checklist_documentacion?.recibio_duplicado ?? (Number(orden?.checklist_documentacion?.cantidad_llaves_recibidas || 1) >= 2)),
    tiene_segunda_llave: Boolean(orden?.checklist_documentacion?.tiene_segunda_llave ?? orden?.checklist_documentacion?.recibio_duplicado ?? false),
    observacion: orden?.checklist_documentacion?.observacion ?? '',
});

const form = useForm({
    checklist_sencillo: construirSencillo(props.orden),
    checklist_documentacion: construirDocumentacion(props.orden),
    checklist_completo: construirChecklistCompleto(props.orden),
    entregar_a_alistamiento: false,
    ubicacion_confirmada_tipo: '',
    ubicacion_confirmada_id: null,
    ubicacion_confirmada_nombre: '',
    observaciones: props.orden?.observaciones ?? '',
    fotos_recepcion: [],
});

const limpiarPreviews = () => {
    for (const url of previewsFotosNuevas.value) {
        URL.revokeObjectURL(url);
    }
    previewsFotosNuevas.value = [];
};

onBeforeUnmount(() => {
    limpiarPreviews();
});

watch(
    () => props.orden,
    (nueva, anterior) => {
        if (!nueva) {
            limpiarPreviews();
            return;
        }
        if (nueva.id_alistamiento !== anterior?.id_alistamiento) {
            pestanaActiva.value = 'sencillo';
        }
        form.checklist_sencillo = construirSencillo(nueva);
        form.checklist_documentacion = construirDocumentacion(nueva);
        form.checklist_completo = construirChecklistCompleto(nueva);
        form.entregar_a_alistamiento = false;
        ubicacionSeleccionKey.value = resolverKeyUbicacionPorDefecto(nueva);
        form.observaciones = nueva.observaciones ?? '';
        form.fotos_recepcion = [];
        form.clearErrors();
        limpiarPreviews();
    },
    { deep: true },
);

const onSeleccionarFotos = (archivos) => {
    const existentes = Array.isArray(form.fotos_recepcion) ? [...form.fotos_recepcion] : [];
    const combinados = [...existentes, ...archivos].slice(0, 15);
    form.fotos_recepcion = combinados;

    limpiarPreviews();
    previewsFotosNuevas.value = combinados.map((file) => URL.createObjectURL(file));
};

const onQuitarFotoNueva = (indice) => {
    const lista = [...(form.fotos_recepcion ?? [])];
    lista.splice(indice, 1);
    form.fotos_recepcion = lista;

    limpiarPreviews();
    previewsFotosNuevas.value = lista.map((file) => URL.createObjectURL(file));
};

const itemsMarcadosCount = computed(() =>
    props.checklistCatalogo.filter((item) => Boolean(form.checklist_completo.items[item.clave])).length,
);
const totalItems = computed(() => props.checklistCatalogo.length);

const generaAlertaCompras = computed(() => {
    const s = form.checklist_sencillo;
    const requierePalancas = Boolean(props.orden?.requiere_palancas);

    return (
        s.gata === 'faltante' ||
        s.llave_ruedas === 'faltante' ||
        (requierePalancas && s.palancas === 'faltante') ||
        s.tapacubos === 'faltante' ||
        ['mal_estado', 'no_tiene'].includes(s.estado_llanta_emergencia) ||
        !s.todo_electrico_ok ||
        !s.todo_mecanico_ok ||
        Boolean(form.checklist_completo.repuestos_requeridos?.trim())
    );
});

const cerrar = () => {
    if (form.processing) return;
    limpiarPreviews();
    emit('close');
};

const enviarRecepcion = (entregarAlistamiento = false) => {
    if (!props.orden || form.processing) return;

    const opcionUbicacion = opcionesUbicacionEntrega.value.find(
        (op) => op.key === ubicacionSeleccionKey.value,
    );

    if (entregarAlistamiento && !opcionUbicacion) {
        form.setError('ubicacion_confirmada_tipo', 'Debes seleccionar la ubicación donde dejaste el vehículo.');
        return;
    }

    form.ubicacion_confirmada_tipo = opcionUbicacion?.tipo ?? '';
    form.ubicacion_confirmada_id = opcionUbicacion?.id ?? null;
    form.ubicacion_confirmada_nombre = opcionUbicacion?.nombre ?? '';
    form.entregar_a_alistamiento = entregarAlistamiento;
    form.post(route('conductor.recibir-y-entregar', props.orden.id_alistamiento), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            form.fotos_recepcion = [];
            limpiarPreviews();
            if (entregarAlistamiento) {
                emit('close');
            }
        },
    });
};
</script>

<template>
    <div
        v-if="orden"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 backdrop-blur-sm sm:p-4"
        @click.self="cerrar"
    >
        <div class="flex max-h-[94vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
            <!-- Encabezado -->
            <div class="flex items-start justify-between gap-3 border-b border-gray-200 bg-gray-900 px-5 py-4 text-white">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                            {{ orden.placa }}
                        </span>
                        <span class="rounded bg-gray-800 px-2 py-0.5 text-[11px] font-semibold text-gray-200">
                            {{ orden.tipo_vehiculo }}
                        </span>
                        <span class="text-xs font-semibold text-gray-300">
                            📍 {{ orden.lugar_retiro || 'Sin dirección' }}
                        </span>
                    </div>
                    <h3 class="mt-1 text-lg font-bold">
                        {{ orden.marca }} {{ orden.modelo }}<span v-if="orden.anio"> ({{ orden.anio }})</span>
                    </h3>
                </div>
                <button
                    type="button"
                    @click="cerrar"
                    class="rounded-md p-1 text-gray-400 hover:bg-gray-800 hover:text-white"
                >
                    ✕
                </button>
            </div>

            <!-- Pestañas -->
            <div class="flex border-b border-gray-200 bg-gray-50 px-5 pt-2">
                <button
                    type="button"
                    @click="pestanaActiva = 'sencillo'"
                    class="border-b-2 px-4 py-2.5 text-xs font-bold transition"
                    :class="
                        pestanaActiva === 'sencillo'
                            ? 'border-yellow-500 text-gray-900'
                            : 'border-transparent text-gray-500 hover:text-gray-800'
                    "
                >
                    📋 A. Checklist Sencillo y Evidencias
                </button>
                <button
                    type="button"
                    @click="pestanaActiva = 'completo'"
                    class="border-b-2 px-4 py-2.5 text-xs font-bold transition"
                    :class="
                        pestanaActiva === 'completo'
                            ? 'border-yellow-500 text-gray-900'
                            : 'border-transparent text-gray-500 hover:text-gray-800'
                    "
                >
                    🔧 B. Checklist Completo ({{ itemsMarcadosCount }}/{{ totalItems }})
                </button>
            </div>

            <!-- Cuerpo -->
            <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4">
                <!-- Errores -->
                <div
                    v-if="Object.keys(form.errors).length > 0"
                    class="rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs text-red-800"
                >
                    <p class="font-bold">Revisa los siguientes errores:</p>
                    <ul class="mt-1 list-inside list-disc">
                        <li v-for="(mensaje, campo) in form.errors" :key="campo">{{ mensaje }}</li>
                    </ul>
                </div>

                <!-- Aviso Compras -->
                <div
                    v-if="generaAlertaCompras"
                    class="flex items-start gap-2 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs text-red-900"
                >
                    <span class="text-base">🛒</span>
                    <div>
                        <strong class="font-bold">Alerta automática para Compras:</strong>
                        Se detectaron artículos faltantes, llanta de emergencia dañada/ausente o fallos/repuestos. Al guardar o entregar se notificará automáticamente al módulo de <strong>Compras</strong>.
                    </div>
                </div>

                <!-- PESTAÑA A -->
                <div v-show="pestanaActiva === 'sencillo'" class="space-y-5">
                    <SeccionFotosRecepcion
                        :fotos-guardadas="orden.fotos_recepcion || []"
                        :previews-nuevas="previewsFotosNuevas"
                        @seleccionar-fotos="onSeleccionarFotos"
                        @quitar-foto-nueva="onQuitarFotoNueva"
                    />

                    <ChecklistDocumentacionLlaves :documentacion="form.checklist_documentacion" />

                    <ChecklistSencilloConductor
                        :sencillo="form.checklist_sencillo"
                        :requiere-palancas="Boolean(orden.requiere_palancas)"
                    />
                </div>

                <!-- PESTAÑA B -->
                <div v-show="pestanaActiva === 'completo'" class="space-y-4">
                    <ChecklistCompletoConductor
                        :completo="form.checklist_completo"
                        :checklist-catalogo="checklistCatalogo"
                        v-model:observaciones="form.observaciones"
                    />
                </div>
            </div>

            <!-- Confirmación obligatoria de ubicación física de entrega -->
            <div class="border-t border-amber-200 bg-amber-50/70 px-5 py-3">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <label
                            for="conductor-ubicacion-entrega"
                            class="block text-xs font-extrabold uppercase tracking-wide text-amber-950"
                        >
                            📍 Ubicación donde dejó el vehículo *
                        </label>
                        <p class="text-[11px] text-amber-900/80">
                            Confirma el patio, bodega o proveedor exacto donde entregaste físicamente la unidad.
                        </p>
                    </div>
                    <div class="w-full sm:w-80">
                        <select
                            id="conductor-ubicacion-entrega"
                            v-model="ubicacionSeleccionKey"
                            required
                            class="w-full rounded-lg border-amber-300 bg-white text-xs font-bold text-gray-900 shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        >
                            <option value="" disabled>Seleccione ubicación de entrega...</option>
                            <option
                                v-for="op in opcionesUbicacionEntrega"
                                :key="op.key"
                                :value="op.key"
                            >
                                {{ op.etiqueta }}
                            </option>
                        </select>
                        <p
                            v-if="form.errors.ubicacion_confirmada_tipo || form.errors.ubicacion_confirmada_id || form.errors.ubicacion_confirmada_nombre"
                            class="mt-1 text-[11px] font-bold text-red-600"
                        >
                            {{ form.errors.ubicacion_confirmada_tipo || form.errors.ubicacion_confirmada_id || form.errors.ubicacion_confirmada_nombre }}
                        </p>
                    </div>
                </div>
            </div>

            <!-- Pie -->
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                <button
                    type="button"
                    @click="cerrar"
                    :disabled="form.processing"
                    class="rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                >
                    Cerrar
                </button>
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        @click="enviarRecepcion(false)"
                        :disabled="form.processing"
                        class="rounded-lg border border-amber-400 bg-amber-50 px-4 py-2 text-xs font-bold text-amber-900 shadow-sm hover:bg-amber-100 disabled:opacity-50"
                    >
                        {{ form.processing ? 'Guardando...' : '💾 Guardar avance' }}
                    </button>
                    <button
                        type="button"
                        @click="enviarRecepcion(true)"
                        :disabled="form.processing || !ubicacionSeleccionKey"
                        class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ form.processing ? 'Entregando...' : '✅ Confirmar entrega a Alistamiento' }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
