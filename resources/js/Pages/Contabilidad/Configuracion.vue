<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    ivaConfig: { type: Object, required: true },
    retenciones: { type: Array, default: () => [] },
});

const page = usePage();
const success = computed(() => page.props.flash?.success || '');

const formIva = useForm({
    nombre: props.ivaConfig.nombre || 'IVA General Ecuador (%)',
    valor: props.ivaConfig.valor ?? 15,
});

const guardarIva = () => {
    formIva.patch(route('contabilidad.configuracion.iva.update'), {
        preserveScroll: true,
    });
};

const formNueva = useForm({
    codigo_sri: '',
    tipo: 'IR',
    nombre: '',
    porcentaje: 0,
    activo: true,
});

const crearRetencion = () => {
    formNueva.post(route('contabilidad.configuracion.retenciones.store'), {
        preserveScroll: true,
        onSuccess: () => {
            formNueva.reset();
            formNueva.tipo = 'IR';
            formNueva.activo = true;
        },
    });
};

const editandoId = ref(null);
const formEditar = useForm({
    codigo_sri: '',
    tipo: 'IR',
    nombre: '',
    porcentaje: 0,
    activo: true,
});

const iniciarEdicion = (ret) => {
    editandoId.value = ret.id;
    formEditar.codigo_sri = ret.codigo_sri || '';
    formEditar.tipo = ret.tipo;
    formEditar.nombre = ret.nombre;
    formEditar.porcentaje = Number(ret.porcentaje);
    formEditar.activo = Boolean(ret.activo);
};

const guardarEdicion = (id) => {
    formEditar.patch(route('contabilidad.configuracion.retenciones.update', id), {
        preserveScroll: true,
        onSuccess: () => {
            editandoId.value = null;
        },
    });
};

const toggleActivo = (id) => {
    router.patch(route('contabilidad.configuracion.retenciones.toggle', id), {}, { preserveScroll: true });
};
</script>

