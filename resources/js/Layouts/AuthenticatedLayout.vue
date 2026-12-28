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
const showingAlistamientosResponsive = ref(false);
const showingOperacionesResponsive = ref(false);
const showingComercialResponsive = ref(false);
const showingContabilidadResponsive = ref(false);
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
        roles.value.includes('Vendedor') ||
        permissions.value.includes('ver reportes financieros'),
);

const puedeIngresarVehiculo = computed(
    () =>
        esAdministrador.value ||
        esAdministracion.value ||
        roles.value.includes('Vendedor') ||
        permissions.value.includes('ingresar vehiculo'),
);

const puedeVerDocumentos = computed(
    () =>
        esAdministrador.value ||
        esAdministracion.value ||
        roles.value.includes('Vendedor'),
);
const documentosPendientesCount = computed(
    () => Number(page.props.documentos_pendientes_count ?? 0),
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
const puedeVerAlistamientoInterno = computed(
    () =>
        roles.value.includes('Alistamiento Interno') ||
        esAdministrador.value ||
        permissions.value.includes('ver alistamiento interno'),
);
const puedeVerAlistamientoExterno = computed(
    () =>
        roles.value.includes('Alistamiento Externo') ||
        esAdministrador.value ||
        permissions.value.includes('ver alistamiento externo'),
);
const alistamientoPendientesCount = computed(
    () => Number(page.props.alistamiento_pendientes_count ?? 0),
);
const alistamientoInternoPendientesCount = computed(
    () => Number(page.props.alistamiento_interno_pendientes_count ?? page.props.alistamiento_interno_pendientes ?? 0),
);
const alistamientoExternoPendientesCount = computed(
    () => Number(page.props.alistamiento_externo_pendientes_count ?? page.props.alistamiento_externo_pendientes ?? 0),
);
const alistamientoServiciosPendientesCount = computed(
    () => Number(page.props.alistamiento_servicios_pendientes_count ?? 0),
);
const puedeVerAlistamientosGrupo = computed(
    () =>
        puedeVerAlistamiento.value ||
        puedeVerAlistamientoInterno.value ||
        puedeVerAlistamientoExterno.value,
);
const alistamientosTotalPendientesCount = computed(
    () =>
        (puedeVerAlistamiento.value ? alistamientoPendientesCount.value : 0) +
        (puedeVerAlistamientoInterno.value ? alistamientoInternoPendientesCount.value : 0) +
        (puedeVerAlistamientoExterno.value ? alistamientoExternoPendientesCount.value : 0),
);

const puedeVerBodega = computed(
    () =>
        roles.value.includes('Bodega') ||
        esAdministrador.value ||
        permissions.value.includes('ver bodega'),
);
const puedeVerUbicaciones = computed(
    () =>
        esAdministrador.value ||
        roles.value.includes('Jefe de Alistamiento') ||
        Boolean(page.props.auth?.user?.es_jefe_patio) ||
        roles.value.includes('Conductor') ||
        roles.value.includes('Vendedor'),
);
const bodegaPendientesCount = computed(
    () => Number(page.props.bodega_pendientes_count ?? 0),
);

const puedeVerCompras = computed(
    () => roles.value.includes('Compras') || esAdministrador.value,
);
const comprasPendientesCount = computed(
    () => Number(page.props.compras_pendientes_count ?? 0),
);

const puedeVerOperaciones = computed(
    () =>
        puedeVerConductor.value ||
        puedeVerBodega.value ||
        puedeVerCompras.value,
);
const operacionesPendientesCount = computed(
    () =>
        (puedeVerConductor.value ? conductorPendientesCount.value : 0) +
        (puedeVerBodega.value ? bodegaPendientesCount.value : 0) +
        (puedeVerCompras.value ? comprasPendientesCount.value : 0),
);

const puedeVerComercialYDocs = computed(
    () => puedeVerDocumentos.value || puedeVerMisVentas.value,
);
const comercialYDocsPendientesCount = computed(
    () => (puedeVerDocumentos.value ? documentosPendientesCount.value : 0),
);

const puedeVerProveedores = computed(
    () =>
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
        puedeVerCatalogos.value ||
        esAdministrador.value,
);

const tabActual = computed(() => {
    const url = String(page.url || '');
    const queryIndex = url.indexOf('?');
    if (queryIndex === -1) {
        return '';
    }
    return new URLSearchParams(url.slice(queryIndex + 1)).get('tab') || '';
});

const esSoloCompras = computed(
    () => roles.value.includes('Compras') && !esAdministrador.value && !esAdministracion.value,
);
const esSoloBodega = computed(
    () =>
        (roles.value.includes('Bodega') || permissions.value.includes('ver bodega')) &&
        !esAdministrador.value &&
        !esAdministracion.value,
);
const esSoloAlistamiento = computed(
    () =>
        (roles.value.includes('Alistamiento') || roles.value.includes('Jefe de Alistamiento')) &&
        !esAdministrador.value &&
        !esAdministracion.value,
);
const esSoloAlistamientoInterno = computed(
    () =>
        roles.value.includes('Alistamiento Interno') &&
        !esAdministrador.value &&
        !esAdministracion.value,
);
const esSoloAlistamientoExterno = computed(
    () =>
        roles.value.includes('Alistamiento Externo') &&
        !esAdministrador.value &&
        !esAdministracion.value,
);
const esRolDesglosado = computed(
    () =>
        esSoloCompras.value ||
        esSoloBodega.value ||
        esSoloAlistamiento.value ||
        esSoloAlistamientoInterno.value ||
        esSoloAlistamientoExterno.value,
);

const rutaLogoInicio = computed(() => {
    if (puedeVerEstadisticas.value) return route('estadisticas.index');
    if (esSoloCompras.value) return route('compras.index');
    if (esSoloBodega.value) return route('bodega.index');
    if (esSoloAlistamiento.value) return route('alistamiento.index');
    if (esSoloAlistamientoInterno.value && !esSoloAlistamientoExterno.value) {
        return route('alistamiento-interno.index');
    }
    if (esSoloAlistamientoExterno.value && !esSoloAlistamientoInterno.value) {
        return route('alistamiento-externo.index');
    }
    return route('dashboard');
});

// Lista plana ordenada de todos los módulos individuales accesibles (excluyendo Inicio/Estadísticas)
const modulosSecundariosVisibles = computed(() => {
    // Desglose directo en 1 clic para roles enfocados en 2 módulos (Compras, Bodega y Alistamiento)
    if (esSoloCompras.value) {
        return [
            {
                key: 'compras-pendientes',
                label: 'Requerimientos Pendientes',
                href: route('compras.index', { tab: 'pendientes' }),
                active: route().current('compras.*') && tabActual.value !== 'saldados',
                badgeCount: comprasPendientesCount.value,
                badgeClass: 'bg-red-600',
            },
            {
                key: 'compras-saldados',
                label: 'Historial / Saldados',
                href: route('compras.index', { tab: 'saldados' }),
                active: route().current('compras.*') && tabActual.value === 'saldados',
                badgeCount: 0,
                badgeClass: '',
            },
            {
                key: 'vehiculos-index',
                label: 'Inventario de Vehículos',
                href: route('vehiculos.index'),
                active: route().current('vehiculos.index'),
                badgeCount: 0,
                badgeClass: '',
            },
        ];
    }

    if (esSoloBodega.value) {
        return [
            {
                key: 'bodega-solicitudes',
                label: 'Recepción de Herramientas',
                href: route('bodega.index', { tab: 'solicitudes' }),
                active:
                    route().current('bodega.*') &&
                    (tabActual.value === '' ||
                        tabActual.value === 'solicitudes' ||
                        tabActual.value === 'recepciones_compra'),
                badgeCount: bodegaPendientesCount.value,
                badgeClass: 'bg-amber-600',
            },
            {
                key: 'bodega-inventario',
                label: 'Inventario de Bodega',
                href: route('bodega.index', { tab: 'inventario' }),
                active: route().current('bodega.*') && tabActual.value === 'inventario',
                badgeCount: 0,
                badgeClass: '',
            },
            {
                key: 'bodega-kardex',
                label: 'Kardex de Bodega',
                href: route('bodega.index', { tab: 'kardex' }),
                active: route().current('bodega.*') && tabActual.value === 'kardex',
                badgeCount: 0,
                badgeClass: '',
            },
            {
                key: 'vehiculos-index',
                label: 'Inventario de Vehículos',
                href: route('vehiculos.index'),
                active: route().current('vehiculos.index'),
                badgeCount: 0,
                badgeClass: '',
            },
        ];
    }

    if (esSoloAlistamiento.value) {
        const itemsAlist = [
            {
                key: 'alistamiento-panel',
                label: 'Panel de Vehículos',
                href: route('alistamiento.index', { tab: 'vehiculos' }),
                active:
                    route().current('alistamiento.*') &&
                    (tabActual.value === '' || tabActual.value === 'vehiculos'),
                badgeCount: alistamientoPendientesCount.value,
                badgeClass: 'bg-amber-500',
            },
            {
                key: 'alistamiento-servicios',
                label: 'Servicios Externos',
                href: route('alistamiento.index', { tab: 'servicios' }),
                active: route().current('alistamiento.*') && tabActual.value === 'servicios',
                badgeCount: alistamientoServiciosPendientesCount.value,
                badgeClass: 'bg-violet-600',
            },
            {
                key: 'alistamiento-patio',
                label: 'Listos para Patio (Etapa 4)',
                href: route('alistamiento.index', { tab: 'listos_patio' }),
                active: route().current('alistamiento.*') && tabActual.value === 'listos_patio',
                badgeCount: 0,
                badgeClass: '',
            },
            {
                key: 'vehiculos-index',
                label: 'Inventario de Vehículos',
                href: route('vehiculos.index'),
                active: route().current('vehiculos.index'),
                badgeCount: 0,
                badgeClass: '',
            },
        ];
        if (puedeVerUbicaciones.value) {
            itemsAlist.push({
                key: 'ubicaciones',
                label: 'Ubicaciones',
                href: route('ubicaciones.index'),
                active: route().current('ubicaciones.*'),
                badgeCount: 0,
                badgeClass: '',
            });
        }
        return itemsAlist;
    }

    const lista = [];

    if (puedeIngresarVehiculo.value) {
        lista.push({
            key: 'vehiculos-create',
            label: 'Ingresar Vehículo',
            href: route('vehiculos.create'),
            active: route().current('vehiculos.create'),
            badgeCount: 0,
            badgeClass: '',
        });
    }

    lista.push({
        key: 'vehiculos-index',
        label: 'Inventario',
        href: route('vehiculos.index'),
        active: route().current('vehiculos.index'),
        badgeCount: 0,
        badgeClass: '',
    });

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
    if (puedeVerAlistamientoInterno.value) {
        lista.push({
            key: 'alistamiento-interno',
            label: 'Alistamiento Interno',
            href: route('alistamiento-interno.index'),
            active: route().current('alistamiento-interno.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }
    if (puedeVerAlistamientoExterno.value) {
        lista.push({
            key: 'alistamiento-externo',
            label: 'Alistamiento Externo',
            href: route('alistamiento-externo.index'),
            active: route().current('alistamiento-externo.*'),
            badgeCount: 0,
            badgeClass: '',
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
    if (puedeVerUbicaciones.value) {
        lista.push({
            key: 'ubicaciones',
            label: 'Ubicaciones',
            href: route('ubicaciones.index'),
            active: route().current('ubicaciones.*'),
            badgeCount: 0,
            badgeClass: '',
        });
    }

    if (puedeVerDocumentos.value) {
        lista.push({
            key: 'validacion-documentos',
            label: 'Documentos',
            href: route('validacion-documentos.index'),
            active: route().current('validacion-documentos.*'),
            badgeCount: documentosPendientesCount.value,
            badgeClass: 'bg-amber-500',
        });
    }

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
const vehiculosActivo = computed(
    () => route().current('vehiculos.*') || route().current('ubicaciones.*'),
);
const alistamientosActivo = computed(
    () =>
        route().current('alistamiento.*') ||
        route().current('alistamiento-interno.*') ||
        route().current('alistamiento-externo.*'),
);
const operacionesActiva = computed(
    () =>
        route().current('conductor.*') ||
        route().current('bodega.*') ||
        route().current('compras.*'),
);
const comercialYDocsActivo = computed(
    () =>
        route().current('validacion-documentos.*') ||
        route().current('mis-ventas.*'),
);
const contabilidadActiva = computed(
    () =>
        route().current('contabilidad.*') ||
        route().current('costos-vehiculos.*') ||
        route().current('pagos-proveedores.*'),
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
            <nav class="border-b border-gray-100 bg-white">
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex items-center">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="rutaLogoInicio">
                                    <ApplicationLogo
                                        class="block h-24 w-auto fill-current text-gray-800"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links (Desktop) -->
                            <div
                                class="hidden h-16 items-stretch sm:-my-px sm:ms-3 sm:flex"
                                :class="usarMenuAgrupado ? 'space-x-1.5 xl:space-x-3' : 'space-x-3 lg:space-x-5'"
                            >
                                <!-- 1. Página Principal: Estadísticas (o Inicio si no tiene acceso a Estadísticas ni menú desglosado) -->
                                <NavLink
                                    v-if="puedeVerEstadisticas"
                                    :href="route('estadisticas.index')"
                                    :active="estadisticasActiva"
                                    class="whitespace-nowrap"
                                >
                                    Estadísticas
                                </NavLink>
                                <NavLink
                                    v-else-if="!esRolDesglosado"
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

                                    <!-- Dropdown: Contabilidad (modo plano) -->
                                    <div v-if="puedeVerCostosVehiculos" class="inline-flex items-center">
                                        <Dropdown align="left" width="56">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center whitespace-nowrap border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                    :class="
                                                        contabilidadActiva
                                                            ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                    "
                                                >
                                                    Contabilidad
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
                                                    :href="route('contabilidad.index')"
                                                    :class="route().current('contabilidad.index') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Libro Central (Facturas y Pagos)
                                                </DropdownLink>
                                                <DropdownLink
                                                    :href="route('costos-vehiculos.index')"
                                                    :class="route().current('costos-vehiculos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Costos por Vehículo
                                                </DropdownLink>
                                                <DropdownLink
                                                    :href="route('pagos-proveedores.index')"
                                                    :class="route().current('pagos-proveedores.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Pago a Proveedores y Lotes
                                                </DropdownLink>
                                                <DropdownLink
                                                    :href="route('contabilidad.configuracion')"
                                                    :class="route().current('contabilidad.configuracion') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Config. IVA y Retenciones
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>
                                </template>

                                <!-- MODO AGRUPADO: roles con muchos módulos (> 6 adicionales, ej. Administrador) en bloques compactos -->
                                <template v-else>
                                    <!-- 2. Dropdown: Vehículos (Ingreso, Inventario, Ubicaciones) -->
                                    <div class="inline-flex items-center">
                                        <Dropdown align="left" width="56">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center gap-1 whitespace-nowrap border-b-2 px-2 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                    :class="
                                                        vehiculosActivo
                                                            ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                    "
                                                >
                                                    <span>Vehículos</span>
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
                                                <DropdownLink
                                                    v-if="puedeVerUbicaciones"
                                                    :href="route('ubicaciones.index')"
                                                    :class="route().current('ubicaciones.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Ubicaciones / Movimientos
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>

                                    <!-- 3. Dropdown unificado: Alistamientos (General, Interno, Externo) -->
                                    <div v-if="puedeVerAlistamientosGrupo" class="inline-flex items-center">
                                        <Dropdown align="left" width="60">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center gap-1.5 whitespace-nowrap border-b-2 px-2 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                    :class="
                                                        alistamientosActivo
                                                            ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                    "
                                                >
                                                    <span>Alistamientos</span>
                                                    <span
                                                        v-if="alistamientosTotalPendientesCount > 0"
                                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                    >
                                                        {{ alistamientosTotalPendientesCount }}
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
                                                    v-if="puedeVerAlistamiento"
                                                    :href="route('alistamiento.index')"
                                                    :class="route().current('alistamiento.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    <span class="flex items-center justify-between gap-2">
                                                        <span>Alistamiento General (4 Etapas)</span>
                                                        <span
                                                            v-if="alistamientoPendientesCount > 0"
                                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                        >
                                                            {{ alistamientoPendientesCount }}
                                                        </span>
                                                    </span>
                                                </DropdownLink>
                                                <DropdownLink
                                                    v-if="puedeVerAlistamientoInterno"
                                                    :href="route('alistamiento-interno.index')"
                                                    :class="route().current('alistamiento-interno.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    <span class="flex items-center justify-between gap-2">
                                                        <span>Alistamiento Interno</span>
                                                        <span
                                                            v-if="alistamientoInternoPendientesCount > 0"
                                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-indigo-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                        >
                                                            {{ alistamientoInternoPendientesCount }}
                                                        </span>
                                                    </span>
                                                </DropdownLink>
                                                <DropdownLink
                                                    v-if="puedeVerAlistamientoExterno"
                                                    :href="route('alistamiento-externo.index')"
                                                    :class="route().current('alistamiento-externo.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    <span class="flex items-center justify-between gap-2">
                                                        <span>Alistamiento Externo</span>
                                                        <span
                                                            v-if="alistamientoExternoPendientesCount > 0"
                                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-emerald-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                        >
                                                            {{ alistamientoExternoPendientesCount }}
                                                        </span>
                                                    </span>
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>

                                    <!-- 4. Dropdown: Operaciones (Conductor, Bodega, Compras) -->
                                    <div v-if="puedeVerOperaciones" class="inline-flex items-center">
                                        <Dropdown align="left" width="52">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center gap-1.5 whitespace-nowrap border-b-2 px-2 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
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
                                                <DropdownLink
                                                    v-if="puedeVerCompras"
                                                    :href="route('compras.index')"
                                                    :class="route().current('compras.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    <span class="flex items-center justify-between gap-2">
                                                        <span>Compras</span>
                                                        <span
                                                            v-if="comprasPendientesCount > 0"
                                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-red-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                        >
                                                            {{ comprasPendientesCount }}
                                                        </span>
                                                    </span>
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>

                                    <!-- 5. Dropdown: Comercial y Docs (Documentos, Mis Ventas) -->
                                    <div v-if="puedeVerComercialYDocs" class="inline-flex items-center">
                                        <Dropdown align="left" width="56">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center gap-1.5 whitespace-nowrap border-b-2 px-2 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                    :class="
                                                        comercialYDocsActivo
                                                            ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                    "
                                                >
                                                    <span>Comercial y Docs</span>
                                                    <span
                                                        v-if="comercialYDocsPendientesCount > 0"
                                                        class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                    >
                                                        {{ comercialYDocsPendientesCount }}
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
                                                    v-if="puedeVerDocumentos"
                                                    :href="route('validacion-documentos.index')"
                                                    :class="route().current('validacion-documentos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    <span class="flex items-center justify-between gap-2">
                                                        <span>Documentos (Validación)</span>
                                                        <span
                                                            v-if="documentosPendientesCount > 0"
                                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                                        >
                                                            {{ documentosPendientesCount }}
                                                        </span>
                                                    </span>
                                                </DropdownLink>
                                                <DropdownLink
                                                    v-if="puedeVerMisVentas"
                                                    :href="route('mis-ventas.index')"
                                                    :class="route().current('mis-ventas.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Mis Ventas
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>

                                    <!-- 6. Dropdown: Contabilidad -->
                                    <div v-if="puedeVerCostosVehiculos" class="inline-flex items-center">
                                        <Dropdown align="left" width="56">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center gap-1 whitespace-nowrap border-b-2 px-2 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                    :class="
                                                        contabilidadActiva
                                                            ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                    "
                                                >
                                                    <span>Contabilidad</span>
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
                                                    :href="route('contabilidad.index')"
                                                    :class="route().current('contabilidad.index') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Libro Central (Facturas y Pagos)
                                                </DropdownLink>
                                                <DropdownLink
                                                    :href="route('costos-vehiculos.index')"
                                                    :class="route().current('costos-vehiculos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Costos por Vehículo
                                                </DropdownLink>
                                                <DropdownLink
                                                    :href="route('pagos-proveedores.index')"
                                                    :class="route().current('pagos-proveedores.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Pago a Proveedores y Lotes
                                                </DropdownLink>
                                                <DropdownLink
                                                    :href="route('contabilidad.configuracion')"
                                                    :class="route().current('contabilidad.configuracion') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Config. IVA y Retenciones
                                                </DropdownLink>
                                            </template>
                                        </Dropdown>
                                    </div>

                                    <!-- 7. Dropdown: Administración / Config. -->
                                    <div v-if="puedeVerAdministracion" class="inline-flex items-center">
                                        <Dropdown align="right" width="48">
                                            <template #trigger>
                                                <button
                                                    type="button"
                                                    class="inline-flex h-16 items-center gap-1 whitespace-nowrap border-b-2 px-2 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none"
                                                    :class="
                                                        administracionActiva
                                                            ? 'border-indigo-400 text-gray-900 focus:border-indigo-700'
                                                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700'
                                                    "
                                                >
                                                    <span>Administración</span>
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
                                                    v-if="puedeVerProveedores"
                                                    :href="route('proveedores.index')"
                                                    :class="route().current('proveedores.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Proveedores
                                                </DropdownLink>
                                                <DropdownLink
                                                    v-if="puedeVerCatalogos"
                                                    :href="route('admin.catalogos.index')"
                                                    :class="route().current('admin.catalogos.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Catálogos
                                                </DropdownLink>
                                                <DropdownLink
                                                    v-if="esAdministrador"
                                                    :href="route('usuarios.index')"
                                                    :class="route().current('usuarios.*') ? 'bg-gray-100 font-semibold text-gray-900' : ''"
                                                >
                                                    Usuarios y Roles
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
                            v-else-if="!esRolDesglosado"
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
                                    <ResponsiveNavLink
                                        v-if="puedeVerUbicaciones"
                                        :href="route('ubicaciones.index')"
                                        :active="route().current('ubicaciones.*')"
                                    >
                                        Ubicaciones / Movimientos
                                    </ResponsiveNavLink>
                                </div>
                            </div>

                            <!-- Sección Alistamientos (Unificada) -->
                            <div v-if="puedeVerAlistamientosGrupo" class="border-t border-gray-100 pt-1">
                                <button
                                    type="button"
                                    @click="showingAlistamientosResponsive = !showingAlistamientosResponsive"
                                    class="flex w-full items-center justify-between border-l-4 py-2 pe-4 ps-3 text-start text-base font-medium transition duration-150 ease-in-out focus:outline-none"
                                    :class="
                                        alistamientosActivo
                                            ? 'border-indigo-400 bg-indigo-50 text-indigo-700'
                                            : 'border-transparent text-gray-600 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800'
                                    "
                                >
                                    <span class="inline-flex items-center gap-2">
                                        <span>Alistamientos</span>
                                        <span
                                            v-if="alistamientosTotalPendientesCount > 0"
                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                        >
                                            {{ alistamientosTotalPendientesCount }}
                                        </span>
                                    </span>
                                    <svg
                                        class="h-4 w-4 transition-transform"
                                        :class="{ 'rotate-180': showingAlistamientosResponsive }"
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
                                <div v-show="showingAlistamientosResponsive" class="space-y-1 bg-gray-50/70 ps-4">
                                    <ResponsiveNavLink
                                        v-if="puedeVerAlistamiento"
                                        :href="route('alistamiento.index')"
                                        :active="route().current('alistamiento.*')"
                                    >
                                        <span class="inline-flex items-center gap-2">
                                            <span>Alistamiento General (4 Etapas)</span>
                                            <span
                                                v-if="alistamientoPendientesCount > 0"
                                                class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                            >
                                                {{ alistamientoPendientesCount }}
                                            </span>
                                        </span>
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        v-if="puedeVerAlistamientoInterno"
                                        :href="route('alistamiento-interno.index')"
                                        :active="route().current('alistamiento-interno.*')"
                                    >
                                        <span class="inline-flex items-center gap-2">
                                            <span>Alistamiento Interno</span>
                                            <span
                                                v-if="alistamientoInternoPendientesCount > 0"
                                                class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-indigo-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                            >
                                                {{ alistamientoInternoPendientesCount }}
                                            </span>
                                        </span>
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        v-if="puedeVerAlistamientoExterno"
                                        :href="route('alistamiento-externo.index')"
                                        :active="route().current('alistamiento-externo.*')"
                                    >
                                        <span class="inline-flex items-center gap-2">
                                            <span>Alistamiento Externo</span>
                                            <span
                                                v-if="alistamientoExternoPendientesCount > 0"
                                                class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-emerald-600 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                            >
                                                {{ alistamientoExternoPendientesCount }}
                                            </span>
                                        </span>
                                    </ResponsiveNavLink>
                                </div>
                            </div>

                            <!-- Sección Operaciones (Conductor, Bodega, Compras) -->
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
                                </div>
                            </div>

                            <!-- Sección Comercial y Docs -->
                            <div v-if="puedeVerComercialYDocs" class="border-t border-gray-100 pt-1">
                                <button
                                    type="button"
                                    @click="showingComercialResponsive = !showingComercialResponsive"
                                    class="flex w-full items-center justify-between border-l-4 py-2 pe-4 ps-3 text-start text-base font-medium transition duration-150 ease-in-out focus:outline-none"
                                    :class="
                                        comercialYDocsActivo
                                            ? 'border-indigo-400 bg-indigo-50 text-indigo-700'
                                            : 'border-transparent text-gray-600 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800'
                                    "
                                >
                                    <span class="inline-flex items-center gap-2">
                                        <span>Comercial y Docs</span>
                                        <span
                                            v-if="comercialYDocsPendientesCount > 0"
                                            class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                        >
                                            {{ comercialYDocsPendientesCount }}
                                        </span>
                                    </span>
                                    <svg
                                        class="h-4 w-4 transition-transform"
                                        :class="{ 'rotate-180': showingComercialResponsive }"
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
                                <div v-show="showingComercialResponsive" class="space-y-1 bg-gray-50/70 ps-4">
                                    <ResponsiveNavLink
                                        v-if="puedeVerDocumentos"
                                        :href="route('validacion-documentos.index')"
                                        :active="route().current('validacion-documentos.*')"
                                    >
                                        <span class="inline-flex items-center gap-2">
                                            <span>Documentos (Validación)</span>
                                            <span
                                                v-if="documentosPendientesCount > 0"
                                                class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold leading-none text-white"
                                            >
                                                {{ documentosPendientesCount }}
                                            </span>
                                        </span>
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        v-if="puedeVerMisVentas"
                                        :href="route('mis-ventas.index')"
                                        :active="route().current('mis-ventas.*')"
                                    >
                                        Mis Ventas
                                    </ResponsiveNavLink>
                                </div>
                            </div>

                            <!-- Contabilidad desplegable en móvil -->
                            <div v-if="puedeVerCostosVehiculos" class="border-t border-gray-100 pt-1">
                                <button
                                    type="button"
                                    @click="showingContabilidadResponsive = !showingContabilidadResponsive"
                                    class="flex w-full items-center justify-between border-l-4 py-2 pe-4 ps-3 text-start text-base font-medium transition duration-150 ease-in-out focus:outline-none"
                                    :class="
                                        contabilidadActiva
                                            ? 'border-indigo-400 bg-indigo-50 text-indigo-700'
                                            : 'border-transparent text-gray-600 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800'
                                    "
                                >
                                    <span>Contabilidad</span>
                                    <svg
                                        class="h-4 w-4 transition-transform"
                                        :class="{ 'rotate-180': showingContabilidadResponsive }"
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
                                <div v-show="showingContabilidadResponsive" class="space-y-1 bg-gray-50/70 ps-4">
                                    <ResponsiveNavLink
                                        :href="route('contabilidad.index')"
                                        :active="route().current('contabilidad.index')"
                                    >
                                        Libro Central (Facturas y Pagos)
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        :href="route('costos-vehiculos.index')"
                                        :active="route().current('costos-vehiculos.*')"
                                    >
                                        Costos por Vehículo
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        :href="route('pagos-proveedores.index')"
                                        :active="route().current('pagos-proveedores.*')"
                                    >
                                        Pago a Proveedores y Lotes
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        :href="route('contabilidad.configuracion')"
                                        :active="route().current('contabilidad.configuracion')"
                                    >
                                        Config. IVA y Retenciones
                                    </ResponsiveNavLink>
                                </div>
                            </div>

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
                                        v-if="puedeVerCatalogos"
                                        :href="route('admin.catalogos.index')"
                                        :active="route().current('admin.catalogos.*')"
                                    >
                                        Catálogos
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink
                                        v-if="esAdministrador"
                                        :href="route('usuarios.index')"
                                        :active="route().current('usuarios.*')"
                                    >
                                        Usuarios y Roles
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
