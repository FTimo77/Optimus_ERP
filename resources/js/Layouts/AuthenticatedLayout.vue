<script setup>
import { ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link } from '@inertiajs/vue3';

const showingNavigationDropdown = ref(false);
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
                                    v-if="$page.props.auth.roles?.includes('Compras') || $page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion')"
                                    :href="route('proveedores.index')"
                                    :active="route().current('proveedores.*')"
                                >
                                    Proveedores
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion') || $page.props.auth.roles?.includes('Contabilidad') || $page.props.auth.roles?.includes('Jefe de Patio') || $page.props.auth.permissions?.includes('ver reportes financieros')"
                                    :href="route('estadisticas.index')"
                                    :active="route().current('estadisticas.*')"
                                >
                                    Estadísticas
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.roles?.includes('Administrador')"
                                    :href="route('usuarios.index')"
                                    :active="route().current('usuarios.*')"
                                >
                                    Usuarios
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.roles?.includes('Administrador')"
                                    :href="route('admin.catalogos.index')"
                                    :active="route().current('admin.catalogos.*')"
                                >
                                    Catálogos
                                </NavLink>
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
                            v-if="$page.props.auth.roles?.includes('Compras') || $page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion')"
                            :href="route('proveedores.index')"
                            :active="route().current('proveedores.*')"
                        >
                            Proveedores
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.roles?.includes('Administrador') || $page.props.auth.roles?.includes('Administracion') || $page.props.auth.roles?.includes('Contabilidad') || $page.props.auth.roles?.includes('Jefe de Patio') || $page.props.auth.permissions?.includes('ver reportes financieros')"
                            :href="route('estadisticas.index')"
                            :active="route().current('estadisticas.*')"
                        >
                            Estadísticas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.roles?.includes('Administrador')"
                            :href="route('usuarios.index')"
                            :active="route().current('usuarios.*')"
                        >
                            Usuarios
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.roles?.includes('Administrador')"
                            :href="route('admin.catalogos.index')"
                            :active="route().current('admin.catalogos.*')"
                        >
                            Configuración / Catálogos
                        </ResponsiveNavLink>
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
