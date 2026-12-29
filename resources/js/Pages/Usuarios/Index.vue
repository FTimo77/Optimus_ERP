<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    usuarios: {
        type: Array,
        default: () => [],
    },
    rolesDisponibles: {
        type: Array,
        default: () => [],
    },
    patiosDisponibles: {
        type: Array,
        default: () => [],
    },
    success: {
        type: String,
        default: null,
    },
});

const page = usePage();
const usuarioActualId = computed(() => page.props.auth?.user?.id ?? null);

const busqueda = ref('');
const filtroRol = ref('');
const modalCrearAbierto = ref(false);
const guardandoPorUsuario = reactive({});

const crearForm = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    role: '',
    es_jefe_patio: false,
    patio_ids: [],
});

const abrirModalCrear = () => {
    crearForm.reset();
    crearForm.clearErrors();
    crearForm.es_jefe_patio = false;
    crearForm.patio_ids = [];
    modalCrearAbierto.value = true;
};

const cerrarModalCrear = () => {
    if (crearForm.processing) return;
    modalCrearAbierto.value = false;
    crearForm.clearErrors();
};

const togglePatioNuevo = (patioId) => {
    const idNum = Number(patioId);
    const idx = crearForm.patio_ids.indexOf(idNum);
    if (idx === -1) {
        crearForm.patio_ids.push(idNum);
    } else {
        crearForm.patio_ids.splice(idx, 1);
    }
};

watch(
    () => crearForm.role,
    (nuevoRol) => {
        if (nuevoRol !== 'Vendedor') {
            crearForm.es_jefe_patio = false;
            crearForm.patio_ids = [];
        }
    },
);

const crearUsuario = () => {
    crearForm.post(route('usuarios.store'), {
        preserveScroll: true,
        onSuccess: () => {
            crearForm.reset();
            crearForm.es_jefe_patio = false;
            crearForm.patio_ids = [];
            modalCrearAbierto.value = false;
        },
    });
};
const errorPorUsuario = reactive({});
const seleccionPorUsuario = reactive({});
const jefePatioPorUsuario = reactive({});
const patiosPorUsuario = reactive({});

const sincronizarSelecciones = (lista) => {
    for (const usuario of lista || []) {
        seleccionPorUsuario[usuario.id] = usuario.rol_actual || '';
        jefePatioPorUsuario[usuario.id] = Boolean(usuario.es_jefe_patio);
        patiosPorUsuario[usuario.id] = Array.isArray(usuario.patios_a_cargo_ids)
            ? usuario.patios_a_cargo_ids.map(Number)
            : [];
    }
};

watch(() => props.usuarios, sincronizarSelecciones, { immediate: true });

const usuariosFiltrados = computed(() => {
    const termino = busqueda.value.trim().toLowerCase();

    return (props.usuarios || []).filter((usuario) => {
        if (termino) {
            const nombre = String(usuario.name || '').toLowerCase();
            const correo = String(usuario.email || '').toLowerCase();
            if (!nombre.includes(termino) && !correo.includes(termino)) {
                return false;
            }
        }

        if (filtroRol.value === '__sin_rol__') {
            return !usuario.rol_actual;
        }

        if (filtroRol.value && usuario.rol_actual !== filtroRol.value) {
            return false;
        }

        return true;
    });
});

