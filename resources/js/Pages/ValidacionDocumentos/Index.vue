<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import {
    estadoVisualExpediente,
    useValidacionFiltros,
} from '@/Composables/useValidacionFiltros';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    validaciones: {
        type: Object,
        required: true,
    },
    pendientes: {
        type: Number,
        required: true,
    },
    tabActiva: {
        type: String,
        default: 'activas',
    },
    totalActivas: {
        type: Number,
        default: 0,
    },
    totalHistorial: {
        type: Number,
        default: 0,
    },
});

const {
    busqueda,
    filtroMarca,
    filtroAnio,
    filtroCategoria,
    filtroEstado,
    filtroAlerta,
    marcasDisponibles,
    aniosDisponibles,
    estadosDisponibles,
    hayFiltrosActivos,
    limpiarFiltros,
    validacionesFiltradas,
} = useValidacionFiltros(() => props.validaciones?.data ?? []);

const estadoVisual = (validacion) => estadoVisualExpediente(validacion);

const estadoTexto = (estado, categoriaIngreso = null) => {
    if (estado === 'pendiente_comprobante') {
        const cat = String(categoriaIngreso || '').trim().toLowerCase();
        if (cat === 'empresa' || cat === 'nuevos' || cat === 'nuevo') {
            return 'Pendiente subir factura';
        }
        return 'Pendiente subir comprobante de pago';
    }

    return {
        pendiente: 'Pendiente',
        pendiente_constancia: 'Pendiente generar constancia',
        aprobada_con_pendientes: 'Aprobado — Con puntos pendientes',
        aprobada: 'Aprobado',
        rechazada: 'Rechazada',
        registrada: 'Registrada en inventario',
    }[estado] || estado;
};

const estadoClases = (estado) => ({
    pendiente: 'bg-amber-100 text-amber-800',
    pendiente_comprobante: 'bg-yellow-100 text-yellow-900',
    pendiente_constancia: 'bg-indigo-100 text-indigo-900',
    aprobada_con_pendientes: 'border border-amber-300 bg-amber-50 text-amber-900',
    aprobada: 'bg-green-100 text-green-800',
    rechazada: 'bg-red-100 text-red-800',
    registrada: 'bg-blue-100 text-blue-800',
}[estado] || 'bg-gray-100 text-gray-800');

const fechaTexto = (fecha) => (
    fecha ? new Date(fecha).toLocaleString('es-EC') : 'No disponible'
);

const abrirExpediente = (id) => {
    router.visit(route('validacion-documentos.show', id));
};
</script>

