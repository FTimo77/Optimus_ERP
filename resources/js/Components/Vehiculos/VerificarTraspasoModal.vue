<script setup>
import axios from 'axios';
import { onMounted, ref } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    modo: {
        type: String,
        default: 'postventa', // 'postventa' | 'compra_concesionario'
    },
});

const esCompraConcesionario = props.modo === 'compra_concesionario';

const emit = defineEmits(['close', 'confirmado']);

const consultando = ref(false);
const confirmando = ref(false);
const errorConsulta = ref('');
const errorConfirmacion = ref('');
const consultaRealizada = ref(false);
const propietarioOficial = ref('');
const compradorRegistrado = ref(props.vehiculo.comprador_venta_nombre || '');
const propietarioAnterior = ref(props.vehiculo.propietario_anterior_ingreso || '');

const consultarPropietarioActual = async () => {
    if (consultando.value) return;

    consultando.value = true;
    errorConsulta.value = '';
    errorConfirmacion.value = '';

    try {
        const { data } = await axios.post(
            route('vehiculos.consultar-propietario-postventa', props.vehiculo.id_vehiculo),
        );

        consultaRealizada.value = true;
        propietarioOficial.value = data?.propietario_oficial || '';
        if (data?.comprador_registrado) {
            compradorRegistrado.value = data.comprador_registrado;
        }
        if (data?.propietario_anterior_ingreso) {
            propietarioAnterior.value = data.propietario_anterior_ingreso;
        }

        if (!data?.ok) {
            errorConsulta.value = data?.error || 'No se pudo obtener el propietario actual desde el sistema oficial.';
        }
    } catch (error) {
        consultaRealizada.value = true;
        errorConsulta.value =
            error?.response?.data?.message ||
            error?.response?.data?.error ||
            'Error de conexión al consultar el propietario actual.';
    } finally {
        consultando.value = false;
    }
};

const confirmarCambioPropietario = async () => {
    if (confirmando.value) return;

    confirmando.value = true;
    errorConfirmacion.value = '';

    try {
        const rutaConfirmar = esCompraConcesionario
            ? route('vehiculos.confirmar-propietario-empresa', props.vehiculo.id_vehiculo)
            : route('vehiculos.confirmar-traspaso-propietario', props.vehiculo.id_vehiculo);

        const { data } = await axios.post(rutaConfirmar, {
            propietario_oficial: propietarioOficial.value || null,
        });

        emit('confirmado', {
            id_vehiculo: props.vehiculo.id_vehiculo,
            modo: props.modo,
            propietario_oficial:
                data?.propietario_empresa_confirmado ||
                data?.ultimo_propietario_consultado ||
                propietarioOficial.value ||
                '',
            message: data?.message || 'Traspaso de dominio confirmado.',
        });
    } catch (error) {
        errorConfirmacion.value =
            error?.response?.data?.message ||
            'No se pudo confirmar la verificación del traspaso. Inténtalo nuevamente.';
    } finally {
        confirmando.value = false;
    }
};

