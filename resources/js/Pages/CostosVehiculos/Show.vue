<script setup>
import LectorComprobanteForm from '@/Components/Comprobantes/LectorComprobanteForm.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    gastos: {
        type: Array,
        default: () => [],
    },
    porCategoria: {
        type: Array,
        default: () => [],
    },
    categorias: {
        type: Array,
        default: () => [],
    },
    proveedores: {
        type: Array,
        default: () => [],
    },
    success: {
        type: String,
        default: null,
    },
});

const lectorKey = ref(0);
const hoyIso = new Date().toISOString().slice(0, 10);

const form = useForm({
    categoria: 'Gastos Menores / Varios',
    concepto: '',
    monto: '',
    fecha_comprobante: hoyIso,
    proveedor_id: '',
    nombre_pagador: '',
    numero_comprobante: '',
    numero_factura: '',
    banco_comprobante: '',
    archivo_comprobante: null,
    archivo_factura: null,
    lectura_manual_forzada: false,
    datos_ocr_comprobante: '',
    observaciones: '',
});

const onSeleccionarFactura = (event) => {
    form.archivo_factura = event.target.files?.[0] || null;
};

const enviarGasto = () => {
    form.post(route('costos-vehiculos.store', props.vehiculo.placa), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            form.reset();
            form.categoria = 'Gastos Menores / Varios';
            form.fecha_comprobante = hoyIso;
            lectorKey.value += 1;
        },
    });
};

const eliminandoId = ref(null);
const eliminarGasto = (gasto) => {
    if (!gasto.es_manual || eliminandoId.value !== null) {
        return;
    }
    if (!window.confirm(`¿Eliminar el gasto "${gasto.concepto}" por ${formatoMoneda(gasto.monto)}?`)) {
        return;
    }

    eliminandoId.value = gasto.id;
    router.delete(route('costos-vehiculos.destroy', [props.vehiculo.placa, gasto.id]), {
        preserveScroll: true,
        onFinish: () => {
            eliminandoId.value = null;
        },
    });
};

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;

const claseOrigen = (origen) => {
    if (origen === 'Compras') {
        return 'border-indigo-300 bg-indigo-50 text-indigo-800';
    }
    if (origen === 'Validación Documental') {
        return 'border-violet-300 bg-violet-50 text-violet-800';
    }
    if (origen === 'Inventario') {
        return 'border-sky-300 bg-sky-50 text-sky-800';
    }
    return 'border-amber-300 bg-amber-50 text-amber-900';
};
</script>

