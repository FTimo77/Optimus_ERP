<script setup>
import LectorFacturaIA from '@/Components/Contabilidad/LectorFacturaIA.vue';
import Modal from '@/Components/Modal.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    asientos: { type: Object, required: true },
    kpis: { type: Object, required: true },
    filtros: { type: Object, required: true },
    ivaVigente: { type: Number, default: 15 },
    retencionesIr: { type: Array, default: () => [] },
    retencionesIva: { type: Array, default: () => [] },
    proveedores: { type: Array, default: () => [] },
    vehiculos: { type: Array, default: () => [] },
    origenesDisponibles: { type: Array, default: () => [] },
});

const page = usePage();
const success = computed(() => page.props.flash?.success || '');

const filtroBuscar = ref(props.filtros.buscar || '');
const filtroOrigen = ref(props.filtros.origen_modulo || '');
const filtroEstado = ref(props.filtros.estado || '');

const aplicarFiltros = () => {
    router.get(
        route('contabilidad.index'),
        {
            buscar: filtroBuscar.value || undefined,
            origen_modulo: filtroOrigen.value || undefined,
            estado: filtroEstado.value || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const limpiarFiltros = () => {
    filtroBuscar.value = '';
    filtroOrigen.value = '';
    filtroEstado.value = '';
    aplicarFiltros();
};

const mostrarModal = ref(false);

const form = useForm({
    tipo_movimiento: 'egreso',
    origen_modulo: 'Manual',
    id_vehiculo: '',
    id_proveedor: '',
    numero_factura: '',
    clave_acceso_sri: '',
    fecha_emision_factura: new Date().toISOString().slice(0, 10),
    ruc_emisor: '',
    razon_social_emisor: '',
    subtotal_0: 0,
    subtotal_iva: 0,
    porcentaje_iva: props.ivaVigente,
    valor_iva: 0,
    total_factura: 0,
    retencion_ir_id: null,
    retencion_iva_id: null,
    actualizar_retencion_proveedor: false,
    numero_comprobante_retencion: '',
    numero_comprobante: '',
    nombre_pagador: '',
    beneficiario: '',
    estado: 'pendiente',
    datos_ocr_json: '',
    archivo_factura: null,
    archivo_comprobante: null,
});

const abrirModal = () => {
    form.reset();
    form.porcentaje_iva = props.ivaVigente;
    form.fecha_emision_factura = new Date().toISOString().slice(0, 10);
    mostrarModal.value = true;
};

const guardarAsiento = () => {
    form.post(route('contabilidad.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            mostrarModal.value = false;
            form.reset();
        },
    });
};

const fmt = (n) =>
    Number(n || 0).toLocaleString('es-EC', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

const clasesEstado = (estado) => {
    switch (estado) {
        case 'pagado':
            return 'bg-emerald-100 text-emerald-800 border-emerald-200';
        case 'parcial':
            return 'bg-blue-100 text-blue-800 border-blue-200';
        case 'anulado':
            return 'bg-red-100 text-red-800 border-red-200';
        default:
            return 'bg-amber-100 text-amber-800 border-amber-200';
    }
};
</script>

<template>
    <div>
        <Head title="Contabilidad — Libro Central" />

        <AuthenticatedLayout>
            <template #header>
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h2 class="text-xl font-bold leading-tight text-gray-900">
                            Contabilidad · Libro Central de Facturas y Comprobantes
                        </h2>
                        <p class="mt-0.5 text-xs text-gray-500">
                            Registro centralizado de egresos, facturas electrónicas SRI, IVA vigente ({{ ivaVigente }}%) y retenciones.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Link
                            :href="route('costos-vehiculos.index')"
                            class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                        >
                            Costos por Vehículo
                        </Link>
                        <Link
                            :href="route('pagos-proveedores.index')"
                            class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                        >
                            Pago a Proveedores
                        </Link>
                        <Link
                            :href="route('contabilidad.configuracion')"
                            class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                        >
                            Config. IVA y Retenciones
                        </Link>
                        <button
                            type="button"
                            class="rounded-md bg-gray-900 px-4 py-2 text-xs font-bold text-yellow-400 shadow-sm hover:bg-gray-800"
                            @click="abrirModal"
                        >
                            + Registrar Factura / Comprobante
                        </button>
                    </div>
                </div>
            </template>

            <div class="py-6">
                <div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
                    <div
                        v-if="success"
                        role="status"
                        class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800"
                    >
                        {{ success }}
                    </div>

                    <!-- KPIs -->
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Total Facturado</p>
                            <p class="mt-1 font-mono text-xl font-extrabold text-gray-900">${{ fmt(kpis.total_facturado) }}</p>
                        </div>
                        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Total IVA</p>
                            <p class="mt-1 font-mono text-xl font-extrabold text-indigo-700">${{ fmt(kpis.total_iva) }}</p>
                        </div>
                        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Total Retenciones</p>
                            <p class="mt-1 font-mono text-xl font-extrabold text-purple-700">${{ fmt(kpis.total_retenciones) }}</p>
                        </div>
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4 shadow-sm">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-emerald-700">Total Neto Pagado</p>
                            <p class="mt-1 font-mono text-xl font-extrabold text-emerald-900">${{ fmt(kpis.total_neto_pagado) }}</p>
                        </div>
                        <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 shadow-sm">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-amber-800">Pendiente por Pagar</p>
                            <p class="mt-1 font-mono text-xl font-extrabold text-amber-950">${{ fmt(kpis.pendiente_por_pagar) }}</p>
                        </div>
                    </div>

                    <!-- Filtros -->
                    <form
                        class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-end"
                        @submit.prevent="aplicarFiltros"
                    >
                        <div class="flex-1">
                            <label class="block text-[11px] font-bold uppercase text-gray-600">Buscar</label>
                            <input
                                v-model="filtroBuscar"
                                type="text"
                                placeholder="N° factura, placa, proveedor, RUC o comprobante..."
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div class="w-full sm:w-48">
                            <label class="block text-[11px] font-bold uppercase text-gray-600">Origen</label>
                            <select
                                v-model="filtroOrigen"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos los módulos</option>
                                <option v-for="orig in origenesDisponibles" :key="orig" :value="orig">
                                    {{ orig }}
                                </option>
                            </select>
                        </div>
                        <div class="w-full sm:w-40">
                            <label class="block text-[11px] font-bold uppercase text-gray-600">Estado</label>
                            <select
                                v-model="filtroEstado"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos</option>
                                <option value="pendiente">Pendiente</option>
                                <option value="parcial">Parcial</option>
                                <option value="pagado">Pagado</option>
                                <option value="anulado">Anulado</option>
                            </select>
                        </div>
                        <div class="flex gap-2">
                            <button
                                type="submit"
                                class="rounded-md bg-gray-900 px-4 py-2 text-xs font-bold text-white hover:bg-gray-800"
                            >
                                Filtrar
                            </button>
                            <button
                                type="button"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                                @click="limpiarFiltros"
                            >
                                Limpiar
                            </button>
                        </div>
                    </form>

                    <!-- Tabla unificada -->
                    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-900 text-gray-100">
                                    <tr>
                                        <th class="px-3 py-3 text-left font-bold uppercase">Fecha</th>
                                        <th class="px-3 py-3 text-left font-bold uppercase">Origen</th>
                                        <th class="px-3 py-3 text-left font-bold uppercase">Vehículo / Placa</th>
                                        <th class="px-3 py-3 text-left font-bold uppercase">Proveedor / Emisor</th>
                                        <th class="px-3 py-3 text-left font-bold uppercase">N° Factura</th>
                                        <th class="px-3 py-3 text-right font-bold uppercase">Subtotal</th>
                                        <th class="px-3 py-3 text-right font-bold uppercase">IVA</th>
                                        <th class="px-3 py-3 text-right font-bold uppercase">Retenciones</th>
                                        <th class="px-3 py-3 text-right font-bold uppercase">Neto a Pagar</th>
                                        <th class="px-3 py-3 text-center font-bold uppercase">Estado</th>
                                        <th class="px-3 py-3 text-center font-bold uppercase">Archivos</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 bg-white">
                                    <tr v-if="!asientos.data.length">
                                        <td colspan="11" class="px-4 py-10 text-center text-sm text-gray-500">
                                            Aún no existen asientos contables registrados con los filtros seleccionados.
                                        </td>
                                    </tr>
                                    <tr v-for="a in asientos.data" :key="a.id" class="hover:bg-gray-50">
                                        <td class="whitespace-nowrap px-3 py-2.5 font-mono text-gray-700">
                                            {{ a.fecha_emision_factura || a.created_at }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5">
                                            <span class="rounded bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-800">
                                                {{ a.origen_modulo }}
                                            </span>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5">
                                            <span v-if="a.id_vehiculo" class="font-mono font-bold text-gray-900">
                                                {{ a.id_vehiculo }}
                                            </span>
                                            <span v-else class="text-gray-400">—</span>
                                        </td>
                                        <td class="max-w-[210px] px-3 py-2.5 text-gray-800" :title="a.proveedor_nombre">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="truncate font-semibold">{{ a.proveedor_nombre || '—' }}</span>
                                                <span
                                                    v-if="a.proveedor_tipo === 'Notaria'"
                                                    class="inline-flex shrink-0 items-center rounded-full border border-purple-300 bg-purple-50 px-2 py-0.2 text-[9px] font-extrabold uppercase text-purple-800"
                                                >
                                                    Notaría
                                                </span>
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 font-mono text-gray-800">
                                            {{ a.numero_factura || '—' }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-gray-700">
                                            <div>${{ fmt(a.subtotal_0 + a.subtotal_iva) }}</div>
                                            <div
                                                v-if="Number(a.subtotal_0 || 0) > 0 && Number(a.subtotal_iva || 0) > 0"
                                                class="text-[10px] text-gray-400"
                                            >
                                                0%: ${{ fmt(a.subtotal_0) }} · Grav.: ${{ fmt(a.subtotal_iva) }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-indigo-700">
                                            ${{ fmt(a.valor_iva) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-purple-700">
                                            ${{ fmt(a.total_retenciones) }}
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                            <div>${{ fmt(a.total_neto_a_pagar) }}</div>
                                            <div
                                                v-if="Number(a.total_retenciones || 0) > 0"
                                                class="text-[10px] font-normal text-gray-500"
                                            >
                                                Fac.: ${{ fmt(a.total_factura) }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                            <span
                                                class="inline-flex rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                                :class="clasesEstado(a.estado)"
                                            >
                                                {{ a.estado }}
                                            </span>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                            <div class="inline-flex items-center gap-1.5">
                                                <a
                                                    v-if="a.url_factura"
                                                    :href="a.url_factura"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="rounded bg-indigo-50 px-2 py-1 text-[10px] font-bold text-indigo-700 hover:bg-indigo-100"
                                                >
                                                    Factura
                                                </a>
                                                <a
                                                    v-if="a.url_comprobante"
                                                    :href="a.url_comprobante"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="rounded bg-emerald-50 px-2 py-1 text-[10px] font-bold text-emerald-700 hover:bg-emerald-100"
                                                >
                                                    Comprobante
                                                </a>
                                                <span v-if="!a.url_factura && !a.url_comprobante" class="text-gray-400">—</span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal de registro manual con LectorFacturaIA -->
            <Modal :show="mostrarModal" max-width="4xl" @close="mostrarModal = false">
                <form class="space-y-4 p-6" @submit.prevent="guardarAsiento">
                    <div class="flex items-center justify-between border-b border-gray-200 pb-3">
                        <div>
                            <h3 class="text-base font-extrabold text-gray-900">
                                Registrar Factura / Comprobante en Libro Central
                            </h3>
                            <p class="text-xs text-gray-500">
                                Sube la factura PDF para lectura automática con IA o ingresa los datos manualmente.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="text-sm font-bold text-gray-400 hover:text-gray-700"
                            @click="mostrarModal = false"
                        >
                            ✕
                        </button>
                    </div>

                    <LectorFacturaIA
                        :form="form"
                        :iva-vigente="ivaVigente"
                        :retenciones-ir="retencionesIr"
                        :retenciones-iva="retencionesIva"
                        modulo="Contabilidad"
                    />

                    <!-- Datos operativos y de pago -->
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Tipo Movimiento</label>
                            <select
                                v-model="form.tipo_movimiento"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="egreso">Egreso</option>
                                <option value="cxp">Cuenta por Pagar (CxP)</option>
                                <option value="ingreso">Ingreso</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Origen</label>
                            <select
                                v-model="form.origen_modulo"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option v-for="orig in origenesDisponibles" :key="orig" :value="orig">
                                    {{ orig }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Vehículo / Placa (opcional)</label>
                            <select
                                v-model="form.id_vehiculo"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Sin vehículo</option>
                                <option v-for="v in vehiculos" :key="v.id_vehiculo" :value="v.id_vehiculo">
                                    {{ v.id_vehiculo }} — {{ v.modelo }} {{ v.anio }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Proveedor (opcional)</label>
                            <select
                                v-model="form.id_proveedor"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Sin proveedor</option>
                                <option v-for="p in proveedores" :key="p.id_proveedor" :value="p.id_proveedor">
                                    {{ p.nombre }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">N° Comprobante Retención</label>
                            <input
                                v-model="form.numero_comprobante_retencion"
                                type="text"
                                maxlength="20"
                                placeholder="001-001-000000123"
                                class="mt-1 w-full rounded-md border-gray-300 font-mono text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">N° Comprobante Pago</label>
                            <input
                                v-model="form.numero_comprobante"
                                type="text"
                                maxlength="100"
                                placeholder="Ref. transferencia / depósito"
                                class="mt-1 w-full rounded-md border-gray-300 font-mono text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Estado</label>
                            <select
                                v-model="form.estado"
                                class="mt-1 w-full rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="pendiente">Pendiente</option>
                                <option value="parcial">Parcial</option>
                                <option value="pagado">Pagado</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700">Adjuntar Comprobante (opcional)</label>
                            <input
                                type="file"
                                accept=".pdf,image/jpeg,image/png,image/webp"
                                class="mt-1 block w-full text-[11px] text-gray-600"
                                @change="(e) => (form.archivo_comprobante = e.target.files?.[0] || null)"
                            />
                        </div>
                    </div>

                    <div v-if="Object.keys(form.errors).length" class="rounded-md border border-red-200 bg-red-50 p-3 text-xs text-red-700">
                        <p v-for="(err, key) in form.errors" :key="key">{{ err }}</p>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-200 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="mostrarModal = false"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="rounded-md bg-gray-900 px-5 py-2 text-xs font-bold text-yellow-400 shadow-sm hover:bg-gray-800 disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : 'Guardar Asiento Contable' }}
                        </button>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    </div>
</template>
