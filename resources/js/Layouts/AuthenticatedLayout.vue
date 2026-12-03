<script setup>
import { computed, ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();
const showingNavigationDropdown = ref(false);
const showingAdminResponsive = ref(false);

const roles = computed(() => page.props.auth?.roles ?? []);
const esAdministrador = computed(() => roles.value.includes('Administrador'));
const puedeVerProveedores = computed(
    () =>
        roles.value.includes('Compras') ||
        roles.value.includes('Administrador') ||
        roles.value.includes('Administracion'),
);
const puedeVerAdministracion = computed(
    () => puedeVerProveedores.value || esAdministrador.value,
);
const administracionActiva = computed(
    () =>
        route().current('proveedores.*') ||
        route().current('usuarios.*') ||
        route().current('admin.catalogos.*'),
);
</script>

<template>
    <div>
        <div class="min-h-screen bg-gray-100">
            <nav
                class="border-b border-gray-100 bg-white"
            >
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="route('dashboard')">
                                    <ApplicationLogo
                                        class="block h-24 w-auto fill-current text-gray-800"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links -->
                            <div
                                class="hidden space-x-8 sm:-my-px sm:ms-10 sm:flex"
                            >
                                <NavLink
                                    :href="route('dashboard')"
                                    :active="route().current('dashboard')"
                                >
                                    Página Principal
                                </NavLink>

                                <!-- CREAR VEHÍCULO -->
                                <NavLink 
                                    :href="route('vehiculos.create')" 
                                    :active="route().current('vehiculos.create')"
                                    >
                                    Ingresar Vehículo
                                </NavLink>
                                <!-- CONSULTAR VEHÍCULO -->
                                <NavLink 
                                    :href="route('vehiculos.index')"
                                    :active="route().current('vehiculos.index')"
                                    >
                                    Inventario de Vehículos
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.roles?.includes('Vendedor') || $page.props.auth.roles?.includes('Jefe de Patio') || $page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion') || $page.props.auth.permissions?.includes('vender vehiculo')"
                                    :href="route('mis-ventas.index')"
                                    :active="route().current('mis-ventas.*')"
                                >
                                    Mis Ventas
                                </NavLink>
                                <NavLink
                                    :href="route('validacion-documentos.index')"
                                    :active="route().current('validacion-documentos.*')"
                                >
                                    Validación de documentos
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion') || $page.props.auth.roles?.includes('Contabilidad') || $page.props.auth.roles?.includes('Jefe de Patio') || $page.props.auth.permissions?.includes('ver reportes financieros')"
                                    :href="route('estadisticas.index')"
                                    :active="route().current('estadisticas.*')"
                                >
                                    Estadísticas
                                </NavLink>

                                <!-- Menú desplegable Administración -->
                                <div
                                    v-if="puedeVerAdministracion"
                                    class="inline-flex items-center"
                                >
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button
                                                type="button"
                                                class="inline-flex h-16 items-center border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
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
                                                v-if="esAdministrador"
                                                :href="route('admin.catalogos.index')"
                                                :class="route().current('admin.catalogos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                            >
                                                Catálogos
                                            </DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>
                            </div>
                        </div>

                        <div class="hidden sm:ms-6 sm:flex sm:items-center">
                            <!-- Settings Dropdown -->
                            <div class="relative ms-3">
                                <Dropdown align="right" width="48">
                                    <template #trigger>
                                        <span class="inline-flex rounded-md">
                                            <button
                                                type="button"
                                                class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none"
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
                                        <DropdownLink
                                            :href="route('profile.edit')"
                                        >
                                            Perfil
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('logout')"
                                            method="post"
                                            as="button"
                                        >
                                            Cerrar Sesión
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Hamburger -->
                        <div class="-me-2 flex items-center sm:hidden">
                            <button
                                @click="
                                    showingNavigationDropdown =
                                        !showingNavigationDropdown
                                "
                                class="inline-flex items-center justify-center rounded-md p-2 text-gray-400 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-500 focus:bg-gray-100 focus:text-gray-500 focus:outline-none"
                            >
                                <svg
                                    class="h-6 w-6"
                                    stroke="currentColor"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        :class="{
                                            hidden: showingNavigationDropdown,
                                            'inline-flex':
                                                !showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{
                                            hidden: !showingNavigationDropdown,
                                            'inline-flex':
                                                showingNavigationDropdown,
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

                <!-- Responsive Navigation Menu -->
                <div
                    :class="{
                        block: showingNavigationDropdown,
                        hidden: !showingNavigationDropdown,
                    }"
                    class="sm:hidden"
                >
                    <div class="space-y-1 pb-3 pt-2">
                        <ResponsiveNavLink
                            :href="route('dashboard')"
                            :active="route().current('dashboard')"
                        >
                            Página Principal
                        </ResponsiveNavLink>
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
                        <ResponsiveNavLink
                            v-if="$page.props.auth.roles?.includes('Vendedor') || $page.props.auth.roles?.includes('Jefe de Patio') || $page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion') || $page.props.auth.permissions?.includes('vender vehiculo')"
                            :href="route('mis-ventas.index')"
                            :active="route().current('mis-ventas.*')"
                        >
                            Mis Ventas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            :href="route('validacion-documentos.index')"
                            :active="route().current('validacion-documentos.*')"
                        >
                            Validación de documentos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion') || $page.props.auth.roles?.includes('Contabilidad') || $page.props.auth.roles?.includes('Jefe de Patio') || $page.props.auth.permissions?.includes('ver reportes financieros')"
                            :href="route('estadisticas.index')"
                            :active="route().current('estadisticas.*')"
                        >
                            Estadísticas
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
                                    v-if="esAdministrador"
                                    :href="route('admin.catalogos.index')"
                                    :active="route().current('admin.catalogos.*')"
                                >
                                    Catálogos
                                </ResponsiveNavLink>
                            </div>
                        </div>
                    </div>

                    <!-- Responsive Settings Options -->
                    <div
                        class="border-t border-gray-200 pb-1 pt-4"
                    >
                        <div class="px-4">
                            <div
                                class="text-base font-medium text-gray-800"
                            >
                                {{ $page.props.auth.user.name }}
                            </div>
                            <div class="text-sm font-medium text-gray-500">
                                {{ $page.props.auth.user.email }}
                            </div>
                        </div>

                        <div class="mt-3 space-y-1">
                            <ResponsiveNavLink :href="route('profile.edit')">
                                Perfil
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Cerrar Sesión
                            </ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Page Heading -->
            <header
                class="bg-white shadow"
                v-if="$slots.header"
            >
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
