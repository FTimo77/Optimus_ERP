<script setup>
import { computed, ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import CampanaNotificaciones from '@/Components/CampanaNotificaciones.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();
const showingNavigationDropdown = ref(false);
const showingVehiculosResponsive = ref(false);
const showingOperacionesResponsive = ref(false);
const showingAdminResponsive = ref(false);

const roles = computed(() => page.props.auth?.roles ?? []);
const permissions = computed(() => page.props.auth?.permissions ?? []);
const esAdministrador = computed(() => roles.value.includes('Administrador'));
const esAdministracion = computed(
    () =>
        roles.value.includes('Administracion') ||
        roles.value.includes('Administración') ||
        roles.value.includes('Administrativo'),
);

const puedeVerEstadisticas = computed(
    () =>
        esAdministrador.value ||
        esAdministracion.value ||
        roles.value.includes('Contabilidad') ||
        roles.value.includes('Jefe de Patio') ||
        permissions.value.includes('ver reportes financieros'),
);

const puedeVerMisVentas = computed(
    () =>
        roles.value.includes('Vendedor') ||
        roles.value.includes('Jefe de Patio') ||
        esAdministrador.value ||
        permissions.value.includes('vender vehiculo'),
);

const puedeVerConductor = computed(
    () => roles.value.includes('Conductor') || esAdministrador.value,
);
const conductorPendientesCount = computed(
    () => Number(page.props.conductor_pendientes_count ?? 0),
);

const puedeVerAlistamiento = computed(
    () =>
        roles.value.includes('Alistamiento') ||
        roles.value.includes('Jefe de Alistamiento') ||
        esAdministrador.value,
);
const alistamientoPendientesCount = computed(
    () => Number(page.props.alistamiento_pendientes_count ?? 0),
);

const puedeVerBodega = computed(
    () =>
        roles.value.includes('Bodega') ||
        esAdministrador.value ||
        permissions.value.includes('ver bodega'),
);
const bodegaPendientesCount = computed(
    () => Number(page.props.bodega_pendientes_count ?? 0),
);

const puedeVerOperaciones = computed(
    () =>
        puedeVerConductor.value ||
        puedeVerAlistamiento.value ||
        puedeVerBodega.value,
);
const operacionesPendientesCount = computed(
    () =>
        (puedeVerConductor.value ? conductorPendientesCount.value : 0) +
        (puedeVerAlistamiento.value ? alistamientoPendientesCount.value : 0) +
        (puedeVerBodega.value ? bodegaPendientesCount.value : 0),
);

const puedeVerCompras = computed(
    () => roles.value.includes('Compras') || esAdministrador.value,
);
const comprasPendientesCount = computed(
    () => Number(page.props.compras_pendientes_count ?? 0),
);

const puedeVerProveedores = computed(
    () =>
        roles.value.includes('Compras') ||
        esAdministrador.value ||
        esAdministracion.value,
);
const puedeVerCostosVehiculos = computed(
    () =>
        esAdministrador.value ||
        esAdministracion.value ||
        roles.value.includes('Contabilidad') ||
        permissions.value.includes('ver costos vehiculos'),
);
const puedeVerCatalogos = computed(
    () => esAdministrador.value || esAdministracion.value,
);
const puedeVerAdministracion = computed(
    () =>
        puedeVerProveedores.value ||
        puedeVerCostosVehiculos.value ||
        puedeVerCatalogos.value ||
        esAdministrador.value,
);

// Lista plana ordenada de todos los módulos individuales accesibles (excluyendo Inicio/Estadísticas)
const modulosSecundariosVisibles = computed(() => {
    const lista = [
        {
            key: 'vehiculos-create',
            label: 'Ingresar Vehículo',
            href: route('vehiculos.create'),
            active: route().current('vehiculos.create'),
            badgeCount: 0,
            badgeClass: '',
        },
        {
            key: 'vehiculos-index',
            label: 'Inventario',
            href: route('vehiculos.index'),
            active: route().current('vehiculos.index'),
            badgeCount: 0,
            badgeClass: '',
        },
    ];

    if (puedeVerConductor.value) {
        lista.push({
            key: 'conductor',
            label: 'Conductor',
            href: route('conductor.index'),
            active: route().current('conductor.*'),
            badgeCount: conductorPendientesCount.value,
            badgeClass: 'bg-violet-600',
        });
    }
    if (puedeVerAlistamiento.value) {
        lista.push({
            key: 'alistamiento',
            label: 'Alistamiento',
            href: route('alistamiento.index'),
            active: route().current('alistamiento.*'),
            badgeCount: alistamientoPendientesCount.value,
            badgeClass: 'bg-amber-500',
        });
    }
    if (puedeVerBodega.value) {
        lista.push({
            key: 'bodega',
            label: 'Bodega',
            href: route('bodega.index'),
            active: route().current('bodega.*'),
            badgeCount: bodegaPendientesCount.value,
            badgeClass: 'bg-amber-600',
        });
    }

    lista.push({
        key: 'validacion-documentos',
        label: 'Documentos',
        href: route('validacion-documentos.index'),
        active: route().current('validacion-documentos.*'),
        badgeCount: 0,
        badgeClass: '',
    });

    if (puedeVerMisVentas.value) {
        lista.push({
            key: 'mis-ventas',
            label: 'Mis Ventas',
            href: route('mis-ventas.index'),
            active: route().current('mis-ventas.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }
    if (puedeVerCompras.value) {
        lista.push({
            key: 'compras',
            label: 'Compras',
            href: route('compras.index'),
            active: route().current('compras.*'),
            badgeCount: comprasPendientesCount.value,
            badgeClass: 'bg-red-600',
        });
    }
    if (puedeVerCostosVehiculos.value) {
        lista.push({
            key: 'costos-vehiculos',
            label: 'Pagos y Costos',
            href: route('costos-vehiculos.index'),
            active: route().current('costos-vehiculos.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }
    if (puedeVerProveedores.value) {
        lista.push({
            key: 'proveedores',
            label: 'Proveedores',
            href: route('proveedores.index'),
            active: route().current('proveedores.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }
    if (esAdministrador.value) {
        lista.push({
            key: 'usuarios',
            label: 'Usuarios',
            href: route('usuarios.index'),
            active: route().current('usuarios.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }
    if (puedeVerCatalogos.value) {
        lista.push({
            key: 'catalogos',
            label: 'Catálogos',
            href: route('admin.catalogos.index'),
            active: route().current('admin.catalogos.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }

    return lista;
});

// Si el usuario tiene <= 6 módulos adicionales (ej. Administración, Vendedor, Alistamiento, Conductor, Bodega, Compras),
// renderizar pestañas independientes directas sin comprimirlas en dropdowns por categorías.
const usarMenuAgrupado = computed(() => modulosSecundariosVisibles.value.length > 6);

// Estados activos de secciones
const estadisticasActiva = computed(
    () => route().current('estadisticas.*') || route().current('dashboard'),
);
const vehiculosActivo = computed(() => route().current('vehiculos.*'));
const operacionesActiva = computed(
    () =>
        route().current('conductor.*') ||
        route().current('alistamiento.*') ||
        route().current('bodega.*'),
);
const administracionActiva = computed(
    () =>
        route().current('costos-vehiculos.*') ||
        route().current('proveedores.*') ||
        route().current('usuarios.*') ||
        route().current('admin.catalogos.*'),
);
</script>

<template>
    <div>
        <div class="min-h-screen bg-gray-100">
            <nav class="border-b border-gray-100 bg-white">
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex items-center">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="puedeVerEstadisticas ? route('estadisticas.index') : route('dashboard')">
                                    <ApplicationLogo
                                        class="block h-24 w-auto fill-current text-gray-800"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links (Desktop) -->
                            <div
                                class="hidden h-16 items-stretch sm:-my-px sm:ms-6 sm:flex"
                                :class="usarMenuAgrupado ? 'space-x-5' : 'space-x-3 lg:space-x-5'"
                            >
                                <!-- 1. Página Principal: Estadísticas (o Inicio si no tiene acceso a Estadísticas) -->
                                <NavLink
                                    v-if="puedeVerEstadisticas"
                                    :href="route('estadisticas.index')"
                                    :active="estadisticasActiva"
                                    class="whitespace-nowrap"
                                >
                                    Estadísticas
                                </NavLink>
                                <NavLink
                                    v-else
                                    :href="route('dashboard')"
                                    :active="route().current('dashboard')"
                                    class="whitespace-nowrap"
                                >
                                    Inicio
                                </NavLink>

                                <!-- MODO PLANO: roles con pocos módulos (<= 6 adicionales) muestran pestañas independientes sin dropdowns -->
                                <template v-if="!usarMenuAgrupado">
                                    <NavLink
                                        v-for="mod in modulosSecundariosVisibles"
                                        :key="mod.key"
                                        :href="mod.href"
                                        :active="mod.active"
                                        class="gap-1.5 whitespace-nowrap"
                                    >
                                        <span>{{ mod.label }}</span>
                                        <span
                                            v-if="mod.badgeCount > 0"
                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                            :class="mod.badgeClass"
                                        >
                                            {{ mod.badgeCount }}
                                        </span>
                                    </NavLink>
                                </template>

                                <!-- MODO AGRUPADO: roles con muchos módulos (> 6 adicionales, ej. Administrador) mantienen dropdowns por categoría -->
                                <template v-else>
                                    <!-- 2. Dropdown: Vehículos -->
                                    <div class="inline-flex items-center">
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button
                                                type="button"
                                                class="inline-flex h-16 items-center whitespace-nowrap border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                :class="
                                                    vehiculosActivo
                                                        ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                "
                                            >
                                                Vehículos
                                                <svg
                                                    class="-me-0.5 ms-1.5 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink
                                                :href="route('vehiculos.create')"
                                                :class="route().current('vehiculos.create') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                Ingresar Vehículo
                                            </DropdownLink>
                                            <DropdownLink
                                                :href="route('vehiculos.index')"
                                                :class="route().current('vehiculos.index') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                Inventario de Vehículos
                                            </DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <!-- 3. Dropdown: Operaciones (Conductor, Alistamiento, Bodega) -->
                                <div v-if="puedeVerOperaciones" class="inline-flex items-center">
                                    <Dropdown align="left" width="56">
                                        <template #trigger>
                                            <button
                                                type="button"
                                                class="inline-flex h-16 items-center gap-1.5 whitespace-nowrap border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                :class="
                                                    operacionesActiva
                                                        ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                "
                                            >
                                                <span>Operaciones</span>
                                                <span
                                                    v-if="operacionesPendientesCount > 0"
                                                    class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                >
                                                    {{ operacionesPendientesCount }}
                                                </span>
                                                <svg
                                                    class="-me-0.5 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink
                                                v-if="puedeVerConductor"
                                                :href="route('conductor.index')"
                                                :class="route().current('conductor.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                <span class="flex items-center justify-between gap-2">
                                                    <span>Conductor</span>
                                                    <span
                                                        v-if="conductorPendientesCount > 0"
                                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-violet-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                    >
                                                        {{ conductorPendientesCount }}
                                                    </span>
                                                </span>
                                            </DropdownLink>
                                            <DropdownLink
                                                v-if="puedeVerAlistamiento"
                                                :href="route('alistamiento.index')"
                                                :class="route().current('alistamiento.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                <span class="flex items-center justify-between gap-2">
                                                    <span>Alistamiento</span>
                                                    <span
                                                        v-if="alistamientoPendientesCount > 0"
                                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                    >
                                                        {{ alistamientoPendientesCount }}
                                                    </span>
                                                </span>
                                            </DropdownLink>
                                            <DropdownLink
                                                v-if="puedeVerBodega"
                                                :href="route('bodega.index')"
                                                :class="route().current('bodega.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                <span class="flex items-center justify-between gap-2">
                                                    <span>Bodega</span>
                                                    <span
                                                        v-if="bodegaPendientesCount > 0"
                                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                    >
                                                        {{ bodegaPendientesCount }}
                                                    </span>
                                                </span>
                                            </DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <!-- 4. Módulos Comerciales y Documentales -->
                                <NavLink
                                    :href="route('validacion-documentos.index')"
                                    :active="route().current('validacion-documentos.*')"
                                    class="whitespace-nowrap"
                                >
                                    Documentos
                                </NavLink>

                                <NavLink
                                    v-if="puedeVerMisVentas"
                                    :href="route('mis-ventas.index')"
                                    :active="route().current('mis-ventas.*')"
                                    class="whitespace-nowrap"
                                >
                                    Mis Ventas
                                </NavLink>

                                <NavLink
                                    v-if="puedeVerCompras"
                                    :href="route('compras.index')"
                                    :active="route().current('compras.*')"
                                    class="gap-1.5 whitespace-nowrap"
                                >
                                    <span>Compras</span>
                                    <span
                                        v-if="comprasPendientesCount > 0"
                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-red-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                    >
                                        {{ comprasPendientesCount }}
                                    </span>
                                </NavLink>

                                <!-- 5. Dropdown: Administración -->
                                <div v-if="puedeVerAdministracion" class="inline-flex items-center">
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button
                                                type="button"
                                                class="inline-flex h-16 items-center whitespace-nowrap border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                :class="
                                                    administracionActiva
                                                        ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                "
                                            >
                                                Administración
                                                <svg
                                                    class="-me-0.5 ms-1.5 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink
                                                v-if="puedeVerCostosVehiculos"
                                                :href="route('costos-vehiculos.index')"
                                                :class="route().current('costos-vehiculos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                Pagos y Costos
                                            </DropdownLink>
                                            <DropdownLink
                                                v-if="puedeVerProveedores"
                                                :href="route('proveedores.index')"
                                                :class="route().current('proveedores.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                Proveedores
                                            </DropdownLink>
                                            <DropdownLink
                                                v-if="esAdministrador"
                                                :href="route('usuarios.index')"
                                                :class="route().current('usuarios.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                Usuarios
                                            </DropdownLink>
                                                <DropdownLink
                                                    v-if="puedeVerCatalogos"
                                                    :href="route('admin.catalogos.index')"
                                                    :class="route().current('admin.catalogos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Catálogos
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div class="hidden sm:ms-4 sm:flex sm:items-center sm:gap-2">
                            <CampanaNotificaciones />

                            <!-- Settings Dropdown -->
                            <div class="relative">
                                <Dropdown align="right" width="48">
                                    <template #trigger>
                                        <span class="inline-flex rounded-md">
                                            <button
                                                type="button"
                                                class="inline-flex items-center whitespace-nowrap rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none"
                                            >
                                                {{ $page.props.auth.user.name }}

                                                <svg
                                                    class="-me-0.5 ms-2 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </span>
                                    </template>

                                    <template #content>
                                        <DropdownLink :href="route('profile.edit')">
                                            Profile
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('logout')"
                                            method="post"
                                            as="button"
                                        >
                                            Log Out
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Hamburger + Campana móvil -->
                        <div class="-me-2 flex items-center gap-1 sm:hidden">
                            <CampanaNotificaciones />
                            <button
                                @click="showingNavigationDropdown = !showingNavigationDropdown"
                                class="inline-flex items-center justify-center rounded-md p-2 text-gray-400 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-500 focus:bg-gray-100 focus:text-gray-500 focus:outline-none"
                            >
                                <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                                    <path
                                        :class="{
                                            hidden: showingNavigationDropdown,
                                            'inline-flex': !showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{
                                            hidden: !showingNavigationDropdown,
                                            'inline-flex': showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Responsive Navigation Menu (Mobile) -->
                <div
                    :class="{
                        block: showingNavigationDropdown,
                        hidden: !showingNavigationDropdown,
                    }"
                    class="sm:hidden"
                >
                    <div class="space-y-1 pb-3 pt-2">
                        <!-- Estadísticas / Inicio -->
                        <ResponsiveNavLink
                            v-if="puedeVerEstadisticas"
                            :href="route('estadisticas.index')"
                            :active="estadisticasActiva"
                        >
                            Estadísticas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-else
                            :href="route('dashboard')"
                            :active="route().current('dashboard')"
                        >
                            Inicio
                        </ResponsiveNavLink>

                        <!-- MODO PLANO MÓVIL: enlaces directos sin submenús por categorías -->
                        <template v-if="!usarMenuAgrupado">
                            <ResponsiveNavLink
                                v-for="mod in modulosSecundariosVisibles"
                                :key="mod.key"
                                :href="mod.href"
                                :active="mod.active"
                            >
                                <span class="inline-flex items-center gap-2">
                                    <span>{{ mod.label }}</span>
                                    <span
                                        v-if="mod.badgeCount > 0"
                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                        :class="mod.badgeClass"
                                    >
                                        {{ mod.badgeCount }}
                                    </span>
                                </span>
                            </ResponsiveNavLink>
                        </template>

                        <!-- MODO AGRUPADO MÓVIL: submenús desplegables por categoría -->
                        <template v-else>
                            <!-- Sección Vehículos -->
                            <div class="border-t border-gray-100 pt-1">
                            <button
                                type="button"
                                @click="showingVehiculosResponsive = !showingVehiculosResponsive"
                                class="flex w-full items-center justify-between border-l-4 py-2 pe-4 ps-3 text-start text-base font-medium transition duration-150 ease-in-out focus:outline-none"
                                :class="
                                    vehiculosActivo
                                        ? 'border-indigo-400 bg-indigo-50 text-indigo-700'
                                        : 'border-transparent text-gray-600 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800'
                                "
                            >
                                <span>Vehículos</span>
                                <svg
                                    class="h-4 w-4 transition-transform"
                                    :class="{ 'rotate-180': showingVehiculosResponsive }"
                                    xmlns="http://www.w3.org/2000/svg"
                                    viewBox="0 0 20 20"
                                    fill="currentColor"
                                >
                                    <path
                                        fill-rule="evenodd"
                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                        clip-rule="evenodd"
                                    />
                                </svg>
                            </button>
                            <div v-show="showingVehiculosResponsive" class="space-y-1 bg-gray-50/70 ps-4">
                                <ResponsiveNavLink
                                    :href="route('vehiculos.create')"
                                    :active="route().current('vehiculos.create')"
                                >
                                    Ingresar Vehículo
                                </ResponsiveNavLink>
                                <ResponsiveNavLink
                                    :href="route('vehiculos.index')"
                                    :active="route().current('vehiculos.index')"
                                >
                                    Inventario de Vehículos
                                </ResponsiveNavLink>
                            </div>
                        </div>

                        <!-- Sección Operaciones -->
                        <div v-if="puedeVerOperaciones" class="border-t border-gray-100 pt-1">
                            <button
                                type="button"
                                @click="showingOperacionesResponsive = !showingOperacionesResponsive"
                                class="flex w-full items-center justify-between border-l-4 py-2 pe-4 ps-3 text-start text-base font-medium transition duration-150 ease-in-out focus:outline-none"
                                :class="
                                    operacionesActiva
                                        ? 'border-indigo-400 bg-indigo-50 text-indigo-700'
                                        : 'border-transparent text-gray-600 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800'
                                "
                            >
                                <span class="inline-flex items-center gap-2">
                                    <span>Operaciones</span>
                                    <span
                                        v-if="operacionesPendientesCount > 0"
                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                    >
                                        {{ operacionesPendientesCount }}
                                    </span>
                                </span>
                                <svg
                                    class="h-4 w-4 transition-transform"
                                    :class="{ 'rotate-180': showingOperacionesResponsive }"
                                    xmlns="http://www.w3.org/2000/svg"
                                    viewBox="0 0 20 20"
                                    fill="currentColor"
                                >
                                    <path
                                        fill-rule="evenodd"
                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                        clip-rule="evenodd"
                                    />
                                </svg>
                            </button>
                            <div v-show="showingOperacionesResponsive" class="space-y-1 bg-gray-50/70 ps-4">
                                <ResponsiveNavLink
                                    v-if="puedeVerConductor"
                                    :href="route('conductor.index')"
                                    :active="route().current('conductor.*')"
                                >
                                    <span class="inline-flex items-center gap-2">
                                        <span>Conductor</span>
                                        <span
                                            v-if="conductorPendientesCount > 0"
                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-violet-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                        >
                                            {{ conductorPendientesCount }}
                                        </span>
                                    </span>
                                </ResponsiveNavLink>
                                <ResponsiveNavLink
                                    v-if="puedeVerAlistamiento"
                                    :href="route('alistamiento.index')"
                                    :active="route().current('alistamiento.*')"
                                >
                                    <span class="inline-flex items-center gap-2">
                                        <span>Alistamiento</span>
                                        <span
                                            v-if="alistamientoPendientesCount > 0"
                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                        >
                                            {{ alistamientoPendientesCount }}
                                        </span>
                                    </span>
                                </ResponsiveNavLink>
                                <ResponsiveNavLink
                                    v-if="puedeVerBodega"
                                    :href="route('bodega.index')"
                                    :active="route().current('bodega.*')"
                                >
                                    <span class="inline-flex items-center gap-2">
                                        <span>Bodega</span>
                                        <span
                                            v-if="bodegaPendientesCount > 0"
                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                        >
                                            {{ bodegaPendientesCount }}
                                        </span>
                                    </span>
                                </ResponsiveNavLink>
                            </div>
                        </div>

                        <!-- Módulos Comerciales y Documentales -->
                        <ResponsiveNavLink
                            :href="route('validacion-documentos.index')"
                            :active="route().current('validacion-documentos.*')"
                        >
                            Documentos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="puedeVerMisVentas"
                            :href="route('mis-ventas.index')"
                            :active="route().current('mis-ventas.*')"
                        >
                            Mis Ventas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="puedeVerCompras"
                            :href="route('compras.index')"
                            :active="route().current('compras.*')"
                        >
                            <span class="inline-flex items-center gap-2">
                                <span>Compras</span>
                                <span
                                    v-if="comprasPendientesCount > 0"
                                    class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-red-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                >
                                    {{ comprasPendientesCount }}
                                </span>
                            </span>
                        </ResponsiveNavLink>

                        <!-- Administración desplegable en móvil -->
                        <div v-if="puedeVerAdministracion" class="border-t border-gray-100 pt-1">
                            <button
                                type="button"
                                @click="showingAdminResponsive = !showingAdminResponsive"
                                class="flex w-full items-center justify-between border-l-4 py-2 pe-4 ps-3 text-start text-base font-medium transition duration-150 ease-in-out focus:outline-none"
                                :class="
                                    administracionActiva
                                        ? 'border-indigo-400 bg-indigo-50 text-indigo-700'
                                        : 'border-transparent text-gray-600 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800'
                                "
                            >
                                <span>Administración</span>
                                <svg
                                    class="h-4 w-4 transition-transform"
                                    :class="{ 'rotate-180': showingAdminResponsive }"
                                    xmlns="http://www.w3.org/2000/svg"
                                    viewBox="0 0 20 20"
                                    fill="currentColor"
                                >
                                    <path
                                        fill-rule="evenodd"
                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                        clip-rule="evenodd"
                                    />
                                </svg>
                            </button>
                            <div v-show="showingAdminResponsive" class="space-y-1 bg-gray-50/70 ps-4">
                                <ResponsiveNavLink
                                    v-if="puedeVerCostosVehiculos"
                                    :href="route('costos-vehiculos.index')"
                                    :active="route().current('costos-vehiculos.*')"
                                >
                                    Pagos y Costos
                                </ResponsiveNavLink>
                                <ResponsiveNavLink
                                    v-if="puedeVerProveedores"
                                    :href="route('proveedores.index')"
                                    :active="route().current('proveedores.*')"
                                >
                                    Proveedores
                                </ResponsiveNavLink>
                                <ResponsiveNavLink
                                    v-if="esAdministrador"
                                    :href="route('usuarios.index')"
                                    :active="route().current('usuarios.*')"
                                >
                                    Usuarios
                                </ResponsiveNavLink>
                                <ResponsiveNavLink
                                    v-if="puedeVerCatalogos"
                                    :href="route('admin.catalogos.index')"
                                    :active="route().current('admin.catalogos.*')"
                                >
                                    Catálogos
                                </ResponsiveNavLink>
                            </div>
                        </div>
                        </template>
                    </div>

                    <!-- Responsive Settings Options -->
                    <div class="border-t border-gray-200 pb-1 pt-4">
                        <div class="px-4">
                            <div class="text-base font-medium text-gray-800">
                                {{ $page.props.auth.user.name }}
                            </div>
                            <div class="text-sm font-medium text-gray-500">
                                {{ $page.props.auth.user.email }}
                            </div>
                        </div>

                        <div class="mt-3 space-y-1">
                            <ResponsiveNavLink :href="route('profile.edit')">
                                Profile
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Log Out
                            </ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Page Heading -->
            <header class="bg-white shadow" v-if="$slots.header">
                <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page Content -->
            <main>
                <slot />
            </main>
        </div>
    </div>
</template>
