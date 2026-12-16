<script setup>
import {
    documentosFaltantes,
    formatearMoneda,
    useInventarioFiltros,
} from '@/Composables/useInventarioVehiculos';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineAsyncComponent, reactive, ref } from 'vue';

const DetalleVehiculoModal = defineAsyncComponent(
    () => import('@/Components/Vehiculos/DetalleVehiculoModal.vue'),
);
const VerificarTraspasoModal = defineAsyncComponent(
    () => import('@/Components/Vehiculos/VerificarTraspasoModal.vue'),
);

const props = defineProps({
    vehiculos: {
        type: Array,
        default: () => [],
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
    success: {
        type: String,
        default: null,
    },
});

const puedeVerDatosFinancieros = computed(() =>
    Boolean(props.usuarioActual?.puede_ver_datos_financieros),
);
const esVistaAdministrativa = computed(() =>
    Boolean(
        props.usuarioActual?.es_admin
        || props.usuarioActual?.es_administrativo
        || props.usuarioActual?.puede_ver_datos_financieros,
    ),
);
const puedeVerPosesionDocumentos = computed(() =>
    Boolean(props.usuarioActual?.es_admin || props.usuarioActual?.es_administrativo),
);

const seccionActiva = ref('activos'); // 'activos' | 'vendidos_limpios'
const vehiculoModalTraspaso = ref(null);
const modoModalTraspaso = ref('postventa');
const placasTraspasoConfirmadas = reactive(new Set());
const placasEmpresaConfirmadas = reactive(new Set());
const mensajeTraspasoConfirmado = ref('');

const tieneAlertaTraspaso = (v) =>
    Boolean(
        puedeVerPosesionDocumentos.value
        && v?.alerta_traspaso_30_dias
        && !placasTraspasoConfirmadas.has(v.id_vehiculo),
    );

const tieneAlertaPropietarioEmpresa = (v) =>
    Boolean(
        puedeVerPosesionDocumentos.value
        && v?.tramites_administrativos?.alerta_verificar_propietario_empresa
        && !placasEmpresaConfirmadas.has(v.id_vehiculo),
    );

const abrirModalTraspaso = (vehiculo, modo = 'postventa') => {
    modoModalTraspaso.value = modo;
    vehiculoModalTraspaso.value = vehiculo;
};

const onTraspasoConfirmado = ({ id_vehiculo, modo, message }) => {
    if (modo === 'compra_concesionario') {
        placasEmpresaConfirmadas.add(id_vehiculo);
    } else {
        placasTraspasoConfirmadas.add(id_vehiculo);
    }
    vehiculoModalTraspaso.value = null;
    mensajeTraspasoConfirmado.value = message || `Traspaso de dominio confirmado para ${id_vehiculo}.`;
    router.reload({ only: ['vehiculos'], preserveScroll: true });
};

// Partición en una sola pasada O(n) para evitar múltiples recorridos del arreglo
const seccionesAdministrativas = computed(() => {
    const activos = [];
    const vendidosLimpios = [];

    for (const v of props.vehiculos || []) {
        if (Boolean(v.es_vendido) && (!v.nivel_alerta || v.nivel_alerta === 'ninguno') && !tieneAlertaTraspaso(v)) {
            vendidosLimpios.push(v);
        } else {
            activos.push(v);
        }
    }

    return { activos, vendidosLimpios };
});

const vehiculosActivosYConPendientes = computed(() => seccionesAdministrativas.value.activos);
const vehiculosVendidosSinAlertas = computed(() => seccionesAdministrativas.value.vendidosLimpios);

const vehiculosFuenteTabla = computed(() => {
    if (!esVistaAdministrativa.value) {
        return props.vehiculos || [];
    }

    return seccionActiva.value === 'vendidos_limpios'
        ? vehiculosVendidosSinAlertas.value
        : vehiculosActivosYConPendientes.value;
});

const {
    busqueda,
    filtroMarca,
    filtroEstado,
    filtroPatio,
    filtroAlerta,
    filtroMetodoIngreso,
    marcasDisponibles,
    estadosDisponibles,
    patiosDisponibles,
    hayFiltrosActivos,
    limpiarFiltros,
    vehiculosFiltrados,
} = useInventarioFiltros(() => vehiculosFuenteTabla.value);

const vehiculoSeleccionadoId = ref(null);
const seccionInicialModal = ref(null);
const vehiculoSeleccionado = computed(() =>
    props.vehiculos.find((v) => v.id_vehiculo === vehiculoSeleccionadoId.value) || null,
);

const badgeNivelAlerta = (nivel) => {
    if (nivel === 'alto') {
        return { texto: '🔴 Alto', clases: 'border-red-400 bg-red-100 text-red-900' };
    }
    if (nivel === 'medio') {
        return { texto: '🟠 Medio', clases: 'border-orange-300 bg-orange-100 text-orange-900' };
    }
    if (nivel === 'bajo') {
        return { texto: '🟡 Bajo', clases: 'border-amber-300 bg-amber-50 text-amber-800' };
    }
    return { texto: '🟢 Limpio', clases: 'border-emerald-200 bg-emerald-50 text-emerald-700' };
};

const formatearKilometraje = (km) =>
    km !== null && km !== undefined && km !== ''
        ? `${Number(km).toLocaleString('es-EC')} km`
        : 'No registrado';

const abrirDetalles = (auto, seccion = null) => {
    seccionInicialModal.value = seccion;
    vehiculoSeleccionadoId.value = auto.id_vehiculo;
};

const cerrarDetalles = () => {
    vehiculoSeleccionadoId.value = null;
    seccionInicialModal.value = null;
};

const exportandoExcel = ref(false);

const exportarInventarioExcel = () => {
    if (exportandoExcel.value) {
        return;
    }

    exportandoExcel.value = true;
    window.location.href = route('vehiculos.inventario.exportar-excel');
    setTimeout(() => {
        exportandoExcel.value = false;
    }, 2000);
};
</script>

<template>
    <Head title="Inventario de Vehículos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-gray-800">
                        Inventario General de Vehículos
                    </h2>
                    <p class="mt-0.5 text-[11px] text-gray-500">
                        Haz clic sobre cualquier vehículo para abrir su tarjeta y gestionar documentos, llaves y seguimiento.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        :disabled="exportandoExcel"
                        class="inline-flex w-fit items-center gap-1.5 rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        @click="exportarInventarioExcel"
                    >
                        <span>{{ exportandoExcel ? '⏳ Exportando...' : '📊 Exportar a Excel' }}</span>
                    </button>
                    <Link
                        :href="route('vehiculos.create')"
                        class="w-fit rounded-md bg-yellow-500 px-3 py-1.5 text-xs font-bold text-black shadow-xs transition hover:bg-yellow-600"
                    >
                        + Nuevo Ingreso
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-3">
            <div class="mx-auto w-full max-w-full space-y-2 px-2 sm:px-4">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-md border border-green-200 bg-green-50 px-3 py-1.5 text-xs font-medium text-green-800"
                >
                    {{ success }}
                </div>

                <!-- PESTAÑAS DE SECCIÓN (SOLO ADMINISTRACIÓN Y ADMINISTRADOR) -->
                <div
                    v-if="esVistaAdministrativa"
                    class="flex flex-wrap items-center gap-2 border-b border-gray-200 pb-2"
                >
                    <button
                        type="button"
                        @click="seccionActiva = 'activos'"
                        class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-bold transition"
                        :class="seccionActiva === 'activos'
                            ? 'bg-gray-900 text-yellow-400 shadow-sm'
                            : 'border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
                    >
                        <span>Inventario Activo / Con Pendientes</span>
                        <span
                            class="rounded-full px-2 py-0.5 text-[11px] font-extrabold"
                            :class="seccionActiva === 'activos'
                                ? 'bg-yellow-500 text-gray-900'
                                : 'bg-gray-100 text-gray-700'"
                        >
                            {{ vehiculosActivosYConPendientes.length }}
                        </span>
                    </button>

                    <button
                        type="button"
                        @click="seccionActiva = 'vendidos_limpios'"
                        class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-bold transition"
                        :class="seccionActiva === 'vendidos_limpios'
                            ? 'bg-emerald-700 text-white shadow-sm'
                            : 'border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
                    >
                        <span>Vendidos (Sin Alertas / Cerrados)</span>
                        <span
                            class="rounded-full px-2 py-0.5 text-[11px] font-extrabold"
                            :class="seccionActiva === 'vendidos_limpios'
                                ? 'bg-emerald-500 text-white'
                                : 'bg-emerald-50 text-emerald-700'"
                        >
                            {{ vehiculosVendidosSinAlertas.length }}
                        </span>
                    </button>
                </div>

                <!-- BARRA DE FILTROS MULTICRITERIO Y BÚSQUEDA (ALTA DENSIDAD) -->
                <div class="rounded-lg border border-gray-200 bg-white px-3 py-2 shadow-xs">
                    <div class="grid grid-cols-2 items-end gap-2 sm:grid-cols-3 lg:grid-cols-12">
                        <div class="col-span-2 sm:col-span-3 lg:col-span-3">
                            <label for="filtro-busqueda" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                Buscar placa, marca o modelo
                            </label>
                            <input
                                id="filtro-busqueda"
                                v-model="busqueda"
                                type="search"
                                placeholder="Ej. PBA1234 o Toyota Corolla..."
                                class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div class="lg:col-span-2">
                            <label for="filtro-marca" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">Marca</label>
                            <select
                                id="filtro-marca"
                                v-model="filtroMarca"
                                class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todas</option>
                                <option v-for="marca in marcasDisponibles" :key="marca" :value="marca">
                                    {{ marca }}
                                </option>
                            </select>
                        </div>

                        <div class="lg:col-span-2">
                            <label for="filtro-estado" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">Estado</label>
                            <select
                                id="filtro-estado"
                                v-model="filtroEstado"
                                class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos</option>
                                <option v-for="estado in estadosDisponibles" :key="estado" :value="estado">
                                    {{ estado }}
                                </option>
                            </select>
                        </div>

                        <div class="lg:col-span-1">
                            <label for="filtro-patio" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">Patio</label>
                            <select
                                id="filtro-patio"
                                v-model="filtroPatio"
                                class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos</option>
                                <option v-for="patio in patiosDisponibles" :key="patio" :value="patio">
                                    {{ patio }}
                                </option>
                            </select>
                        </div>

                        <div class="lg:col-span-1">
                            <label for="filtro-metodo-ingreso" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">Ingreso</label>
                            <select
                                id="filtro-metodo-ingreso"
                                v-model="filtroMetodoIngreso"
                                class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos</option>
                                <option value="particular">Particular</option>
                                <option value="empresa">Empresa</option>
                                <option value="nuevos">Nuevos</option>
                            </select>
                        </div>

                        <div class="lg:col-span-1">
                            <label for="filtro-alerta" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">Alerta</label>
                            <select
                                id="filtro-alerta"
                                v-model="filtroAlerta"
                                class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todas</option>
                                <option value="en_alerta">En alerta</option>
                                <option v-if="esVistaAdministrativa" value="alto">🔴 Alerta Alta</option>
                                <option v-if="esVistaAdministrativa" value="medio">🟠 Alerta Media</option>
                                <option v-if="esVistaAdministrativa" value="bajo">🟡 Alerta Baja</option>
                                <option value="sin_alerta">Sin alerta</option>
                            </select>
                        </div>

                        <div class="col-span-2 flex items-center justify-between gap-2 sm:col-span-3 lg:col-span-2 lg:justify-end">
                            <span class="whitespace-nowrap text-[11px] text-gray-600">
                                <strong class="text-gray-900">{{ vehiculosFiltrados.length }}</strong>/{{ vehiculosFuenteTabla.length }}
                            </span>
                            <button
                                type="button"
                                :disabled="!hayFiltrosActivos"
                                class="whitespace-nowrap rounded border border-gray-300 bg-gray-50 px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                                @click="limpiarFiltros"
                            >
                                Limpiar
                            </button>
                        </div>
                    </div>
                </div>

                <!-- TABLA PRINCIPAL DEL INVENTARIO (ALTA DENSIDAD) -->
                <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs">
                    <div class="overflow-x-auto">
                        <table class="w-full table-auto divide-y divide-gray-200 text-[11px]">
                            <thead class="bg-gray-900 text-white">
                                <tr>
                                    <th class="whitespace-nowrap px-2 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Placa</th>
                                    <th v-if="esVistaAdministrativa" class="whitespace-nowrap px-1.5 py-2 text-center text-[11px] font-semibold leading-tight tracking-tight">Prior.</th>
                                    <th class="whitespace-nowrap px-2 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Vehículo</th>
                                    <th v-if="!puedeVerDatosFinancieros" class="whitespace-nowrap px-2 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Km</th>
                                    <th v-if="!puedeVerDatosFinancieros" class="whitespace-nowrap px-2 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Precio Venta</th>
                                    <th class="whitespace-nowrap px-1.5 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Patio</th>
                                    <th class="whitespace-nowrap px-1.5 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Contrato</th>
                                    <th v-if="puedeVerDatosFinancieros" class="whitespace-nowrap px-1.5 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Multas</th>
                                    <th v-if="puedeVerDatosFinancieros" class="whitespace-nowrap px-1.5 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Crédito</th>
                                    <th class="whitespace-nowrap px-1.5 py-2 text-center text-[11px] font-semibold leading-tight tracking-tight">Llaves</th>
                                    <th class="whitespace-nowrap px-2 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Documentación</th>
                                    <th v-if="puedeVerPosesionDocumentos" class="whitespace-nowrap px-2 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Posesión Docs</th>
                                    <th class="whitespace-nowrap px-1.5 py-2 text-left text-[11px] font-semibold leading-tight tracking-tight">Estado</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="auto in vehiculosFiltrados"
                                    :key="auto.id_vehiculo"
                                    class="cursor-pointer transition duration-150 hover:bg-yellow-50"
                                    @click="abrirDetalles(auto)"
                                >
                                    <td class="whitespace-nowrap px-2 py-2">
                                        <div class="font-mono text-xs font-bold leading-tight text-gray-900">
                                            {{ auto.id_vehiculo || auto.placa }}
                                        </div>
                                        <div class="text-[10px] leading-snug text-gray-500">
                                            {{ auto.anio || 'N/D' }}<span v-if="auto.color?.nombre"> · {{ auto.color.nombre }}</span>
                                        </div>
                                        <div
                                            v-if="auto.metodo_ingreso === 'nuevos' && auto.ficha_nuevo_pendiente"
                                            class="mt-0.5 text-[10px] font-medium leading-tight text-amber-700"
                                            title="Sube la matrícula en la ficha del vehículo para autocompletar sus datos técnicos y placa definitiva"
                                        >
                                            Matrícula / ficha pendiente
                                        </div>
                                    </td>
                                    <td v-if="esVistaAdministrativa" class="whitespace-nowrap px-1.5 py-2 text-center">
                                        <span
                                            class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] font-medium leading-none"
                                            :class="badgeNivelAlerta(auto.nivel_alerta).clases"
                                            :title="(auto.motivos_alerta || []).length > 0 ? auto.motivos_alerta.join(' · ') : 'Sin alertas pendientes'"
                                        >
                                            {{ badgeNivelAlerta(auto.nivel_alerta).texto }}
                                        </span>
                                    </td>
                                    <td class="max-w-[165px] px-2 py-2 text-gray-900">
                                        <div
                                            class="truncate text-xs font-semibold leading-tight"
                                            :title="`${auto.marca?.nombre || 'Sin marca'} ${auto.modelo || ''}`.trim()"
                                        >
                                            {{ auto.marca?.nombre || 'Sin marca' }} {{ auto.modelo }}
                                        </div>
                                        <div class="truncate text-[10px] leading-snug text-gray-500">
                                            {{ auto.clase?.nombre }}<span v-if="auto.transmision?.nombre"> · {{ auto.transmision.nombre }}</span>
                                        </div>
                                    </td>
                                    <td v-if="!puedeVerDatosFinancieros" class="whitespace-nowrap px-2 py-2 text-[11px] leading-snug text-gray-700">
                                        {{ formatearKilometraje(auto.kilometraje) }}
                                    </td>
                                    <td v-if="!puedeVerDatosFinancieros" class="whitespace-nowrap px-2 py-2 font-mono text-xs font-semibold text-emerald-800">
                                        <span v-if="auto.precio_venta !== null && auto.precio_venta !== undefined && auto.precio_venta !== ''">
                                            {{ formatearMoneda(auto.precio_venta) }}
                                        </span>
                                        <span v-else class="font-sans text-[10px] font-medium italic text-gray-400">
                                            Por definir
                                        </span>
                                    </td>
                                    <td class="max-w-[95px] truncate whitespace-nowrap px-1.5 py-2 text-[11px] leading-snug text-gray-700" :title="auto.patio?.nombre || 'Sin asignar'">
                                        {{ auto.patio?.nombre || 'Sin asignar' }}
                                    </td>
                                    <td class="max-w-[115px] px-1.5 py-2">
                                        <div class="flex flex-col items-start gap-0.5">
                                            <span
                                                v-if="auto.tipo_contrato?.nombre || auto.tipo_contrato_nombre"
                                                class="inline-flex max-w-full truncate rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-indigo-800"
                                                :title="auto.tipo_contrato?.nombre || auto.tipo_contrato_nombre"
                                            >
                                                {{ auto.tipo_contrato?.nombre || auto.tipo_contrato_nombre }}
                                            </span>
                                            <span v-else class="text-[10px] text-gray-400">—</span>
                                            <span
                                                v-if="auto.contrato_en_posesion"
                                                class="inline-flex max-w-full truncate rounded border border-emerald-300 bg-emerald-50 px-1.5 py-0.5 text-[9px] font-semibold leading-none text-emerald-800"
                                                :title="`Contrato en posesión — Registrado${auto.contrato_posesion_usuario ? ` por ${auto.contrato_posesion_usuario}` : ''}${auto.contrato_posesion_fecha ? ` el ${auto.contrato_posesion_fecha}` : ''}`"
                                            >
                                                ✓ En posesión
                                            </span>
                                        </div>
                                    </td>
                                    <!-- Multas / Tránsito -->
                                    <td v-if="puedeVerDatosFinancieros" class="whitespace-nowrap px-1.5 py-2">
                                        <span
                                            v-if="auto.multas_pendientes_count > 0 && auto.multas_requieren_revision_manual && Number(auto.multas_pendientes_total || 0) <= 0"
                                            class="inline-flex items-center gap-0.5 whitespace-nowrap rounded border border-amber-300 bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-amber-900"
                                            :title="`${auto.multas_pendientes_count} multa(s) requieren revisión manual`"
                                        >
                                            ⚠️ {{ auto.multas_pendientes_count }} · Rev.
                                        </span>
                                        <span
                                            v-else-if="auto.multas_pendientes_count > 0"
                                            class="inline-flex items-center gap-0.5 whitespace-nowrap rounded border border-red-300 bg-red-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-red-800"
                                            :title="`${auto.multas_pendientes_count} multa(s) pendiente(s) por ${formatearMoneda(auto.multas_pendientes_total)}`"
                                        >
                                            ⚠️ {{ auto.multas_pendientes_count }} · {{ formatearMoneda(auto.multas_pendientes_total) }}
                                        </span>
                                        <span
                                            v-else
                                            class="inline-flex items-center whitespace-nowrap rounded border border-green-200 bg-green-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-green-700"
                                        >
                                            ✓ Sin multas
                                        </span>
                                    </td>

                                    <!-- Cuotas / Crédito -->
                                    <td v-if="puedeVerDatosFinancieros" class="whitespace-nowrap px-1.5 py-2">
                                        <div class="flex flex-wrap items-center gap-1">
                                            <span
                                                v-if="auto.credito_vencido"
                                                class="inline-flex items-center whitespace-nowrap rounded border border-red-300 bg-red-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-red-800"
                                                :title="auto.credito_resumen?.fecha_vencimiento ? `Crédito vencido el ${auto.credito_resumen.fecha_vencimiento}` : 'Crédito de adquisición vencido'"
                                            >
                                                🚨 Vencido
                                            </span>
                                            <span
                                                v-if="Number(auto.saldo_pendiente_pago || 0) > 0.009"
                                                class="inline-flex items-center whitespace-nowrap rounded border border-amber-300 bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-amber-900"
                                                :title="auto.credito_resumen?.fecha_vencimiento ? `Saldo pendiente · Vence: ${auto.credito_resumen.fecha_vencimiento}` : 'Saldo pendiente por pagar en adquisición'"
                                            >
                                                ⏳ {{ formatearMoneda(auto.saldo_pendiente_pago) }}
                                            </span>
                                            <span
                                                v-if="!auto.credito_vencido && Number(auto.saldo_pendiente_pago || 0) <= 0.009"
                                                class="inline-flex items-center whitespace-nowrap rounded border border-green-200 bg-green-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-green-700"
                                            >
                                                ✓ Pagado
                                            </span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-1.5 py-2 text-center">
                                        <template v-if="['empresa', 'nuevos'].includes(String(auto.metodo_ingreso || '').trim().toLowerCase())">
                                            <span
                                                v-if="auto.llaves_en_posesion"
                                                class="inline-flex items-center rounded border border-green-300 bg-green-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-green-800"
                                                :title="`Llaves en posesión física de la empresa (${auto.cantidad_llaves_fisicas || auto.cantidad_llaves_confirmadas || 1})`"
                                            >
                                                🔑 {{ auto.cantidad_llaves_fisicas || auto.cantidad_llaves_confirmadas || 1 }}
                                            </span>
                                            <span
                                                v-else-if="Number(auto.cantidad_llaves_confirmadas || 0) > 0"
                                                class="inline-flex items-center rounded border border-red-300 bg-red-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-red-800"
                                                :title="`${auto.cantidad_llaves_confirmadas} llave(s) confirmada(s) por el proveedor, pero aún sin posesión física en la empresa.`"
                                            >
                                                ⚠️ {{ auto.cantidad_llaves_confirmadas }} sin pos.
                                            </span>
                                            <span
                                                v-else
                                                class="inline-flex items-center rounded border border-red-300 bg-red-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-red-800"
                                                title="La empresa aún no tiene las llaves físicas en su poder."
                                            >
                                                ⚠️ Sin llaves
                                            </span>
                                        </template>
                                        <template v-else>
                                            <span class="text-[11px] text-gray-400" title="No aplica control de retiro de llaves para categoría Particular">
                                                —
                                            </span>
                                        </template>
                                    </td>
                                    <td class="max-w-[165px] px-2 py-2">
                                        <div class="flex flex-wrap gap-0.5">
                                            <span
                                                v-if="auto.pendiente_validacion_documentos"
                                                title="Pendiente aprobar filtros en Validación de Documentos — No habilitado para venta"
                                                class="inline-flex items-center rounded border border-red-400 bg-red-600 px-1.5 py-0.5 text-[10px] font-medium leading-none text-white"
                                            >
                                                ⚠️ Pend. Validación
                                            </span>
                                            <span
                                                v-if="auto.matricula_caducada"
                                                :title="auto.matricula_alerta_info?.mensaje || 'Matrícula caducada — Hay que pagar'"
                                                class="inline-flex items-center rounded border border-red-400 bg-red-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-red-900"
                                            >
                                                🚨 Matrícula caducada
                                            </span>
                                            <span
                                                v-if="auto.custodia_actual?.some((c) => c.estado === 'pendiente_recepcion')"
                                                title="Hay documentos físicos pendientes de confirmar recepción"
                                                class="inline-flex items-center rounded border border-violet-300 bg-violet-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-violet-900"
                                            >
                                                📄 Recibir docs
                                            </span>
                                            <span
                                                v-if="(usuarioActual?.es_admin || usuarioActual?.es_administrativo || usuarioActual?.es_jefe_patio || usuarioActual?.puede_gestionar_patio) && auto.herramientas_bodega?.estado_resumen === 'pendiente_recepcion'"
                                                title="Herramientas desde Bodega pendientes de confirmar recepción en Patio"
                                                class="inline-flex items-center rounded border border-amber-300 bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-amber-900"
                                            >
                                                🧰 Recibir herram.
                                            </span>
                                            <span
                                                v-else-if="(usuarioActual?.es_admin || usuarioActual?.es_administrativo || usuarioActual?.es_jefe_patio || usuarioActual?.puede_gestionar_patio) && auto.herramientas_bodega?.estado_resumen === 'sin_solicitar'"
                                                :title="`${auto.herramientas_bodega.en_bodega_count} herramienta(s) en custodia de Bodega para esta placa`"
                                                class="inline-flex items-center rounded border border-sky-300 bg-sky-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-sky-900"
                                            >
                                                📦 Bodega ({{ auto.herramientas_bodega.en_bodega_count }})
                                            </span>
                                            <span
                                                v-for="faltante in documentosFaltantes(auto)"
                                                :key="faltante.texto"
                                                class="inline-flex items-center rounded border px-1.5 py-0.5 text-[10px] font-medium leading-none"
                                                :class="faltante.severidad === 'red'
                                                    ? 'border-red-300 bg-red-100 text-red-800'
                                                    : 'border-amber-300 bg-amber-100 text-amber-900'"
                                            >
                                                {{ faltante.texto }}
                                            </span>
                                            <span
                                                v-if="!auto.pendiente_validacion_documentos && !auto.matricula_caducada && !documentosFaltantes(auto).length && !(auto.custodia_actual?.some((c) => c.estado === 'pendiente_recepcion'))"
                                                class="inline-flex items-center rounded border border-green-300 bg-green-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-green-800"
                                            >
                                                ✓ Al día
                                            </span>
                                        </div>
                                    </td>
                                    <td
                                        v-if="puedeVerPosesionDocumentos"
                                        class="max-w-[140px] px-2 py-2"
                                        @click.stop="abrirDetalles(auto, 'sec-custodia-docs')"
                                    >
                                        <div
                                            v-if="auto.posesion_documentos?.estado_posesion === 'en_posesion'"
                                            class="space-y-0.5"
                                            :title="`En posesión física de ${auto.posesion_documentos.poseedor_nombre || 'Sin nombre'}${auto.posesion_documentos.poseedor_rol ? ` (${auto.posesion_documentos.poseedor_rol})` : ''} — Clic para abrir Entrega-Recepción`"
                                        >
                                            <div class="truncate text-[11px] font-semibold leading-snug text-emerald-900">
                                                👤 {{ auto.posesion_documentos.poseedor_nombre || 'Confirmado' }}
                                            </div>
                                            <div class="flex flex-wrap items-center gap-0.5">
                                                <span
                                                    v-for="docNombre in (auto.posesion_documentos.documentos_en_posesion || [])"
                                                    :key="docNombre"
                                                    class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-medium leading-none text-blue-800"
                                                >
                                                    {{ docNombre }}
                                                </span>
                                            </div>
                                        </div>

                                        <div
                                            v-else-if="auto.posesion_documentos?.estado_posesion === 'en_transito'"
                                            class="space-y-0.5"
                                            :title="`En tránsito · En poder de: ${auto.posesion_documentos.poseedor_nombre || 'N/D'}${auto.posesion_documentos.destinatario_nombre ? ` → Para: ${auto.posesion_documentos.destinatario_nombre}` : ''} — Clic para gestionar recepción`"
                                        >
                                            <div class="truncate text-[11px] font-semibold leading-snug text-amber-900">
                                                ⏳ {{ auto.posesion_documentos.poseedor_nombre || 'En tránsito' }}
                                            </div>
                                            <div class="flex flex-wrap items-center gap-0.5">
                                                <span
                                                    v-for="docNombre in (auto.posesion_documentos.documentos_en_posesion || [])"
                                                    :key="docNombre"
                                                    class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-amber-900"
                                                >
                                                    {{ docNombre }}
                                                </span>
                                            </div>
                                        </div>

                                        <span
                                            v-else
                                            class="text-[11px] italic text-gray-400"
                                            title="Aún sin entrega-recepción registrada — Clic para asignar"
                                        >
                                            Sin asignar
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-1.5 py-2">
                                        <div class="flex flex-col items-start gap-1">
                                            <span
                                                class="inline-flex max-w-[110px] truncate rounded border border-yellow-300 bg-yellow-100 px-1.5 py-0.5 text-[10px] font-medium leading-none text-yellow-800"
                                                :title="auto.estado?.nombre"
                                            >
                                                {{ auto.estado?.nombre }}
                                            </span>
                                            <button
                                                v-if="tieneAlertaTraspaso(auto)"
                                                type="button"
                                                class="inline-flex items-center gap-1 rounded border border-orange-400 bg-orange-50 px-1.5 py-0.5 text-[10px] font-bold leading-none text-orange-900 shadow-2xs transition hover:bg-orange-100"
                                                :title="`Vendido hace ${auto.dias_desde_venta} días · Clic para consultar propietario actual y confirmar traspaso`"
                                                @click.stop="abrirModalTraspaso(auto, 'postventa')"
                                            >
                                                ⚠ Verificar traspaso ({{ auto.dias_desde_venta }}d vendido)
                                            </button>
                                            <button
                                                v-if="tieneAlertaPropietarioEmpresa(auto)"
                                                type="button"
                                                class="inline-flex items-center gap-1 rounded border border-indigo-400 bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold leading-none text-indigo-900 shadow-2xs transition hover:bg-indigo-100"
                                                title="Trámite de matrícula o transferencia en curso · Clic para verificar si ya figura a nuestro nombre"
                                                @click.stop="abrirModalTraspaso(auto, 'compra_concesionario')"
                                            >
                                                ⚠ Verificar propietario (Trámite)
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <tr v-if="!vehiculosFiltrados.length">
                                    <td :colspan="13" class="px-4 py-8 text-center text-xs text-gray-500">
                                        {{ vehiculos.length === 0
                                            ? 'No hay vehículos registrados en el inventario todavía.'
                                            : 'Ningún vehículo coincide con los filtros seleccionados.' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL DESACOPLADO (MONTADO BAJO DEMANDA CON v-if) -->
        <Transition
            enter-active-class="transition ease-out duration-200"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition ease-in duration-150"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <DetalleVehiculoModal
                v-if="vehiculoSeleccionado"
                :key="vehiculoSeleccionado.id_vehiculo"
                :vehiculo="vehiculoSeleccionado"
                :patios="patios"
                :usuarios="usuarios"
                :usuario-actual="usuarioActual"
                :seccion-inicial="seccionInicialModal"
                :success="success"
                @placa-actualizada="(nuevaPlaca) => (vehiculoSeleccionadoId = nuevaPlaca)"
                @close="cerrarDetalles"
            />
        </Transition>

        <!-- MODAL COMPACTO DE VERIFICACIÓN DE PROPIETARIO (POST-VENTA 30D O COMPRA CONCESIONARIO) -->
        <VerificarTraspasoModal
            v-if="vehiculoModalTraspaso"
            :key="`traspaso-${modoModalTraspaso}-${vehiculoModalTraspaso.id_vehiculo}`"
            :vehiculo="vehiculoModalTraspaso"
            :modo="modoModalTraspaso"
            @close="vehiculoModalTraspaso = null"
            @confirmado="onTraspasoConfirmado"
        />
    </AuthenticatedLayout>
</template>