<template>
    <Head :title="`Costos y Pagos — ${vehiculo.placa}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    <Link
                        :href="route('costos-vehiculos.index')"
                        class="inline-flex items-center rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-700 shadow-2xs transition hover:bg-gray-50"
                    >
                        ← Volver
                    </Link>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-gray-900 px-2.5 py-0.5 font-mono text-sm font-black text-yellow-400">
                                {{ vehiculo.placa }}
                            </span>
                            <h2 class="text-lg font-extrabold leading-tight text-gray-900">
                                {{ vehiculo.marca }} {{ vehiculo.modelo }} {{ vehiculo.anio }}
                            </h2>
                            <span class="rounded-full border border-gray-200 bg-gray-100 px-2.5 py-0.5 text-xs font-bold text-gray-700">
                                {{ vehiculo.estado }}
                            </span>
                        </div>
                        <p class="mt-0.5 text-xs text-gray-500">
                            Color: {{ vehiculo.color || 'Sin color' }} · Patio: {{ vehiculo.patio }}
                            <span v-if="vehiculo.proveedor_inicial"> · Proveedor origen: {{ vehiculo.proveedor_inicial }}</span>
                        </p>
                    </div>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                <!-- Flash success -->
                <div
                    v-if="success"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-900 shadow-2xs"
                >
                    ✓ {{ success }}
                </div>

                <!-- 4 Tarjetas Financieras Comparativas -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            1. Costo de Adquisición
                        </p>
                        <p class="mt-1 text-2xl font-black text-gray-900">
                            {{ formatoMoneda(vehiculo.costo_adquisicion) }}
                        </p>
                        <p class="mt-1 text-[11px] text-gray-500">Valor inicial de compra del auto</p>
                    </div>

                    <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-amber-800">
                            2. Gastos Acumulados
                        </p>
                        <p class="mt-1 text-2xl font-black text-amber-900">
                            {{ formatoMoneda(vehiculo.gastos_acumulados) }}
                        </p>
                        <p class="mt-1 text-[11px] text-amber-800">
                            {{ gastos.length }} registro(s) sincronizados y manuales
                        </p>
                    </div>

                    <div class="rounded-xl border border-gray-800 bg-gray-900 p-4 text-white shadow-2xs">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-yellow-400">
                            3. Costo Total Real
                        </p>
                        <p class="mt-1 text-2xl font-black text-white">
                            {{ formatoMoneda(vehiculo.costo_total_real) }}
                        </p>
                        <p class="mt-1 text-[11px] text-gray-300">Adquisición + Gastos Acumulados</p>
                    </div>

                    <div
                        class="rounded-xl border p-4 shadow-2xs"
                        :class="
                            vehiculo.precio_venta <= 0
                                ? 'border-gray-200 bg-gray-50'
                                : vehiculo.estado_margen === 'perdida'
                                  ? 'border-red-300 bg-red-50'
                                  : vehiculo.estado_margen === 'bajo'
                                    ? 'border-amber-300 bg-amber-50'
                                    : 'border-emerald-300 bg-emerald-50'
                        "
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-[11px] font-bold uppercase tracking-wide text-gray-700">
                                4. Utilidad Neta Real
                            </p>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                                :class="
                                    vehiculo.tipo_precio_venta === 'vendido'
                                        ? 'bg-indigo-100 text-indigo-800'
                                        : 'bg-white text-gray-600'
                                "
                            >
                                {{ vehiculo.tipo_precio_venta === 'vendido' ? 'Vendido' : 'Sugerido' }}:
                                {{ formatoMoneda(vehiculo.precio_venta) }}
                            </span>
                        </div>
                        <p
                            v-if="vehiculo.precio_venta > 0"
                            class="mt-1 text-2xl font-black"
                            :class="
                                vehiculo.estado_margen === 'perdida'
                                    ? 'text-red-800'
                                    : vehiculo.estado_margen === 'bajo'
                                      ? 'text-amber-900'
                                      : 'text-emerald-800'
                            "
                        >
                            {{ formatoMoneda(vehiculo.utilidad_neta) }}
                        </p>
                        <p v-else class="mt-1 text-lg font-bold text-gray-500">Sin precio de venta</p>
                        <p v-if="vehiculo.precio_venta > 0" class="mt-1 text-[11px] font-bold text-gray-700">
                            Margen neto: {{ vehiculo.margen_porcentaje }}%
                        </p>
                    </div>
                </div>

                <!-- Layout 2 columnas: Formulario de Nuevo Gasto (Izq) + Desglose (Der) -->
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <!-- Formulario de Nuevo Gasto con OCR Reutilizable -->
                    <div class="lg:col-span-5">
                        <form
                            class="space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-2xs"
                            @submit.prevent="enviarGasto"
                        >
                            <div class="border-b border-gray-100 pb-3">
                                <h3 class="text-base font-extrabold text-gray-900">
                                    ➕ Registrar Nuevo Gasto / Pago
                                </h3>
                                <p class="mt-0.5 text-xs text-gray-500">
                                    Sube el comprobante para autocompletar con Gemini Vision o ingresa los datos manualmente.
                                </p>
                            </div>

                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label class="block text-xs font-bold text-gray-700">Categoría del gasto *</label>
                                    <select
                                        v-model="form.categoria"
                                        required
                                        class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                    >
                                        <option v-for="cat in categorias" :key="cat" :value="cat">
                                            {{ cat }}
                                        </option>
                                    </select>
                                    <p v-if="form.errors.categoria" class="mt-1 text-xs font-semibold text-red-600">
                                        {{ form.errors.categoria }}
                                    </p>
                                </div>

                                <div class="sm:col-span-2">
                                    <label class="block text-xs font-bold text-gray-700">Concepto / Detalle *</label>
                                    <input
                                        v-model="form.concepto"
                                        type="text"
                                        required
                                        maxlength="255"
                                        placeholder="Ej. Lavado expreso, cambio de aceite y filtro, grúa..."
                                        class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                    />
                                    <p v-if="form.errors.concepto" class="mt-1 text-xs font-semibold text-red-600">
                                        {{ form.errors.concepto }}
                                    </p>
                                </div>

                                <div class="sm:col-span-2">
                                    <label class="block text-xs font-bold text-gray-700">Proveedor / Taller (Opcional)</label>
                                    <select
                                        v-model="form.proveedor_id"
                                        class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                    >
                                        <option value="">Sin proveedor específico / Gasto menor</option>
                                        <option
                                            v-for="prov in proveedores"
                                            :key="prov.id_proveedor"
                                            :value="prov.id_proveedor"
                                        >
                                            {{ prov.nombre }}{{ prov.tipo ? ` (${prov.tipo})` : '' }}
                                        </option>
                                    </select>
                                </div>
                            </div>

                            <!-- Componente Reutilizable OCR de Comprobantes -->
                            <LectorComprobanteForm
                                :key="lectorKey"
                                :form="form"
                                modulo="costos_vehiculos"
                                campo-monto="monto"
                                campo-archivo="archivo_comprobante"
                                :requerido="false"
                            />
                            <p v-if="form.errors.monto" class="text-xs font-semibold text-red-600">
                                {{ form.errors.monto }}
                            </p>
                            <p v-if="form.errors.archivo_comprobante" class="text-xs font-semibold text-red-600">
                                {{ form.errors.archivo_comprobante }}
                            </p>

                            <!-- Factura opcional -->
                            <div class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-gray-50/60 p-3 sm:grid-cols-2">
                                <div>
                                    <label class="block text-xs font-bold text-gray-700">N.º Factura (Opcional)</label>
                                    <input
                                        v-model="form.numero_factura"
                                        type="text"
                                        maxlength="80"
                                        placeholder="001-001-000123"
                                        class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                    />
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-gray-700">Factura PDF / Imagen</label>
                                    <input
                                        :key="`fact-${lectorKey}`"
                                        type="file"
                                        accept=".pdf,.jpg,.jpeg,.png,.webp"
                                        class="mt-1 block w-full text-[11px] text-gray-700 file:mr-2 file:rounded file:border-0 file:bg-gray-800 file:px-2.5 py-1 file:text-[11px] file:font-bold file:text-yellow-400"
                                        @change="onSeleccionarFactura"
                                    />
                                </div>
                            </div>

                            <div>
                                <label class="block text-xs font-bold text-gray-700">Observaciones (Opcional)</label>
                                <textarea
                                    v-model="form.observaciones"
                                    rows="2"
                                    maxlength="2000"
                                    placeholder="Notas adicionales para auditoría contable..."
                                    class="mt-1 w-full rounded-lg border-gray-300 text-xs shadow-2xs focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>

                            <button
                                type="submit"
                                :disabled="form.processing"
                                class="w-full rounded-lg bg-gray-900 px-4 py-2.5 text-sm font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800 disabled:opacity-50"
                            >
                                {{ form.processing ? 'Guardando gasto...' : 'Guardar Gasto y Recalcular Costo Total' }}
                            </button>
                        </form>
                    </div>

                    <!-- Desglose por Categoría + Tabla Cronológica -->
                    <div class="space-y-5 lg:col-span-7">
                        <!-- Resumen por categoría -->
                        <div
                            v-if="porCategoria.length > 0"
                            class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs"
                        >
                            <h3 class="text-xs font-extrabold uppercase tracking-wide text-gray-600">
                                Desglose por Categoría
                            </h3>
                            <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <div
                                    v-for="cat in porCategoria"
                                    :key="cat.categoria"
                                    class="flex items-center justify-between rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 text-xs"
                                >
                                    <div>
                                        <p class="font-bold text-gray-900">{{ cat.categoria }}</p>
                                        <p class="text-[11px] text-gray-500">{{ cat.cantidad }} movimiento(s)</p>
                                    </div>
                                    <span class="font-black text-gray-900">{{ formatoMoneda(cat.total) }}</span>
                                </div>
                            </div>
                        </div>

                        <!-- Tabla Cronológica de Gastos -->
                        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xs">
                            <div class="border-b border-gray-100 px-4 py-3">
                                <h3 class="text-sm font-extrabold text-gray-900">
                                    📋 Historial Cronológico de Gastos y Pagos ({{ gastos.length }})
                                </h3>
                                <p class="text-[11px] text-gray-500">
                                    Incluye automáticamente gastos saldados en Compras, Validación Documental e Inventario sin duplicarlos.
                                </p>
                            </div>

                            <div class="divide-y divide-gray-100">
                                <div
                                    v-for="g in gastos"
                                    :key="g.id"
                                    class="flex flex-col gap-3 p-4 sm:flex-row sm:items-start sm:justify-between"
                                >
                                    <div class="min-w-0 flex-1 space-y-1">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="text-[11px] font-bold text-gray-500">
                                                {{ g.fecha_pago_texto }}
                                            </span>
                                            <span
                                                class="rounded-full border px-2 py-0.5 text-[10px] font-bold"
                                                :class="claseOrigen(g.origen_modulo)"
                                            >
                                                {{ g.origen_modulo === 'Manual' ? 'Registro Directo' : g.origen_modulo }}
                                            </span>
                                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-bold text-gray-700">
                                                {{ g.categoria }}
                                            </span>
                                        </div>

                                        <p class="text-sm font-bold text-gray-900">
                                            {{ g.concepto }}
                                        </p>

                                        <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-gray-500">
                                            <span>Registró: <strong class="text-gray-700">{{ g.usuario_nombre }}</strong></span>
                                            <span v-if="g.proveedor_nombre">
                                                Proveedor: <strong class="text-gray-700">{{ g.proveedor_nombre }}</strong>
                                            </span>
                                            <span v-if="g.nombre_pagador">
                                                Ordenante: <strong class="text-gray-700">{{ g.nombre_pagador }}</strong>
                                            </span>
                                            <span v-if="g.numero_comprobante">
                                                Comp.: <strong class="font-mono text-gray-700">{{ g.numero_comprobante }}</strong>
                                            </span>
                                            <span v-if="g.numero_factura">
                                                Fact.: <strong class="font-mono text-gray-700">{{ g.numero_factura }}</strong>
                                            </span>
                                        </div>

                                        <p v-if="g.observaciones" class="text-[11px] italic text-gray-600">
                                            "{{ g.observaciones }}"
                                        </p>
                                    </div>

                                    <div class="flex shrink-0 flex-row items-center justify-between gap-2 sm:flex-col sm:items-end">
                                        <span class="text-base font-black text-gray-900">
                                            {{ formatoMoneda(g.monto) }}
                                        </span>

                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <a
                                                v-if="g.comprobante_url"
                                                :href="g.comprobante_url"
                                                target="_blank"
                                                rel="noopener"
                                                class="rounded-md border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-bold text-indigo-800 hover:bg-indigo-100"
                                            >
                                                🧾 Comprobante
                                            </a>
                                            <a
                                                v-if="g.factura_url"
                                                :href="g.factura_url"
                                                target="_blank"
                                                rel="noopener"
                                                class="rounded-md border border-emerald-300 bg-emerald-50 px-2 py-1 text-[11px] font-bold text-emerald-800 hover:bg-emerald-100"
                                            >
                                                📄 Factura
                                            </a>
                                            <button
                                                v-if="g.es_manual"
                                                type="button"
                                                :disabled="eliminandoId === g.id"
                                                class="rounded-md border border-red-200 bg-red-50 px-2 py-1 text-[11px] font-bold text-red-700 hover:bg-red-100 disabled:opacity-50"
                                                @click="eliminarGasto(g)"
                                            >
                                                Eliminar
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div v-if="gastos.length === 0" class="px-4 py-10 text-center text-xs text-gray-500">
                                    Este vehículo todavía no tiene gastos adicionales registrados. El Costo Total Real coincide con su Costo de Adquisición.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
