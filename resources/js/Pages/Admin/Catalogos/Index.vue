<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    catalogos: {
        type: Object,
        required: true,
    },
    clasesVehiculo: {
        type: Array,
        default: () => [],
    },
    success: {
        type: String,
        default: null,
    },
});

const listaCatalogos = computed(() => Object.values(props.catalogos || {}));

const gruposCatalogos = computed(() => {
    const mapa = new Map();
    for (const cat of listaCatalogos.value) {
        const g = cat.grupo || 'General';
        if (!mapa.has(g)) {
            mapa.set(g, []);
        }
        mapa.get(g).push(cat);
    }
    return Array.from(mapa.entries()).map(([nombre, items]) => ({ nombre, items }));
});

const claveActiva = ref(listaCatalogos.value[0]?.clave || 'fuente_venta');
const busqueda = ref('');
const modalAbierto = ref(false);
const itemEditando = ref(null);

const catalogoActual = computed(() => props.catalogos?.[claveActiva.value] || listaCatalogos.value[0] || null);

const itemsFiltrados = computed(() => {
    const items = catalogoActual.value?.items || [];
    const termino = busqueda.value.trim().toLowerCase();
    if (!termino) return items;

    return items.filter((item) =>
        String(item.nombre || '').toLowerCase().includes(termino)
        || String(item.descripcion || '').toLowerCase().includes(termino)
        || String(item.ruc_ci || '').toLowerCase().includes(termino)
        || String(item.telefono || '').toLowerCase().includes(termino)
        || String(item.direccion || '').toLowerCase().includes(termino),
    );
});

const form = useForm({
    nombre: '',
    descripcion: '',
    ruc_ci: '',
    telefono: '',
    direccion: '',
    modalidad_cobro: 'por_orden',
    tarifa_base: '',
    tarifa_esponja_base: '',
    tarifa_referencial: '',
    tarifa_por_pieza: '',
    tarifas: [],
    activo: true,
    requiere_documento: true,
    cantidad_documentos: 1,
    tasa_mensual: 1.7,
    tasa_mensual_desde_mes_13: 1.5,
    tasa_mora: 5.0,
    plazo_minimo_meses: 1,
    plazo_maximo_meses: 48,
});

const seleccionarCatalogo = (clave) => {
    claveActiva.value = clave;
    busqueda.value = '';
};

const abrirCrear = () => {
    itemEditando.value = null;
    form.reset();
    form.clearErrors();
    form.activo = true;
    form.modalidad_cobro = catalogoActual.value?.clave === 'proveedores_tapiceria' ? 'por_pieza' : 'por_orden';
    form.tarifa_base = '';
    form.tarifa_esponja_base = '';
    form.tarifas = [];
    form.requiere_documento = true;
    form.cantidad_documentos = 1;
    modalAbierto.value = true;
};

const abrirEditar = (item) => {
    itemEditando.value = item;
    form.clearErrors();
    form.nombre = item.nombre ?? '';
    form.descripcion = item.descripcion ?? '';
    form.ruc_ci = item.ruc_ci ?? '';
    form.telefono = item.telefono ?? '';
    form.direccion = item.direccion ?? '';
    form.modalidad_cobro = item.modalidad_cobro ?? 'por_orden';
    form.tarifa_base = item.tarifa_base !== null && item.tarifa_base !== undefined
        ? Number(item.tarifa_base)
        : '';
    form.tarifa_esponja_base = item.tarifa_esponja_base !== null && item.tarifa_esponja_base !== undefined
        ? Number(item.tarifa_esponja_base)
        : '';
    form.tarifa_referencial = item.tarifa_referencial !== null && item.tarifa_referencial !== undefined
        ? Number(item.tarifa_referencial)
        : '';
    form.tarifa_por_pieza = item.tarifa_por_pieza !== null && item.tarifa_por_pieza !== undefined
        ? Number(item.tarifa_por_pieza)
        : '';
    form.tarifas = Array.isArray(item.tarifas)
        ? item.tarifas.map((t) => ({
            id_clase: t.id_clase ?? '',
            modalidad_cobro: t.modalidad_cobro || 'por_orden',
            precio_unitario: t.precio_unitario ?? '',
            precio_esponja: t.precio_esponja !== null && t.precio_esponja !== undefined
                ? Number(t.precio_esponja)
                : '',
            descripcion_item: t.descripcion_item ?? '',
        }))
        : [];
    form.activo = Boolean(item.activo ?? true);
    form.requiere_documento = Boolean(item.requiere_documento ?? true);
    form.cantidad_documentos = Number(item.cantidad_documentos ?? (item.requiere_documento ? 1 : 0));
    form.tasa_mensual = Number(item.tasa_mensual ?? 0);
    form.tasa_mensual_desde_mes_13 = item.tasa_mensual_desde_mes_13 !== null && item.tasa_mensual_desde_mes_13 !== undefined
        ? Number(item.tasa_mensual_desde_mes_13)
        : '';
    form.tasa_mora = Number(item.tasa_mora ?? 0);
    form.plazo_minimo_meses = Number(item.plazo_minimo_meses ?? 1);
    form.plazo_maximo_meses = Number(item.plazo_maximo_meses ?? 48);
    modalAbierto.value = true;
};