const formatearFecha = (fecha) => {
    if (!fecha) return 'No registrada';
    return new Date(fecha).toLocaleDateString('es-EC', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
};

const clasesBadgeRol = (rol) => {
    if (!rol) return 'border-amber-200 bg-amber-50 text-amber-800';
    if (rol === 'Administrador') return 'border-purple-200 bg-purple-100 text-purple-800';
    if (rol === 'Administracion') return 'border-indigo-200 bg-indigo-100 text-indigo-800';
    return 'border-emerald-200 bg-emerald-50 text-emerald-800';
};

const togglePatioUsuario = (usuarioId, patioId) => {
    if (!Array.isArray(patiosPorUsuario[usuarioId])) {
        patiosPorUsuario[usuarioId] = [];
    }
    const idNum = Number(patioId);
    const idx = patiosPorUsuario[usuarioId].indexOf(idNum);
    if (idx === -1) {
        patiosPorUsuario[usuarioId].push(idNum);
    } else {
        patiosPorUsuario[usuarioId].splice(idx, 1);
    }
};

const tieneCambio = (usuario) => {
    const rolNuevo = seleccionPorUsuario[usuario.id] ?? '';
    const rolActual = usuario.rol_actual || '';
    if (rolNuevo !== rolActual) {
        return true;
    }

    const jefeNuevo = rolNuevo === 'Vendedor' && Boolean(jefePatioPorUsuario[usuario.id]);
    const jefeActual = Boolean(usuario.es_jefe_patio);
    if (jefeNuevo !== jefeActual) {
        return true;
    }

    if (jefeNuevo) {
        const nuevos = [...(patiosPorUsuario[usuario.id] || [])].map(Number).sort((a, b) => a - b);
        const actuales = [...(usuario.patios_a_cargo_ids || [])].map(Number).sort((a, b) => a - b);
        return JSON.stringify(nuevos) !== JSON.stringify(actuales);
    }

    return false;
};

const guardarRol = (usuario) => {
    errorPorUsuario[usuario.id] = '';
    guardandoPorUsuario[usuario.id] = true;

    const rolSeleccionado = seleccionPorUsuario[usuario.id] || null;
    const esJefe = rolSeleccionado === 'Vendedor' && Boolean(jefePatioPorUsuario[usuario.id]);

    router.patch(
        route('usuarios.rol.update', usuario.id),
        {
            role: rolSeleccionado,
            es_jefe_patio: esJefe,
            patios_ids: esJefe ? (patiosPorUsuario[usuario.id] || []) : [],
        },
        {
            preserveScroll: true,
            onError: (errors) => {
                errorPorUsuario[usuario.id] =
                    errors.patios_ids || errors.role || 'No se pudo actualizar el rol.';
            },
            onFinish: () => {
                guardandoPorUsuario[usuario.id] = false;
            },
        },
    );
};
</script>

<template>
    <Head title="Gestión de Usuarios" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Gestión de Usuarios y Roles
                    </h2>
                    <p class="mt-1 text-xs text-gray-500">
                        Administra los usuarios registrados en el sistema y asigna sus roles operativos.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="w-fit rounded-full bg-gray-900 px-3 py-1 text-xs font-bold text-yellow-400">
                        Solo Administrador
                    </span>
                    <button
                        type="button"
                        class="rounded-md bg-yellow-500 px-3.5 py-2 text-xs font-extrabold text-black shadow-xs transition hover:bg-yellow-600"
                        @click="abrirModalCrear"
                    >
                        + Nuevo Usuario
                    </button>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-md border border-emerald-200 bg-emerald-50 p-4 text-sm font-medium text-emerald-800"
                >
                    {{ success }}
                </div>

                <!-- BARRA DE FILTROS -->
                <div class="flex flex-col gap-3 rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:flex-row sm:items-end sm:justify-between">
                    <div class="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label for="busqueda-usuarios" class="block text-xs font-semibold text-gray-700">
                                Buscar usuario
                            </label>
                            <input
                                id="busqueda-usuarios"
                                v-model="busqueda"
                                type="search"
                                placeholder="Nombre o correo electrónico..."
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                        <div>
                            <label for="filtro-rol" class="block text-xs font-semibold text-gray-700">
                                Filtrar por rol
                            </label>
                            <select
                                id="filtro-rol"
                                v-model="filtroRol"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            >
                                <option value="">Todos los roles</option>
                                <option value="__sin_rol__">Sin rol asignado</option>
                                <option v-for="rol in rolesDisponibles" :key="rol" :value="rol">
                                    {{ rol }}
                                </option>
                            </select>
                        </div>
                    </div>
                    <p class="text-xs text-gray-600">
                        Mostrando <strong class="text-gray-900">{{ usuariosFiltrados.length }}</strong> de
                        <strong class="text-gray-900">{{ usuarios.length }}</strong> usuario(s)
                    </p>
                </div>

                <!-- TABLA DE USUARIOS -->
                <div class="overflow-hidden border border-gray-200 bg-white shadow-sm sm:rounded-lg">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-900 text-white">
                                <tr>
                                    <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider">Usuario</th>
                                    <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider">Correo</th>
                                    <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider">Registro</th>
                                    <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider">Rol actual</th>
                                    <th class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider">Asignar rol</th>
                                    <th class="px-4 py-3.5 text-right text-xs font-bold uppercase tracking-wider">Acción</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-white">
                                <tr v-if="usuariosFiltrados.length === 0">
                                    <td colspan="6" class="px-4 py-8 text-center text-sm text-gray-500">
                                        No se encontraron usuarios con los criterios seleccionados.
                                    </td>
                                </tr>
                                <tr
                                    v-for="usuario in usuariosFiltrados"
                                    :key="usuario.id"
                                    class="hover:bg-gray-50"
                                >
                                    <td class="whitespace-nowrap px-4 py-3 font-semibold text-gray-900">
                                        <div class="flex items-center gap-2">
                                            <span>{{ usuario.name }}</span>
                                            <span
                                                v-if="usuario.id === usuarioActualId"
                                                class="rounded bg-yellow-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-yellow-800"
                                            >
                                                Tú
                                            </span>
                                        </div>
                                        <p v-if="usuario.patio_nombre" class="text-xs font-normal text-gray-500">
                                            Patio: {{ usuario.patio_nombre }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-gray-700">
                                        {{ usuario.email }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-gray-500">
                                        {{ formatearFecha(usuario.created_at) }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                :class="clasesBadgeRol(usuario.rol_actual)"
                                                class="inline-flex rounded-full border px-2.5 py-0.5 text-xs font-bold"
                                            >
                                                {{ usuario.rol_actual || 'Sin rol' }}
                                            </span>
                                            <span
                                                v-if="usuario.es_jefe_patio"
                                                class="inline-flex rounded-full border border-yellow-400 bg-yellow-100 px-2 py-0.5 text-[10px] font-extrabold text-yellow-900"
                                            >
                                                ★ Jefe de Patio
                                            </span>
                                        </div>
                                        <p
                                            v-if="usuario.es_jefe_patio && (usuario.patios_a_cargo_nombres || []).length > 0"
                                            class="mt-1 text-[11px] text-gray-600"
                                        >
                                            A cargo: <strong>{{ usuario.patios_a_cargo_nombres.join(', ') }}</strong>
                                        </p>
                                    </td>
                                    <td class="px-4 py-3">
                                        <select
                                            v-model="seleccionPorUsuario[usuario.id]"
                                            :aria-label="`Rol para ${usuario.name}`"
                                            :disabled="guardandoPorUsuario[usuario.id]"
                                            class="block w-full min-w-[190px] rounded-md border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                        >
                                            <option value="">Sin rol</option>
                                            <option
                                                v-for="rol in rolesDisponibles"
                                                :key="rol"
                                                :value="rol"
                                            >
                                                {{ rol }}
                                            </option>
                                        </select>

                                        <!-- Flag Es Jefe de Patio + Patios asignados cuando el rol es Vendedor -->
                                        <div
                                            v-if="seleccionPorUsuario[usuario.id] === 'Vendedor'"
                                            class="mt-2 space-y-2 rounded-lg border border-amber-200 bg-amber-50/60 p-2.5"
                                        >
                                            <label class="flex cursor-pointer items-center gap-2 text-xs font-bold text-amber-950">
                                                <input
                                                    v-model="jefePatioPorUsuario[usuario.id]"
                                                    type="checkbox"
                                                    :disabled="guardandoPorUsuario[usuario.id]"
                                                    class="h-4 w-4 rounded border-gray-300 text-yellow-600 focus:ring-yellow-500"
                                                />
                                                <span>Es Jefe de Patio</span>
                                            </label>

                                            <div v-if="jefePatioPorUsuario[usuario.id]" class="space-y-1.5">
                                                <p class="text-[10px] font-bold uppercase tracking-wide text-amber-900">
                                                    Patios asignados para autorizar movimientos:
                                                </p>
                                                <div class="flex flex-wrap gap-1.5">
                                                    <button
                                                        v-for="patio in patiosDisponibles"
                                                        :key="`${usuario.id}-patio-${patio.id_patio}`"
                                                        type="button"
                                                        :disabled="guardandoPorUsuario[usuario.id]"
                                                        class="rounded-full border px-2.5 py-0.5 text-[11px] font-bold transition"
                                                        :class="
                                                            (patiosPorUsuario[usuario.id] || []).includes(Number(patio.id_patio))
                                                                ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                                                : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                                                        "
                                                        @click="togglePatioUsuario(usuario.id, patio.id_patio)"
                                                    >
                                                        {{ patio.nombre }}
                                                    </button>
                                                </div>
                                            </div>
                                        </div>

                                        <p
                                            v-if="errorPorUsuario[usuario.id]"
                                            class="mt-1 text-xs font-medium text-red-600"
                                            role="alert"
                                        >
                                            {{ errorPorUsuario[usuario.id] }}
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            :disabled="!tieneCambio(usuario) || guardandoPorUsuario[usuario.id]"
                                            class="rounded-md bg-yellow-500 px-3 py-1.5 text-xs font-bold text-black shadow-sm transition hover:bg-yellow-600 disabled:cursor-not-allowed disabled:opacity-40"
                                            @click="guardarRol(usuario)"
                                        >
                                            {{ guardandoPorUsuario[usuario.id] ? 'Guardando...' : 'Guardar' }}
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL CREAR NUEVO USUARIO -->
        <div
            v-if="modalCrearAbierto"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-3 backdrop-blur-xs"
            @click.self="cerrarModalCrear"
        >
            <div class="flex max-h-[92vh] w-full max-w-lg flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b-4 border-yellow-500 bg-gray-900 px-5 py-4 text-white">
                    <div>
                        <h3 class="text-base font-extrabold text-yellow-400">
                            + Nuevo Usuario
                        </h3>
                        <p class="mt-0.5 text-[11px] text-gray-300">
                            Crea una cuenta interna y asigna su rol operativo en el ERP.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="flex h-8 w-8 items-center justify-center rounded-lg bg-gray-800 text-lg font-bold text-gray-300 hover:bg-gray-700 hover:text-white"
                        @click="cerrarModalCrear"
                    >
                        &times;
                    </button>
                </div>

                <form class="flex-1 space-y-4 overflow-y-auto p-5" @submit.prevent="crearUsuario">
                    <div>
                        <label for="nuevo-user-name" class="block text-xs font-bold text-gray-700">
                            Nombre completo *
                        </label>
                        <input
                            id="nuevo-user-name"
                            v-model="crearForm.name"
                            type="text"
                            maxlength="255"
                            required
                            placeholder="Ej. Carlos Mendoza"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                        <p v-if="crearForm.errors.name" class="mt-1 text-xs font-semibold text-red-600">
                            {{ crearForm.errors.name }}
                        </p>
                    </div>

                    <div>
                        <label for="nuevo-user-email" class="block text-xs font-bold text-gray-700">
                            Correo electrónico *
                        </label>
                        <input
                            id="nuevo-user-email"
                            v-model="crearForm.email"
                            type="email"
                            maxlength="255"
                            required
                            placeholder="usuario@concesionario.com"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        />
                        <p v-if="crearForm.errors.email" class="mt-1 text-xs font-semibold text-red-600">
                            {{ crearForm.errors.email }}
                        </p>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label for="nuevo-user-password" class="block text-xs font-bold text-gray-700">
                                Contraseña (mín. 8 caracteres) *
                            </label>
                            <input
                                id="nuevo-user-password"
                                v-model="crearForm.password"
                                type="password"
                                minlength="8"
                                required
                                autocomplete="new-password"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                            <p v-if="crearForm.errors.password" class="mt-1 text-xs font-semibold text-red-600">
                                {{ crearForm.errors.password }}
                            </p>
                        </div>

                        <div>
                            <label for="nuevo-user-password-confirm" class="block text-xs font-bold text-gray-700">
                                Confirmar contraseña *
                            </label>
                            <input
                                id="nuevo-user-password-confirm"
                                v-model="crearForm.password_confirmation"
                                type="password"
                                minlength="8"
                                required
                                autocomplete="new-password"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                            />
                        </div>
                    </div>

                    <div>
                        <label for="nuevo-user-role" class="block text-xs font-bold text-gray-700">
                            Rol operativo *
                        </label>
                        <select
                            id="nuevo-user-role"
                            v-model="crearForm.role"
                            required
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-yellow-500 focus:ring-yellow-500"
                        >
                            <option value="" disabled>Seleccione un rol...</option>
                            <option v-for="rol in rolesDisponibles" :key="`crear-rol-${rol}`" :value="rol">
                                {{ rol }}
                            </option>
                        </select>
                        <p v-if="crearForm.errors.role" class="mt-1 text-xs font-semibold text-red-600">
                            {{ crearForm.errors.role }}
                        </p>
                    </div>

                    <!-- Opciones adicionales para rol Vendedor: Jefe de Patio + Patios asignados -->
                    <div
                        v-if="crearForm.role === 'Vendedor'"
                        class="space-y-2.5 rounded-lg border border-amber-200 bg-amber-50/70 p-3.5"
                    >
                        <label class="flex cursor-pointer items-center gap-2 text-xs font-bold text-amber-950">
                            <input
                                v-model="crearForm.es_jefe_patio"
                                type="checkbox"
                                class="h-4 w-4 rounded border-gray-300 text-yellow-600 focus:ring-yellow-500"
                            />
                            <span>¿Es Jefe de Patio?</span>
                        </label>

                        <div v-if="crearForm.es_jefe_patio" class="space-y-2">
                            <p class="text-[11px] font-bold uppercase tracking-wide text-amber-900">
                                Selecciona los patios asignados *
                            </p>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="patio in patiosDisponibles"
                                    :key="`nuevo-patio-${patio.id_patio}`"
                                    type="button"
                                    class="rounded-full border px-3 py-1 text-xs font-bold transition"
                                    :class="
                                        crearForm.patio_ids.includes(Number(patio.id_patio))
                                            ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'
                                    "
                                    @click="togglePatioNuevo(patio.id_patio)"
                                >
                                    {{ patio.nombre }}
                                </button>
                            </div>
                            <p v-if="crearForm.errors.patio_ids" class="text-xs font-semibold text-red-600">
                                {{ crearForm.errors.patio_ids }}
                            </p>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-100 pt-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 bg-white px-3.5 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            @click="cerrarModalCrear"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="crearForm.processing"
                            class="rounded-md bg-gray-900 px-4 py-2 text-xs font-extrabold text-yellow-400 shadow-xs transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ crearForm.processing ? 'Creando usuario...' : 'Crear usuario' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
