<script setup>
import ChecklistDocumentacionLlaves from '@/Components/Conductor/ChecklistDocumentacionLlaves.vue';
import ChecklistSencilloConductor from '@/Components/Conductor/ChecklistSencilloConductor.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    validacion: {
        type: Object,
        required: true,
    },
});

const mostrarDetalleResumen = ref(false);

const datosGuardados = computed(() => props.validacion.checklist_recepcion_datos || {});
const sencilloGuardado = computed(() => datosGuardados.value.checklist_sencillo || {});
const docGuardada = computed(() => datosGuardados.value.checklist_documentacion || {});

const form = useForm({
    checklist_sencillo: {
        gata: sencilloGuardado.value.gata ?? 'presente',
        gata_observacion: sencilloGuardado.value.gata_observacion ?? '',
        llave_ruedas: sencilloGuardado.value.llave_ruedas ?? 'presente',
        llave_ruedas_observacion: sencilloGuardado.value.llave_ruedas_observacion ?? '',
        palancas: sencilloGuardado.value.palancas ?? (props.validacion.requiere_palancas ? 'presente' : 'no_aplica'),
        palancas_observacion: sencilloGuardado.value.palancas_observacion ?? '',
        tapacubos: sencilloGuardado.value.tapacubos ?? 'presente',
        tapacubos_observacion: sencilloGuardado.value.tapacubos_observacion ?? '',
        estado_llanta_emergencia: sencilloGuardado.value.estado_llanta_emergencia ?? 'buen_estado',
        llanta_emergencia_observacion: sencilloGuardado.value.llanta_emergencia_observacion ?? '',
        todo_electrico_ok: sencilloGuardado.value.todo_electrico_ok ?? true,
        fallos_electricos: Array.isArray(sencilloGuardado.value.fallos_electricos)
            ? [...sencilloGuardado.value.fallos_electricos]
            : [],
        fallos_electricos_detalle: sencilloGuardado.value.fallos_electricos_detalle ?? '',
        todo_mecanico_ok: sencilloGuardado.value.todo_mecanico_ok ?? true,
        fallos_mecanicos: Array.isArray(sencilloGuardado.value.fallos_mecanicos)
            ? [...sencilloGuardado.value.fallos_mecanicos]
            : [],
        fallos_mecanicos_detalle: sencilloGuardado.value.fallos_mecanicos_detalle ?? '',
    },
    checklist_documentacion: {
        tiene_matricula: Boolean(docGuardada.value.tiene_matricula ?? true),
        tiene_rtv: Boolean(docGuardada.value.tiene_rtv ?? false),
        tiene_llaves: Boolean(docGuardada.value.tiene_llaves ?? true),
        cantidad_llaves_recibidas: Number(docGuardada.value.cantidad_llaves_recibidas || 1),
        recibio_duplicado: Boolean(docGuardada.value.recibio_duplicado ?? (Number(docGuardada.value.cantidad_llaves_recibidas || 1) >= 2)),
        tiene_segunda_llave: Boolean(docGuardada.value.tiene_segunda_llave ?? docGuardada.value.recibio_duplicado ?? false),
        observacion: docGuardada.value.observacion ?? '',
    },
    observaciones: datosGuardados.value.observaciones ?? '',
});

const enviarChecklist = () => {
    form.post(route('validacion-documentos.checklist-recepcion.store', props.validacion.id), {
        preserveScroll: true,
    });
};

const etiquetaLlanta = (valor) => {
    const mapa = {
        buen_estado: 'Buen estado',
        desgastada: 'Desgastada / Media vida',
        mal_estado: 'En mal estado / Pinchada',
        no_tiene: 'No tiene / Faltante',
    };
    return mapa[valor] || valor || 'N/D';
};
</script>