const agregarFilaTarifa = () => {
    form.tarifas.push({
        id_clase: '',
        modalidad_cobro: form.modalidad_cobro || 'por_orden',
        precio_unitario: '',
        precio_esponja: '',
        descripcion_item: '',
    });
};

const eliminarFilaTarifa = (idx) => {
    form.tarifas.splice(idx, 1);
};

const cerrarModal = () => {
    if (form.processing) return;
    modalAbierto.value = false;
    itemEditando.value = null;
    form.clearErrors();
};

const guardarRegistro = () => {
    if (!catalogoActual.value) return;
    const clave = catalogoActual.value.clave;

    if (itemEditando.value) {
        form.put(route('admin.catalogos.update', [clave, itemEditando.value.id]), {
            preserveScroll: true,
            onSuccess: () => cerrarModal(),
        });
        return;
    }

    form.post(route('admin.catalogos.store', clave), {
        preserveScroll: true,
        onSuccess: () => cerrarModal(),
    });
};

const alternarActivo = (item) => {
    if (!catalogoActual.value) return;
    router.patch(
        route('admin.catalogos.toggle-activo', [catalogoActual.value.clave, item.id]),
        {},
        { preserveScroll: true },
    );
};

const tieneCampo = (campo) => (catalogoActual.value?.campos_extra || []).includes(campo);

const esCatalogoProveedorAlistamiento = (clave) =>
    [
        'proveedores_tapiceria',
        'proveedores_volantes',
        'proveedores_placas',
        'proveedores_plasticos',
        'proveedores_lavanderia',
        'proveedores_pintura',
        'proveedores_pulido',
        'proveedores_limpieza_interiores',
    ].includes(clave);

const esCatalogoRubroUnificado = (clave) =>
    ['proveedores_tapiceria', 'proveedores_volantes', 'proveedores_placas', 'proveedores_plasticos'].includes(clave);

const esCatalogoTarifaReferencial = (clave) =>
    ['proveedores_lavanderia', 'proveedores_pulido', 'proveedores_limpieza_interiores'].includes(clave);
</script>