onMounted(() => {
    consultarPropietarioActual();
});
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
        @click.self="emit('close')"
    >
        <div class="w-full max-w-lg overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
            <!-- Cabecera -->
            <div class="flex items-start justify-between gap-3 border-b-4 border-amber-500 bg-gray-900 px-5 py-3.5 text-white">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-yellow-500 px-2 py-0.5 font-mono text-xs font-extrabold text-gray-950">
                            {{ vehiculo.id_vehiculo }}
                        </span>
                        <span
                            v-if="!esCompraConcesionario && vehiculo.dias_desde_venta"
                            class="rounded-full bg-amber-500/20 px-2.5 py-0.5 text-[11px] font-bold text-amber-300"
                        >
                            {{ vehiculo.dias_desde_venta }} días vendido
                        </span>
                        <span
                            v-else-if="esCompraConcesionario"
                            class="rounded-full bg-indigo-500/30 px-2.5 py-0.5 text-[11px] font-bold text-indigo-200"
                        >
                            Trámite Administrativo
                        </span>
                    </div>
                    <h3 class="mt-1 text-sm font-extrabold text-white">
                        {{
                            esCompraConcesionario
                                ? 'Verificar Transferencia de Dominio a Nuestro Nombre'
                                : 'Verificación Post-Venta de Traspaso de Dominio'
                        }}
                    </h3>
                    <p class="text-[11px] text-gray-300">
                        {{ vehiculo.marca?.nombre || '' }} {{ vehiculo.modelo || '' }}
                        <span v-if="vehiculo.anio">({{ vehiculo.anio }})</span>
                    </p>
                </div>
                <button
                    type="button"
                    class="rounded bg-gray-800 px-2 py-1 text-sm font-bold text-gray-300 hover:bg-gray-700 hover:text-white"
                    @click="emit('close')"
                >
                    ✕
                </button>
            </div>

            <!-- Cuerpo -->
            <div class="space-y-4 p-5 text-xs">
                <!-- Referencia de venta -->
                <div class="grid grid-cols-1 gap-2.5 rounded-lg border border-gray-200 bg-gray-50 p-3 sm:grid-cols-2">
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-gray-500">
                            Comprador registrado en venta
                        </span>
                        <p class="mt-0.5 font-bold text-gray-900">
                            {{ compradorRegistrado || 'No registrado' }}
                        </p>
                    </div>
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wide text-gray-500">
                            Propietario anterior (ingreso)
                        </span>
                        <p class="mt-0.5 font-semibold text-gray-700">
                            {{ propietarioAnterior || 'No registrado' }}
                        </p>
                    </div>
                </div>

                <!-- Resultado de consulta oficial (propietario.cjs) -->
                <div class="rounded-xl border border-indigo-200 bg-indigo-50/60 p-4">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] font-extrabold uppercase tracking-wider text-indigo-900">
                            Registro Oficial de Propietario
                        </span>
                        <button
                            type="button"
                            :disabled="consultando"
                            class="rounded-md border border-indigo-300 bg-white px-2.5 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100 disabled:opacity-50"
                            @click="consultarPropietarioActual"
                        >
                            {{ consultando ? 'Consultando...' : '↻ Consultar Propietario Actual' }}
                        </button>
                    </div>

                    <div v-if="consultando" class="mt-3 flex items-center gap-2 text-xs font-semibold text-indigo-800">
                        <span class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-indigo-600 border-t-transparent" />
                        <span>Consultando propietario actual en registro oficial...</span>
                    </div>

                    <div v-else-if="errorConsulta" role="alert" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-900">
                        <p class="font-bold">⚠️ {{ errorConsulta }}</p>
                        <p class="mt-1 text-[11px] text-amber-800">
                            Puedes reintentar la consulta o confirmar manualmente si ya verificaste el traspaso por fuera.
                        </p>
                    </div>

                    <div v-else-if="consultaRealizada" class="mt-3 rounded-lg border border-indigo-200 bg-white p-3">
                        <span class="block text-[10px] font-semibold uppercase text-gray-500">
                            Propietario actual en registro oficial:
                        </span>
                        <p class="mt-1 text-sm font-extrabold text-gray-950">
                            {{ propietarioOficial || 'Sin propietario visible en la consulta' }}
                        </p>
                    </div>
                </div>

                <p v-if="errorConfirmacion" role="alert" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 font-semibold text-red-700">
                    {{ errorConfirmacion }}
                </p>

                <!-- Acciones -->
                <div class="flex flex-col-reverse gap-2 border-t border-gray-200 pt-3 sm:flex-row sm:items-center sm:justify-between">
                    <button
                        type="button"
                        :disabled="confirmando"
                        class="rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                        @click="emit('close')"
                    >
                        Aún no realiza el traspaso (Cerrar)
                    </button>
                    <button
                        type="button"
                        :disabled="confirmando || consultando"
                        class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-extrabold text-white shadow-sm hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="confirmarCambioPropietario"
                    >
                        {{
                            confirmando
                                ? 'Confirmando...'
                                : esCompraConcesionario
                                  ? '✓ Confirmar: El propietario ya somos nosotros'
                                  : '✓ Confirmar: Ya es otra persona'
                        }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
