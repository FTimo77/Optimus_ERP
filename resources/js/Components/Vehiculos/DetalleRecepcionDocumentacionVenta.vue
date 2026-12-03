<script setup>
import { formatearFecha, formatearMoneda } from '@/Composables/useInventarioVehiculos';
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
});

const ventaDoc = computed(() => props.vehiculo?.venta_documentacion_fisica ?? null);
const documentos = computed(() => ventaDoc.value?.documentos ?? []);

const obtenerRecibidosIniciales = (docData) =>
    (docData?.documentos ?? [])
        .filter((item) => Boolean(item.recibido_administrativo))
        .map((item) => item.clave);

const form = useForm({
    items_recibidos: obtenerRecibidosIniciales(ventaDoc.value),
    codigo_carpeta: ventaDoc.value?.codigo_carpeta ?? '',
    observaciones_administrativo: ventaDoc.value?.observaciones_administrativo ?? '',
});

watch(
    () => props.vehiculo?.venta_documentacion_fisica,
    (nuevo) => {
        if (!nuevo) {
            return;
        }
        form.items_recibidos = obtenerRecibidosIniciales(nuevo);
        form.codigo_carpeta = nuevo.codigo_carpeta ?? '';
        form.observaciones_administrativo = nuevo.observaciones_administrativo ?? '';
        form.clearErrors();
    },
    { deep: true },
);

const totalDocumentos = computed(() => documentos.value.length);
const seleccionadosCount = computed(() => form.items_recibidos.length);
const todosSeleccionados = computed(
    () => totalDocumentos.value > 0 && seleccionadosCount.value === totalDocumentos.value,
);
const yaCompleto = computed(() => Boolean(ventaDoc.value?.recepcion_completa));

const marcarTodosRecibidos = () => {
    form.items_recibidos = documentos.value.map((doc) => doc.clave);
};

const desmarcarTodos = () => {
    form.items_recibidos = [];
};

const confirmarRecepcion = () => {
    if (!ventaDoc.value || form.processing || form.items_recibidos.length === 0) {
        return;
    }

    form.post(route('vehiculos.recepcion-documentacion-venta.store', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
    });
};
</script>