<template>
    <Head title="Configuración de Catálogos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-gray-800">
                        Configuración / Catálogos Maestros
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Administra los catálogos del sistema (fuentes de venta, contratos, tasas, marcas, patios, etc.) sin necesidad de modificar seeders.
                    </p>
                </div>
                <span class="w-fit rounded-full bg-gray-900 px-3 py-1 text-xs font-bold text-yellow-400">
                    Administrador / Administración
                </span>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-md border border-green-200 bg-green-50 px-4 py-2.5 text-xs font-semibold text-green-800"
                >
                    ✅ {{ success }}
                </div>

                <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
                    <!-- Barra lateral de catálogos -->
                    <aside class="space-y-4 lg:col-span-3">
                        <div
                            v-for="grupo in gruposCatalogos"
                            :key="grupo.nombre"
                            class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs"
                        >
                            <div class="border-b border-gray-200 bg-gray-900 px-3.5 py-2.5">
                                <h3 class="text-[11px] font-extrabold uppercase tracking-wider text-yellow-400">
                                    {{ grupo.nombre }}
                                </h3>
                            </div>
                            <nav class="divide-y divide-gray-100">
                                <button
                                    v-for="cat in grupo.items"
                                    :key="cat.clave"
                                    type="button"
                                    class="flex w-full items-center justify-between px-3.5 py-2.5 text-left text-xs font-semibold transition"
                                    :class="claveActiva === cat.clave
                                        ? 'bg-indigo-50 text-indigo-900 border-l-4 border-indigo-600'
                                        : 'text-gray-700 hover:bg-gray-50'"
                                    @click="seleccionarCatalogo(cat.clave)"
                                >
                                    <span class="truncate">{{ cat.titulo }}</span>
                                    <span
                                        class="ml-2 rounded-full px-2 py-0.5 text-[10px] font-bold"
                                        :class="claveActiva === cat.clave
                                            ? 'bg-indigo-100 text-indigo-800'
                                            : 'bg-gray-100 text-gray-600'"
                                    >
                                        {{ cat.items.length }}
                                    </span>
                                </button>
                            </nav>
                        </div>
                    </aside>

                    <!-- Panel principal del catálogo seleccionado -->
                    <section v-if="catalogoActual" class="lg:col-span-9">
                        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs">
                            <div class="flex flex-col justify-between gap-3 border-b border-gray-200 bg-gray-50 px-5 py-4 sm:flex-row sm:items-center">
                                <div>
                                    <h3 class="text-base font-extrabold text-gray-900">
                                        {{ catalogoActual.titulo }}
                                    </h3>
                                    <p class="mt-0.5 text-xs text-gray-500">
                                        {{ catalogoActual.descripcion }}
                                    </p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <input
                                        v-model="busqueda"
                                        type="search"
                                        placeholder="Filtrar..."
                                        class="w-44 rounded-md border-gray-300 px-2.5 py-1.5 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                    <button
                                        type="button"
                                        class="rounded-md bg-yellow-500 px-3.5 py-1.5 text-xs font-bold text-black shadow-xs transition hover:bg-yellow-600"
                                        @click="abrirCrear"
                                    >
                                        + Nuevo registro
                                    </button>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200 text-xs">
                                    <thead class="bg-gray-900 text-white">
                                        <tr>
                                            <th class="px-4 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">ID</th>
                                            <th class="px-4 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Nombre</th>
                                            <th v-if="tieneCampo('descripcion')" class="px-4 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Descripción</th>
                                            <th v-if="catalogoActual.clave === 'tipo_contrato'" class="px-4 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Documentos</th>
                                            <th v-if="catalogoActual.clave === 'tasas_interes'" class="px-4 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Tasas y Plazo</th>
                                            <th v-if="esCatalogoProveedorAlistamiento(catalogoActual.clave)" class="px-4 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Contacto / Tarifa</th>
                                            <th v-if="catalogoActual.soporta_activo" class="px-4 py-2.5 text-center text-[10px] font-bold uppercase tracking-wider">Estado</th>
                                            <th class="px-4 py-2.5 text-right text-[10px] font-bold uppercase tracking-wider">Acciones</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 bg-white">
                                        <tr
                                            v-for="item in itemsFiltrados"
                                            :key="item.id"
                                            class="transition hover:bg-gray-50"
                                            :class="!item.activo ? 'bg-gray-50/70 opacity-70' : ''"
                                        >
                                            <td class="whitespace-nowrap px-4 py-3 font-mono text-gray-500">
                                                #{{ item.id }}
                                            </td>
                                            <td class="px-4 py-3 font-bold text-gray-900">
                                                {{ item.nombre }}
                                            </td>
                                            <td v-if="tieneCampo('descripcion')" class="max-w-xs px-4 py-3 text-gray-600">
                                                {{ item.descripcion || '—' }}
                                            </td>
                                            <td v-if="catalogoActual.clave === 'tipo_contrato'" class="whitespace-nowrap px-4 py-3">
                                                <span
                                                    v-if="item.requiere_documento"
                                                    class="rounded-full bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-800"
                                                >
                                                    Requiere {{ item.cantidad_documentos || 1 }} archivo(s)
                                                </span>
                                                <span
                                                    v-else
                                                    class="rounded-full bg-gray-100 px-2.5 py-0.5 text-[11px] font-semibold text-gray-600"
                                                >
                                                    No requiere archivo
                                                </span>
                                            </td>
                                            <td v-if="catalogoActual.clave === 'tasas_interes'" class="px-4 py-3 text-[11px] text-gray-700">
                                                <div class="font-semibold text-gray-900">
                                                    Mensual: {{ Number(item.tasa_mensual || 0).toFixed(2) }}%
                                                    <span v-if="item.tasa_mensual_desde_mes_13" class="text-indigo-700">
                                                        (Mes 13+: {{ Number(item.tasa_mensual_desde_mes_13).toFixed(2) }}%)
                                                    </span>
                                                </div>
                                                <div class="text-gray-500">
                                                    Mora: {{ Number(item.tasa_mora || 0).toFixed(2) }}% · Plazo: {{ item.plazo_minimo_meses }}–{{ item.plazo_maximo_meses }} meses
                                                </div>
                                            </td>
                                            <td v-if="esCatalogoProveedorAlistamiento(catalogoActual.clave)" class="px-4 py-3 text-[11px] text-gray-700">
                                                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                    <span v-if="item.ruc_ci" class="font-mono text-gray-600">RUC/CI: {{ item.ruc_ci }}</span>
                                                    <span v-if="item.telefono">📞 {{ item.telefono }}</span>
                                                    <span
                                                        v-if="esCatalogoRubroUnificado(catalogoActual.clave)"
                                                        class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900"
                                                    >
                                                        {{ item.modalidad_cobro === 'por_pieza' ? 'Por pieza' : 'Por orden' }}
                                                    </span>
                                                    <span
                                                        v-if="esCatalogoRubroUnificado(catalogoActual.clave) && item.tarifa_base !== null && item.tarifa_base !== undefined"
                                                        class="rounded bg-emerald-50 px-1.5 py-0.5 font-bold text-emerald-800"
                                                    >
                                                        Base: ${{ Number(item.tarifa_base).toFixed(2) }}
                                                    </span>
                                                    <span
                                                        v-if="catalogoActual.clave === 'proveedores_tapiceria' && item.tarifa_esponja_base !== null && item.tarifa_esponja_base !== undefined"
                                                        class="rounded bg-sky-50 px-1.5 py-0.5 font-bold text-sky-800"
                                                    >
                                                        Esponja: ${{ Number(item.tarifa_esponja_base).toFixed(2) }}
                                                    </span>
                                                    <span
                                                        v-if="esCatalogoTarifaReferencial(catalogoActual.clave) && item.tarifa_referencial !== null && item.tarifa_referencial !== undefined"
                                                        class="rounded bg-emerald-50 px-1.5 py-0.5 font-bold text-emerald-800"
                                                    >
                                                        Ref.: ${{ Number(item.tarifa_referencial).toFixed(2) }}
                                                    </span>
                                                    <span
                                                        v-if="catalogoActual.clave === 'proveedores_pintura' && item.tarifa_por_pieza !== null && item.tarifa_por_pieza !== undefined"
                                                        class="rounded bg-indigo-50 px-1.5 py-0.5 font-bold text-indigo-800"
                                                    >
                                                        ${{ Number(item.tarifa_por_pieza).toFixed(2) }} / pieza
                                                    </span>
                                                    <span
                                                        v-if="(item.tarifas || []).length > 0"
                                                        class="rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-800"
                                                    >
                                                        🏷️ {{ item.tarifas.length }} tarifa(s) por tipo
                                                    </span>
                                                </div>
                                                <div v-if="item.direccion" class="mt-0.5 text-[10px] text-gray-500">
                                                    📍 {{ item.direccion }}
                                                </div>
                                            </td>
                                            <td v-if="catalogoActual.soporta_activo" class="whitespace-nowrap px-4 py-3 text-center">
                                                <span
                                                    class="rounded-full px-2.5 py-0.5 text-[11px] font-bold"
                                                    :class="item.activo
                                                        ? 'bg-emerald-100 text-emerald-800'
                                                        : 'bg-gray-200 text-gray-600'"
                                                >
                                                    {{ item.activo ? 'Activo' : 'Inactivo' }}
                                                </span>
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                                <div class="inline-flex items-center gap-1.5">
                                                    <button
                                                        type="button"
                                                        class="rounded bg-gray-900 px-2.5 py-1 text-[11px] font-semibold text-yellow-400 transition hover:bg-gray-800"
                                                        @click="abrirEditar(item)"
                                                    >
                                                        Editar
                                                    </button>
                                                    <button
                                                        v-if="catalogoActual.soporta_activo"
                                                        type="button"
                                                        class="rounded px-2.5 py-1 text-[11px] font-semibold transition"
                                                        :class="item.activo
                                                            ? 'border border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100'
                                                            : 'border border-emerald-300 bg-emerald-50 text-emerald-800 hover:bg-emerald-100'"
                                                        @click="alternarActivo(item)"
                                                    >
                                                        {{ item.activo ? 'Desactivar' : 'Activar' }}
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                        <tr v-if="!itemsFiltrados.length">
                                            <td colspan="7" class="px-4 py-8 text-center text-xs text-gray-500">
                                                No hay registros que coincidan en este catálogo.
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>

        <!-- Modal Crear / Editar Registro de Catálogo -->
        <div
            v-if="modalAbierto && catalogoActual"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModal"
        >
            <div
                class="flex max-h-[92vh] w-full flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl"
                :class="esCatalogoProveedorAlistamiento(catalogoActual.clave) ? 'max-w-2xl' : 'max-w-lg'"
            >
                <div class="flex shrink-0 items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-3.5 text-white">
                    <div>
                        <h3 class="text-sm font-extrabold text-yellow-400">
                            {{ itemEditando ? 'Editar registro' : 'Nuevo registro' }} · {{ catalogoActual.titulo }}
                        </h3>
                    </div>
                    <button
                        type="button"
                        class="flex h-7 w-7 items-center justify-center rounded bg-gray-800 text-lg font-bold text-gray-300 hover:bg-gray-700 hover:text-white"
                        @click="cerrarModal"
                    >
                        &times;
                    </button>
                </div>

                <form class="flex-1 space-y-4 overflow-y-auto p-5" @submit.prevent="guardarRegistro">
                    <div v-if="Object.keys(form.errors).length" class="rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-800" role="alert">
                        <p v-for="(err, campo) in form.errors" :key="campo">{{ err }}</p>
                    </div>

                    <div>
                        <label for="cat-nombre" class="block text-xs font-semibold text-gray-700">Nombre *</label>
                        <input
                            id="cat-nombre"
                            v-model="form.nombre"
                            type="text"
                            maxlength="120"
                            required
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                        />
                    </div>

                    <div v-if="tieneCampo('descripcion')">
                        <label for="cat-descripcion" class="block text-xs font-semibold text-gray-700">Descripción (opcional)</label>
                        <input
                            id="cat-descripcion"
                            v-model="form.descripcion"
                            type="text"
                            maxlength="255"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500"
                        />
                    </div>

                    <!-- Campos específicos de tipo_contrato -->
                    <div v-if="catalogoActual.clave === 'tipo_contrato'" class="grid grid-cols-1 gap-3 rounded-md border border-gray-200 bg-gray-50 p-3 sm:grid-cols-2">
                        <label class="flex items-center gap-2 text-xs font-semibold text-gray-800">
                            <input
                                v-model="form.requiere_documento"
                                type="checkbox"
                                class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            />
                            Requiere subir documento
                        </label>
                        <div v-if="form.requiere_documento">
                            <label class="block text-[11px] font-semibold text-gray-700">Cantidad de documentos</label>
                            <input
                                v-model.number="form.cantidad_documentos"
                                type="number"
                                min="1"
                                max="5"
                                class="mt-0.5 block w-full rounded-md border-gray-300 text-xs shadow-xs"
                            />
                        </div>
                    </div>

                    <!-- Campos específicos de tasas_interes -->
                    <div v-if="catalogoActual.clave === 'tasas_interes'" class="grid grid-cols-2 gap-3 rounded-md border border-gray-200 bg-gray-50 p-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-gray-700">Tasa mensual (%) *</label>
                            <input v-model.number="form.tasa_mensual" type="number" step="0.01" min="0" max="100" required class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-gray-700">Tasa desde mes 13 (%)</label>
                            <input v-model="form.tasa_mensual_desde_mes_13" type="number" step="0.01" min="0" max="100" class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-gray-700">Tasa mora (%) *</label>
                            <input v-model.number="form.tasa_mora" type="number" step="0.01" min="0" max="100" required class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-700">Plazo mín.</label>
                                <input v-model.number="form.plazo_minimo_meses" type="number" min="1" max="120" required class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-700">Plazo máx.</label>
                                <input v-model.number="form.plazo_maximo_meses" type="number" min="1" max="120" required class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>
                        </div>
                    </div>

                    <!-- Campos específicos de proveedores de Alistamiento (Tapicería, Volantes, Placas, Plásticos, Lavandería, Pintura, Pulido, Limpieza Interiores) -->
                    <div
                        v-if="esCatalogoProveedorAlistamiento(catalogoActual.clave)"
                        class="space-y-4"
                    >
                        <div class="grid grid-cols-1 gap-3 rounded-md border border-gray-200 bg-gray-50 p-3 sm:grid-cols-2">
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-700">RUC / Cédula</label>
                                <input v-model="form.ruc_ci" type="text" maxlength="30" placeholder="1790000000001" class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-700">Teléfono</label>
                                <input v-model="form.telefono" type="text" maxlength="40" placeholder="0999999999" class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-semibold text-gray-700">Dirección</label>
                                <input v-model="form.direccion" type="text" maxlength="255" placeholder="Sector / Calle principal" class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>

                            <!-- Esquema de costos para los 4 nuevos rubros de Etapa 1 -->
                            <template v-if="esCatalogoRubroUnificado(catalogoActual.clave)">
                                <div>
                                    <label class="block text-[11px] font-semibold text-gray-700">Modalidad principal de cobro *</label>
                                    <select
                                        v-model="form.modalidad_cobro"
                                        required
                                        class="mt-0.5 block w-full rounded-md border-gray-300 text-xs"
                                    >
                                        <option value="por_orden">Cobro por Orden (Valor fijo por vehículo)</option>
                                        <option value="por_pieza">Cobro por Pieza (Cantidad × Tarifa unitaria)</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-semibold text-gray-700">
                                        {{ catalogoActual.clave === 'proveedores_tapiceria' ? 'Tarifa Base Tapicería ($ — respaldo)' : 'Tarifa Base General ($ — respaldo)' }}
                                    </label>
                                    <input
                                        v-model="form.tarifa_base"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="Ej. 45.00"
                                        class="mt-0.5 block w-full rounded-md border-gray-300 text-xs"
                                    />
                                </div>
                                <div v-if="catalogoActual.clave === 'proveedores_tapiceria'" class="sm:col-span-2">
                                    <label class="block text-[11px] font-semibold text-gray-700">
                                        Tarifa Base Pieza de Esponja ($ — opcional; si se omite usa tarifa de tapicería)
                                    </label>
                                    <input
                                        v-model="form.tarifa_esponja_base"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        placeholder="Ej. 20.00"
                                        class="mt-0.5 block w-full rounded-md border-gray-300 text-xs"
                                    />
                                </div>
                            </template>

                            <div v-else-if="esCatalogoTarifaReferencial(catalogoActual.clave)" class="sm:col-span-2">
                                <label class="block text-[11px] font-semibold text-gray-700">Tarifa referencial del servicio ($)</label>
                                <input v-model="form.tarifa_referencial" type="number" step="0.01" min="0" placeholder="Ej. 35.00" class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>
                            <div v-else class="sm:col-span-2">
                                <label class="block text-[11px] font-semibold text-gray-700">Tarifa por pieza ($ — opcional para cotización automática)</label>
                                <input v-model="form.tarifa_por_pieza" type="number" step="0.01" min="0" placeholder="Ej. 80.00" class="mt-0.5 block w-full rounded-md border-gray-300 text-xs" />
                            </div>
                        </div>

                        <!-- Tabla Dinámica de Tarifas por Tipo / Clase de Vehículo -->
                        <div class="rounded-lg border border-indigo-200 bg-indigo-50/40 p-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h4 class="text-xs font-extrabold text-indigo-950">
                                        🏷️ Tarifario Diferenciado por Tipo / Clase de Vehículo
                                    </h4>
                                    <p class="text-[10px] text-indigo-800/80">
                                        Configura precios específicos por clase (Automóvil, SUV, Camioneta, etc.) para cálculo automático en Alistamiento.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    class="rounded-md bg-indigo-700 px-2.5 py-1 text-[11px] font-bold text-white shadow-2xs hover:bg-indigo-800"
                                    @click="agregarFilaTarifa"
                                >
                                    + Agregar tarifa por tipo de auto
                                </button>
                            </div>

                            <div v-if="!form.tarifas.length" class="mt-2.5 rounded border border-dashed border-indigo-200 bg-white/70 px-3 py-2.5 text-center text-[11px] text-gray-500">
                                Sin tarifas diferenciadas aún. Se usará la Tarifa Base General si aplica.
                            </div>

                            <div v-else class="mt-2.5 space-y-2">
                                <div
                                    v-for="(fila, idx) in form.tarifas"
                                    :key="idx"
                                    class="grid grid-cols-1 gap-2 rounded-lg border border-indigo-200 bg-white p-2.5 sm:grid-cols-12"
                                >
                                    <div class="sm:col-span-3">
                                        <label class="block text-[10px] font-bold text-gray-600">Tipo / Clase Auto</label>
                                        <select
                                            v-model="fila.id_clase"
                                            class="mt-0.5 w-full rounded border-gray-300 text-[11px]"
                                        >
                                            <option value="">General (Cualquiera)</option>
                                            <option
                                                v-for="cl in clasesVehiculo"
                                                :key="cl.id_clase"
                                                :value="cl.id_clase"
                                            >
                                                {{ cl.nombre }}
                                            </option>
                                        </select>
                                    </div>
                                    <div class="sm:col-span-3">
                                        <label class="block text-[10px] font-bold text-gray-600">Modalidad</label>
                                        <select
                                            v-model="fila.modalidad_cobro"
                                            required
                                            class="mt-0.5 w-full rounded border-gray-300 text-[11px]"
                                        >
                                            <option value="por_orden">Por orden</option>
                                            <option value="por_pieza">Por pieza</option>
                                        </select>
                                    </div>
                                    <div :class="catalogoActual.clave === 'proveedores_tapiceria' ? 'sm:col-span-2' : 'sm:col-span-3'">
                                        <label class="block text-[10px] font-bold text-gray-600">Concepto (opcional)</label>
                                        <input
                                            v-model="fila.descripcion_item"
                                            type="text"
                                            maxlength="180"
                                            placeholder="Ej. Tapizado asiento"
                                            class="mt-0.5 w-full rounded border-gray-300 text-[11px]"
                                        />
                                    </div>
                                    <div :class="catalogoActual.clave === 'proveedores_tapiceria' ? 'sm:col-span-2' : 'sm:col-span-2'">
                                        <label class="block text-[10px] font-bold text-gray-600">
                                            {{ catalogoActual.clave === 'proveedores_tapiceria' ? 'Tapicería ($) *' : 'Costo ($) *' }}
                                        </label>
                                        <input
                                            v-model.number="fila.precio_unitario"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            required
                                            placeholder="0.00"
                                            class="mt-0.5 w-full rounded border-gray-300 text-[11px] font-bold"
                                        />
                                    </div>
                                    <div v-if="catalogoActual.clave === 'proveedores_tapiceria'" class="sm:col-span-2">
                                        <label class="block text-[10px] font-bold text-sky-700">Esponja ($)</label>
                                        <input
                                            v-model="fila.precio_esponja"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            placeholder="Opcional"
                                            class="mt-0.5 w-full rounded border-sky-300 text-[11px] font-bold"
                                        />
                                    </div>
                                    <div class="flex items-end justify-end sm:col-span-1">
                                        <button
                                            type="button"
                                            title="Quitar fila"
                                            class="rounded border border-red-200 bg-red-50 px-2 py-1 text-xs font-bold text-red-700 hover:bg-red-100"
                                            @click="eliminarFilaTarifa(idx)"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <label v-if="catalogoActual.soporta_activo" class="flex items-center gap-2 text-xs font-semibold text-gray-800">
                        <input
                            v-model="form.activo"
                            type="checkbox"
                            class="rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"
                        />
                        Registro activo (visible en los formularios del ERP)
                    </label>

                    <div class="flex items-center justify-end gap-2 border-t border-gray-200 pt-3">
                        <button
                            type="button"
                            :disabled="form.processing"
                            class="rounded-md border border-gray-300 bg-white px-4 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-100"
                            @click="cerrarModal"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="rounded-md bg-yellow-500 px-4 py-1.5 text-xs font-bold text-black shadow-xs transition hover:bg-yellow-600 disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : itemEditando ? 'Guardar cambios' : 'Crear registro' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
