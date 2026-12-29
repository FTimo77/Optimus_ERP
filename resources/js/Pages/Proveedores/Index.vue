<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    proveedores: {
        type: Array,
        default: () => [],
    },
    tipos: {
        type: Object,
        default: () => ({}),
    },
    notarias: {
        type: Array,
        default: () => [],
    },
    retencionesIr: {
        type: Array,
        default: () => [],
    },
    retencionesIva: {
        type: Array,
        default: () => [],
    },
    success: {
        type: String,
        default: null,
    },
});

const busqueda = ref('');
const filtroTipo = ref('');
const modalAbierto = ref(false);
const proveedorEditando = ref(null);
const errorEliminacion = ref('');
const nuevoLugarRetiro = ref('');

const form = useForm({
    tipo: 'Vehiculo',
    es_tipo_banco: false,
    notaria_id: '',
    retencion_ir_id: '',
    retencion_iva_id: '',
    ruc_cedula: '',
    nombre: '',
    representante_legal: '',
    telefono: '',
    email: '',
    direccion: '',
    ciudad: '',
    lugares_retiro: [],
    documento_cedula_ruc: null,
    documento_nombramiento_contrato: null,
    documento_certificado_bancario: null,
});

const agregarLugarRetiro = () => {
    const valor = nuevoLugarRetiro.value.trim();
    if (!valor) return;
    if (!form.lugares_retiro.includes(valor)) {
        form.lugares_retiro.push(valor);
    }
    nuevoLugarRetiro.value = '';
};

const quitarLugarRetiro = (index) => {
    form.lugares_retiro.splice(index, 1);
};

const notariasDisponibles = computed(() => props.notarias || []);

const inputCedulaRuc = ref(null);
const inputNombramiento = ref(null);
const inputCertificado = ref(null);

const proveedoresFiltrados = computed(() => {
    const termino = busqueda.value.trim().toLowerCase();

    return (props.proveedores || []).filter((p) => {
        if (filtroTipo.value && p.tipo !== filtroTipo.value) {
            return false;
        }

        if (!termino) {
            return true;
        }

        return (
            String(p.nombre || '').toLowerCase().includes(termino)
            || String(p.ruc_cedula || '').toLowerCase().includes(termino)
            || String(p.representante_legal || '').toLowerCase().includes(termino)
            || String(p.ciudad || '').toLowerCase().includes(termino)
        );
    });
});

const limpiarInputsArchivo = () => {
    if (inputCedulaRuc.value) inputCedulaRuc.value.value = '';
    if (inputNombramiento.value) inputNombramiento.value.value = '';
    if (inputCertificado.value) inputCertificado.value.value = '';
};

const abrirCrear = () => {
    proveedorEditando.value = null;
    errorEliminacion.value = '';
    form.reset();
    form.clearErrors();
    form.tipo = 'Vehiculo';
    form.es_tipo_banco = false;
    form.notaria_id = '';
    form.retencion_ir_id = '';
    form.retencion_iva_id = '';
    form.lugares_retiro = [];
    nuevoLugarRetiro.value = '';
    limpiarInputsArchivo();
    modalAbierto.value = true;
};

const abrirEditar = (proveedor) => {
    proveedorEditando.value = proveedor;
    errorEliminacion.value = '';
    form.clearErrors();
    form.tipo = proveedor.tipo || 'Vehiculo';
    form.es_tipo_banco = Boolean(proveedor.es_tipo_banco);
    form.notaria_id = proveedor.notaria_id ? Number(proveedor.notaria_id) : '';
    form.retencion_ir_id = proveedor.retencion_ir_id ? Number(proveedor.retencion_ir_id) : '';
    form.retencion_iva_id = proveedor.retencion_iva_id ? Number(proveedor.retencion_iva_id) : '';
    form.ruc_cedula = proveedor.ruc_cedula || '';
    form.nombre = proveedor.nombre || '';
    form.representante_legal = proveedor.representante_legal || '';
    form.telefono = proveedor.telefono || '';
    form.email = proveedor.email || '';
    form.direccion = proveedor.direccion || '';
    form.ciudad = proveedor.ciudad || '';
    form.lugares_retiro = Array.isArray(proveedor.lugares_retiro) ? [...proveedor.lugares_retiro] : [];
    nuevoLugarRetiro.value = '';
    form.documento_cedula_ruc = null;
    form.documento_nombramiento_contrato = null;
    form.documento_certificado_bancario = null;
    limpiarInputsArchivo();
    modalAbierto.value = true;
};