<template>
    <section class="overflow-hidden rounded-xl border shadow-sm" :class="validacion.checklist_recepcion_completado ? 'border-emerald-300 bg-emerald-50/40' : 'border-amber-300 bg-white'">
        <!-- ESTADO COMPLETADO: RESUMEN COLAPSABLE EN VERDE -->
        <template v-if="validacion.checklist_recepcion_completado">
            <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5">
                <div class="flex items-center gap-2.5">
                    <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-extrabold text-white">
                        ✓
                    </span>
                    <div>
                        <p class="text-sm font-bold text-emerald-950">
                            ✓ Checklist de recepción completado
                            <span v-if="validacion.checklist_recepcion_usuario">
                                por {{ validacion.checklist_recepcion_usuario }}
                            </span>
                            <span v-if="validacion.checklist_recepcion_fecha">
                                el {{ validacion.checklist_recepcion_fecha }}
                            </span>
                        </p>
                        <p class="text-xs text-emerald-800">
                            Verificación de herramientas, llaves y estado general registrada. La carga de comprobantes de pago está habilitada.
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    class="rounded-md border border-emerald-300 bg-white px-3 py-1.5 text-xs font-bold text-emerald-900 hover:bg-emerald-50"
                    @click="mostrarDetalleResumen = !mostrarDetalleResumen"
                >
                    {{ mostrarDetalleResumen ? 'Ocultar resumen' : 'Ver resumen del checklist' }}
                </button>
            </div>

            <div v-if="mostrarDetalleResumen" class="border-t border-emerald-200 bg-white px-5 py-4 text-xs text-gray-700">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <p class="font-bold text-gray-900">🧰 Herramientas</p>
                        <ul class="mt-1.5 space-y-1">
                            <li>Gata: <strong>{{ sencilloGuardado.gata || 'N/D' }}</strong></li>
                            <li>Llave de ruedas: <strong>{{ sencilloGuardado.llave_ruedas || 'N/D' }}</strong></li>
                            <li>Tapacubos: <strong>{{ sencilloGuardado.tapacubos || 'N/D' }}</strong></li>
                            <li>Llanta emergencia: <strong>{{ etiquetaLlanta(sencilloGuardado.estado_llanta_emergencia) }}</strong></li>
                        </ul>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <p class="font-bold text-gray-900">📄 Documentos y Llaves</p>
                        <ul class="mt-1.5 space-y-1">
                            <li>Matrícula: <strong>{{ docGuardada.tiene_matricula ? 'Sí' : 'No' }}</strong></li>
                            <li>RTV: <strong>{{ docGuardada.tiene_rtv ? 'Sí' : 'No' }}</strong></li>
                            <li>
                                Llaves:
                                <strong>
                                    {{
                                        docGuardada.recibio_duplicado
                                            ? `${Math.max(2, Number(docGuardada.cantidad_llaves_recibidas || 2))} llaves (duplicado recibido)`
                                            : docGuardada.tiene_segunda_llave
                                                ? '1 llave (2da llave pendiente de seguimiento)'
                                                : '1 llave (sin duplicado)'
                                    }}
                                </strong>
                            </li>
                        </ul>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <p class="font-bold text-gray-900">⚡ Sistema Eléctrico</p>
                        <p class="mt-1.5">
                            {{ sencilloGuardado.todo_electrico_ok ? '✓ Sin fallos eléctricos' : `⚠ ${(sencilloGuardado.fallos_electricos || []).join(', ') || 'Con novedades'}` }}
                        </p>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <p class="font-bold text-gray-900">⚙️ Sistema Mecánico</p>
                        <p class="mt-1.5">
                            {{ sencilloGuardado.todo_mecanico_ok ? '✓ Sin novedades mecánicas' : `⚠ ${(sencilloGuardado.fallos_mecanicos || []).join(', ') || 'Con novedades'}` }}
                        </p>
                    </div>
                </div>
                <p v-if="datosGuardados.observaciones" class="mt-3 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-700">
                    <strong>Observaciones:</strong> {{ datosGuardados.observaciones }}
                </p>
            </div>
        </template>

        <!-- PENDIENTE: FORMULARIO ACTIVO PARA VENDEDOR / ADMINISTRADOR -->
        <template v-else-if="validacion.puede_completar_checklist_recepcion">
            <div class="border-b border-amber-200 bg-amber-50 px-5 py-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h4 class="text-sm font-extrabold text-amber-950">
                            🧰 Paso Previo Obligatorio (Particular) — Checklist de Recepción del Vehículo
                        </h4>
                        <p class="mt-0.5 text-xs text-amber-900">
                            Completa y guarda la verificación de herramientas, llaves y estado general del vehículo para habilitar la carga de comprobantes de pago.
                        </p>
                    </div>
                    <span class="rounded-full border border-amber-400 bg-amber-100 px-2.5 py-0.5 text-[11px] font-extrabold text-amber-950">
                        Requerido antes de pagos
                    </span>
                </div>
            </div>

            <form class="space-y-4 p-4 sm:p-5" @submit.prevent="enviarChecklist">
                <div
                    v-if="Object.keys(form.errors).length"
                    role="alert"
                    class="rounded-md border border-red-200 bg-red-50 p-3 text-xs text-red-700"
                >
                    <p v-for="(err, key) in form.errors" :key="key">{{ err }}</p>
                </div>

                <ChecklistDocumentacionLlaves :documentacion="form.checklist_documentacion" />

                <ChecklistSencilloConductor
                    :sencillo="form.checklist_sencillo"
                    :requiere-palancas="Boolean(validacion.requiere_palancas)"
                />

                <div>
                    <label for="checklist-recepcion-obs" class="block text-xs font-bold text-gray-700">
                        Observaciones generales de recepción (opcional)
                    </label>
                    <textarea
                        id="checklist-recepcion-obs"
                        v-model="form.observaciones"
                        rows="2"
                        maxlength="2000"
                        placeholder="Detalles adicionales de herramientas, llaves o estado general del vehículo..."
                        class="mt-1 block w-full rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                    />
                </div>

                <div class="flex justify-end border-t border-gray-100 pt-3">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="rounded-lg bg-gray-900 px-5 py-2.5 text-xs font-extrabold text-yellow-400 shadow-sm hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        {{ form.processing ? 'Guardando checklist...' : '✓ Guardar Checklist y Habilitar Comprobantes' }}
                    </button>
                </div>
            </form>
        </template>

        <!-- PENDIENTE: VISTA DE SOLO LECTURA PARA ADMINISTRACIÓN -->
        <template v-else>
            <div class="bg-amber-50/90 px-5 py-4">
                <p class="text-sm font-extrabold text-amber-950">
                    ⏳ Pendiente de Checklist de Recepción (Vendedor)
                </p>
                <p class="mt-1 text-xs text-amber-900">
                    Se está a la espera de que el <strong>Vendedor</strong> registre el Checklist de Recepción física (herramientas, llaves y estado general del vehículo) para habilitar la carga de comprobantes de pago.
                </p>
            </div>
        </template>
    </section>
</template>