<template>
    <section
        v-if="ventaDoc"
        class="rounded-lg border p-4 shadow-sm"
        :class="
            yaCompleto
                ? 'border-emerald-300 bg-emerald-50/40'
                : 'border-amber-300 bg-amber-50/40'
        "
    >
        <div class="mb-3 flex flex-wrap items-start justify-between gap-2">
            <div>
                <h4 class="text-sm font-bold text-gray-900">
                    📋 Recepción de Documentación Física de Venta
                </h4>
                <p class="mt-0.5 text-xs text-gray-600">
                    Verifica los documentos físicos entregados por el vendedor para cerrar la venta y marcar la unidad como <strong>Vendido</strong>.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                <span
                    class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold"
                    :class="
                        ventaDoc.es_credito
                            ? 'border-indigo-300 bg-indigo-50 text-indigo-800'
                            : 'border-sky-300 bg-sky-50 text-sky-800'
                    "
                >
                    {{ ventaDoc.es_credito ? `Crédito · ${totalDocumentos} docs` : `Contado · ${totalDocumentos} docs` }}
                </span>
                <span
                    class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold"
                    :class="
                        yaCompleto
                            ? 'border-emerald-300 bg-emerald-100 text-emerald-800'
                            : ventaDoc.estado_entrega === 'enviado_vendedor'
                              ? 'border-amber-300 bg-amber-100 text-amber-900'
                              : 'border-gray-300 bg-gray-100 text-gray-700'
                    "
                >
                    {{
                        yaCompleto
                            ? '✓ Recibido completo (Vendido)'
                            : ventaDoc.estado_entrega === 'enviado_vendedor'
                              ? '📦 Enviado por vendedor'
                              : '⏳ Pendiente de entrega'
                    }}
                </span>
            </div>
        </div>

        <!-- Resumen de la venta -->
        <div class="mb-3 grid grid-cols-1 gap-2 rounded-md border border-gray-200 bg-white p-3 text-xs sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <span class="block text-[10px] font-bold uppercase text-gray-400">Venta / Comprador</span>
                <span class="font-bold text-gray-900">#{{ ventaDoc.id_venta }} · {{ ventaDoc.comprador_nombre || 'Sin comprador' }}</span>
                <span v-if="ventaDoc.comprador_cedula" class="block text-[11px] text-gray-500">CI/RUC: {{ ventaDoc.comprador_cedula }}</span>
            </div>
            <div>
                <span class="block text-[10px] font-bold uppercase text-gray-400">Vendedor</span>
                <span class="font-semibold text-gray-900">{{ ventaDoc.entregado_por_nombre || ventaDoc.vendedor_nombre || 'N/A' }}</span>
                <span v-if="ventaDoc.fecha_entrega" class="block text-[11px] text-gray-500">
                    Enviado: {{ formatearFecha(ventaDoc.fecha_entrega) }}
                </span>
            </div>
            <div>
                <span class="block text-[10px] font-bold uppercase text-gray-400">Monto Acordado</span>
                <span class="font-bold text-gray-900">{{ formatearMoneda(ventaDoc.precio_venta) }}</span>
            </div>
            <div>
                <span class="block text-[10px] font-bold uppercase text-gray-400">Progreso Recepción</span>
                <span class="font-bold" :class="yaCompleto ? 'text-emerald-700' : 'text-amber-700'">
                    {{ ventaDoc.recibidos_count }} / {{ totalDocumentos }} recibidos
                </span>
                <span v-if="ventaDoc.receptor_nombre" class="block text-[11px] text-gray-500">
                    Receptor: {{ ventaDoc.receptor_nombre }}
                </span>
            </div>
        </div>

        <div
            v-if="ventaDoc.observaciones_vendedor"
            class="mb-3 rounded-md border border-blue-200 bg-blue-50/70 px-3 py-2 text-xs text-blue-900"
        >
            <span class="font-bold">Nota del vendedor:</span> {{ ventaDoc.observaciones_vendedor }}
        </div>

        <!-- Checklist de documentos -->
        <div class="rounded-md border border-gray-200 bg-white">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-3 py-2">
                <span class="text-xs font-bold uppercase tracking-wide text-gray-700">
                    Checklist de Documentos Requeridos ({{ seleccionadosCount }}/{{ totalDocumentos }})
                </span>
                <div v-if="!yaCompleto" class="flex items-center gap-2">
                    <button
                        type="button"
                        @click="marcarTodosRecibidos"
                        class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 hover:bg-emerald-100"
                    >
                        Marcar todos
                    </button>
                    <button
                        v-if="seleccionadosCount > 0"
                        type="button"
                        @click="desmarcarTodos"
                        class="rounded border border-gray-300 bg-white px-2 py-0.5 text-[11px] font-semibold text-gray-600 hover:bg-gray-100"
                    >
                        Limpiar
                    </button>
                </div>
            </div>

            <div class="divide-y divide-gray-100">
                <label
                    v-for="doc in documentos"
                    :key="doc.clave"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 text-xs transition"
                    :class="yaCompleto ? 'cursor-default bg-emerald-50/20' : 'cursor-pointer hover:bg-gray-50'"
                >
                    <div class="flex items-center gap-2.5">
                        <input
                            v-model="form.items_recibidos"
                            type="checkbox"
                            :value="doc.clave"
                            :disabled="yaCompleto || form.processing"
                            class="h-4 w-4 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500 disabled:opacity-70"
                        />
                        <div>
                            <span class="font-semibold text-gray-900">{{ doc.etiqueta }}</span>
                            <span
                                v-if="doc.fecha_recepcion"
                                class="ml-2 text-[10px] text-emerald-700"
                            >
                                (Recibido: {{ formatearFecha(doc.fecha_recepcion) }})
                            </span>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5">
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold"
                            :class="
                                doc.entregado_vendedor
                                    ? 'bg-emerald-100 text-emerald-800'
                                    : 'bg-gray-100 text-gray-500'
                            "
                        >
                            {{ doc.entregado_vendedor ? '✓ Entregado vendedor' : 'Sin marcar vendedor' }}
                        </span>
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold"
                            :class="
                                doc.recibido_administrativo
                                    ? 'bg-blue-100 text-blue-800'
                                    : 'bg-amber-50 text-amber-700'
                            "
                        >
                            {{ doc.recibido_administrativo ? '✓ Recibido Admin' : 'Pendiente Admin' }}
                        </span>
                    </div>
                </label>
            </div>
        </div>

        <p v-if="form.errors.items_recibidos" class="mt-2 text-xs font-semibold text-red-600">
            {{ form.errors.items_recibidos }}
        </p>

        <!-- Datos de archivo / observaciones y botón de confirmación -->
        <div v-if="!yaCompleto" class="mt-3 space-y-3">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-600">
                        Código de carpeta / archivo (opcional)
                    </label>
                    <input
                        v-model="form.codigo_carpeta"
                        type="text"
                        maxlength="80"
                        placeholder="Ej. VENTA-2026-0045"
                        class="w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-emerald-500 focus:ring-emerald-500"
                    />
                    <p v-if="form.errors.codigo_carpeta" class="mt-1 text-[11px] text-red-600">
                        {{ form.errors.codigo_carpeta }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-600">
                        Observaciones de Administración (opcional)
                    </label>
                    <input
                        v-model="form.observaciones_administrativo"
                        type="text"
                        maxlength="1000"
                        placeholder="Ej. Documentación original completa y firmada"
                        class="w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-emerald-500 focus:ring-emerald-500"
                    />
                    <p v-if="form.errors.observaciones_administrativo" class="mt-1 text-[11px] text-red-600">
                        {{ form.errors.observaciones_administrativo }}
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-[11px] text-gray-600">
                    <span v-if="todosSeleccionados" class="font-semibold text-emerald-700">
                        Al confirmar, la venta quedará aprobada y el vehículo pasará a estado Vendido.
                    </span>
                    <span v-else>
                        Marca los {{ totalDocumentos }} documentos requeridos para pasar la unidad a Vendido, o guarda un avance parcial.
                    </span>
                </p>
                <button
                    type="button"
                    @click="confirmarRecepcion"
                    :disabled="form.processing || seleccionadosCount === 0"
                    class="inline-flex items-center gap-1.5 rounded-md px-4 py-2 text-xs font-bold text-white shadow-sm transition disabled:cursor-not-allowed disabled:opacity-50"
                    :class="
                        todosSeleccionados
                            ? 'bg-emerald-600 hover:bg-emerald-700'
                            : 'bg-amber-600 hover:bg-amber-700'
                    "
                >
                    <span v-if="form.processing">Guardando recepción...</span>
                    <span v-else-if="todosSeleccionados">✅ Confirmar recepción completa y pasar a Vendido</span>
                    <span v-else>💾 Guardar recepción parcial ({{ seleccionadosCount }}/{{ totalDocumentos }})</span>
                </button>
            </div>
        </div>

        <!-- Pie informativo cuando ya está completo -->
        <div
            v-else
            class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-100/60 px-3 py-2 text-xs text-emerald-900"
        >
            <div>
                <span class="font-bold">✅ Recepción física completada</span>
                <span v-if="ventaDoc.receptor_nombre"> por {{ ventaDoc.receptor_nombre }}</span>
                <span v-if="ventaDoc.fecha_recepcion"> el {{ formatearFecha(ventaDoc.fecha_recepcion) }}</span>.
            </div>
            <div class="flex flex-wrap items-center gap-3 text-[11px]">
                <span v-if="ventaDoc.codigo_carpeta">
                    <strong>Carpeta:</strong> {{ ventaDoc.codigo_carpeta }}
                </span>
                <span v-if="ventaDoc.observaciones_administrativo">
                    <strong>Obs.:</strong> {{ ventaDoc.observaciones_administrativo }}
                </span>
            </div>
        </div>
    </section>
</template>