const cerrarModal = () => {
    if (form.processing) return;
    modalAbierto.value = false;
    proveedorEditando.value = null;
    form.clearErrors();
};

const guardarProveedor = () => {
    if (nuevoLugarRetiro.value.trim()) {
        agregarLugarRetiro();
    }

    if (proveedorEditando.value) {
        form.transform((data) => ({
            ...data,
            lugares_retiro: data.lugares_retiro.length ? data.lugares_retiro : [''],
            _method: 'PUT',
        })).post(route('proveedores.update', proveedorEditando.value.id_proveedor), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                cerrarModal();
            },
        });

        return;
    }

    form.transform((data) => ({
        ...data,
        lugares_retiro: data.lugares_retiro.length ? data.lugares_retiro : [''],
    })).post(route('proveedores.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            cerrarModal();
        },
    });
};

const eliminarProveedor = (proveedor) => {
    errorEliminacion.value = '';
    if (!window.confirm(`¿Eliminar al proveedor "${proveedor.nombre}" (${proveedor.ruc_cedula})? Esta acción también eliminará sus documentos privados.`)) {
        return;
    }

    router.delete(route('proveedores.destroy', proveedor.id_proveedor), {
        preserveScroll: true,
        onError: (errors) => {
            errorEliminacion.value = errors.proveedor || Object.values(errors)[0] || 'No se pudo eliminar el proveedor.';
        },
    });
};

const documentosCargadosCount = (proveedor) => {
    if (!proveedor?.documentos) return 0;
    return Object.values(proveedor.documentos).filter((d) => d.disponible).length;
};
</script>

