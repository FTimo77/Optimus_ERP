<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import VerificarTraspasoModal from '@/Components/Vehiculos/VerificarTraspasoModal.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
});

const tramites = computed(() => props.vehiculo.tramites_administrativos || {});
const modalVerificarAbierto = ref(false);
const mensajeConfirmacion = ref('');
const hoyIso = new Date().toISOString().slice(0, 10);

const configForm = useForm({
    solicitar_matricula: Boolean(tramites.value.solicitar_matricula),
    solicitar_transferencia: Boolean(tramites.value.solicitar_transferencia),
});

const formMatricula = useForm({
    tipo: 'matricula',
    monto: tramites.value.monto_matricula ?? '',
    comprobante: null,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});

const formTransferencia = useForm({
    tipo: 'transferencia',
    monto: tramites.value.monto_transferencia ?? '',
    comprobante: null,
    fecha_comprobante: hoyIso,
    nombre_pagador: '',
    numero_comprobante: '',
    banco_comprobante: '',
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
});

const formArchivoMatricula = useForm({
    archivo: null,
});

watch(
    () => props.vehiculo.tramites_administrativos,
    (nuevo) => {
        if (!nuevo) return;
        configForm.solicitar_matricula = Boolean(nuevo.solicitar_matricula);
        configForm.solicitar_transferencia = Boolean(nuevo.solicitar_transferencia);
        if (nuevo.monto_matricula !== null && nuevo.monto_matricula !== undefined) {
            formMatricula.monto = nuevo.monto_matricula;
        }
        if (nuevo.monto_transferencia !== null && nuevo.monto_transferencia !== undefined) {
            formTransferencia.monto = nuevo.monto_transferencia;
        }
    },
    { deep: true },
);

const guardarConfiguracion = () => {
    configForm.patch(route('vehiculos.tramites-admin.configurar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
    });
};

const saldarMatricula = () => {
    formMatricula.post(route('vehiculos.tramites-admin.saldar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            formMatricula.comprobante = null;
        },
    });
};

const saldarTransferencia = () => {
    formTransferencia.post(route('vehiculos.tramites-admin.saldar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            formTransferencia.comprobante = null;
        },
    });
};

const subirArchivoMatricula = () => {
    if (!formArchivoMatricula.archivo) return;
    formArchivoMatricula.post(route('vehiculos.matricula-actualizada.store', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            formArchivoMatricula.archivo = null;
        },
    });
};

const onPropietarioConfirmado = ({ message }) => {
    modalVerificarAbierto.value = false;
    mensajeConfirmacion.value = message || 'Propietario confirmado a nombre del concesionario.';
    router.reload({ only: ['vehiculos'], preserveScroll: true });
};

const formatearDinero = (valor) =>
    Number(valor || 0).toLocaleString('es-EC', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: 2,
    });
</script>