<template>
    <div>
        <Head title="Validación de documentos" />

        <AuthenticatedLayout>
            <template #header>
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h2 class="text-xl font-semibold leading-tight text-gray-800">
                            Validación de documentos
                        </h2>
                        <p class="mt-1 text-sm text-gray-500">
                            Revisa los expedientes en proceso y consulta el historial de solicitudes aprobadas.
                        </p>
                    </div>
                    <div class="rounded-md bg-amber-100 px-4 py-2 text-sm font-semibold text-amber-900">
                        {{ pendientes }} pendiente{{ pendientes === 1 ? '' : 's' }}
                    </div>
                </div>
            </template>

            <div class="py-6">
                <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                    <!-- PESTAÑAS: BANDEJA ACTIVA / HISTORIAL DE APROBACIONES -->
                    <div class="border-b border-gray-200">
                        <nav class="-mb-px flex flex-wrap gap-6" aria-label="Secciones de validación">
                            <Link
                                :href="route('validacion-documentos.index')"
                                class="inline-flex items-center gap-2 border-b-2 px-1 py-3 text-sm font-semibold transition"
                                :class="tabActiva === 'activas'
                                    ? 'border-yellow-500 text-gray-900'
                                    : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'"
                            >
                                <span>En proceso / Por revisar</span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs font-bold"
                                    :class="tabActiva === 'activas'
                                        ? 'bg-amber-100 text-amber-900'
                                        : 'bg-gray-100 text-gray-600'"
                                >
                                    {{ totalActivas }}
                                </span>
                            </Link>

                            <Link
                                :href="route('validacion-documentos.index', { tab: 'historial' })"
                                class="inline-flex items-center gap-2 border-b-2 px-1 py-3 text-sm font-semibold transition"
                                :class="tabActiva === 'historial'
                                    ? 'border-emerald-600 text-emerald-900'
                                    : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'"
                            >
                                <span>Historial de aprobaciones</span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs font-bold"
                                    :class="tabActiva === 'historial'
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-gray-100 text-gray-600'"
                                >
                                    {{ totalHistorial }}
                                </span>
                            </Link>
                        </nav>
                    </div>

                    <!-- BARRA DE FILTROS MULTICRITERIO Y BÚSQUEDA (ESTILO INVENTARIO) -->
                    <div class="rounded-lg border border-gray-200 bg-white px-3 py-2.5 shadow-sm">
                        <div class="grid grid-cols-2 items-end gap-2 sm:grid-cols-3 lg:grid-cols-12">
                            <div class="col-span-2 sm:col-span-3 lg:col-span-3">
                                <label for="val-filtro-busqueda" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                    Buscar placa, vehículo, propietario o #
                                </label>
                                <input
                                    id="val-filtro-busqueda"
                                    v-model="busqueda"
                                    type="search"
                                    placeholder="Ej. PBA1234, Kia, cédula o #15..."
                                    class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>

                            <div class="lg:col-span-2">
                                <label for="val-filtro-marca" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                    Marca
                                </label>
                                <select
                                    id="val-filtro-marca"
                                    v-model="filtroMarca"
                                    class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todas</option>
                                    <option v-for="marca in marcasDisponibles" :key="marca" :value="marca">
                                        {{ marca }}
                                    </option>
                                </select>
                            </div>

                            <div class="lg:col-span-1">
                                <label for="val-filtro-anio" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                    Año
                                </label>
                                <select
                                    id="val-filtro-anio"
                                    v-model="filtroAnio"
                                    class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todos</option>
                                    <option v-for="anio in aniosDisponibles" :key="anio" :value="anio">
                                        {{ anio }}
                                    </option>
                                </select>
                            </div>

                            <div class="lg:col-span-1">
                                <label for="val-filtro-categoria" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                    Categoría
                                </label>
                                <select
                                    id="val-filtro-categoria"
                                    v-model="filtroCategoria"
                                    class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todas</option>
                                    <option value="particular">Particular</option>
                                    <option value="empresa">Empresa</option>
                                    <option value="nuevos">Nuevos</option>
                                </select>
                            </div>

                            <div class="lg:col-span-2">
                                <label for="val-filtro-estado" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                    Estado
                                </label>
                                <select
                                    id="val-filtro-estado"
                                    v-model="filtroEstado"
                                    class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todos</option>
                                    <option v-for="estado in estadosDisponibles" :key="estado" :value="estado">
                                        {{ estadoTexto(estado) }}
                                    </option>
                                </select>
                            </div>

                            <div class="lg:col-span-1">
                                <label for="val-filtro-alerta" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                    Alertas
                                </label>
                                <select
                                    id="val-filtro-alerta"
                                    v-model="filtroAlerta"
                                    class="mt-0.5 block w-full rounded border-gray-300 px-2 py-1 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Todas</option>
                                    <option value="con_alertas">Con alertas</option>
                                    <option value="sin_alertas">Sin alertas</option>
                                </select>
                            </div>

                            <div class="col-span-2 flex items-center justify-between gap-2 sm:col-span-3 lg:col-span-2 lg:justify-end">
                                <span class="whitespace-nowrap text-[11px] text-gray-600">
                                    Mostrando
                                    <strong class="text-gray-900">{{ validacionesFiltradas.length }}</strong>
                                    de {{ validaciones.data.length }}
                                </span>
                                <button
                                    v-if="hayFiltrosActivos"
                                    type="button"
                                    class="whitespace-nowrap rounded border border-gray-300 bg-gray-50 px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-100"
                                    @click="limpiarFiltros"
                                >
                                    Limpiar filtros
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                        <div v-if="validaciones.data.length === 0" class="p-8 text-center text-sm text-gray-500">
                            {{ tabActiva === 'historial'
                                ? 'Todavía no hay solicitudes aprobadas en el historial.'
                                : 'No hay documentos pendientes o en proceso por revisar.' }}
                        </div>

                        <div v-else-if="validacionesFiltradas.length === 0" class="p-8 text-center">
                            <p class="text-sm font-medium text-gray-700">
                                Ningún expediente coincide con los filtros aplicados.
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                Ajusta los criterios de búsqueda o limpia los filtros para ver todos los expedientes.
                            </p>
                            <button
                                type="button"
                                class="mt-3 inline-flex items-center rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                                @click="limpiarFiltros"
                            >
                                Limpiar filtros
                            </button>
                        </div>

                        <div v-else class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Placa</th>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Vehículo</th>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Categoría</th>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Alertas críticas</th>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Estado</th>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                            {{ tabActiva === 'historial' ? 'Aprobado por' : 'Subido por' }}
                                        </th>
                                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                            {{ tabActiva === 'historial' ? 'Fecha de aprobación' : 'Fecha' }}
                                        </th>
                                        <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Expediente</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 bg-white">
                                    <tr
                                        v-for="validacion in validacionesFiltradas"
                                        :key="validacion.id"
                                        tabindex="0"
                                        role="button"
                                        class="cursor-pointer transition hover:bg-amber-50/70 focus:bg-amber-50 focus:outline-none"
                                        @click="abrirExpediente(validacion.id)"
                                        @keydown.enter="abrirExpediente(validacion.id)"
                                    >
                                        <td class="whitespace-nowrap px-5 py-4 font-mono text-sm font-semibold text-gray-900">
                                            <div>{{ validacion.placa }}</div>
                                            <div class="font-sans text-[11px] font-normal text-gray-400">
                                                #{{ validacion.id }}
                                            </div>
                                        </td>
                                        <td class="px-5 py-4 text-sm text-gray-700">
                                            <div class="font-medium text-gray-900">
                                                {{ validacion.marca }} {{ validacion.modelo }}
                                                <span v-if="validacion.anio" class="text-xs font-normal text-gray-500">
                                                    ({{ validacion.anio }})
                                                </span>
                                            </div>
                                            <div v-if="validacion.propietario" class="text-xs text-gray-500">
                                                {{ validacion.propietario }}
                                                <span v-if="validacion.cedula_propietario" class="font-mono text-[11px] text-gray-400">
                                                    · {{ validacion.cedula_propietario }}
                                                </span>
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4">
                                            <span
                                                class="rounded-full px-2.5 py-1 text-xs font-semibold"
                                                :class="validacion.categoria_ingreso === 'empresa'
                                                    ? 'bg-slate-800 text-yellow-400'
                                                    : validacion.categoria_ingreso === 'nuevos'
                                                      ? 'bg-indigo-900 text-yellow-300'
                                                      : 'bg-gray-100 text-gray-700'"
                                            >
                                                {{
                                                    validacion.categoria_ingreso === 'empresa'
                                                        ? 'Empresa'
                                                        : validacion.categoria_ingreso === 'nuevos'
                                                          ? 'Nuevos'
                                                          : 'Particular'
                                                }}
                                            </span>
                                        </td>
                                        <td class="px-5 py-4 text-sm">
                                            <span :class="validacion.alertas_criticas > 0 ? 'font-semibold text-red-700' : 'text-gray-600'">
                                                {{ validacion.alertas_criticas }}
                                            </span>
                                        </td>
                                        <td class="px-5 py-4">
                                            <div class="flex flex-col items-start gap-1">
                                                <span :class="estadoClases(estadoVisual(validacion))" class="whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-semibold">
                                                    {{ estadoTexto(estadoVisual(validacion), validacion.categoria_ingreso || validacion.metodo_ingreso) }}
                                                </span>
                                                <p
                                                    v-if="tabActiva !== 'historial' && validacion.estado_revision === 'aprobada' && validacion.puntos_pendientes?.length"
                                                    class="max-w-xs text-[11px] font-medium leading-snug text-amber-800"
                                                >
                                                    <span class="font-bold">Falta:</span>
                                                    {{ validacion.puntos_pendientes.join(' · ') }}
                                                </p>
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600">
                                            <template v-if="tabActiva === 'historial'">
                                                <div class="font-medium text-gray-800">{{ validacion.revisado_por || 'No registrado' }}</div>
                                                <div class="text-xs text-gray-400">Subido por: {{ validacion.subido_por }}</div>
                                            </template>
                                            <template v-else>
                                                {{ validacion.subido_por }}
                                            </template>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600">
                                            {{ fechaTexto(tabActiva === 'historial' ? (validacion.revisado_en || validacion.created_at) : validacion.created_at) }}
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-right text-sm">
                                            <Link
                                                :href="route('validacion-documentos.show', validacion.id)"
                                                class="font-semibold text-indigo-700 hover:text-indigo-900"
                                                @click.stop
                                            >
                                                {{ tabActiva === 'historial' ? 'Ver expediente' : 'Revisar' }}
                                            </Link>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div
                            v-if="validaciones.prev_page_url || validaciones.next_page_url"
                            class="flex items-center justify-between border-t border-gray-200 px-5 py-4"
                        >
                            <Link
                                v-if="validaciones.prev_page_url"
                                :href="validaciones.prev_page_url"
                                class="text-sm font-medium text-indigo-700 hover:text-indigo-900"
                            >
                                Anterior
                            </Link>
                            <span v-else />
                            <span class="text-sm text-gray-500">
                                Página {{ validaciones.current_page }} de {{ validaciones.last_page }}
                            </span>
                            <Link
                                v-if="validaciones.next_page_url"
                                :href="validaciones.next_page_url"
                                class="text-sm font-medium text-indigo-700 hover:text-indigo-900"
                            >
                                Siguiente
                            </Link>
                            <span v-else />
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    </div>
</template>