<template>
    <div>
        <Head title="Contabilidad — Configuración IVA y Retenciones" />

        <AuthenticatedLayout>
            <template #header>
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h2 class="text-xl font-bold leading-tight text-gray-900">
                            Configuración Fiscal · IVA y Retenciones (SRI)
                        </h2>
                        <p class="mt-0.5 text-xs text-gray-500">
                            Administra el porcentaje de IVA vigente y los porcentajes/códigos SRI de retención en la fuente (IR e IVA).
                        </p>
                    </div>
                    <Link
                        :href="route('contabilidad.index')"
                        class="w-fit rounded-md border border-gray-300 bg-white px-3.5 py-2 text-xs font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                    >
                        ← Volver al Libro Central
                    </Link>
                </div>
            </template>

            <div class="py-6">
                <div class="mx-auto max-w-6xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <div
                        v-if="success"
                        role="status"
                        class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800"
                    >
                        {{ success }}
                    </div>

                    <!-- Tarjeta 1: IVA Vigente -->
                    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <div class="mb-4 flex items-center justify-between border-b border-gray-100 pb-3">
                            <div>
                                <h3 class="text-sm font-extrabold uppercase tracking-wider text-gray-900">
                                    Porcentaje de IVA Vigente
                                </h3>
                                <p class="text-xs text-gray-500">
                                    Todos los nuevos registros contables tomarán este valor por defecto (sin modificar histórico).
                                </p>
                            </div>
                            <span class="rounded-full bg-gray-900 px-3 py-1 font-mono text-sm font-extrabold text-yellow-400">
                                {{ Number(ivaConfig.valor).toFixed(2) }}%
                            </span>
                        </div>

                        <form class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="guardarIva">
                            <div class="flex-1">
                                <label class="block text-xs font-bold text-gray-700">Descripción</label>
                                <input
                                    v-model="formIva.nombre"
                                    type="text"
                                    required
                                    class="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                            <div class="w-full sm:w-40">
                                <label class="block text-xs font-bold text-gray-700">IVA (%)</label>
                                <input
                                    v-model.number="formIva.valor"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="100"
                                    required
                                    class="mt-1 w-full rounded-md border-gray-300 text-right font-mono text-sm font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                            <button
                                type="submit"
                                :disabled="formIva.processing"
                                class="rounded-md bg-gray-900 px-5 py-2.5 text-xs font-bold text-yellow-400 shadow-sm hover:bg-gray-800 disabled:opacity-50"
                            >
                                {{ formIva.processing ? 'Guardando...' : 'Actualizar IVA' }}
                            </button>
                        </form>
                        <p v-if="formIva.errors.valor" class="mt-2 text-xs text-red-600">{{ formIva.errors.valor }}</p>
                    </section>

                    <!-- Tarjeta 2: Catálogo de Retenciones -->
                    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <div class="mb-4 border-b border-gray-100 pb-3">
                            <h3 class="text-sm font-extrabold uppercase tracking-wider text-gray-900">
                                Catálogo de Retenciones (IR / IVA)
                            </h3>
                            <p class="text-xs text-gray-500">
                                Códigos SRI y porcentajes disponibles para cálculo automático de retenciones.
                            </p>
                        </div>

                        <!-- Nueva retención -->
                        <form
                            class="mb-5 grid grid-cols-1 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3.5 sm:grid-cols-12 sm:items-end"
                            @submit.prevent="crearRetencion"
                        >
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-bold text-gray-700">Tipo</label>
                                <select
                                    v-model="formNueva.tipo"
                                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="IR">IR</option>
                                    <option value="IVA">IVA</option>
                                </select>
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-bold text-gray-700">Código SRI</label>
                                <input
                                    v-model="formNueva.codigo_sri"
                                    type="text"
                                    maxlength="20"
                                    placeholder="Ej. 312"
                                    class="mt-1 w-full rounded-md border-gray-300 bg-white font-mono text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                            <div class="sm:col-span-4">
                                <label class="block text-[11px] font-bold text-gray-700">Nombre / Concepto</label>
                                <input
                                    v-model="formNueva.nombre"
                                    type="text"
                                    required
                                    placeholder="Ej. IR 2.75% Servicios"
                                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-bold text-gray-700">Porcentaje (%)</label>
                                <input
                                    v-model.number="formNueva.porcentaje"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="100"
                                    required
                                    class="mt-1 w-full rounded-md border-gray-300 bg-white text-right font-mono text-xs font-bold shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                            </div>
                            <div class="sm:col-span-2">
                                <button
                                    type="submit"
                                    :disabled="formNueva.processing"
                                    class="w-full rounded-md bg-gray-900 px-3 py-2 text-xs font-bold text-yellow-400 hover:bg-gray-800 disabled:opacity-50"
                                >
                                    + Agregar
                                </button>
                            </div>
                        </form>

                        <!-- Tabla editable -->
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-100 text-gray-700">
                                    <tr>
                                        <th class="px-3 py-2.5 text-left font-bold uppercase">Tipo</th>
                                        <th class="px-3 py-2.5 text-left font-bold uppercase">Código SRI</th>
                                        <th class="px-3 py-2.5 text-left font-bold uppercase">Nombre</th>
                                        <th class="px-3 py-2.5 text-right font-bold uppercase">Porcentaje</th>
                                        <th class="px-3 py-2.5 text-center font-bold uppercase">Estado</th>
                                        <th class="px-3 py-2.5 text-right font-bold uppercase">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 bg-white">
                                    <tr v-for="ret in retenciones" :key="ret.id" class="hover:bg-gray-50">
                                        <template v-if="editandoId === ret.id">
                                            <td class="px-3 py-2">
                                                <select v-model="formEditar.tipo" class="rounded border-gray-300 text-xs">
                                                    <option value="IR">IR</option>
                                                    <option value="IVA">IVA</option>
                                                </select>
                                            </td>
                                            <td class="px-3 py-2">
                                                <input v-model="formEditar.codigo_sri" type="text" class="w-24 rounded border-gray-300 font-mono text-xs" />
                                            </td>
                                            <td class="px-3 py-2">
                                                <input v-model="formEditar.nombre" type="text" class="w-full rounded border-gray-300 text-xs" />
                                            </td>
                                            <td class="px-3 py-2 text-right">
                                                <input v-model.number="formEditar.porcentaje" type="number" step="0.01" class="w-20 rounded border-gray-300 text-right font-mono text-xs" />
                                            </td>
                                            <td class="px-3 py-2 text-center">—</td>
                                            <td class="whitespace-nowrap px-3 py-2 text-right">
                                                <button
                                                    type="button"
                                                    class="mr-1.5 rounded bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-700"
                                                    @click="guardarEdicion(ret.id)"
                                                >
                                                    Guardar
                                                </button>
                                                <button
                                                    type="button"
                                                    class="rounded border border-gray-300 px-2.5 py-1 text-[11px] font-semibold text-gray-600 hover:bg-gray-100"
                                                    @click="editandoId = null"
                                                >
                                                    Cancelar
                                                </button>
                                            </td>
                                        </template>
                                        <template v-else>
                                            <td class="whitespace-nowrap px-3 py-2.5">
                                                <span
                                                    class="rounded px-2 py-0.5 text-[10px] font-extrabold"
                                                    :class="ret.tipo === 'IR' ? 'bg-indigo-100 text-indigo-800' : 'bg-purple-100 text-purple-800'"
                                                >
                                                    {{ ret.tipo }}
                                                </span>
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2.5 font-mono font-bold text-gray-700">
                                                {{ ret.codigo_sri || '—' }}
                                            </td>
                                            <td class="px-3 py-2.5 text-gray-800">{{ ret.nombre }}</td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold text-gray-900">
                                                {{ Number(ret.porcentaje).toFixed(2) }}%
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-center">
                                                <span
                                                    class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                                                    :class="ret.activo ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-500'"
                                                >
                                                    {{ ret.activo ? 'Activa' : 'Inactiva' }}
                                                </span>
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    class="mr-2 font-semibold text-indigo-600 hover:text-indigo-900"
                                                    @click="iniciarEdicion(ret)"
                                                >
                                                    Editar
                                                </button>
                                                <button
                                                    type="button"
                                                    class="font-semibold"
                                                    :class="ret.activo ? 'text-amber-700 hover:text-amber-900' : 'text-emerald-700 hover:text-emerald-900'"
                                                    @click="toggleActivo(ret.id)"
                                                >
                                                    {{ ret.activo ? 'Desactivar' : 'Activar' }}
                                                </button>
                                            </td>
                                        </template>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            </div>
        </AuthenticatedLayout>
    </div>
</template>