<template>
    <section class="overflow-hidden rounded-xl border border-indigo-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-200 bg-gray-900 px-4 py-3 text-white">
            <div>
                <h4 class="text-sm font-extrabold text-yellow-400">
                    📋 Trámites Administrativos: Matrícula y Transferencia de Dominio
                </h4>
                <p class="text-[11px] text-gray-300">
                    Exclusivo Administración / Administrador · Liquidación con comprobante IA (Pagos y Costos), matrícula actualizada y verificación oficial de propietario.
                </p>
            </div>
            <span
                v-if="tramites.alerta_verificar_propietario_empresa"
                class="rounded-full bg-orange-500 px-2.5 py-0.5 text-[10px] font-extrabold text-white"
            >
                ⚠ Verificación de propietario pendiente
            </span>
            <span
                v-else-if="tramites.transferencia_empresa_verificada"
                class="rounded-full bg-emerald-600 px-2.5 py-0.5 text-[10px] font-bold text-white"
            >
                ✓ A nuestro nombre
            </span>
        </div>

        <div class="space-y-4 p-4 text-xs">
            <div v-if="mensajeConfirmacion" role="status" class="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 font-bold text-emerald-900">
                ✅ {{ mensajeConfirmacion }}
            </div>

            <!-- Selectores de solicitud de trámites -->
            <form
                class="flex flex-col gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3.5 sm:flex-row sm:items-center sm:justify-between"
                @submit.prevent="guardarConfiguracion"
            >
                <div class="flex flex-wrap items-center gap-4">
                    <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                        <input
                            v-model="configForm.solicitar_matricula"
                            type="checkbox"
                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span>Solicitar Generación de Matrícula</span>
                    </label>
                    <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                        <input
                            v-model="configForm.solicitar_transferencia"
                            type="checkbox"
                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span>Solicitar Transferencia de Dominio</span>
                    </label>
                </div>
                <button
                    type="submit"
                    :disabled="configForm.processing"
                    class="w-fit shrink-0 rounded-md bg-gray-900 px-3.5 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                >
                    {{ configForm.processing ? 'Guardando...' : 'Guardar selección' }}
                </button>
            </form>

            <!-- TARJETA 1: GENERACIÓN DE MATRÍCULA + ACTUALIZACIÓN DE ARCHIVO -->
            <div
                v-if="tramites.solicitar_matricula"
                class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/30 p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h5 class="text-xs font-extrabold uppercase tracking-wide text-indigo-950">
                        🪪 Generación de Matrícula
                    </h5>
                    <span
                        v-if="tramites.matricula_saldada"
                        class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                    >
                        ✓ Saldada · {{ formatearDinero(tramites.monto_matricula) }}
                    </span>
                    <span v-else class="rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-900">
                        Pendiente de saldar
                    </span>
                </div>

                <!-- Liquidación con LectorComprobanteForm -->
                <div v-if="tramites.matricula_saldada" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50/80 px-3 py-2">
                    <span class="font-semibold text-emerald-900">
                        Gasto registrado en Pagos y Costos ({{ formatearDinero(tramites.monto_matricula) }}) · Contrato actualizado a <strong>Propio</strong>.
                    </span>
                    <a
                        v-if="tramites.comprobante_matricula_url"
                        :href="tramites.comprobante_matricula_url"
                        class="rounded bg-white px-2.5 py-1 font-bold text-emerald-800 ring-1 ring-emerald-300 hover:bg-emerald-100"
                    >
                        🧾 Descargar comprobante
                    </a>
                </div>

                <form v-else class="space-y-3" @submit.prevent="saldarMatricula">
                    <LectorComprobanteForm
                        :form="formMatricula"
                        modulo="inventario_tramites"
                        campo-monto="monto"
                        campo-archivo="comprobante"
                    />
                    <p v-if="formMatricula.errors.monto || formMatricula.errors.comprobante" class="font-semibold text-red-700">
                        {{ formMatricula.errors.monto || formMatricula.errors.comprobante }}
                    </p>
                    <div class="flex justify-end">
                        <button
                            type="submit"
                            :disabled="formMatricula.processing || !formMatricula.comprobante || Number(formMatricula.monto) <= 0"
                            class="rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ formMatricula.processing ? 'Guardando...' : 'Saldar Generación de Matrícula y sumar a Costos' }}
                        </button>
                    </div>
                </form>

                <!-- Bloque de Subir / Actualizar Archivo de Matrícula -->
                <div class="space-y-2 rounded-lg border border-sky-200 bg-white p-3.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <p class="font-bold text-gray-900">📄 Archivo de Nueva Matrícula (Almacenamiento Privado)</p>
                            <p class="text-[11px] text-gray-500">
                                Sube el PDF o imagen de la matrícula actualizada para reemplazar la referencia vigente del vehículo.
                            </p>
                        </div>
                        <a
                            v-if="tramites.matricula_actualizada_url"
                            :href="tramites.matricula_actualizada_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded-md bg-sky-50 px-3 py-1.5 font-bold text-sky-800 ring-1 ring-sky-300 hover:bg-sky-100"
                        >
                            ⬇ Ver / Descargar Matrícula Actualizada
                        </a>
                    </div>

                    <form class="flex flex-col gap-2 sm:flex-row sm:items-center" @submit.prevent="subirArchivoMatricula">
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            required
                            class="block w-full text-xs text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-sky-700 file:px-3 py-1.5 file:text-xs file:font-bold file:text-white hover:file:bg-sky-800"
                            @change="formArchivoMatricula.archivo = $event.target.files?.[0] || null"
                        />
                        <button
                            type="submit"
                            :disabled="formArchivoMatricula.processing || !formArchivoMatricula.archivo"
                            class="shrink-0 rounded-md bg-sky-700 px-4 py-2 text-xs font-bold text-white hover:bg-sky-800 disabled:opacity-50"
                        >
                            {{ formArchivoMatricula.processing ? 'Subiendo...' : 'Subir / Actualizar Archivo de Matrícula' }}
                        </button>
                    </form>
                    <p v-if="formArchivoMatricula.errors.archivo" class="font-semibold text-red-700">
                        {{ formArchivoMatricula.errors.archivo }}
                    </p>
                </div>
            </div>

            <!-- TARJETA 2: TRANSFERENCIA DE DOMINIO -->
            <div
                v-if="tramites.solicitar_transferencia"
                class="space-y-3 rounded-xl border border-amber-200 bg-amber-50/30 p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h5 class="text-xs font-extrabold uppercase tracking-wide text-amber-950">
                        📝 Transferencia de Dominio
                    </h5>
                    <span
                        v-if="tramites.transferencia_saldada"
                        class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                    >
                        ✓ Saldada · {{ formatearDinero(tramites.monto_transferencia) }}
                    </span>
                    <span v-else class="rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-900">
                        Pendiente de saldar
                    </span>
                </div>

                <div v-if="tramites.transferencia_saldada" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50/80 px-3 py-2">
                    <span class="font-semibold text-emerald-900">
                        Transferencia de dominio registrada en Pagos y Costos ({{ formatearDinero(tramites.monto_transferencia) }}).
                    </span>
                    <a
                        v-if="tramites.comprobante_transferencia_url"
                        :href="tramites.comprobante_transferencia_url"
                        class="rounded bg-white px-2.5 py-1 font-bold text-emerald-800 ring-1 ring-emerald-300 hover:bg-emerald-100"
                    >
                        🧾 Descargar comprobante
                    </a>
                </div>

                <form v-else class="space-y-3" @submit.prevent="saldarTransferencia">
                    <LectorComprobanteForm
                        :form="formTransferencia"
                        modulo="inventario_tramites"
                        campo-monto="monto"
                        campo-archivo="comprobante"
                    />
                    <p v-if="formTransferencia.errors.monto || formTransferencia.errors.comprobante" class="font-semibold text-red-700">
                        {{ formTransferencia.errors.monto || formTransferencia.errors.comprobante }}
                    </p>
                    <div class="flex justify-end">
                        <button
                            type="submit"
                            :disabled="formTransferencia.processing || !formTransferencia.comprobante || Number(formTransferencia.monto) <= 0"
                            class="rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                        >
                            {{ formTransferencia.processing ? 'Guardando...' : 'Saldar Transferencia de Dominio y sumar a Costos' }}
                        </button>
                    </div>
                </form>
            </div>

            <!-- VERIFICACIÓN DE PROPIETARIO A NOMBRE DEL CONCESIONARIO (propietario.cjs) -->
            <div
                v-if="tramites.solicitar_transferencia || tramites.solicitar_matricula"
                class="flex flex-col justify-between gap-3 rounded-xl border p-3.5 sm:flex-row sm:items-center"
                :class="
                    tramites.transferencia_empresa_verificada
                        ? 'border-emerald-300 bg-emerald-50/70'
                        : 'border-orange-300 bg-orange-50/70'
                "
            >
                <div>
                    <p class="font-extrabold text-gray-900">
                        {{
                            tramites.transferencia_empresa_verificada
                                ? '✓ Propietario confirmado a nombre del concesionario'
                                : '⚠ Verificación de propietario en registro oficial (propietario.cjs)'
                        }}
                    </p>
                    <p v-if="tramites.transferencia_empresa_verificada" class="mt-0.5 text-[11px] text-emerald-900">
                        Confirmado como: <strong>{{ tramites.propietario_empresa_confirmado }}</strong>
                    </p>
                    <p v-else class="mt-0.5 text-[11px] text-orange-900">
                        Consulta el registro oficial para comprobar si el vehículo ya figura a nuestro nombre y cerrar la alerta.
                    </p>
                </div>
                <button
                    v-if="!tramites.transferencia_empresa_verificada"
                    type="button"
                    class="shrink-0 rounded-lg bg-orange-600 px-3.5 py-2 text-xs font-extrabold text-white shadow-xs hover:bg-orange-700"
                    @click="modalVerificarAbierto = true"
                >
                    🔍 Verificar propietario (Ya somos nosotros)
                </button>
            </div>
        </div>

        <VerificarTraspasoModal
            v-if="modalVerificarAbierto"
            :vehiculo="vehiculo"
            modo="compra_concesionario"
            @close="modalVerificarAbierto = false"
            @confirmado="onPropietarioConfirmado"
        />
    </section>
</template>
