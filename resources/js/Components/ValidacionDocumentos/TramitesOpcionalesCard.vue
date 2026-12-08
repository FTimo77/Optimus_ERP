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

const tramites = computed(() => props.validacion.tramites_opcionales || {});

const configForm = useForm({
    requiere_transferencia_dominio: Boolean(tramites.value.requiere_transferencia_dominio),
    requiere_generar_matricula: Boolean(tramites.value.requiere_generar_matricula),
});

const formTransferencia = useForm({
    tipo: 'transferencia_dominio',
    monto: tramites.value.monto_transferencia_dominio ?? '',
    comprobante: null,
});

const formMatricula = useForm({
    tipo: 'generar_matricula',
    monto: tramites.value.monto_generar_matricula ?? '',
    comprobante: null,
});

watch(
    () => props.validacion.tramites_opcionales,
    (nuevo) => {
        if (!nuevo) return;
        configForm.requiere_transferencia_dominio = Boolean(nuevo.requiere_transferencia_dominio);
        configForm.requiere_generar_matricula = Boolean(nuevo.requiere_generar_matricula);
        if (nuevo.monto_transferencia_dominio !== null && nuevo.monto_transferencia_dominio !== undefined) {
            formTransferencia.monto = nuevo.monto_transferencia_dominio;
        }
        if (nuevo.monto_generar_matricula !== null && nuevo.monto_generar_matricula !== undefined) {
            formMatricula.monto = nuevo.monto_generar_matricula;
        }
    },
    { deep: true },
);

const hayPendientes = computed(
    () =>
        (Boolean(tramites.value.requiere_transferencia_dominio) && !Boolean(tramites.value.transferencia_dominio_saldada)) ||
        (Boolean(tramites.value.requiere_generar_matricula) && !Boolean(tramites.value.generar_matricula_saldada)),
);

const ningunoActivo = computed(
    () => !configForm.requiere_transferencia_dominio && !configForm.requiere_generar_matricula,
);

const guardarConfiguracion = () => {
    configForm.patch(route('validacion-documentos.tramites-opcionales.configurar', props.validacion.id), {
        preserveScroll: true,
    });
};

const saldarTransferencia = () => {
    formTransferencia.post(route('validacion-documentos.tramites-opcionales.saldar', props.validacion.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            formTransferencia.comprobante = null;
        },
    });
};

const saldarMatricula = () => {
    formMatricula.post(route('validacion-documentos.tramites-opcionales.saldar', props.validacion.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            formMatricula.comprobante = null;
        },
    });
};

