<script setup>
import { fechaTexto } from '@/Composables/useValidacionDocumentoHelpers';
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps({
    validacion: {
        type: Object,
        required: true,
    },
    numeroBloque: {
        type: [Number, String],
        default: null,
    },
});

const controlActual = computed(() => props.validacion.control_firmas || {});

const form = useForm({
    generacion_actas: Boolean(controlActual.value.generacion_actas),
    firma_nosotros: Boolean(controlActual.value.firma_nosotros),
    firma_proveedor: Boolean(controlActual.value.firma_proveedor),
    contrato_en_oficina: Boolean(controlActual.value.contrato_en_oficina),
    observacion_firmas: controlActual.value.observacion_firmas || '',
});

watch(
    () => props.validacion.control_firmas,
    (nuevo) => {
        if (!nuevo) {
            return;
        }
        form.generacion_actas = Boolean(nuevo.generacion_actas);
        form.firma_nosotros = Boolean(nuevo.firma_nosotros);
        form.firma_proveedor = Boolean(nuevo.firma_proveedor);
        form.contrato_en_oficina = Boolean(nuevo.contrato_en_oficina);
        form.observacion_firmas = nuevo.observacion_firmas || '';
    },
    { deep: true },
);

const totalCompletados = computed(
    () =>
        Number(Boolean(form.generacion_actas)) +
        Number(Boolean(form.firma_proveedor)) +
        Number(Boolean(form.firma_nosotros)) +
        Number(Boolean(form.contrato_en_oficina)),
);

const todoCompletado = computed(() => totalCompletados.value === 4);

const items = [
    {
        campo: 'generacion_actas',
        titulo: 'Generación de actas',
        descripcion: 'Las actas y constancias iniciales del contrato han sido generadas.',
    },
    {
        campo: 'firma_proveedor',
        titulo: 'Enviado al proveedor / En posesión de notaría',
        descripcion: 'El contrato fue enviado al proveedor o se encuentra en notaría para legalización.',
    },
    {
        campo: 'firma_nosotros',
        titulo: 'Firma de nosotros (Concesionario)',
        descripcion: 'El contrato ya cuenta con la firma autorizada del concesionario.',
    },
    {
        campo: 'contrato_en_oficina',
        titulo: 'Contrato en posesión de nosotros',
        descripcion: 'El documento original firmado reposa físicamente en nuestra posesión.',
    },
];

const guardarControlFirmas = () => {
    form.patch(route('validacion-documentos.control-firmas.update', props.validacion.id), {
        preserveScroll: true,
    });
};
</script>

<template>
    <section class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 bg-gray-50 px-5 py-3.5">
            <div class="flex items-center gap-2.5">
                <span
                    v-if="numeroBloque !== null"
                    class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs font-extrabold text-yellow-400"
                >
                    {{ numeroBloque }}
                </span>
                <div>
                    <h3 class="text-sm font-bold text-gray-900">
                        Control de Firmas y Posesión Física del Contrato
                    </h3>
                    <p class="text-xs text-gray-500">
                        Lleva el seguimiento exacto de firmas y custodia física del contrato; se sincroniza con el expediente del vehículo.
                    </p>
                </div>
            </div>

            <span
                class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold"
                :class="
                    todoCompletado
                        ? 'border border-emerald-300 bg-emerald-100 text-emerald-900'
                        : 'border border-amber-300 bg-amber-100 text-amber-900'
                "
            >
                <span
                    class="h-2 w-2 rounded-full"
                    :class="todoCompletado ? 'bg-emerald-600' : 'bg-amber-500'"
                />
                {{ todoCompletado ? 'Completado (4/4)' : `Pendiente (${totalCompletados}/4)` }}
            </span>
        </div>

        <form class="space-y-4 p-5" @submit.prevent="guardarControlFirmas">
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-4">
                <label
                    v-for="item in items"
                    :key="item.campo"
                    class="flex cursor-pointer flex-col justify-between gap-3 rounded-lg border p-4 transition"
                    :class="
                        form[item.campo]
                            ? 'border-emerald-300 bg-emerald-50/70 shadow-sm'
                            : 'border-gray-200 bg-white hover:border-amber-300 hover:bg-amber-50/30'
                    "
                >
                    <div class="flex items-start gap-3">
                        <input
                            v-model="form[item.campo]"
                            type="checkbox"
                            class="mt-0.5 h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                        />
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-bold text-gray-900">
                                {{ item.titulo }}
                            </p>
                            <p class="mt-1 text-xs text-gray-600">
                                {{ item.descripcion }}
                            </p>
                            <p
                                v-if="
                                    item.campo === 'contrato_en_oficina'
                                        && form.contrato_en_oficina
                                        && controlActual.contrato_en_oficina
                                        && (controlActual.contrato_posesion_fecha || controlActual.contrato_posesion_usuario)
                                "
                                class="mt-2 rounded border border-emerald-200 bg-emerald-100/80 px-2 py-1 text-[11px] font-semibold text-emerald-900"
                            >
                                ✓ Confirmado en posesión nuestra
                                <span v-if="controlActual.contrato_posesion_fecha">
                                    el {{ controlActual.contrato_posesion_fecha }}
                                </span>
                                <span v-if="controlActual.contrato_posesion_usuario">
                                    por {{ controlActual.contrato_posesion_usuario }}
                                </span>
                            </p>
                        </div>
                    </div>

                    <div class="flex justify-end">
                        <span
                            class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-bold"
                            :class="
                                form[item.campo]
                                    ? 'bg-emerald-100 text-emerald-800'
                                    : 'bg-amber-100 text-amber-800'
                            "
                        >
                            {{ form[item.campo] ? 'Completado' : 'Pendiente' }}
                        </span>
                    </div>
                </label>
            </div>

            <div>
                <label
                    :for="`obs-firmas-${validacion.id}`"
                    class="block text-xs font-semibold text-gray-700"
                >
                    Observación de control de contrato (opcional)
                </label>
                <textarea
                    :id="`obs-firmas-${validacion.id}`"
                    v-model="form.observacion_firmas"
                    rows="2"
                    maxlength="1000"
                    placeholder="Ej. Contrato firmado por proveedor el día de hoy; pendiente archivar copia en carpeta física."
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                />
                <p v-if="form.errors.observacion_firmas" class="mt-1 text-xs font-medium text-red-600">
                    {{ form.errors.observacion_firmas }}
                </p>
            </div>

            <div class="flex flex-col justify-between gap-3 border-t border-gray-100 pt-3 sm:flex-row sm:items-center">
                <p class="text-xs text-gray-500">
                    <template v-if="controlActual.actualizado_por">
                        Última actualización por <strong class="text-gray-800">{{ controlActual.actualizado_por }}</strong>
                        <span v-if="controlActual.actualizado_en">
                            el {{ fechaTexto(controlActual.actualizado_en) }}
                        </span>.
                    </template>
                    <template v-else>
                        Aún no se ha registrado una actualización de control de firmas.
                    </template>
                </p>

                <button
                    type="submit"
                    :disabled="form.processing"
                    class="inline-flex shrink-0 items-center justify-center rounded-md bg-gray-900 px-5 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {{ form.processing ? 'Guardando...' : 'Guardar control de firmas' }}
                </button>
            </div>
        </form>
    </section>
</template>