<template>
    <Head title="Gestión de Proveedores" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                <div>
                    <h2 class="text-lg font-semibold leading-tight text-gray-800">
                        Gestión de Proveedores
                    </h2>
                    <p class="mt-0.5 text-[11px] text-gray-500">
                        Administra empresas, concesionarios y proveedores comerciales junto con su documentación legal privada.
                    </p>
                </div>
                <button
                    type="button"
                    class="w-fit rounded-md bg-yellow-500 px-3.5 py-2 text-xs font-bold text-black shadow-xs transition hover:bg-yellow-600"
                    @click="abrirCrear"
                >
                    + Nuevo Proveedor
                </button>
            </div>
        </template>

        <div class="py-4">
            <div class="mx-auto max-w-7xl space-y-3 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-md border border-green-200 bg-green-50 px-3.5 py-2 text-xs font-semibold text-green-800"
                >
                    ✅ {{ success }}
                </div>

                <div
                    v-if="errorEliminacion"
                    role="alert"
                    class="rounded-md border border-red-200 bg-red-50 px-3.5 py-2 text-xs font-semibold text-red-800"
                >
                    ⚠️ {{ errorEliminacion }}
                </div>

                <!-- Barra de búsqueda y filtro -->
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-3 shadow-xs">
                    <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-12">
                        <div class="sm:col-span-6">
                            <label for="busqueda-proveedores" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                Buscar por nombre, RUC/cédula, representante o ciudad
                            </label>
                            <input
                                id="busqueda-proveedores"
                                v-model="busqueda"
                                type="search"
                                placeholder="Ej. Automotores del Pacífico o 1790012345001..."
                                class="mt-1 block w-full rounded-md border-gray-300 px-3 py-1.5 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div class="sm:col-span-4">
                            <label for="filtro-tipo-proveedor" class="block text-[10px] font-semibold uppercase tracking-wide text-gray-600">
                                Tipo de proveedor
                            </label>
                            <select
                                id="filtro-tipo-proveedor"
                                v-model="filtroTipo"
                                class="mt-1 block w-full rounded-md border-gray-300 px-3 py-1.5 text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos los tipos</option>
                                <option v-for="(etiqueta, clave) in tipos" :key="clave" :value="clave">
                                    {{ etiqueta }}
                                </option>
                            </select>
                        </div>
                        <div class="flex items-center justify-between gap-2 sm:col-span-2 sm:justify-end">
                            <span class="text-xs text-gray-600">
                                <strong class="text-gray-900">{{ proveedoresFiltrados.length }}</strong>/{{ proveedores.length }}
                            </span>
                            <button
                                v-if="busqueda || filtroTipo"
                                type="button"
                                class="rounded border border-gray-300 bg-gray-50 px-2.5 py-1.5 text-[11px] font-semibold text-gray-700 hover:bg-gray-100"
                                @click="busqueda = ''; filtroTipo = ''"
                            >
                                Limpiar
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Tabla de proveedores -->
                <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs">
                    <div class="overflow-x-auto">
                        <table class="w-full table-auto divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-900 text-white">
                                <tr>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">RUC / Cédula</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Nombre / Razón Social</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Tipo</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Contacto</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Ubicación</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">Documentos (Privados)</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-center text-[10px] font-bold uppercase tracking-wider">Vehículos</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right text-[10px] font-bold uppercase tracking-wider">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr
                                    v-for="p in proveedoresFiltrados"
                                    :key="p.id_proveedor"
                                    class="transition hover:bg-yellow-50/60"
                                >
                                    <td class="whitespace-nowrap px-3 py-2.5 font-mono font-bold text-gray-900">
                                        {{ p.ruc_cedula }}
                                    </td>
                                    <td class="px-3 py-2.5">
                                        <div class="font-bold text-gray-900">{{ p.nombre }}</div>
                                        <div v-if="p.representante_legal" class="text-[11px] text-gray-500">
                                            Rep. legal: {{ p.representante_legal }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5">
                                        <div class="flex flex-wrap items-center gap-1">
                                            <span class="rounded-full bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-800">
                                                {{ p.tipo_etiqueta }}
                                            </span>
                                            <span
                                                v-if="p.es_tipo_banco"
                                                class="rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 text-[10px] font-extrabold text-sky-900"
                                            >
                                                🏦 Tipo Banco
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-3 py-2.5 text-[11px] text-gray-700">
                                        <div class="font-semibold text-gray-900">{{ p.telefono || 'Sin teléfono' }}</div>
                                        <div v-if="p.email" class="text-gray-500">{{ p.email }}</div>
                                    </td>
                                    <td class="max-w-[200px] px-3 py-2.5 text-[11px] text-gray-700">
                                        <div class="truncate" :title="p.direccion">{{ p.direccion || 'Sin dirección' }}</div>
                                        <div v-if="p.ciudad" class="text-gray-500">{{ p.ciudad }}</div>
                                    </td>
                                    <td class="px-3 py-2.5">
                                        <div class="flex flex-wrap items-center gap-1">
                                            <template v-for="doc in Object.values(p.documentos || {})" :key="doc.clave">
                                                <a
                                                    v-if="doc.disponible"
                                                    :href="doc.ver_url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    :title="`Ver ${doc.etiqueta}`"
                                                    class="inline-flex items-center gap-1 rounded border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-800 hover:bg-emerald-100"
                                                >
                                                    📄 {{ doc.etiqueta.split(' ')[0] }}
                                                </a>
                                            </template>
                                            <span
                                                v-if="documentosCargadosCount(p) === 0"
                                                class="text-[11px] italic text-gray-400"
                                            >
                                                Sin adjuntos
                                            </span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-center font-mono font-bold text-gray-800">
                                        {{ p.vehiculos_count }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                        <div class="inline-flex items-center gap-1.5">
                                            <button
                                                type="button"
                                                class="rounded bg-gray-900 px-2.5 py-1 text-[11px] font-semibold text-yellow-400 transition hover:bg-gray-800"
                                                @click="abrirEditar(p)"
                                            >
                                                Editar
                                            </button>
                                            <button
                                                type="button"
                                                :disabled="p.vehiculos_count > 0"
                                                :title="p.vehiculos_count > 0 ? 'Tiene vehículos asociados' : 'Eliminar proveedor'"
                                                class="rounded bg-red-600 px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-40"
                                                @click="eliminarProveedor(p)"
                                            >
                                                Eliminar
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!proveedoresFiltrados.length">
                                    <td colspan="8" class="px-4 py-8 text-center text-xs text-gray-500">
                                        {{ proveedores.length === 0
                                            ? 'Aún no hay proveedores registrados. Haz clic en "+ Nuevo Proveedor" para crear el primero.'
                                            : 'Ningún proveedor coincide con los filtros actuales.' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Crear / Editar Proveedor -->
        <div
            v-if="modalAbierto"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModal"
        >
            <div class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <h3 class="text-base font-extrabold text-yellow-400">
                            {{ proveedorEditando ? 'Editar Proveedor' : 'Nuevo Proveedor' }}
                        </h3>
                        <p class="mt-0.5 text-[11px] text-gray-300">
                            La documentación legal se almacena exclusivamente en el disco privado del servidor.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="flex h-8 w-8 items-center justify-center rounded-lg bg-gray-800 text-lg font-bold text-gray-300 hover:bg-gray-700 hover:text-white"
                        @click="cerrarModal"
                    >
                        &times;
                    </button>
                </div>

                <form class="flex-1 space-y-5 overflow-y-auto p-5" @submit.prevent="guardarProveedor">
                    <div v-if="Object.keys(form.errors).length" class="rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-800" role="alert">
                        <p class="font-bold">Revisa los siguientes campos:</p>
                        <ul class="mt-1 list-inside list-disc">
                            <li v-for="(err, campo) in form.errors" :key="campo">{{ err }}</li>
                        </ul>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="prov-tipo" class="block text-xs font-semibold text-gray-700">Tipo de proveedor *</label>
                            <select
                                id="prov-tipo"
                                v-model="form.tipo"
                                required
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option v-for="(etiqueta, clave) in tipos" :key="clave" :value="clave">
                                    {{ etiqueta }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <label for="prov-ruc" class="block text-xs font-semibold text-gray-700">RUC / Cédula *</label>
                            <input
                                id="prov-ruc"
                                v-model="form.ruc_cedula"
                                type="text"
                                maxlength="20"
                                required
                                placeholder="Ej. 1790012345001"
                                class="mt-1 block w-full rounded-md border-gray-300 font-mono text-sm uppercase shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <label
                                for="prov-es-tipo-banco"
                                class="flex cursor-pointer items-start gap-2.5 rounded-lg border px-3.5 py-2.5 transition"
                                :class="
                                    form.es_tipo_banco
                                        ? 'border-sky-300 bg-sky-50/80'
                                        : 'border-gray-200 bg-gray-50/60 hover:bg-gray-50'
                                "
                            >
                                <input
                                    id="prov-es-tipo-banco"
                                    v-model="form.es_tipo_banco"
                                    type="checkbox"
                                    class="mt-0.5 h-4 w-4 rounded border-gray-300 text-sky-600 focus:ring-sky-500"
                                />
                                <span class="text-xs leading-snug">
                                    <span class="block font-bold text-gray-900">
                                        ¿Es proveedor Tipo Banco?
                                    </span>
                                    <span class="mt-0.5 block text-[11px] text-gray-600">
                                        Si se marca, en Validación de Documentos la subida y comparación de matrícula será opcional.
                                    </span>
                                </span>
                            </label>
                        </div>

                        <div class="sm:col-span-2">
                            <label for="prov-nombre" class="block text-xs font-semibold text-gray-700">Nombre / Razón Social *</label>
                            <input
                                id="prov-nombre"
                                v-model="form.nombre"
                                type="text"
                                maxlength="150"
                                required
                                placeholder="Ej. Automotores del Pacífico S.A."
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div>
                            <label for="prov-rep" class="block text-xs font-semibold text-gray-700">Representante Legal (opcional)</label>
                            <input
                                id="prov-rep"
                                v-model="form.representante_legal"
                                type="text"
                                maxlength="150"
                                placeholder="Nombre del representante"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div>
                            <label for="prov-tel" class="block text-xs font-semibold text-gray-700">Teléfono (opcional)</label>
                            <input
                                id="prov-tel"
                                v-model="form.telefono"
                                type="text"
                                maxlength="30"
                                placeholder="Ej. 0991234567"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div>
                            <label for="prov-email" class="block text-xs font-semibold text-gray-700">Correo electrónico (opcional)</label>
                            <input
                                id="prov-email"
                                v-model="form.email"
                                type="email"
                                maxlength="120"
                                placeholder="contacto@empresa.com"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div>
                            <label for="prov-ciudad" class="block text-xs font-semibold text-gray-700">Ciudad (opcional)</label>
                            <input
                                id="prov-ciudad"
                                v-model="form.ciudad"
                                type="text"
                                maxlength="100"
                                placeholder="Ej. Quito / Guayaquil"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <label for="prov-direccion" class="block text-xs font-semibold text-gray-700">Dirección *</label>
                            <input
                                id="prov-direccion"
                                v-model="form.direccion"
                                type="text"
                                maxlength="255"
                                required
                                placeholder="Dirección comercial o matriz"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div v-if="form.tipo !== 'Notaria'" class="sm:col-span-2">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <label for="prov-notaria" class="block text-xs font-semibold text-gray-700">
                                    Notaría asignada (opcional)
                                </label>
                                <a
                                    :href="route('admin.catalogos.index', { catalogo: 'notarias' })"
                                    class="inline-flex items-center gap-1 rounded-md bg-gray-900 px-2.5 py-1 text-[11px] font-bold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                                >
                                    + Crear notaría
                                </a>
                            </div>
                            <select
                                id="prov-notaria"
                                v-model="form.notaria_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Sin notaría asignada</option>
                                <option v-for="n in notariasDisponibles" :key="n.id" :value="n.id">
                                    {{ n.nombre }}{{ n.numero_notaria ? ` (${n.numero_notaria})` : '' }}{{ n.ciudad ? ` — ${n.ciudad}` : '' }}
                                </option>
                            </select>
                            <p v-if="!notariasDisponibles.length" class="mt-1 text-[11px] text-amber-700">
                                Aún no hay notarías activas en el catálogo. Usa el botón <strong>+ Crear notaría</strong> para registrarlas.
                            </p>
                            <p v-else class="mt-1 text-[11px] text-gray-500">
                                Las tarifas se administran en <strong>Catálogos → Notarías</strong>.
                            </p>
                        </div>

                        <!-- Lugares de retiro del proveedor -->
                        <div class="sm:col-span-2 rounded-lg border border-gray-200 bg-gray-50/70 p-3.5">
                            <div class="mb-2">
                                <label for="prov-nuevo-lugar-retiro" class="block text-xs font-bold text-gray-800">
                                    Lugares de retiro (opcional)
                                </label>
                                <p class="text-[11px] text-gray-500">
                                    Agrega las sucursales, bodegas o patios de retiro de este proveedor para seleccionarlos al ingresar vehículos.
                                </p>
                            </div>
                            <div class="flex flex-col gap-2 sm:flex-row">
                                <input
                                    id="prov-nuevo-lugar-retiro"
                                    v-model="nuevoLugarRetiro"
                                    type="text"
                                    maxlength="255"
                                    placeholder="Ej. Patio Guayaquil Norte / Bodega Matriz Quito"
                                    class="block w-full rounded-md border-gray-300 bg-white text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                                    @keydown.enter.prevent="agregarLugarRetiro"
                                />
                                <button
                                    type="button"
                                    class="shrink-0 rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                                    @click="agregarLugarRetiro"
                                >
                                    + Añadir lugar
                                </button>
                            </div>
                            <div v-if="form.lugares_retiro.length" class="mt-2.5 flex flex-wrap gap-1.5">
                                <span
                                    v-for="(lugar, idx) in form.lugares_retiro"
                                    :key="`${lugar}-${idx}`"
                                    class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-800 shadow-2xs"
                                >
                                    <span>{{ lugar }}</span>
                                    <button
                                        type="button"
                                        class="ml-0.5 rounded text-gray-400 transition hover:text-red-600"
                                        :aria-label="`Quitar ${lugar}`"
                                        @click="quitarLugarRetiro(idx)"
                                    >
                                        ✕
                                    </button>
                                </span>
                            </div>
                            <p v-else class="mt-2 text-[11px] italic text-gray-400">
                                Sin lugares de retiro registrados todavía.
                            </p>
                        </div>
                    </div>

                    <!-- Retenciones predeterminadas (Opcional) -->
                    <div class="space-y-2.5 rounded-lg border border-indigo-200 bg-indigo-50/40 p-4">
                        <div>
                            <h4 class="text-xs font-bold uppercase tracking-wide text-indigo-950">
                                Retenciones predeterminadas (Opcional)
                            </h4>
                            <p class="text-[11px] text-indigo-800/80">
                                Se aplicarán automáticamente en Contabilidad al subir facturas PDF de este RUC.
                            </p>
                        </div>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label for="prov-ret-ir" class="block text-xs font-semibold text-gray-700">
                                    Retención IR por defecto
                                </label>
                                <select
                                    id="prov-ret-ir"
                                    v-model="form.retencion_ir_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 bg-white text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Sin retención IR por defecto</option>
                                    <option v-for="r in retencionesIr" :key="r.id" :value="r.id">
                                        [{{ r.codigo_sri || 'IR' }}] {{ r.porcentaje }}% — {{ r.nombre }}
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label for="prov-ret-iva" class="block text-xs font-semibold text-gray-700">
                                    Retención IVA por defecto
                                </label>
                                <select
                                    id="prov-ret-iva"
                                    v-model="form.retencion_iva_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 bg-white text-xs shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="">Sin retención IVA por defecto</option>
                                    <option v-for="r in retencionesIva" :key="r.id" :value="r.id">
                                        [{{ r.codigo_sri || 'IVA' }}] {{ r.porcentaje }}% — {{ r.nombre }}
                                    </option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Documentación legal privada -->
                    <div class="space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-4">
                        <div>
                            <h4 class="text-xs font-bold uppercase tracking-wide text-gray-800">
                                Documentación de Respaldo (Almacenamiento Privado)
                            </h4>
                            <p class="text-[11px] text-gray-500">
                                Formatos permitidos: JPG, PNG, WebP o PDF (máx. 10 MB por archivo).
                            </p>
                        </div>

                        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                            <!-- Cédula / RUC -->
                            <div class="rounded-md border border-gray-200 bg-white p-3">
                                <p class="text-xs font-bold text-gray-800">Cédula / RUC</p>
                                <div
                                    v-if="proveedorEditando?.documentos?.cedula_ruc?.disponible"
                                    class="mt-1.5 flex items-center gap-1.5"
                                >
                                    <a
                                        :href="proveedorEditando.documentos.cedula_ruc.ver_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="rounded bg-gray-900 px-2 py-0.5 text-[10px] font-semibold text-yellow-400"
                                    >
                                        Ver
                                    </a>
                                    <a
                                        :href="proveedorEditando.documentos.cedula_ruc.descargar_url"
                                        class="rounded bg-indigo-700 px-2 py-0.5 text-[10px] font-semibold text-white"
                                    >
                                        Descargar
                                    </a>
                                </div>
                                <input
                                    ref="inputCedulaRuc"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp,.pdf"
                                    class="mt-2 block w-full text-[11px] text-gray-600 file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2 file:py-1 file:text-[10px] file:font-semibold file:text-white"
                                    @change="form.documento_cedula_ruc = $event.target.files?.[0] || null"
                                />
                            </div>

                            <!-- Nombramiento / Contrato -->
                            <div class="rounded-md border border-gray-200 bg-white p-3">
                                <p class="text-xs font-bold text-gray-800">Nombramiento / Contrato</p>
                                <div
                                    v-if="proveedorEditando?.documentos?.nombramiento_contrato?.disponible"
                                    class="mt-1.5 flex items-center gap-1.5"
                                >
                                    <a
                                        :href="proveedorEditando.documentos.nombramiento_contrato.ver_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="rounded bg-gray-900 px-2 py-0.5 text-[10px] font-semibold text-yellow-400"
                                    >
                                        Ver
                                    </a>
                                    <a
                                        :href="proveedorEditando.documentos.nombramiento_contrato.descargar_url"
                                        class="rounded bg-indigo-700 px-2 py-0.5 text-[10px] font-semibold text-white"
                                    >
                                        Descargar
                                    </a>
                                </div>
                                <input
                                    ref="inputNombramiento"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp,.pdf"
                                    class="mt-2 block w-full text-[11px] text-gray-600 file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2 file:py-1 file:text-[10px] file:font-semibold file:text-white"
                                    @change="form.documento_nombramiento_contrato = $event.target.files?.[0] || null"
                                />
                            </div>

                            <!-- Certificado Bancario -->
                            <div class="rounded-md border border-gray-200 bg-white p-3">
                                <p class="text-xs font-bold text-gray-800">Certificado Bancario</p>
                                <div
                                    v-if="proveedorEditando?.documentos?.certificado_bancario?.disponible"
                                    class="mt-1.5 flex items-center gap-1.5"
                                >
                                    <a
                                        :href="proveedorEditando.documentos.certificado_bancario.ver_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="rounded bg-gray-900 px-2 py-0.5 text-[10px] font-semibold text-yellow-400"
                                    >
                                        Ver
                                    </a>
                                    <a
                                        :href="proveedorEditando.documentos.certificado_bancario.descargar_url"
                                        class="rounded bg-indigo-700 px-2 py-0.5 text-[10px] font-semibold text-white"
                                    >
                                        Descargar
                                    </a>
                                </div>
                                <input
                                    ref="inputCertificado"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp,.pdf"
                                    class="mt-2 block w-full text-[11px] text-gray-600 file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2 file:py-1 file:text-[10px] file:font-semibold file:text-white"
                                    @change="form.documento_certificado_bancario = $event.target.files?.[0] || null"
                                />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-2 border-t border-gray-200 pt-4">
                        <button
                            type="button"
                            :disabled="form.processing"
                            class="rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                            @click="cerrarModal"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="rounded-md bg-yellow-500 px-5 py-2 text-xs font-bold text-black shadow-xs transition hover:bg-yellow-600 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : proveedorEditando ? 'Guardar Cambios' : 'Registrar Proveedor' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
