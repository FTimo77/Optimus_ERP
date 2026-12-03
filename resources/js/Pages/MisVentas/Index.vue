<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    ventas: {
        type: Object,
        required: true,
    },
    tabActiva: {
        type: String,
        default: 'activas',
    },
    totalTodas: {
        type: Number,
        default: 0,
    },
    totalActivas: {
        type: Number,
        default: 0,
    },
    totalHistorial: {
        type: Number,
        default: 0,
    },
    pendientesAprobacion: {
        type: Number,
        default: 0,
    },
    success: {
        type: String,
        default: null,
    },
});

const busqueda = ref('');

const formatearMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const estadoVisual = (venta) => {
    if (venta.estado_aprobacion_descuento === 'pendiente') {
        return 'pendiente_aprobacion_descuento';
    }
    if (venta.credito_estado === 'pendiente_aprobacion_credito') {
        return 'pendiente_aprobacion_credito';
    }
    if (venta.estado_aprobacion_descuento === 'rechazado') {
        return 'descuento_rechazado';
    }
    if (venta.estado === 'pendiente_documentacion_fisica') {
        return 'pendiente_documentacion_fisica';
    }
    if (venta.estado === 'aprobada' && venta.tiene_constancia) {
        return 'aprobada';
    }
    if (venta.estado === 'pagada' && !venta.tiene_constancia) {
        return 'pendiente_constancia';
    }
    if (venta.tipo_operacion === 'reserva') {
        return 'reservado';
    }

    return venta.estado || 'en_proceso';
};

const estadoTexto = (estado) => ({
    en_proceso: 'En negociación',
    reservado: 'Reservado',
    pendiente_aprobacion_descuento: 'Pendiente aprobación descuento',
    pendiente_aprobacion_credito: 'Pendiente aprobación crédito',
    descuento_rechazado: 'Descuento rechazado',
    pagada: 'Pago registrado',
    pendiente_constancia: 'Pendiente constancia',
    pendiente_documentacion_fisica: 'Pendiente entrega documentación física',
    aprobada: 'Completada / Vendido',
}[estado] || estado);

const estadoClases = (estado) => ({
    en_proceso: 'border-amber-300 bg-amber-100 text-amber-900',
    reservado: 'border-indigo-300 bg-indigo-100 text-indigo-900',
    pendiente_aprobacion_descuento: 'border-yellow-400 bg-yellow-100 text-yellow-900',
    pendiente_aprobacion_credito: 'border-orange-300 bg-orange-100 text-orange-900',
    descuento_rechazado: 'border-red-300 bg-red-100 text-red-800',
    pagada: 'border-blue-300 bg-blue-100 text-blue-900',
    pendiente_constancia: 'border-purple-300 bg-purple-100 text-purple-900',
    pendiente_documentacion_fisica: 'border-amber-400 bg-amber-100 text-amber-950',
    aprobada: 'border-emerald-300 bg-emerald-100 text-emerald-900',
}[estado] || 'border-gray-300 bg-gray-100 text-gray-800');

const modalidadTexto = (formaPago) => {
    const val = String(formaPago || '').trim().toLowerCase();
    if (val === 'contado') return 'Contado';
    if (val === 'credito' || val === 'cuotas') return 'Crédito';
    return 'Sin definir';
};

const fechaTexto = (fecha) => (
    fecha
        ? new Date(fecha).toLocaleString('es-EC', {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        })
        : 'No disponible'
);

const ventasFiltradas = computed(() => {
    const lista = props.ventas?.data || [];
    const termino = busqueda.value.trim().toLowerCase();

    if (!termino) {
        return lista;
    }

    return lista.filter((v) =>
        String(v.placa || '').toLowerCase().includes(termino)
        || `${v.marca || ''} ${v.modelo || ''}`.toLowerCase().includes(termino)
        || String(v.cliente_nombre || '').toLowerCase().includes(termino)
        || String(v.cliente_cedula || '').toLowerCase().includes(termino)
        || String(v.vendedor || '').toLowerCase().includes(termino),
    );
});