const formatearDinero = (valor) =>
    Number(valor || 0).toLocaleString('es-EC', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: 2,
    });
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
                        Trámites Opcionales: Transferencia de Dominio y Matriculación
                    </h3>
                    <p class="text-xs text-gray-500">
                        Opcionales por defecto. Si activas alguno, requerirá monto y comprobante privado para saldarlo y pasar al Historial.
                    </p>
                </div>
            </div>

            <span
                class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold"
                :class="
                    hayPendientes
                        ? 'border border-amber-300 bg-amber-100 text-amber-900'
                        : 'border border-emerald-300 bg-emerald-100 text-emerald-900'
                "
            >
                <span
                    class="h-2 w-2 rounded-full"
                    :class="hayPendientes ? 'bg-amber-500' : 'bg-emerald-600'"
                />
                {{ hayPendientes ? 'Pendiente de saldar' : ningunoActivo ? 'No aplica (Opcional)' : 'Saldado' }}
            </span>
        </div>

        <div class="space-y-4 p-5">
            <!-- Interruptores independientes -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label
                    class="flex cursor-pointer items-center justify-between gap-3 rounded-lg border p-3.5 transition"
                    :class="
                        configForm.requiere_transferencia_dominio
                            ? 'border-indigo-300 bg-indigo-50/50'
                            : 'border-gray-200 bg-white hover:bg-gray-50'
                    "
                >
                    <div class="flex items-center gap-2.5">
                        <input
                            v-model="configForm.requiere_transferencia_dominio"
                            type="checkbox"
                            :disabled="configForm.processing"
                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            @change="guardarConfiguracion"
                        />
                        <div>
                            <p class="text-sm font-bold text-gray-900">Añadir transferencia de dominio</p>
                            <p class="text-[11px] text-gray-500">Opcional · Habilita registro de monto y comprobante.</p>
                        </div>
                    </div>
                    <span
                        v-if="tramites.transferencia_dominio_saldada"
                        class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800"
                    >
                        ✓ Saldado
                    </span>
                </label>

                <label
                    class="flex cursor-pointer items-center justify-between gap-3 rounded-lg border p-3.5 transition"
                    :class="
                        configForm.requiere_generar_matricula
                            ? 'border-indigo-300 bg-indigo-50/50'
                            : 'border-gray-200 bg-white hover:bg-gray-50'
                    "
                >
                    <div class="flex items-center gap-2.5">
                        <input
                            v-model="configForm.requiere_generar_matricula"
                            type="checkbox"
                            :disabled="configForm.processing"
                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            @change="guardarConfiguracion"
                        />
                        <div>
                            <p class="text-sm font-bold text-gray-900">Generar matrícula</p>
                            <p class="text-[11px] text-gray-500">Opcional · Habilita registro de monto y comprobante.</p>
                        </div>
                    </div>
                    <span
                        v-if="tramites.generar_matricula_saldada"
                        class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800"
                    >
                        ✓ Saldado
                    </span>
                </label>
            </div>

            <!-- Tarjeta 1: Transferencia de Dominio -->
            <div
                v-if="configForm.requiere_transferencia_dominio"
                class="rounded-xl border p-4"
                :class="
                    tramites.transferencia_dominio_saldada
                        ? 'border-emerald-300 bg-emerald-50/40'
                        : 'border-amber-300 bg-amber-50/30'
                "
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h4 class="text-sm font-bold text-gray-900">📑 Transferencia de Dominio</h4>
                        <p v-if="tramites.transferencia_dominio_saldada" class="mt-0.5 text-xs text-emerald-800">
                            Saldado por <strong>{{ formatearDinero(tramites.monto_transferencia_dominio) }}</strong>
                            <span v-if="tramites.transferencia_dominio_saldada_en">
                                el {{ fechaTexto(tramites.transferencia_dominio_saldada_en) }}
                            </span>.
                        </p>
                        <p v-else class="mt-0.5 text-xs text-amber-800">
                            Pendiente de saldar: ingresa el monto y sube la foto o PDF del comprobante.
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span
                            class="rounded-full px-2.5 py-0.5 text-xs font-bold"
                            :class="
                                tramites.transferencia_dominio_saldada
                                    ? 'bg-emerald-100 text-emerald-800'
                                    : 'bg-amber-100 text-amber-900'
                            "
                        >
                            {{ tramites.transferencia_dominio_saldada ? '✓ Saldado' : '⏳ Pendiente' }}
                        </span>
                        <a
                            v-if="tramites.comprobante_transferencia_dominio_url"
                            :href="tramites.comprobante_transferencia_dominio_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-md bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                        >
                            Ver / Descargar comprobante
                        </a>
                    </div>
                </div>

                <form
                    class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-12 md:items-end"
                    @submit.prevent="saldarTransferencia"
                >
                    <div class="md:col-span-3">
                        <label :for="`monto-td-${validacion.id}`" class="block text-xs font-semibold text-gray-700">
                            Monto transferencia ($) *
                        </label>
                        <input
                            :id="`monto-td-${validacion.id}`"
                            v-model="formTransferencia.monto"
                            type="number"
                            step="0.01"
                            min="0.01"
                            required
                            placeholder="Ej. 120.00"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="md:col-span-5">
                        <label :for="`comp-td-${validacion.id}`" class="block text-xs font-semibold text-gray-700">
                            Comprobante (Foto / PDF) *
                        </label>
                        <input
                            :id="`comp-td-${validacion.id}`"
                            type="file"
                            accept="image/jpeg,image/png,image/webp,.pdf"
                            required
                            class="mt-1 block w-full text-xs text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-gray-800"
                            @input="formTransferencia.comprobante = $event.target.files[0] || null"
                        />
                    </div>
                    <div class="md:col-span-4">
                        <button
                            type="submit"
                            :disabled="formTransferencia.processing || !formTransferencia.monto || !formTransferencia.comprobante"
                            class="w-full rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ formTransferencia.processing ? 'Guardando...' : 'Saldar / Registrar Transferencia de Dominio' }}
                        </button>
                    </div>
                </form>

                <p v-if="formTransferencia.errors.monto" class="mt-1.5 text-xs font-medium text-red-600">
                    {{ formTransferencia.errors.monto }}
                </p>
                <p v-if="formTransferencia.errors.comprobante" class="mt-1.5 text-xs font-medium text-red-600">
                    {{ formTransferencia.errors.comprobante }}
                </p>
            </div>

            <!-- Tarjeta 2: Generar Matrícula -->
            <div
                v-if="configForm.requiere_generar_matricula"
                class="rounded-xl border p-4"
                :class="
                    tramites.generar_matricula_saldada
                        ? 'border-emerald-300 bg-emerald-50/40'
                        : 'border-amber-300 bg-amber-50/30'
                "
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h4 class="text-sm font-bold text-gray-900">🚗 Generación de Matrícula</h4>
                        <p v-if="tramites.generar_matricula_saldada" class="mt-0.5 text-xs text-emerald-800">
                            Saldado por <strong>{{ formatearDinero(tramites.monto_generar_matricula) }}</strong>
                            <span v-if="tramites.generar_matricula_saldada_en">
                                el {{ fechaTexto(tramites.generar_matricula_saldada_en) }}
                            </span>.
                        </p>
                        <p v-else class="mt-0.5 text-xs text-amber-800">
                            Pendiente de saldar: ingresa el monto y sube la foto o PDF del comprobante de matrícula.
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span
                            class="rounded-full px-2.5 py-0.5 text-xs font-bold"
                            :class="
                                tramites.generar_matricula_saldada
                                    ? 'bg-emerald-100 text-emerald-800'
                                    : 'bg-amber-100 text-amber-900'
                            "
                        >
                            {{ tramites.generar_matricula_saldada ? '✓ Saldado' : '⏳ Pendiente' }}
                        </span>
                        <a
                            v-if="tramites.comprobante_generar_matricula_url"
                            :href="tramites.comprobante_generar_matricula_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-md bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                        >
                            Ver / Descargar comprobante
                        </a>
                    </div>
                </div>

                <form
                    class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-12 md:items-end"
                    @submit.prevent="saldarMatricula"
                >
                    <div class="md:col-span-3">
                        <label :for="`monto-mat-${validacion.id}`" class="block text-xs font-semibold text-gray-700">
                            Monto matrícula ($) *
                        </label>
                        <input
                            :id="`monto-mat-${validacion.id}`"
                            v-model="formMatricula.monto"
                            type="number"
                            step="0.01"
                            min="0.01"
                            required
                            placeholder="Ej. 240.00"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                        />
                    </div>
                    <div class="md:col-span-5">
                        <label :for="`comp-mat-${validacion.id}`" class="block text-xs font-semibold text-gray-700">
                            Comprobante (Foto / PDF) *
                        </label>
                        <input
                            :id="`comp-mat-${validacion.id}`"
                            type="file"
                            accept="image/jpeg,image/png,image/webp,.pdf"
                            required
                            class="mt-1 block w-full text-xs text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-gray-800"
                            @input="formMatricula.comprobante = $event.target.files[0] || null"
                        />
                    </div>
                    <div class="md:col-span-4">
                        <button
                            type="submit"
                            :disabled="formMatricula.processing || !formMatricula.monto || !formMatricula.comprobante"
                            class="w-full rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ formMatricula.processing ? 'Guardando...' : 'Saldar / Registrar Generación de Matrícula' }}
                        </button>
                    </div>
                </form>

                <p v-if="formMatricula.errors.monto" class="mt-1.5 text-xs font-medium text-red-600">
                    {{ formMatricula.errors.monto }}
                </p>
                <p v-if="formMatricula.errors.comprobante" class="mt-1.5 text-xs font-medium text-red-600">
                    {{ formMatricula.errors.comprobante }}
                </p>
            </div>
        </div>
    </section>
</template>