const pasoPagoEstado = (venta) => {
    if (venta.credito_estado === 'pendiente_aprobacion_credito' || venta.estado_aprobacion_descuento === 'pendiente') {
        return 'pendiente_aprobacion';
    }
    if (venta.tiene_pago) {
        return 'completo';
    }
    return 'pendiente';
};

const abrirExpediente = (idVenta) => {
    router.visit(route('mis-ventas.show', idVenta));
};
</script>

<template>
    <Head title="Mis Ventas y Reservas" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Mis Ventas y Reservas
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Haz clic en cualquier tarjeta para abrir el expediente comercial, gestionar pagos/créditos o emitir constancias.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div
                        v-if="pendientesAprobacion > 0"
                        class="rounded-full border border-yellow-300 bg-yellow-100 px-3.5 py-1.5 text-xs font-bold text-yellow-900"
                    >
                        ⏳ {{ pendientesAprobacion }} pendiente{{ pendientesAprobacion === 1 ? '' : 's' }} de aprobación
                    </div>
                    <div class="rounded-full border border-amber-300 bg-amber-50 px-3.5 py-1.5 text-xs font-bold text-amber-900">
                        {{ totalActivas }} en proceso
                    </div>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-md border border-green-200 bg-green-50 p-3.5 text-sm font-medium text-green-800"
                >
                    ✅ {{ success }}
                </div>

                <!-- BARRA DE FILTROS RÁPIDOS (PILLS) Y BUSCADOR -->
                <div class="flex flex-col justify-between gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-xs lg:flex-row lg:items-center">
                    <nav class="flex flex-wrap items-center gap-2" aria-label="Filtros por estado de ventas">
                        <Link
                            :href="route('mis-ventas.index', { tab: 'todas' })"
                            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-bold transition"
                            :class="tabActiva === 'todas'
                                ? 'border-gray-900 bg-gray-900 text-yellow-400 shadow-xs'
                                : 'border-gray-200 bg-gray-50 text-gray-700 hover:border-gray-300 hover:bg-gray-100'"
                        >
                            <span>Todas</span>
                            <span
                                class="rounded-full px-1.5 py-0.5 text-[10px]"
                                :class="tabActiva === 'todas' ? 'bg-yellow-400/20 text-yellow-300' : 'bg-gray-200 text-gray-700'"
                            >
                                {{ totalTodas }}
                            </span>
                        </Link>

                        <Link
                            :href="route('mis-ventas.index', { tab: 'activas' })"
                            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-bold transition"
                            :class="tabActiva === 'activas'
                                ? 'border-amber-500 bg-amber-500 text-gray-900 shadow-xs'
                                : 'border-gray-200 bg-gray-50 text-gray-700 hover:border-gray-300 hover:bg-gray-100'"
                        >
                            <span>En proceso / Reservas</span>
                            <span
                                class="rounded-full px-1.5 py-0.5 text-[10px]"
                                :class="tabActiva === 'activas' ? 'bg-black/15 text-gray-900' : 'bg-amber-100 text-amber-900'"
                            >
                                {{ totalActivas }}
                            </span>
                        </Link>

                        <Link
                            :href="route('mis-ventas.index', { tab: 'pendientes' })"
                            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-bold transition"
                            :class="tabActiva === 'pendientes'
                                ? 'border-yellow-500 bg-yellow-400 text-gray-900 shadow-xs'
                                : 'border-gray-200 bg-gray-50 text-gray-700 hover:border-gray-300 hover:bg-gray-100'"
                        >
                            <span>Pendientes de aprobación</span>
                            <span
                                class="rounded-full px-1.5 py-0.5 text-[10px]"
                                :class="tabActiva === 'pendientes'
                                    ? 'bg-black/15 text-gray-900'
                                    : pendientesAprobacion > 0
                                        ? 'bg-yellow-200 text-yellow-900'
                                        : 'bg-gray-200 text-gray-700'"
                            >
                                {{ pendientesAprobacion }}
                            </span>
                        </Link>

                        <Link
                            :href="route('mis-ventas.index', { tab: 'historial' })"
                            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-bold transition"
                            :class="tabActiva === 'historial'
                                ? 'border-emerald-600 bg-emerald-600 text-white shadow-xs'
                                : 'border-gray-200 bg-gray-50 text-gray-700 hover:border-gray-300 hover:bg-gray-100'"
                        >
                            <span>Cerradas</span>
                            <span
                                class="rounded-full px-1.5 py-0.5 text-[10px]"
                                :class="tabActiva === 'historial' ? 'bg-white/20 text-white' : 'bg-emerald-100 text-emerald-800'"
                            >
                                {{ totalHistorial }}
                            </span>
                        </Link>
                    </nav>

                    <div class="w-full lg:w-80">
                        <label for="buscador-mis-ventas" class="sr-only">Buscar ventas</label>
                        <input
                            id="buscador-mis-ventas"
                            v-model="busqueda"
                            type="search"
                            placeholder="Buscar placa, marca, modelo, cliente o cédula..."
                            class="block w-full rounded-lg border-gray-300 px-3 py-1.5 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                        />
                    </div>
                </div>

                <!-- LISTADO DE TARJETAS INTERACTIVAS -->
                <div
                    v-if="ventasFiltradas.length === 0"
                    class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500"
                >
                    {{ busqueda
                        ? 'Ninguna venta coincide con tu búsqueda en esta página.'
                        : tabActiva === 'historial'
                            ? 'Todavía no hay ventas o reservas cerradas en el historial.'
                            : tabActiva === 'pendientes'
                                ? 'No hay ventas pendientes de aprobación de descuento o crédito.'
                                : 'No tienes vehículos en proceso de venta o reserva. Inicia uno desde el botón «Vender» en Inventario.' }}
                </div>

                <div v-else class="space-y-3">
                    <article
                        v-for="venta in ventasFiltradas"
                        :key="venta.id_venta"
                        role="button"
                        tabindex="0"
                        class="group cursor-pointer rounded-xl border border-gray-200 bg-white p-4 shadow-xs transition-all duration-150 hover:border-indigo-400 hover:bg-indigo-50/40 hover:shadow-md focus-visible:border-indigo-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                        @click="abrirExpediente(venta.id_venta)"
                        @keydown.enter="abrirExpediente(venta.id_venta)"
                        @keydown.space.prevent="abrirExpediente(venta.id_venta)"
                    >
                        <!-- 1. Cabecera: Placa + Vehículo + Badges de operación y estado -->
                        <div class="flex flex-col justify-between gap-2.5 border-b border-gray-100 pb-3 sm:flex-row sm:items-center">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <span class="rounded-md border border-gray-800 bg-gray-900 px-2.5 py-1 font-mono text-xs font-extrabold tracking-wider text-yellow-400 shadow-xs">
                                    {{ venta.placa }}
                                </span>
                                <h3 class="text-sm font-extrabold text-gray-900 group-hover:text-indigo-900 sm:text-base">
                                    {{ venta.marca }} {{ venta.modelo }}
                                    <span v-if="venta.anio" class="font-semibold text-gray-500">({{ venta.anio }})</span>
                                </h3>
                                <span
                                    class="rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase"
                                    :class="venta.tipo_operacion === 'reserva'
                                        ? 'bg-indigo-100 text-indigo-800'
                                        : 'bg-slate-800 text-yellow-400'"
                                >
                                    {{ venta.tipo_operacion === 'reserva' ? 'Reserva' : 'Venta' }}
                                </span>
                                <span
                                    class="rounded-full border px-2.5 py-0.5 text-[11px] font-semibold"
                                    :class="venta.forma_pago === 'credito'
                                        ? 'border-sky-200 bg-sky-50 text-sky-800'
                                        : venta.forma_pago === 'contado'
                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                            : 'border-gray-200 bg-gray-50 text-gray-600'"
                                >
                                    Pago: {{ modalidadTexto(venta.forma_pago) }}
                                </span>
                            </div>

                            <span
                                :class="estadoClases(estadoVisual(venta))"
                                class="w-fit shrink-0 rounded-full border px-3 py-1 text-xs font-bold"
                            >
                                {{ estadoTexto(estadoVisual(venta)) }}
                            </span>
                        </div>

                        <!-- 2. Cuerpo: Cliente + Detalles comerciales + Precio acordado -->
                        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-12 sm:items-center">
                            <div class="sm:col-span-5">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-gray-400">
                                    Comprador
                                </p>
                                <p v-if="venta.cliente_nombre" class="mt-0.5 text-sm font-bold text-gray-900">
                                    {{ venta.cliente_nombre }}
                                    <span v-if="venta.cliente_cedula" class="ml-1.5 font-mono text-xs font-medium text-gray-500">
                                        · CI {{ venta.cliente_cedula }}
                                    </span>
                                </p>
                                <p v-else class="mt-0.5 text-xs italic text-gray-400">
                                    Cliente pendiente de registrar
                                </p>
                            </div>

                            <div class="sm:col-span-4">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-gray-400">
                                    Asesor y actualización
                                </p>
                                <p class="mt-0.5 text-xs font-semibold text-gray-700">
                                    {{ venta.vendedor }}
                                    <span class="font-normal text-gray-400">· {{ fechaTexto(venta.updated_at || venta.created_at) }}</span>
                                </p>
                            </div>

                            <div class="sm:col-span-3 sm:text-right">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-gray-400">
                                    Precio acordado
                                </p>
                                <p class="mt-0.5 font-mono text-lg font-extrabold text-emerald-800">
                                    {{ venta.precio_acordado > 0 ? formatearMoneda(venta.precio_acordado) : 'Por definir' }}
                                </p>
                                <p
                                    v-if="venta.precio_base > 0 && Number(venta.precio_base) !== Number(venta.precio_acordado)"
                                    class="font-mono text-[11px] text-gray-400 line-through"
                                >
                                    Lista: {{ formatearMoneda(venta.precio_base) }}
                                </p>
                            </div>
                        </div>

                        <!-- 3. Pie: Progreso de pasos (1. Cédula -> 2. Pago/Crédito -> 3. Constancia) y acción -->
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-3">
                            <div class="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold">
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5"
                                    :class="venta.tiene_cedula
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-gray-100 text-gray-500'"
                                >
                                    {{ venta.tiene_cedula ? '✓' : '1.' }} Cédula
                                </span>
                                <span class="text-gray-300">→</span>
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5"
                                    :class="pasoPagoEstado(venta) === 'completo'
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : pasoPagoEstado(venta) === 'pendiente_aprobacion'
                                            ? 'bg-amber-100 text-amber-900'
                                            : 'bg-gray-100 text-gray-500'"
                                >
                                    {{ pasoPagoEstado(venta) === 'completo' ? '✓' : pasoPagoEstado(venta) === 'pendiente_aprobacion' ? '⏳' : '2.' }}
                                    Pago / Crédito
                                </span>
                                <span class="text-gray-300">→</span>
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5"
                                    :class="venta.tiene_constancia
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-gray-100 text-gray-500'"
                                >
                                    {{ venta.tiene_constancia ? '✓' : '3.' }} Constancia
                                </span>
                            </div>

                            <div class="flex items-center gap-3">
                                <a
                                    v-if="venta.constancia_url"
                                    :href="venta.constancia_url"
                                    class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 transition hover:bg-indigo-100"
                                    @click.stop
                                >
                                    📄 Descargar constancia
                                </a>
                                <span class="text-xs font-bold text-indigo-700 group-hover:text-indigo-900">
                                    {{ tabActiva === 'historial' ? 'Ver expediente →' : 'Gestionar →' }}
                                </span>
                            </div>
                        </div>
                    </article>
                </div>

                <!-- PAGINACIÓN -->
                <div
                    v-if="ventas.prev_page_url || ventas.next_page_url"
                    class="flex items-center justify-between rounded-xl border border-gray-200 bg-white px-5 py-3 shadow-xs"
                >
                    <Link
                        v-if="ventas.prev_page_url"
                        :href="ventas.prev_page_url"
                        class="text-sm font-semibold text-indigo-700 hover:text-indigo-900"
                    >
                        ← Anterior
                    </Link>
                    <span v-else />
                    <span class="text-xs font-medium text-gray-500">
                        Página {{ ventas.current_page }} de {{ ventas.last_page }}
                    </span>
                    <Link
                        v-if="ventas.next_page_url"
                        :href="ventas.next_page_url"
                        class="text-sm font-semibold text-indigo-700 hover:text-indigo-900"
                    >
                        Siguiente →
                    </Link>
                    <span v-else />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
