<script setup>
import CatalogoCombobox from '@/Components/CatalogoCombobox.vue';
import EscanerAuditoriaMatricula from '@/Components/EscanerAuditoriaMatricula.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';

// 1. Catálogos iniciales que envía Laravel
const props = defineProps({
    marcas: Array,
    clases: Array,
    paises: Array,
    colores: Array,
    tiposVehiculo: {
        type: Array,
        default: () => [],
    },
    servicios: {
        type: Array,
        default: () => [],
    },
    combustibles: Array,
    transmisiones: Array,
    proveedores: {
        type: Array,
        default: () => [],
    },
    success: String,
});

// 2. Copias reactivas de los catálogos (por si el buscador agrega una marca, color o país nuevo en vivo)
const listaMarcas = ref([...props.marcas]);
const listaClases = ref([...props.clases]);
const listaPaises = ref([...props.paises]);
const listaColores = ref([...props.colores]);
const listaTiposVehiculo = ref([...props.tiposVehiculo]);
const listaServicios = ref([...props.servicios]);
const listaCombustibles = ref([...(props.combustibles || [])]);
const listaTransmisiones = ref([...(props.transmisiones || [])]);
const imagenesInput = ref(null);

// 3. Estado del buscador por placa
const cargandoPlaca = ref(false);
const mensajePlaca = ref('');
const tipoMensaje = ref(''); // 'exito' o 'error'
const categoriaSeleccionada = ref('');

// 4. Formulario conectado con las columnas de tu modelo Vehiculo.php
const form = useForm({
    id_vehiculo: '',
    categoria_ingreso: '',
    validacion_id: null,
    comentario_solicitud: '',
    ultima_fecha_revision: '',
    fecha_caducidad_revision: '',
    lugar_revision: '',
    documento_matricula: null,
    id_marca: '',
    nombre_marca_nuevo: '',
    marca_nombre: '',
    id_clase: '',
    nombre_clase_nuevo: '',
    id_pais: '',
    nombre_pais_nuevo: '',
    id_color: '',
    nombre_color_nuevo: '',
    color_nombre: '',
    id_tipo_combustible: '',
    id_transmision: '',
    id_proveedor: '',
    es_ingreso_lote: true,
    lugar_retiro: '',
    cantidad_llaves_confirmadas: 0,
    modelo: '',
    anio: new Date().getFullYear(),
    motor: '',
    chasis: '',
    cilindraje: '',
    servicio: '',
    tipo_vehiculo: '',
    costo_adquisicion: '',
    tiene_descuento_multas: false,
    descuento_multas: '',
    forma_pago: '',
    imagenes: [],
});

const proveedorSeleccionado = computed(() =>
    (props.proveedores || []).find((p) => Number(p.id_proveedor) === Number(form.id_proveedor)) || null,
);

const lugaresRetiroProveedor = computed(() => {
    const lugares = proveedorSeleccionado.value?.lugares_retiro;
    if (!Array.isArray(lugares)) {
        return [];
    }

    return lugares
        .map((l) => String(l ?? '').trim())
        .filter((l) => l.length > 0);
});

watch(
    () => form.id_proveedor,
    () => {
        const opciones = lugaresRetiroProveedor.value;
        if (!opciones.includes(form.lugar_retiro)) {
            form.lugar_retiro = opciones.length === 1 ? opciones[0] : '';
        }
    },
);

const erroresImagenes = computed(() =>
    Object.entries(form.errors)
        .filter(([campo]) => campo.startsWith('imagenes.'))
        .map(([, error]) => error),
);

const placaAuditada = computed(() =>
    (resultadoAuditoria.value?.datos_oficiales?.placa || form.id_vehiculo || '')
        .toUpperCase()
        .replace(/[^A-Z0-9]/g, ''),
);

const cedulaAuditada = computed(() =>
    String(
        resultadoAuditoria.value?.fiscalia_cedula?.cedula
        || resultadoAuditoria.value?.supa?.cedula
        || resultadoAuditoria.value?.satje?.cedula
        || resultadoAuditoria.value?.datos_oficiales?.identificacion_propietario
        || '',
    ).trim(),
);

const toastPortalAuditoria = ref('');
let timerToastPortal = null;

onBeforeUnmount(() => {
    if (timerToastPortal) {
        clearTimeout(timerToastPortal);
    }
});

const urlsVerificacionManual = computed(() => {
    const placa = placaAuditada.value;

    return {
        multas: placa
            ? `https://multas.autority.io/fines?type=PLA&value=${encodeURIComponent(placa)}&entity=`
            : 'https://multas.autority.io/',
        autority: placa
            ? `https://multas.autority.io/fines?type=PLA&value=${encodeURIComponent(placa)}&entity=`
            : 'https://multas.autority.io/',
        sri: 'https://srienlinea.sri.gob.ec/sri-en-linea/SriVehiculosWeb/ConsultaValoresPagarVehiculo/Consultas/consultaRubros',
        propietarios: 'https://srienlinea.sri.gob.ec/sri-en-linea/SriVehiculosWeb/ConsultaValoresPagarVehiculo/Consultas/consultaRubros',
        amt: 'https://web.amt.gob.ec/web/valoresPagar/#/home',
        cte: 'https://servicios.axiscloud.ec/AutoServicio/inicio.jsp?ps_empresa=16&ps_accion=P55',
        atm: 'https://consultas.atm.gob.ec/PortalWEB/paginas/clientes/clp_criterio_consulta.jsp',
        fiscalia: 'https://www.fiscalia.gob.ec/accesibilidad/consulta-de-noticias-del-delito/',
        fiscalia_cedula: 'https://www.fiscalia.gob.ec/accesibilidad/consulta-de-noticias-del-delito/',
        supa: 'https://supa.funcionjudicial.gob.ec/pensiones/publico/consulta.jsf',
        satje: 'https://procesosjudiciales.funcionjudicial.gob.ec/busqueda',
        axis: 'https://servicios.axiscloud.ec/',
    };
});

const abrirPortalVerificacion = (tipoModulo, placa = null, cedula = null) => {
    const url = urlsVerificacionManual.value[tipoModulo] || urlsVerificacionManual.value.axis;
    const usaCedula = ['fiscalia_cedula', 'supa', 'satje'].includes(tipoModulo);
    const valorCopiar = String(
        usaCedula
            ? (cedula ?? cedulaAuditada.value)
            : (placa ?? placaAuditada.value),
    ).trim();
    const etiqueta = usaCedula ? 'Cédula' : 'Placa';

    if (valorCopiar && valorCopiar !== 'No detectada' && valorCopiar !== 'No disponible') {
        if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(valorCopiar).catch(() => {});
        }
        toastPortalAuditoria.value = `✓ ${etiqueta} ${valorCopiar} copiada — abriendo portal...`;
    } else {
        toastPortalAuditoria.value = '↗ Abriendo portal oficial en nueva pestaña...';
    }

    if (timerToastPortal) {
        clearTimeout(timerToastPortal);
    }
    timerToastPortal = setTimeout(() => {
        toastPortalAuditoria.value = '';
    }, 3200);

    if (typeof window !== 'undefined' && url) {
        window.open(url, '_blank', 'noopener,noreferrer');
    }
};

const abrirVerificacionManual = (servicio) => {
    abrirPortalVerificacion(servicio);
};

const fuentesMultasDirectas = computed(() => {
    if (!resultadoAuditoria.value) {
        return [];
    }

    return [
        { key: 'amt', titulo: 'AMT (Quito)', data: resultadoAuditoria.value.amt },
        { key: 'cte', titulo: 'CTE (Comisión de Tránsito)', data: resultadoAuditoria.value.cte },
        { key: 'atm', titulo: 'ATM (Guayaquil)', data: resultadoAuditoria.value.atm },
    ];
});

const esNoRegistradoAmt = (fuente) => {
    if (fuente?.key !== 'amt' || !fuente?.data) {
        return false;
    }
    if (fuente.data.no_registrado_amt === true) {
        return true;
    }
    const msg = String(fuente.data.message || fuente.data.mensaje || fuente.data.error || '');
    return String(fuente.data.codRetorno || '') === '0002'
        || /no se encontr[oó] veh[ií]culo/i.test(msg);
};

// 5. Función que consulta la placa en segundo plano
const buscarPorPlaca = async () => {
    if (!form.id_vehiculo.trim()) {
        tipoMensaje.value = 'error';
        mensajePlaca.value = 'Por favor escribe un número de placa primero.';
        return;
    }

    cargandoPlaca.value = true;
    mensajePlaca.value = '';

    try {
        const res = await axios.post(route('vehiculos.consultar.axis'), {
            placa: form.id_vehiculo,
        });

        if (res.data.success) {
            const v = res.data.vehiculo;

            // Actualizamos las listas de los <select> por si se creó una marca/color/país nuevo
            listaMarcas.value = res.data.catalogos.marcas;
            listaPaises.value = res.data.catalogos.paises;
            listaColores.value = res.data.catalogos.colores;
            listaClases.value = res.data.catalogos.clases;
            if (Array.isArray(res.data.catalogos.tipos_vehiculo)) {
                listaTiposVehiculo.value = res.data.catalogos.tipos_vehiculo;
            }
            if (Array.isArray(res.data.catalogos.servicios)) {
                listaServicios.value = res.data.catalogos.servicios;
            }
            if (Array.isArray(res.data.catalogos.combustibles)) {
                listaCombustibles.value = res.data.catalogos.combustibles;
            }
            if (Array.isArray(res.data.catalogos.transmisiones)) {
                listaTransmisiones.value = res.data.catalogos.transmisiones;
            }

            // Rellenamos automáticamente los campos del formulario
            if (v.chasis) form.chasis = v.chasis;
            if (v.motor) form.motor = v.motor;
            if (v.modelo) form.modelo = v.modelo;
            if (v.anio) form.anio = v.anio;
            if (v.cilindraje) form.cilindraje = String(v.cilindraje);
            if (v.id_tipo_combustible) form.id_tipo_combustible = v.id_tipo_combustible;
            if (v.id_transmision) form.id_transmision = v.id_transmision;
            if (v.id_marca) {
                form.id_marca = v.id_marca;
                const marcaEncontrada = listaMarcas.value.find(
                    (m) => String(m.id_marca) === String(v.id_marca),
                );
                if (marcaEncontrada) form.marca_nombre = marcaEncontrada.nombre;
            }
            if (v.id_pais) form.id_pais = v.id_pais;
            if (v.id_color) {
                form.id_color = v.id_color;
                const colorEncontrado = listaColores.value.find(
                    (c) => String(c.id_color) === String(v.id_color),
                );
                if (colorEncontrado) form.color_nombre = colorEncontrado.nombre;
            }
            if (v.id_clase) form.id_clase = v.id_clase;
            if (v.servicio) form.servicio = v.servicio;
            if (v.tipo_vehiculo) form.tipo_vehiculo = v.tipo_vehiculo;
            if (v.fecha_caducidad_revision) form.fecha_caducidad_revision = v.fecha_caducidad_revision;

            tipoMensaje.value = 'exito';
            mensajePlaca.value = '¡Datos del vehículo cargados automáticamente! Puedes editar o completar cualquier campo.';
        }
    } catch (error) {
        tipoMensaje.value = 'error';
        mensajePlaca.value = error.response?.data?.message
            || 'No se encontraron datos para esta placa. Edición manual habilitada para que completes los campos.';
    } finally {
        cargandoPlaca.value = false;
    }
};

const excedeCostoAdquisicion = computed(() => (
    categoriaSeleccionada.value === 'particular'
    && Boolean(form.tiene_descuento_multas)
    && form.descuento_multas !== ''
    && form.descuento_multas !== null
    && Number(form.descuento_multas) > Number(form.costo_adquisicion || 0)
));

// 6. Envío del formulario a MySQL
const enviarFormulario = () => {
    if (excedeCostoAdquisicion.value) {
        form.setError(
            'descuento_multas',
            `El descuento por multas no puede ser mayor al costo de adquisición ($${Number(form.costo_adquisicion || 0).toFixed(2)}).`,
        );
        return;
    }

    form.categoria_ingreso = categoriaSeleccionada.value || 'particular';
    if (form.categoria_ingreso === 'empresa') {
        form.forma_pago = '';
    }
    form.post(route('vehiculos.store'), {
        onSuccess: () => {
            form.reset();
            form.categoria_ingreso = categoriaSeleccionada.value;
            if (imagenesInput.value) {
                imagenesInput.value.value = '';
            }
            if (escanerRef.value) {
                escanerRef.value.reset();
            }
            mensajePlaca.value = '';
            resultadoAuditoria.value = null;
            camposAxisPendientes.value = [];
            errorAuditoria.value = '';
            puedeEnviarRevisionManual.value = false;
            modoIngresoManual.value = false;
        },
    });
};

const escanerRef = ref(null);
const resultadoAuditoria = ref(null);
const errorAuditoria = ref('');
const puedeEnviarRevisionManual = ref(false);
const modoIngresoManual = ref(false);
const camposAxisPendientes = ref([]);
const camposAxisFormulario = [
    { key: 'id_vehiculo', label: 'Placa', field: 'placa' },
    { key: 'id_marca', label: 'Marca', field: 'marca' },
    { key: 'id_clase', label: 'Clase', field: 'clase' },
    { key: 'id_pais', label: 'País', field: 'pais' },
    { key: 'id_color', label: 'Color', field: 'color' },
    { key: 'modelo', label: 'Modelo', field: 'modelo' },
    { key: 'anio', label: 'Año de fabricación', field: 'anio' },
    { key: 'motor', label: 'Motor', field: 'motor' },
    { key: 'chasis', label: 'Chasis (VIN)', field: 'chasis' },
    { key: 'cilindraje', label: 'Cilindraje', field: 'cilindraje' },
];
const camposAxisParaCompletar = computed(() =>
    camposAxisFormulario.filter(({ key }) => camposAxisPendientes.value.includes(key)),
);
const camposAxisInformativos = computed(() => [
    ...camposAxisFormulario,
    { key: 'tipo_vehiculo', label: 'Tipo de vehículo', field: 'tipo_vehiculo' },
    { key: 'servicio', label: 'Servicio', field: 'servicio' },
].filter(({ key }) => !camposAxisPendientes.value.includes(key)));
const mostrarFormularioIngreso = computed(() =>
    categoriaSeleccionada.value === 'empresa'
    || (categoriaSeleccionada.value === 'particular' && (Boolean(errorAuditoria.value) || modoIngresoManual.value)),
);

const toggleIngresoManual = () => {
    modoIngresoManual.value = !modoIngresoManual.value;
    if (modoIngresoManual.value) {
        errorAuditoria.value = '';
        resultadoAuditoria.value = null;
        puedeEnviarRevisionManual.value = false;
        camposAxisPendientes.value = [];
        form.validacion_id = null;
        form.documento_matricula = null;
        form.clearErrors();
    }
};

watch(categoriaSeleccionada, (nuevaCategoria) => {
    form.categoria_ingreso = nuevaCategoria;
    form.validacion_id = null;
    form.documento_matricula = null;
    if (nuevaCategoria !== 'particular') {
        form.forma_pago = '';
        form.tiene_descuento_multas = false;
        form.descuento_multas = '';
    }
    if (nuevaCategoria === 'empresa') {
        form.es_ingreso_lote = true;
    }
    form.clearErrors();
    errorAuditoria.value = '';
    resultadoAuditoria.value = null;
    puedeEnviarRevisionManual.value = false;
    modoIngresoManual.value = false;
    camposAxisPendientes.value = [];
    mensajePlaca.value = '';
});

watch(
    () => form.tiene_descuento_multas,
    (activo) => {
        if (!activo) {
            form.descuento_multas = '';
            return;
        }
        const totalDeudasDetectadas = Number(resultadoAuditoria.value?.total_deudas || 0);
        if (totalDeudasDetectadas > 0 && (!form.descuento_multas || Number(form.descuento_multas) <= 0)) {
            form.descuento_multas = totalDeudasDetectadas.toFixed(2);
        }
    },
);

const cargandoAutority = ref(false);

const consultarAutorityEnSegundoPlano = async (placaObjetivo) => {
    const placaLimpia = String(placaObjetivo || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (!placaLimpia) return;

    cargandoAutority.value = true;
    try {
        const res = await axios.post(route('vehiculos.auditoria-autority'), {
            placa: placaLimpia,
        });
        if (!resultadoAuditoria.value) return;
        const multasResp = res?.data?.multas || {
            ok: false,
            cargando: false,
            tiene_multas: false,
            cantidad: 0,
            total: 0,
            listado: [],
            mensaje: 'Autority no respondió',
        };
        resultadoAuditoria.value.multas = multasResp;
        resultadoAuditoria.value.total_deudas = Number(
            (Number(multasResp?.total ?? 0) + Number(resultadoAuditoria.value.sri?.total ?? 0)).toFixed(2),
        );
    } catch (_) {
        if (!resultadoAuditoria.value) return;
        resultadoAuditoria.value.multas = {
            ok: false,
            cargando: false,
            tiene_multas: false,
            cantidad: 0,
            total: 0,
            listado: [],
            mensaje: 'Autority no respondió',
        };
    } finally {
        cargandoAutority.value = false;
    }
};

const onArchivoMatriculaSeleccionado = () => {
    errorAuditoria.value = '';
    resultadoAuditoria.value = null;
    cargandoAutority.value = false;
    puedeEnviarRevisionManual.value = false;
    camposAxisPendientes.value = [];
    form.validacion_id = null;
    form.comentario_solicitud = '';
    form.documento_matricula = null;
    form.clearErrors();
    form.ultima_fecha_revision = '';
    form.lugar_revision = '';
};

const onAuditoriaExitosa = (data) => {
    errorAuditoria.value = '';
    modoIngresoManual.value = false;
    resultadoAuditoria.value = data;
    form.validacion_id = data.validacion_id;
    const camposDisponibles = new Set(camposAxisFormulario.map(({ key }) => key));
    camposAxisPendientes.value = Array.isArray(data.campos_axis_pendientes)
        ? data.campos_axis_pendientes.filter((campo) => camposDisponibles.has(campo))
        : [];
    for (const { key } of camposAxisFormulario) {
        form[key] = '';
    }
    if (Array.isArray(data.catalogos?.combustibles)) {
        listaCombustibles.value = data.catalogos.combustibles;
    }
    if (Array.isArray(data.catalogos?.transmisiones)) {
        listaTransmisiones.value = data.catalogos.transmisiones;
    }
    if (data.datos_oficiales?.cilindraje) {
        form.cilindraje = String(data.datos_oficiales.cilindraje);
    }
    if (data.datos_oficiales?.id_tipo_combustible && !form.id_tipo_combustible) {
        form.id_tipo_combustible = data.datos_oficiales.id_tipo_combustible;
    }
    if (data.datos_oficiales?.id_transmision && !form.id_transmision) {
        form.id_transmision = data.datos_oficiales.id_transmision;
    }
    form.ultima_fecha_revision = data.ultima_fecha_revision
        || data.datos_oficiales?.ultima_fecha_revision
        || data.datos_oficiales?.fecha_ultima_revision_desde
        || '';
    form.fecha_caducidad_revision = data.fecha_caducidad_revision
        || data.datos_oficiales?.fecha_caducidad_revision
        || '';
    form.lugar_revision = '';
    if (camposAxisPendientes.value.includes('id_vehiculo')) {
        form.id_vehiculo = data.datos_documento?.placa || '';
    }

    const placaParaAutority = data.datos_oficiales?.placa || data.datos_documento?.placa || form.id_vehiculo || '';
    if (data?.multas?.cargando && placaParaAutority) {
        consultarAutorityEnSegundoPlano(placaParaAutority);
    }
    puedeEnviarRevisionManual.value = false;
    form.documento_matricula = null;
};

const onAuditoriaError = ({ message, manualReviewAvailable, file }) => {
    errorAuditoria.value = message;
    resultadoAuditoria.value = null;
    camposAxisPendientes.value = [];
    form.validacion_id = null;
    puedeEnviarRevisionManual.value = manualReviewAvailable;
    form.documento_matricula = manualReviewAvailable ? file : null;
};
</script>

<template>
    <Head title="Ingreso de Vehículo" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                Módulo de Compras: Ingreso de Vehículos
            </h2>
        </template>

        <div class="py-8">
            <div class="max-w-6xl mx-auto sm:px-6 lg:px-8">
                <div class="mb-6 rounded-lg bg-white p-5 shadow-sm">
                    <label for="categoria-formulario" class="block text-sm font-medium text-gray-700">
                        Categoría de ingreso
                    </label>
                    <select
                        id="categoria-formulario"
                        v-model="categoriaSeleccionada"
                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm sm:max-w-sm"
                    >
                        <option value="" disabled>Seleccione una categoría...</option>
                        <option value="particular">Particular</option>
                        <option value="empresa">Empresa</option>
                        <option value="nuevos">Nuevos</option>
                    </select>
                </div>

                <div
                    v-if="success"
                    role="status"
                    aria-live="polite"
                    class="mb-6 flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900 shadow-sm"
                >
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                        <svg
                            xmlns="http://www.w3.org/2000/svg"
                            class="h-6 w-6"
                            fill="none"
                            viewBox="0 0 24 24"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                        </svg>
                    </div>
                    <div class="pt-1">
                        <p class="font-semibold">Envío confirmado</p>
                        <p class="mt-1 text-sm text-emerald-800">{{ success }}</p>
                    </div>
                </div>

                <!-- MÓDULO DE ESCANEO IA Y AUDITORÍA CRUZADA (SOLO PARTICULAR) -->
                <EscanerAuditoriaMatricula
                    v-if="categoriaSeleccionada === 'particular'"
                    ref="escanerRef"
                    :endpoint-url="route('vehiculos.escanear.matricula')"
                    input-id-prefix="ingreso-matricula"
                    class="mb-6"
                    @file-selected="onArchivoMatriculaSeleccionado"
                    @success="onAuditoriaExitosa"
                    @error="onAuditoriaError"
                >
                    <template #actions>
                        <button
                            type="button"
                            class="whitespace-nowrap rounded border border-slate-500 bg-slate-800 px-4 py-2 text-xs font-semibold text-gray-100 shadow transition hover:bg-slate-700"
                            @click="toggleIngresoManual"
                        >
                            {{ modoIngresoManual ? 'Ocultar ingreso manual' : 'Ingreso manual' }}
                        </button>
                    </template>
                    <template #error-extra>
                        <div
                            v-if="puedeEnviarRevisionManual"
                            class="mt-3 rounded border border-amber-400 bg-amber-950/50 p-3"
                        >
                            <p class="font-semibold text-amber-100">
                                Puedes enviar la matrícula a revisión manual sin completar la auditoría automática.
                            </p>
                            <p class="mt-1 text-amber-200">
                                Completa los datos de adquisición en el formulario y envía el documento; el vehículo quedará pendiente de aprobación.
                            </p>
                            <label for="comentario-solicitud-error" class="mt-3 block font-semibold text-amber-100">
                                Comentario para quien revisa (opcional)
                            </label>
                            <textarea
                                id="comentario-solicitud-error"
                                v-model="form.comentario_solicitud"
                                rows="3"
                                maxlength="2000"
                                class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-sm text-white shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                placeholder="Agrega información útil para la revisión..."
                            />
                            <p v-if="form.errors.comentario_solicitud" class="mt-1 text-xs text-red-300">
                                {{ form.errors.comentario_solicitud }}
                            </p>
                            <div class="mt-3 flex justify-end">
                                <button
                                    type="button"
                                    @click="enviarFormulario"
                                    :disabled="form.processing"
                                    class="rounded bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-500 disabled:opacity-50"
                                >
                                    {{ form.processing ? 'Enviando expediente...' : 'Enviar a revisión manual' }}
                                </button>
                            </div>
                        </div>
                    </template>

                    <div
                        v-if="resultadoAuditoria"
                        class="mt-5 rounded-lg border border-gray-700 bg-gray-800 p-4"
                    >
                        <div class="mb-3 flex flex-col justify-between gap-2 md:flex-row">
                            <span
                                class="text-xs font-bold uppercase tracking-wider"
                                :class="resultadoAuditoria.alertas_criticas > 0
                                    ? 'text-red-400'
                                    : resultadoAuditoria.comparacion.some((item) => item.estado !== 'coincide')
                                        ? 'text-amber-400'
                                        : 'text-green-400'"
                            >
                                {{ resultadoAuditoria.alertas_criticas > 0
                                    ? `¡Atención! Se detectaron ${resultadoAuditoria.alertas_criticas} discrepancias críticas (VIN/Motor/Placa/Propietario)`
                                    : resultadoAuditoria.comparacion.some((item) => item.estado !== 'coincide')
                                        ? 'Revisión parcial: hay datos diferentes o no verificables'
                                        : 'Verificación exitosa: datos comparados coinciden con los registros oficiales' }}
                            </span>
                            <div class="text-xs text-gray-400 space-y-0.5">
                                <p>
                                    Propietario en documento:
                                    <strong class="text-white">
                                        {{ resultadoAuditoria.propietario_doc.nombre }}
                                        ({{ resultadoAuditoria.propietario_doc.cedula }})
                                    </strong>
                                </p>
                                <p v-if="resultadoAuditoria.propietario_doc.nombre_web">
                                    Propietario actual registrado (Web):
                                    <strong class="text-yellow-300">
                                        {{ resultadoAuditoria.propietario_doc.nombre_web }}
                                    </strong>
                                </p>
                                <p>
                                    Emisión: {{ resultadoAuditoria.datos_documento.fecha_emision || 'No detectada' }}
                                    · Caducidad: {{ resultadoAuditoria.datos_documento.fecha_caduca || 'No detectada' }}
                                    <template v-if="resultadoAuditoria.datos_documento?.lugar_matricula">
                                        · Lugar de matriculación:
                                        <strong class="text-white">{{ resultadoAuditoria.datos_documento.lugar_matricula }}</strong>
                                    </template>
                                </p>
                                <p>
                                    Última revisión en AxisCloud:
                                    {{ resultadoAuditoria.ultima_fecha_revision || resultadoAuditoria.datos_oficiales.ultima_fecha_revision || resultadoAuditoria.datos_oficiales.fecha_ultima_revision_desde || 'No disponible' }}
                                    · Vigente hasta:
                                    {{ resultadoAuditoria.datos_oficiales.fecha_ultima_revision_hasta || 'No disponible' }}
                                    · Año:
                                    {{ resultadoAuditoria.datos_oficiales.anio_ultima_revision || 'No disponible' }}
                                </p>
                            </div>
                        </div>

                        <!-- TABLA COMPARATIVA MATRÍCULA VS REGISTROS OFICIALES -->
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs text-gray-200">
                                <thead class="bg-gray-900 uppercase text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2">Campo</th>
                                        <th class="px-3 py-2">Leído en matrícula (IA)</th>
                                        <th class="px-3 py-2">Extraído de Fuentes Oficiales</th>
                                        <th class="px-3 py-2 text-center">Estado</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-700">
                                    <tr
                                        v-for="item in resultadoAuditoria.comparacion"
                                        :key="item.clave"
                                        :class="item.estado === 'diferente' && item.critico
                                            ? 'bg-red-950/40'
                                            : item.estado === 'casi_coincide' && item.critico
                                                ? 'bg-amber-950/40'
                                                : ''"
                                    >
                                        <td class="px-3 py-2 font-semibold">{{ item.campo }}</td>
                                        <td class="px-3 py-2 font-mono">{{ item.documento }}</td>
                                        <td class="px-3 py-2 font-mono">{{ item.sistema_web }}</td>
                                        <td class="px-3 py-2 text-center">
                                            <span
                                                v-if="item.estado === 'coincide' || item.coincide"
                                                class="rounded-full bg-green-900 px-2.5 py-0.5 text-[11px] font-bold text-green-300"
                                            >
                                                ✓ Coincide
                                            </span>

                                            <div
                                                v-else-if="item.estado === 'casi_coincide'"
                                                class="flex flex-col items-center"
                                            >
                                                <span class="rounded-full bg-amber-700 px-2.5 py-0.5 text-[11px] font-bold text-yellow-200">
                                                    ⚠ Casi idéntico
                                                </span>
                                                <span class="mt-0.5 text-[10px] text-yellow-400">
                                                    {{ item.nota }}
                                                </span>
                                            </div>

                                            <div
                                                v-else-if="item.estado === 'no_verificable'"
                                                class="flex flex-col items-center"
                                            >
                                                <span class="rounded-full bg-gray-700 px-2.5 py-0.5 text-[11px] font-bold text-gray-200">
                                                    No verificable
                                                </span>
                                                <span v-if="item.nota" class="mt-0.5 text-center text-[10px] text-gray-400">
                                                    {{ item.nota }}
                                                </span>
                                            </div>

                                            <div v-else class="flex flex-col items-center">
                                                <span class="rounded-full bg-red-900 px-2.5 py-0.5 text-[11px] font-bold text-red-300">
                                                    ✕ Diferente
                                                </span>
                                                <span v-if="item.nota" class="mt-0.5 text-center text-[10px] text-red-300">
                                                    {{ item.nota }}
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-3 py-2 font-semibold">Última Revisión Desde</td>
                                        <td class="px-3 py-2 font-mono">No extraída de la matrícula</td>
                                        <td class="px-3 py-2 font-mono">
                                            {{ resultadoAuditoria.ultima_fecha_revision || resultadoAuditoria.datos_oficiales.ultima_fecha_revision || resultadoAuditoria.datos_oficiales.fecha_ultima_revision_desde || 'No disponible' }}
                                        </td>
                                        <td class="px-3 py-2 text-center">
                                            <span class="rounded-full bg-blue-900 px-2.5 py-0.5 text-[11px] font-bold text-blue-200">
                                                Dato oficial
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- AVISO TEMPORAL DE PORTAL / PORTAPAPELES -->
                        <transition
                            enter-active-class="transition duration-200 ease-out"
                            enter-from-class="opacity-0 -translate-y-1"
                            enter-to-class="opacity-100 translate-y-0"
                            leave-active-class="transition duration-150 ease-in"
                            leave-from-class="opacity-100"
                            leave-to-class="opacity-0"
                        >
                            <div
                                v-if="toastPortalAuditoria"
                                role="status"
                                class="mt-4 flex items-center justify-between rounded-lg border border-emerald-400/70 bg-emerald-950/90 px-4 py-2 text-xs font-bold text-emerald-200 shadow"
                            >
                                <span>{{ toastPortalAuditoria }}</span>
                                <span class="text-[10px] font-normal text-emerald-300">Usa Ctrl + V en el portal</span>
                            </div>
                        </transition>

                        <!-- TARJETAS FINANCIERAS: MULTAS (AUTORITY) + VALORES DE MATRÍCULA (SRI) -->
                        <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                            <!-- 1. Multas Autority -->
                            <div
                                role="button"
                                tabindex="0"
                                title="Haz clic para verificar en el portal oficial de Autority"
                                class="cursor-pointer rounded-lg border p-4 transition"
                                :class="cargandoAutority || resultadoAuditoria.multas?.cargando
                                    ? 'bg-slate-800/80 border-sky-500/70 hover:border-sky-400'
                                    : !resultadoAuditoria.multas?.ok
                                        ? 'bg-amber-950/40 border-amber-500 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                        : resultadoAuditoria.multas?.tiene_multas
                                            ? 'bg-red-950/50 border-red-500 hover:ring-2 hover:ring-red-400'
                                            : 'bg-green-950/40 border-green-600 hover:ring-1 hover:ring-green-400'"
                                @click="abrirPortalVerificacion('multas')"
                                @keydown.enter.prevent="abrirPortalVerificacion('multas')"
                                @keydown.space.prevent="abrirPortalVerificacion('multas')"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <h5
                                            class="flex items-center gap-2 text-xs font-extrabold uppercase tracking-wider"
                                            :class="cargandoAutority || resultadoAuditoria.multas?.cargando
                                                ? 'text-sky-300'
                                                : !resultadoAuditoria.multas?.ok
                                                    ? 'text-amber-400'
                                                    : resultadoAuditoria.multas?.tiene_multas
                                                        ? 'text-red-400'
                                                        : 'text-green-400'"
                                        >
                                            <svg
                                                v-if="cargandoAutority || resultadoAuditoria.multas?.cargando"
                                                class="h-3.5 w-3.5 shrink-0 animate-spin text-sky-400"
                                                xmlns="http://www.w3.org/2000/svg"
                                                fill="none"
                                                viewBox="0 0 24 24"
                                            >
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                                            </svg>
                                            <span>
                                                {{ cargandoAutority || resultadoAuditoria.multas?.cargando
                                                    ? 'Consultando multas en Autority...'
                                                    : !resultadoAuditoria.multas?.ok
                                                        ? '⚠️ Autority no respondió (Multas no verificadas)'
                                                        : resultadoAuditoria.multas?.tiene_multas
                                                            ? `🚨 ${resultadoAuditoria.multas.cantidad} Multa(s) Pendiente(s)`
                                                            : '✅ Sin Multas de Tránsito (Autority)' }}
                                            </span>
                                        </h5>
                                        <p class="mt-0.5 text-[11px] text-gray-300">
                                            {{ cargandoAutority || resultadoAuditoria.multas?.cargando
                                                ? 'Esta tarjeta se actualizará automáticamente en unos segundos sin recargar la página.'
                                                : resultadoAuditoria.multas?.ok && resultadoAuditoria.multas?.tiene_multas && Number(resultadoAuditoria.multas?.total || 0) <= 0
                                                    ? 'Multa detectada con valor $0.00: es necesaria revisión manual.'
                                                    : (resultadoAuditoria.multas?.mensaje || 'Fuente oficial: Autority') }}
                                        </p>
                                    </div>

                                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                                        <span
                                            v-if="cargandoAutority || resultadoAuditoria.multas?.cargando"
                                            class="rounded bg-sky-900/70 px-2.5 py-1 text-xs font-bold uppercase text-sky-200"
                                        >
                                            Cargando...
                                        </span>
                                        <span
                                            v-else-if="!resultadoAuditoria.multas?.ok"
                                            class="rounded bg-amber-900/70 px-2.5 py-1 text-xs font-bold uppercase text-amber-300"
                                        >
                                            No disponible
                                        </span>
                                        <span
                                            v-else-if="resultadoAuditoria.multas?.tiene_multas && Number(resultadoAuditoria.multas?.total || 0) <= 0"
                                            class="whitespace-nowrap rounded bg-amber-900/80 px-2.5 py-1 text-xs font-bold uppercase text-amber-200"
                                        >
                                            Revisión manual ($0.00)
                                        </span>
                                        <span
                                            v-else
                                            class="font-mono text-lg font-extrabold"
                                            :class="resultadoAuditoria.multas?.tiene_multas ? 'text-red-400' : 'text-green-400'"
                                        >
                                            ${{ Number(resultadoAuditoria.multas?.total || 0).toFixed(2) }}
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                            :class="resultadoAuditoria.multas?.ok && resultadoAuditoria.multas?.tiene_multas
                                                ? 'bg-red-600 text-white shadow-xs'
                                                : !resultadoAuditoria.multas?.ok
                                                    ? 'bg-amber-600 text-white shadow-xs'
                                                    : 'bg-white/10 text-gray-200'"
                                        >
                                            {{ !resultadoAuditoria.multas?.ok || resultadoAuditoria.multas?.tiene_multas
                                                ? 'Verificar en sitio oficial ↗'
                                                : 'Consultar fuente ↗' }}
                                        </span>
                                    </div>
                                </div>

                                <ul
                                    v-if="resultadoAuditoria.multas?.ok && resultadoAuditoria.multas?.tiene_multas"
                                    class="mt-3 max-h-40 cursor-text space-y-1.5 overflow-y-auto border-t border-red-800/60 pt-2 text-[11px]"
                                    @click.stop
                                >
                                    <li v-for="(m, idx) in resultadoAuditoria.multas.listado" :key="idx" class="flex justify-between gap-2 text-gray-200">
                                        <span class="select-text truncate">{{ m.fecha }} ({{ m.entidad }}): {{ m.descripcion }}</span>
                                        <span
                                            class="whitespace-nowrap font-bold"
                                            :class="Number(m.total || 0) <= 0 ? 'text-amber-300' : 'text-red-300'"
                                        >
                                            {{ Number(m.total || 0) <= 0 ? 'Revisión manual ($0.00)' : `$${Number(m.total).toFixed(2)}` }}
                                        </span>
                                    </li>
                                </ul>
                            </div>

                            <!-- Tarjeta 2: Valores de Matrícula SRI -->
                            <div
                                role="button"
                                tabindex="0"
                                title="Haz clic para abrir el portal oficial del SRI"
                                class="cursor-pointer rounded-lg border p-4 transition"
                                :class="resultadoAuditoria.sri?.ok === false
                                    ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                    : resultadoAuditoria.sri?.tiene_deuda
                                        ? 'border-amber-500 bg-amber-950/40 hover:ring-2 hover:ring-amber-400'
                                        : 'border-green-600 bg-green-950/30 hover:ring-1 hover:ring-green-400'"
                                @click="abrirPortalVerificacion('sri')"
                                @keydown.enter.prevent="abrirPortalVerificacion('sri')"
                                @keydown.space.prevent="abrirPortalVerificacion('sri')"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <h4
                                            class="text-xs font-extrabold uppercase tracking-wider"
                                            :class="resultadoAuditoria.sri?.ok === false || resultadoAuditoria.sri?.tiene_deuda ? 'text-amber-400' : 'text-green-400'"
                                        >
                                            {{ resultadoAuditoria.sri?.ok === false
                                                ? '⚠️ SRI no respondió (Valores no verificados)'
                                                : resultadoAuditoria.sri?.tiene_deuda
                                                    ? '⚠️ Valores Pendientes en el SRI'
                                                    : '✅ Matrícula al Día en el SRI' }}
                                        </h4>
                                        <p class="mt-0.5 text-[11px] text-gray-300">
                                            Último año pagado:
                                            <strong class="text-white">{{ resultadoAuditoria.sri?.ultimo_anio || 'S/N' }}</strong>
                                            <span v-if="resultadoAuditoria.sri?.camv_cpn" class="ml-2 text-gray-400">
                                                · CAMV/CPN: {{ resultadoAuditoria.sri.camv_cpn }}
                                            </span>
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                                        <span
                                            v-if="resultadoAuditoria.sri?.ok === false"
                                            class="rounded bg-amber-900/70 px-2.5 py-1 text-xs font-bold uppercase text-amber-300"
                                        >
                                            No disponible
                                        </span>
                                        <span
                                            v-else
                                            class="font-mono text-lg font-extrabold"
                                            :class="resultadoAuditoria.sri?.tiene_deuda ? 'text-amber-400' : 'text-green-400'"
                                        >
                                            ${{ Number(resultadoAuditoria.sri?.total || 0).toFixed(2) }}
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                            :class="resultadoAuditoria.sri?.ok === false || resultadoAuditoria.sri?.tiene_deuda
                                                ? 'bg-amber-600 text-white shadow-xs'
                                                : 'bg-white/10 text-gray-200'"
                                        >
                                            {{ resultadoAuditoria.sri?.ok === false || resultadoAuditoria.sri?.tiene_deuda
                                                ? 'Verificar en sitio oficial ↗'
                                                : 'Consultar fuente ↗' }}
                                        </span>
                                    </div>
                                </div>

                                <ul
                                    v-if="resultadoAuditoria.sri?.rubros?.length"
                                    class="mt-3 max-h-44 cursor-text space-y-1.5 overflow-y-auto border-t border-amber-800/60 pt-2 text-[11px]"
                                    @click.stop
                                >
                                    <li
                                        v-for="(rubro, idx) in resultadoAuditoria.sri.rubros"
                                        :key="idx"
                                        class="flex justify-between gap-2 text-gray-200"
                                    >
                                        <span class="select-text">{{ rubro.concepto }} {{ rubro.periodo ? `(${rubro.periodo})` : '' }}</span>
                                        <span class="font-mono font-bold text-amber-300">
                                            ${{ Number(rubro.valor).toFixed(2) }}
                                        </span>
                                    </li>
                                </ul>
                            </div>
                        </div>

                        <!-- COMPARACIÓN DE MULTAS POR ENTIDAD DIRECTA (AMT · CTE · ATM) -->
                        <div class="mt-4">
                            <p class="mb-2 text-[11px] font-bold uppercase tracking-wider text-gray-400">
                                Comparación directa por entidad (AMT · CTE · ATM)
                            </p>
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <div
                                    v-for="fuente in fuentesMultasDirectas"
                                    :key="fuente.key"
                                    role="button"
                                    tabindex="0"
                                    :title="`Haz clic para abrir el portal oficial de ${fuente.titulo}`"
                                    class="cursor-pointer rounded-lg border p-4 transition"
                                    :class="esNoRegistradoAmt(fuente)
                                        ? 'border-slate-500/80 bg-slate-800/60 hover:ring-1 hover:ring-sky-400'
                                        : !fuente.data?.ok
                                            ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                            : fuente.data?.tiene_multas
                                                ? 'border-red-500 bg-red-950/50 hover:ring-2 hover:ring-red-400'
                                                : 'border-green-600 bg-green-950/40 hover:ring-1 hover:ring-green-400'"
                                    @click="abrirPortalVerificacion(fuente.key)"
                                    @keydown.enter.prevent="abrirPortalVerificacion(fuente.key)"
                                    @keydown.space.prevent="abrirPortalVerificacion(fuente.key)"
                                >
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <h5
                                                class="text-xs font-extrabold uppercase tracking-wider"
                                                :class="esNoRegistradoAmt(fuente)
                                                    ? 'text-sky-300'
                                                    : !fuente.data?.ok
                                                        ? 'text-amber-400'
                                                        : fuente.data?.tiene_multas
                                                            ? 'text-red-400'
                                                            : 'text-green-400'"
                                            >
                                                {{ esNoRegistradoAmt(fuente)
                                                    ? 'ℹ️ Vehículo no registrado en AMT'
                                                    : !fuente.data?.ok
                                                        ? `⚠️ ${fuente.titulo} no disponible`
                                                        : fuente.data?.tiene_multas
                                                            ? `🚨 ${fuente.data.cantidad} Multa(s) (${fuente.titulo})`
                                                            : `✅ Sin Multas (${fuente.titulo})` }}
                                            </h5>
                                            <p class="mt-0.5 text-[11px] text-gray-300">
                                                {{ esNoRegistradoAmt(fuente)
                                                    ? 'Esta placa no figura registrada en el portal de la AMT (Quito).'
                                                    : !fuente.data?.ok
                                                        ? (fuente.data?.error || fuente.data?.mensaje || 'No se pudo consultar esta entidad.')
                                                        : fuente.data?.tiene_multas && Number(fuente.data?.total || 0) <= 0
                                                            ? 'Multa detectada con valor $0.00: es necesaria revisión manual.'
                                                            : (fuente.data?.mensaje || `Fuente directa: ${fuente.titulo}`) }}
                                            </p>
                                            <p
                                                v-if="fuente.key === 'cte' && fuente.data?.ok && (fuente.data?.historico_pagadas > 0 || fuente.data?.historico_anuladas > 0)"
                                                class="mt-1 text-[10px] text-gray-400"
                                            >
                                                Histórico CTE: {{ fuente.data.historico_pagadas }} pagada(s) · {{ fuente.data.historico_anuladas }} anulada(s)
                                            </p>
                                            <p
                                                v-if="fuente.key === 'amt' && !esNoRegistradoAmt(fuente) && fuente.data?.ok && fuente.data?.propietario_detectado"
                                                class="mt-1 text-[10px] text-gray-400"
                                            >
                                                Titular AMT: {{ fuente.data.propietario_detectado }}
                                            </p>
                                        </div>

                                        <div class="flex shrink-0 flex-col items-end gap-1.5">
                                            <span
                                                v-if="esNoRegistradoAmt(fuente)"
                                                class="rounded bg-slate-700/80 px-2.5 py-1 text-xs font-bold uppercase text-sky-200"
                                            >
                                                No registrado
                                            </span>
                                            <span
                                                v-else-if="!fuente.data?.ok"
                                                class="rounded bg-amber-900/70 px-2.5 py-1 text-xs font-bold uppercase text-amber-300"
                                            >
                                                No disponible
                                            </span>
                                            <span
                                                v-else-if="fuente.data?.tiene_multas && Number(fuente.data?.total || 0) <= 0"
                                                class="rounded bg-amber-900/80 px-2.5 py-1 text-xs font-bold uppercase text-amber-200"
                                            >
                                                Revisión manual ($0.00)
                                            </span>
                                            <span
                                                v-else
                                                class="font-mono text-lg font-extrabold"
                                                :class="fuente.data?.tiene_multas ? 'text-red-400' : 'text-green-400'"
                                            >
                                                ${{ Number(fuente.data?.total || 0).toFixed(2) }}
                                            </span>
                                            <span
                                                class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                                :class="!esNoRegistradoAmt(fuente) && fuente.data?.ok && fuente.data?.tiene_multas
                                                    ? 'bg-red-600 text-white shadow-xs'
                                                    : !esNoRegistradoAmt(fuente) && !fuente.data?.ok
                                                        ? 'bg-amber-600 text-white shadow-xs'
                                                        : 'bg-white/10 text-gray-200'"
                                            >
                                                {{ !esNoRegistradoAmt(fuente) && (!fuente.data?.ok || fuente.data?.tiene_multas)
                                                    ? 'Verificar en sitio oficial ↗'
                                                    : 'Consultar fuente ↗' }}
                                            </span>
                                        </div>
                                    </div>

                                    <ul
                                        v-if="!esNoRegistradoAmt(fuente) && fuente.data?.ok && fuente.data?.tiene_multas && fuente.data?.listado?.length"
                                        class="mt-3 max-h-40 cursor-text space-y-1.5 overflow-y-auto border-t border-red-800/60 pt-2 text-[11px]"
                                        @click.stop
                                    >
                                        <li
                                            v-for="(m, idx) in fuente.data.listado"
                                            :key="idx"
                                            class="flex justify-between gap-2 text-gray-200"
                                        >
                                            <span class="select-text truncate">
                                                {{ m.fecha ? `${m.fecha} · ` : '' }}{{ m.citacion ? `[${m.citacion}] ` : '' }}{{ m.descripcion }}
                                            </span>
                                            <span
                                                class="whitespace-nowrap font-bold"
                                                :class="Number(m.total || 0) <= 0 ? 'text-amber-300' : 'text-red-300'"
                                            >
                                                {{ Number(m.total || 0) <= 0 ? 'Revisión manual ($0.00)' : `$${Number(m.total || 0).toFixed(2)}` }}
                                            </span>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <!-- RESUMEN DE DEUDAS TOTALES (MULTAS + SRI) -->
                        <div class="mt-3 flex flex-col items-start justify-between gap-2 rounded-md border border-gray-700 bg-gray-900/90 px-4 py-2.5 text-xs sm:flex-row sm:items-center">
                            <div>
                                <span class="font-bold uppercase text-yellow-400">Total Deudas Detectadas (Multas + SRI):</span>
                                <span
                                    class="ml-2 font-mono text-sm font-extrabold"
                                    :class="Number(resultadoAuditoria.total_deudas || 0) > 0 ? 'text-red-400' : 'text-green-400'"
                                >
                                    ${{ Number(resultadoAuditoria.total_deudas || 0).toFixed(2) }}
                                </span>
                            </div>
                            <span class="text-[11px] text-gray-400">
                                {{ Number(resultadoAuditoria.total_deudas || 0) > 0
                                    ? 'Recomendación: Descontar o retener este valor del precio de compra.'
                                    : 'Vehículo sin valores pendientes de matrícula ni multas ($0.00).' }}
                            </span>
                        </div>
                        
                        <!-- TARJETA DE CANTIDAD DE TRANSFERENCIAS DE DOMINIO -->
                        <div class="mt-4">
                            <div class="rounded-lg border border-gray-700 bg-gray-800 p-4">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <h4 class="text-xs font-extrabold uppercase tracking-wider text-yellow-400">
                                            👥 Historial de Propietarios (Traspasos Registrados)
                                        </h4>
                                        <p class="mt-0.5 text-[11px] text-gray-300">
                                            {{ resultadoAuditoria.propietarios?.mensaje }}
                                        </p>
                                    </div>
                                    <span
                                        class="rounded px-2.5 py-1 text-xs font-bold font-mono"
                                        :class="(resultadoAuditoria.propietarios?.total_traspasos || 0) >= 3 ? 'bg-amber-600 text-white' : 'bg-blue-900 text-blue-200'"
                                    >
                                        {{ resultadoAuditoria.propietarios?.total_traspasos || 0 }} Traspaso(s)
                                    </span>
                                </div>

                                <div
                                    v-if="(resultadoAuditoria.propietarios?.fechas_transferencias || []).length > 0"
                                    class="mt-3 border-t border-gray-700/80 pt-2.5"
                                >
                                    <p class="mb-1.5 text-[10px] font-bold uppercase tracking-wider text-gray-400">
                                        Fechas de transferencias de dominio (SRI):
                                    </p>
                                    <div class="flex flex-wrap gap-1.5">
                                        <span
                                            v-for="(fecha, idx) in resultadoAuditoria.propietarios.fechas_transferencias"
                                            :key="idx"
                                            class="inline-flex items-center gap-1 rounded-md border border-blue-700/60 bg-blue-950/70 px-2 py-0.5 font-mono text-[11px] font-semibold text-blue-200"
                                        >
                                            📅 {{ fecha }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 2. Fiscalía por PLACA y CÉDULA (lado a lado en escritorio) -->
                        <div class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-2">
                            <!-- Fiscalía por PLACA -->
                            <div
                                v-if="resultadoAuditoria.fiscalia"
                                role="button"
                                tabindex="0"
                                title="Haz clic para abrir el portal de Fiscalía y verificar por placa"
                                class="cursor-pointer rounded-lg border p-4 transition"
                                :class="resultadoAuditoria.fiscalia?.ok === false
                                    ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                    : resultadoAuditoria.fiscalia?.tiene_denuncias
                                        ? 'border-red-600 bg-red-950/70 hover:ring-2 hover:ring-red-400'
                                        : 'border-green-600 bg-green-950/30 hover:ring-1 hover:ring-green-400'"
                                @click="abrirPortalVerificacion('fiscalia')"
                                @keydown.enter.prevent="abrirPortalVerificacion('fiscalia')"
                                @keydown.space.prevent="abrirPortalVerificacion('fiscalia')"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h4
                                            class="text-xs font-extrabold uppercase tracking-wider"
                                            :class="resultadoAuditoria.fiscalia?.ok === false
                                                ? 'text-amber-400'
                                                : resultadoAuditoria.fiscalia?.tiene_denuncias
                                                    ? 'text-red-300 font-black'
                                                    : 'text-green-400'"
                                        >
                                            {{ resultadoAuditoria.fiscalia?.ok === false
                                                ? '⚠️ Fiscalía por Placa no disponible'
                                                : resultadoAuditoria.fiscalia?.tiene_denuncias
                                                    ? `🚨 ${resultadoAuditoria.fiscalia.cantidad} Denuncia(s) en Fiscalía por Placa`
                                                    : '✅ Sin Denuncias en Fiscalía (Placa)' }}
                                        </h4>
                                    </div>
                                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                                        <span
                                            class="rounded px-2.5 py-1 font-mono text-xs font-bold"
                                            :class="resultadoAuditoria.fiscalia?.ok === false
                                                ? 'bg-amber-900/70 text-amber-300'
                                                : resultadoAuditoria.fiscalia?.tiene_denuncias
                                                    ? 'bg-red-600 text-white'
                                                    : 'bg-green-800 text-green-200'"
                                        >
                                            {{ resultadoAuditoria.fiscalia?.ok === false
                                                ? 'NO VERIFICADA'
                                                : `${resultadoAuditoria.fiscalia?.cantidad || 0} registro(s)` }}
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                            :class="resultadoAuditoria.fiscalia?.ok !== false && resultadoAuditoria.fiscalia?.tiene_denuncias
                                                ? 'bg-red-600 text-white shadow-xs'
                                                : resultadoAuditoria.fiscalia?.ok === false
                                                    ? 'bg-amber-600 text-white shadow-xs'
                                                    : 'bg-white/10 text-gray-200'"
                                        >
                                            {{ resultadoAuditoria.fiscalia?.ok === false || resultadoAuditoria.fiscalia?.tiene_denuncias
                                                ? 'Verificar en sitio oficial ↗'
                                                : 'Consultar fuente ↗' }}
                                        </span>
                                    </div>
                                </div>

                                <div
                                    v-if="resultadoAuditoria.fiscalia?.tiene_denuncias && resultadoAuditoria.fiscalia?.listado?.length"
                                    class="mt-2.5 grid max-h-60 cursor-text grid-cols-1 gap-2 overflow-y-auto border-t border-red-800/50 pt-2 pr-1 sm:grid-cols-2 xl:grid-cols-3"
                                    @click.stop
                                >
                                    <div
                                        v-for="(d, idx) in resultadoAuditoria.fiscalia.listado"
                                        :key="idx"
                                        class="select-text rounded border border-red-800/60 bg-red-950/40 p-2 text-[11px] leading-snug"
                                    >
                                        <div class="flex flex-wrap items-center justify-between gap-1">
                                            <span class="font-mono font-bold text-red-300">{{ d.noticia_delito || d.ndd }}</span>
                                            <span class="text-[10px] text-red-200/80">{{ d.fecha }}</span>
                                        </div>
                                        <p
                                            class="mt-1 line-clamp-2 font-semibold text-white"
                                            :title="d.descripcion"
                                        >
                                            {{ d.descripcion }}
                                        </p>
                                        <p class="mt-1 truncate text-[10px] text-gray-400" :title="d.localidad">
                                            {{ d.localidad }}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Fiscalía por CÉDULA DEL PROPIETARIO (Solo alerta si es SOSPECHOSO / DENUNCIADO) -->
                            <div
                                role="button"
                                tabindex="0"
                                title="Haz clic para abrir el portal de Fiscalía y verificar la cédula"
                                class="cursor-pointer rounded-lg border p-4 transition"
                                :class="!resultadoAuditoria.fiscalia_cedula?.consultado || resultadoAuditoria.fiscalia_cedula?.ok === false
                                    ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                    : resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                        ? 'border-red-600 bg-red-950 hover:ring-2 hover:ring-red-400'
                                        : 'border-green-600 bg-green-950/30 hover:ring-1 hover:ring-green-400'"
                                @click="abrirPortalVerificacion('fiscalia_cedula')"
                                @keydown.enter.prevent="abrirPortalVerificacion('fiscalia_cedula')"
                                @keydown.space.prevent="abrirPortalVerificacion('fiscalia_cedula')"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h4
                                            class="text-xs font-extrabold uppercase tracking-wider"
                                            :class="!resultadoAuditoria.fiscalia_cedula?.consultado || resultadoAuditoria.fiscalia_cedula?.ok === false
                                                ? 'text-amber-400'
                                                : resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                                    ? 'text-red-300 font-black'
                                                    : 'text-green-400'"
                                        >
                                            {{ !resultadoAuditoria.fiscalia_cedula?.consultado
                                                ? (resultadoAuditoria.fiscalia_cedula?.cedula && resultadoAuditoria.fiscalia_cedula.cedula !== 'No detectada'
                                                    ? '⚠️ Cédula inválida para consulta'
                                                    : '⚠️ Cédula no detectada en la matrícula')
                                                : resultadoAuditoria.fiscalia_cedula?.ok === false
                                                    ? '⚠️ Fiscalía no pudo verificar la cédula'
                                                    : resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                                        ? `🚨 ¡ALERTA! Propietario figura como SOSPECHOSO/DENUNCIADO en ${resultadoAuditoria.fiscalia_cedula.cantidad} caso(s)`
                                                        : '✅ Propietario sin denuncias como Sospechoso o Denunciado' }}
                                        </h4>
                                        <p class="mt-0.5 text-[11px] text-gray-300">
                                            Cédula auditada: <span class="font-mono font-bold text-white">{{ resultadoAuditoria.fiscalia_cedula?.cedula || 'No disponible' }}</span>
                                            <span v-if="resultadoAuditoria.fiscalia_cedula?.ok && !resultadoAuditoria.fiscalia_cedula?.tiene_denuncias && resultadoAuditoria.fiscalia_cedula?.procesos_otros_roles > 0" class="ml-1 text-gray-400">
                                                (Aparece en {{ resultadoAuditoria.fiscalia_cedula.procesos_otros_roles }} proceso(s) en otros roles o sin clasificación)
                                            </span>
                                        </p>
                                        <p
                                            v-if="resultadoAuditoria.fiscalia_cedula?.ok === false && resultadoAuditoria.fiscalia_cedula?.motivo"
                                            class="mt-1 break-words text-[11px] text-amber-200"
                                            role="status"
                                        >
                                            Detalle de consulta: {{ resultadoAuditoria.fiscalia_cedula.motivo }}
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                                        <span
                                            class="rounded px-2.5 py-1 font-mono text-xs font-bold"
                                            :class="!resultadoAuditoria.fiscalia_cedula?.consultado || resultadoAuditoria.fiscalia_cedula?.ok === false
                                                ? 'bg-amber-900/70 text-amber-300'
                                                : resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                                    ? 'bg-red-600 text-white'
                                                    : 'bg-green-800 text-green-200'"
                                        >
                                            {{ !resultadoAuditoria.fiscalia_cedula?.consultado
                                                ? (resultadoAuditoria.fiscalia_cedula?.cedula && resultadoAuditoria.fiscalia_cedula.cedula !== 'No detectada'
                                                    ? 'CÉDULA INVÁLIDA'
                                                    : 'SIN CÉDULA')
                                                : resultadoAuditoria.fiscalia_cedula?.ok === false
                                                    ? 'NO VERIFICADA'
                                                    : resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                                        ? 'SOSPECHOSO / DENUNCIADO'
                                                        : 'LIMPIO' }}
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                            :class="resultadoAuditoria.fiscalia_cedula?.ok && resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                                ? 'bg-red-600 text-white shadow-xs'
                                                : !resultadoAuditoria.fiscalia_cedula?.consultado || resultadoAuditoria.fiscalia_cedula?.ok === false
                                                    ? 'bg-amber-600 text-white shadow-xs'
                                                    : 'bg-white/10 text-gray-200'"
                                        >
                                            {{ !resultadoAuditoria.fiscalia_cedula?.consultado || resultadoAuditoria.fiscalia_cedula?.ok === false || resultadoAuditoria.fiscalia_cedula?.tiene_denuncias
                                                ? 'Verificar en sitio oficial ↗'
                                                : 'Consultar fuente ↗' }}
                                        </span>
                                    </div>
                                </div>

                                <div
                                    v-if="resultadoAuditoria.fiscalia_cedula?.tiene_denuncias && resultadoAuditoria.fiscalia_cedula?.listado?.length"
                                    class="mt-2.5 grid max-h-60 cursor-text grid-cols-1 gap-2 overflow-y-auto border-t border-red-800/50 pt-2 pr-1 sm:grid-cols-2 xl:grid-cols-3"
                                    @click.stop
                                >
                                    <div
                                        v-for="(d, idx) in resultadoAuditoria.fiscalia_cedula.listado"
                                        :key="idx"
                                        class="select-text rounded border border-red-800/60 bg-red-950/40 p-2 text-[11px] leading-snug"
                                    >
                                        <div class="flex flex-wrap items-center justify-between gap-1">
                                            <span class="font-mono font-bold text-red-300">{{ d.noticia_delito || d.ndd }}</span>
                                            <span class="text-[10px] text-red-200/80">{{ d.fecha }}</span>
                                        </div>
                                        <span
                                            v-if="d.rol"
                                            class="mt-1 inline-block rounded bg-red-800/80 px-1.5 py-0.5 text-[9px] font-bold uppercase text-red-100"
                                        >
                                            {{ d.rol }}
                                        </span>
                                        <p
                                            class="mt-1 line-clamp-2 font-semibold text-white"
                                            :title="d.descripcion"
                                        >
                                            {{ d.descripcion }}
                                        </p>
                                        <p class="mt-1 truncate text-[10px] text-gray-400" :title="d.localidad">
                                            {{ d.localidad }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 3. SUPA y 4. SATJE / Judicatura (lado a lado en escritorio) -->
                        <div class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-2">
                            <!-- Pensiones Alimenticias (SUPA - Alerta solo si hay 3 o más pagos pendientes) -->
                            <div
                                v-if="resultadoAuditoria.supa"
                                role="button"
                                tabindex="0"
                                title="Haz clic para abrir el portal SUPA y verificar"
                                class="cursor-pointer rounded-lg border p-4 transition"
                                :class="!resultadoAuditoria.supa?.consultado || resultadoAuditoria.supa?.ok === false
                                    ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                    : resultadoAuditoria.supa?.tiene_alerta
                                        ? 'border-red-600 bg-red-950 hover:ring-2 hover:ring-red-400'
                                        : 'border-green-600 bg-green-950/30 hover:ring-1 hover:ring-green-400'"
                                @click="abrirPortalVerificacion('supa')"
                                @keydown.enter.prevent="abrirPortalVerificacion('supa')"
                                @keydown.space.prevent="abrirPortalVerificacion('supa')"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h4
                                            class="text-xs font-extrabold uppercase tracking-wider"
                                            :class="!resultadoAuditoria.supa?.consultado || resultadoAuditoria.supa?.ok === false
                                                ? 'text-amber-400'
                                                : resultadoAuditoria.supa?.tiene_alerta
                                                    ? 'text-red-300 font-black'
                                                    : 'text-green-400'"
                                        >
                                            {{ !resultadoAuditoria.supa?.consultado
                                                ? '⚠️ SUPA no consultado (cédula no disponible)'
                                                : resultadoAuditoria.supa?.ok === false
                                                    ? '⚠️ SUPA no pudo verificar la cédula'
                                                    : resultadoAuditoria.supa?.tiene_alerta
                                                        ? `🚨 ¡ALERTA SUPA! ${resultadoAuditoria.supa.pagos_pendientes} pago(s) pendiente(s) de pensión alimenticia`
                                                        : '✅ Pensiones Alimenticias al Día (SUPA)' }}
                                        </h4>
                                        <p class="mt-0.5 text-[11px] text-gray-300">
                                            Cédula: <span class="font-mono font-bold text-white">{{ resultadoAuditoria.supa?.cedula || 'No disponible' }}</span>
                                            <span class="ml-2 text-gray-400">· {{ resultadoAuditoria.supa?.error || resultadoAuditoria.supa?.mensaje }}</span>
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                                        <span
                                            class="rounded px-2.5 py-1 font-mono text-xs font-bold"
                                            :class="!resultadoAuditoria.supa?.consultado || resultadoAuditoria.supa?.ok === false
                                                ? 'bg-amber-900/70 text-amber-300'
                                                : resultadoAuditoria.supa?.tiene_alerta
                                                    ? 'bg-red-600 text-white'
                                                    : 'bg-green-800 text-green-200'"
                                        >
                                            {{ !resultadoAuditoria.supa?.consultado || resultadoAuditoria.supa?.ok === false
                                                ? 'NO VERIFICADA'
                                                : resultadoAuditoria.supa?.tiene_alerta
                                                    ? `${resultadoAuditoria.supa.pagos_pendientes} PENDIENTES ($${Number(resultadoAuditoria.supa?.saldo_pendiente || 0).toFixed(2)})`
                                                    : 'SIN ALERTAS' }}
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                            :class="resultadoAuditoria.supa?.consultado && resultadoAuditoria.supa?.ok !== false && resultadoAuditoria.supa?.tiene_alerta
                                                ? 'bg-red-600 text-white shadow-xs'
                                                : !resultadoAuditoria.supa?.consultado || resultadoAuditoria.supa?.ok === false
                                                    ? 'bg-amber-600 text-white shadow-xs'
                                                    : 'bg-white/10 text-gray-200'"
                                        >
                                            {{ !resultadoAuditoria.supa?.consultado || resultadoAuditoria.supa?.ok === false || resultadoAuditoria.supa?.tiene_alerta
                                                ? 'Verificar en sitio oficial ↗'
                                                : 'Consultar fuente ↗' }}
                                        </span>
                                    </div>
                                </div>

                                <div
                                    v-if="resultadoAuditoria.supa?.tiene_alerta && resultadoAuditoria.supa?.listado?.length"
                                    class="mt-2.5 grid max-h-60 cursor-text grid-cols-1 gap-2 overflow-y-auto border-t border-red-800/50 pt-2 pr-1 sm:grid-cols-2 xl:grid-cols-3"
                                    @click.stop
                                >
                                    <div
                                        v-for="(tarjeta, idx) in resultadoAuditoria.supa.listado.filter(t => t.pagos_pendientes > 0)"
                                        :key="idx"
                                        class="select-text rounded border border-red-800/60 bg-red-950/40 p-2 text-[11px] leading-snug"
                                    >
                                        <div class="flex flex-wrap items-center justify-between gap-1">
                                            <span class="truncate font-mono font-bold text-red-300" :title="`${tarjeta.codigo_tarjeta} · ${tarjeta.proceso_judicial}`">
                                                {{ tarjeta.codigo_tarjeta || tarjeta.proceso_judicial }}
                                            </span>
                                            <span
                                                v-if="tarjeta.rol || tarjeta.tipo"
                                                class="rounded bg-red-800/80 px-1.5 py-0.5 text-[9px] font-bold uppercase text-red-100"
                                            >
                                                {{ tarjeta.rol || tarjeta.tipo }}
                                            </span>
                                        </div>
                                        <p
                                            class="mt-1 line-clamp-2 text-red-100"
                                            :title="tarjeta.dependencia"
                                        >
                                            {{ tarjeta.dependencia }}
                                        </p>
                                        <p class="mt-1 font-mono text-[10px] font-bold text-red-200">
                                            {{ tarjeta.pagos_pendientes }} pend. · ${{ Number(tarjeta.saldo_pendiente || 0).toFixed(2) }}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Causas Judiciales (SATJE - Función Judicial por Cédula) -->
                            <div
                                v-if="resultadoAuditoria.satje"
                                role="button"
                                tabindex="0"
                                title="Haz clic para abrir el portal SATJE (Función Judicial)"
                                class="cursor-pointer rounded-lg border p-4 transition"
                                :class="!resultadoAuditoria.satje?.consultado || resultadoAuditoria.satje?.ok === false
                                    ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                    : resultadoAuditoria.satje?.tiene_causas
                                        ? 'border-red-600 bg-red-950/70 hover:ring-2 hover:ring-red-400'
                                        : 'border-green-600 bg-green-950/30 hover:ring-1 hover:ring-green-400'"
                                @click="abrirPortalVerificacion('satje')"
                                @keydown.enter.prevent="abrirPortalVerificacion('satje')"
                                @keydown.space.prevent="abrirPortalVerificacion('satje')"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h4
                                            class="text-xs font-extrabold uppercase tracking-wider"
                                            :class="!resultadoAuditoria.satje?.consultado || resultadoAuditoria.satje?.ok === false
                                                ? 'text-amber-400'
                                                : resultadoAuditoria.satje?.tiene_causas
                                                    ? 'text-red-300 font-black'
                                                    : 'text-green-400'"
                                        >
                                            {{ !resultadoAuditoria.satje?.consultado
                                                ? '⚠️ SATJE no consultado (cédula no disponible)'
                                                : resultadoAuditoria.satje?.ok === false
                                                    ? '⚠️ SATJE no pudo verificar la cédula'
                                                    : resultadoAuditoria.satje?.tiene_causas
                                                        ? `🚨 Función Judicial: ${resultadoAuditoria.satje.cantidad_demandado} Causa(s) como Demandado`
                                                        : '✅ Sin Causas como Demandado (SATJE)' }}
                                        </h4>
                                        <p class="mt-0.5 text-[11px] text-gray-300">
                                            Cédula: <span class="font-mono font-bold text-white">{{ resultadoAuditoria.satje?.cedula || 'No disponible' }}</span>
                                            <span class="ml-2 text-gray-400">· {{ resultadoAuditoria.satje?.error || resultadoAuditoria.satje?.mensaje }}</span>
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                                        <span
                                            class="rounded px-2.5 py-1 font-mono text-xs font-bold"
                                            :class="!resultadoAuditoria.satje?.consultado || resultadoAuditoria.satje?.ok === false
                                                ? 'bg-amber-900/70 text-amber-300'
                                                : resultadoAuditoria.satje?.tiene_causas
                                                    ? 'bg-red-600 text-white'
                                                    : 'bg-green-800 text-green-200'"
                                        >
                                            {{ !resultadoAuditoria.satje?.consultado || resultadoAuditoria.satje?.ok === false
                                                ? 'NO VERIFICADA'
                                                : resultadoAuditoria.satje?.tiene_causas
                                                    ? `${resultadoAuditoria.satje.cantidad_demandado} DEMANDADO`
                                                    : 'LIMPIO' }}
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                            :class="resultadoAuditoria.satje?.consultado && resultadoAuditoria.satje?.ok !== false && resultadoAuditoria.satje?.tiene_causas
                                                ? 'bg-red-600 text-white shadow-xs'
                                                : !resultadoAuditoria.satje?.consultado || resultadoAuditoria.satje?.ok === false
                                                    ? 'bg-amber-600 text-white shadow-xs'
                                                    : 'bg-white/10 text-gray-200'"
                                        >
                                            {{ !resultadoAuditoria.satje?.consultado || resultadoAuditoria.satje?.ok === false || resultadoAuditoria.satje?.tiene_causas
                                                ? 'Verificar en sitio oficial ↗'
                                                : 'Consultar fuente ↗' }}
                                        </span>
                                    </div>
                                </div>

                                <div
                                    v-if="resultadoAuditoria.satje?.ok && resultadoAuditoria.satje?.listado?.length"
                                    class="mt-2.5 grid max-h-60 cursor-text grid-cols-1 gap-2 overflow-y-auto border-t border-red-800/50 pt-2 pr-1 sm:grid-cols-2 xl:grid-cols-3"
                                    @click.stop
                                >
                                    <div
                                        v-for="(causa, idx) in resultadoAuditoria.satje.listado"
                                        :key="idx"
                                        class="select-text rounded border p-2 text-[11px] leading-snug"
                                        :class="causa.rol === 'DEMANDADO' || causa.rol === 'PROCESADO'
                                            ? 'border-red-800/60 bg-red-950/40'
                                            : 'border-gray-700/80 bg-gray-900/60'"
                                    >
                                        <div class="flex flex-wrap items-center justify-between gap-1">
                                            <span class="truncate font-mono font-bold" :class="causa.rol === 'DEMANDADO' || causa.rol === 'PROCESADO' ? 'text-red-300' : 'text-gray-200'">
                                                {{ causa.id_juicio }}
                                            </span>
                                            <span class="text-[10px] text-gray-400">
                                                {{ causa.fecha_ingreso ? causa.fecha_ingreso.slice(0, 10) : '' }}
                                            </span>
                                        </div>
                                        <span
                                            v-if="causa.rol"
                                            class="mt-1 inline-block rounded px-1.5 py-0.5 text-[9px] font-bold uppercase"
                                            :class="causa.rol === 'DEMANDADO' || causa.rol === 'PROCESADO'
                                                ? 'bg-red-800/80 text-red-100'
                                                : 'bg-gray-700 text-gray-200'"
                                        >
                                            {{ causa.rol }}
                                        </span>
                                        <p
                                            class="mt-1 line-clamp-2 font-semibold text-white"
                                            :title="causa.delito_accion || causa.materia"
                                        >
                                            {{ causa.delito_accion || causa.materia }}
                                        </p>
                                        <p
                                            v-if="causa.dependencia || causa.juzgado"
                                            class="mt-1 truncate text-[10px] text-gray-400"
                                            :title="causa.dependencia || causa.juzgado"
                                        >
                                            {{ causa.dependencia || causa.juzgado }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 4B. Deudas Firmes del SRI por Cédula / RUC -->
                        <div
                            v-if="resultadoAuditoria.sri_deudas"
                            role="button"
                            tabindex="0"
                            title="Haz clic para abrir el portal oficial del SRI"
                            class="mt-4 cursor-pointer rounded-lg border p-4 transition"
                            :class="!resultadoAuditoria.sri_deudas?.consultado || resultadoAuditoria.sri_deudas?.ok === false
                                ? 'border-amber-500 bg-amber-950/40 hover:border-amber-300 hover:ring-1 hover:ring-amber-400'
                                : resultadoAuditoria.sri_deudas?.tiene_deudas
                                    ? 'border-red-600 bg-red-950/70 hover:ring-2 hover:ring-red-400'
                                    : 'border-green-600 bg-green-950/30 hover:ring-1 hover:ring-green-400'"
                            @click="abrirPortalVerificacion('sri')"
                            @keydown.enter.prevent="abrirPortalVerificacion('sri')"
                            @keydown.space.prevent="abrirPortalVerificacion('sri')"
                        >
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                                    <h4
                                        class="text-xs font-extrabold uppercase tracking-wider"
                                        :class="!resultadoAuditoria.sri_deudas?.consultado || resultadoAuditoria.sri_deudas?.ok === false
                                            ? 'text-amber-400'
                                            : resultadoAuditoria.sri_deudas?.tiene_deudas
                                                ? 'text-red-300 font-black'
                                                : 'text-green-400'"
                                    >
                                        {{ !resultadoAuditoria.sri_deudas?.consultado
                                            ? '⚠️ Deudas Firmes SRI no consultadas'
                                            : resultadoAuditoria.sri_deudas?.ok === false
                                                ? '⚠️ SRI no verificó deudas firmes'
                                                : resultadoAuditoria.sri_deudas?.tiene_deudas
                                                    ? `🚨 Deudas Firmes SRI (${resultadoAuditoria.sri_deudas.cantidad})`
                                                    : '✅ Sin Deudas Firmes SRI' }}
                                    </h4>
                                    <span class="text-[11px] text-gray-300">
                                        ID: <span class="font-mono font-bold text-white">{{ resultadoAuditoria.sri_deudas?.ruc || resultadoAuditoria.sri_deudas?.identificacion || 'N/D' }}</span>
                                    </span>
                                    <span v-if="resultadoAuditoria.sri_deudas?.fecha_corte" class="text-[11px] text-gray-400">
                                        Corte: <strong class="font-mono text-gray-200">{{ resultadoAuditoria.sri_deudas.fecha_corte }}</strong>
                                    </span>
                                    <span
                                        v-if="Number(resultadoAuditoria.sri_deudas?.suspendidas || 0) > 0"
                                        class="text-[11px] font-semibold text-amber-300"
                                    >
                                        Suspendidas: ${{ Number(resultadoAuditoria.sri_deudas.suspendidas).toFixed(2) }}
                                    </span>
                                    <span v-if="resultadoAuditoria.sri_deudas?.error" class="break-words text-[11px] text-amber-200">
                                        {{ resultadoAuditoria.sri_deudas.error }}
                                    </span>
                                </div>
                                <div class="flex shrink-0 items-center gap-2">
                                    <span
                                        v-if="!resultadoAuditoria.sri_deudas?.consultado || resultadoAuditoria.sri_deudas?.ok === false"
                                        class="rounded bg-amber-900/70 px-2.5 py-1 font-mono text-xs font-bold text-amber-300"
                                    >
                                        NO VERIFICADA
                                    </span>
                                    <span
                                        v-else
                                        class="font-mono text-base font-extrabold"
                                        :class="resultadoAuditoria.sri_deudas?.tiene_deudas ? 'text-red-400' : 'text-green-400'"
                                    >
                                        ${{ Number(resultadoAuditoria.sri_deudas?.deuda_firme || 0).toFixed(2) }}
                                    </span>
                                    <span
                                        class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold"
                                        :class="resultadoAuditoria.sri_deudas?.consultado && resultadoAuditoria.sri_deudas?.ok !== false && resultadoAuditoria.sri_deudas?.tiene_deudas
                                            ? 'bg-red-600 text-white shadow-xs'
                                            : !resultadoAuditoria.sri_deudas?.consultado || resultadoAuditoria.sri_deudas?.ok === false
                                                ? 'bg-amber-600 text-white shadow-xs'
                                                : 'bg-white/10 text-gray-200'"
                                    >
                                        {{ !resultadoAuditoria.sri_deudas?.consultado || resultadoAuditoria.sri_deudas?.ok === false || resultadoAuditoria.sri_deudas?.tiene_deudas
                                            ? 'Verificar ↗'
                                            : 'Fuente ↗' }}
                                    </span>
                                </div>
                            </div>

                            <div
                                v-if="resultadoAuditoria.sri_deudas?.tiene_deudas && resultadoAuditoria.sri_deudas?.listado?.length"
                                class="mt-2.5 grid max-h-60 cursor-text grid-cols-1 gap-2 overflow-y-auto border-t border-red-800/50 pt-2 pr-1 sm:grid-cols-2 xl:grid-cols-3"
                                @click.stop
                            >
                                <div
                                    v-for="(item, idx) in resultadoAuditoria.sri_deudas.listado"
                                    :key="idx"
                                    class="select-text rounded border border-red-800/60 bg-red-950/40 p-2 text-[11px] leading-snug"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="truncate font-bold text-white" :title="item.impuesto">
                                            {{ item.impuesto }}
                                        </span>
                                        <span v-if="item.anio_fiscal" class="shrink-0 font-mono text-[10px] font-bold text-red-200">
                                            {{ item.anio_fiscal }}
                                        </span>
                                    </div>
                                    <div class="mt-1 flex items-center justify-between gap-2">
                                        <span class="font-mono font-bold text-red-200">
                                            ${{ Number(item.saldo_deuda || 0).toFixed(2) }}
                                        </span>
                                        <span v-if="item.fecha_emision" class="text-[10px] text-gray-400">
                                            {{ item.fecha_emision }}
                                        </span>
                                    </div>
                                    <p class="mt-1 truncate font-mono text-[10px] text-gray-300">
                                        Imp: ${{ Number(item.saldo_impuesto || 0).toFixed(2) }} · Int: ${{ Number(item.saldo_interes || 0).toFixed(2) }} · Mul: ${{ Number(item.saldo_multa || 0).toFixed(2) }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        </div>

                        <form
                            v-if="categoriaSeleccionada === 'particular' && resultadoAuditoria"
                            @submit.prevent="enviarFormulario"
                            class="mt-5 space-y-5 rounded-lg border border-emerald-700 bg-gray-900 p-4"
                        >
                            <div>
                                <h3 class="text-sm font-bold text-emerald-300">
                                    Completa los datos faltantes para enviar el vehículo a revisión
                                </h3>
                                <p class="mt-1 text-xs text-gray-300">
                                    Los datos oficiales se toman de AxisCloud. Completa los campos faltantes y envía la solicitud; el vehículo ingresará al inventario solo si se aprueba.
                                </p>
                            </div>

                            <div v-if="Object.keys(form.errors).length" class="rounded border border-red-500 bg-red-950/60 p-3 text-sm text-red-200" role="alert">
                                <p v-for="(error, campo) in form.errors" :key="campo">{{ error }}</p>
                            </div>

                            <div
                                v-if="camposAxisParaCompletar.length"
                                class="space-y-3 rounded-md border border-amber-600 bg-amber-950/40 p-3"
                            >
                                <p class="text-sm text-amber-100">
                                    La auditoría se completó. AxisCloud no informó estos campos; completa solo los que aparecen aquí.
                                </p>
                                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                                    <div v-for="campo in camposAxisParaCompletar" :key="campo.key">
                                        <label :for="`axis-${campo.key}`" class="block text-sm font-medium text-amber-100">
                                            {{ campo.label }} (no recibido)
                                        </label>

                                        <CatalogoCombobox
                                            v-if="campo.key === 'id_marca'"
                                            :input-id="`axis-${campo.key}`"
                                            v-model="form.id_marca"
                                            :options="listaMarcas"
                                            value-key="id_marca"
                                            tipo="marca"
                                            placeholder="Buscar o crear marca..."
                                            :required="true"
                                            :dark="true"
                                            @created="({ lista }) => (listaMarcas = lista)"
                                            @update:texto-nuevo="(val) => (form.nombre_marca_nuevo = val)"
                                        />
                                        <CatalogoCombobox
                                            v-else-if="campo.key === 'tipo_vehiculo'"
                                            :input-id="`axis-${campo.key}`"
                                            v-model="form.tipo_vehiculo"
                                            :options="listaTiposVehiculo"
                                            value-key="nombre"
                                            tipo="tipo_vehiculo"
                                            placeholder="Ej: SEDAN / SUV / CAMIONETA"
                                            :dark="true"
                                            @created="({ lista }) => (listaTiposVehiculo = lista)"
                                        />
                                        <CatalogoCombobox
                                            v-else-if="campo.key === 'servicio'"
                                            :input-id="`axis-${campo.key}`"
                                            v-model="form.servicio"
                                            :options="listaServicios"
                                            value-key="nombre"
                                            tipo="tipo_servicio"
                                            placeholder="Ej: USO PARTICULAR"
                                            :dark="true"
                                            @created="({ lista }) => (listaServicios = lista)"
                                        />
                                        <CatalogoCombobox
                                            v-else-if="campo.key === 'id_clase'"
                                            :input-id="`axis-${campo.key}`"
                                            v-model="form.id_clase"
                                            :options="listaClases"
                                            value-key="id_clase"
                                            tipo="clase"
                                            placeholder="Buscar o crear clase..."
                                            :required="true"
                                            :dark="true"
                                            @created="({ lista }) => (listaClases = lista)"
                                            @update:texto-nuevo="(val) => (form.nombre_clase_nuevo = val)"
                                        />
                                        <CatalogoCombobox
                                            v-else-if="campo.key === 'id_pais'"
                                            :input-id="`axis-${campo.key}`"
                                            v-model="form.id_pais"
                                            :options="listaPaises"
                                            value-key="id_pais"
                                            tipo="pais"
                                            placeholder="Buscar o crear país..."
                                            :required="true"
                                            :dark="true"
                                            @created="({ lista }) => (listaPaises = lista)"
                                            @update:texto-nuevo="(val) => (form.nombre_pais_nuevo = val)"
                                        />
                                        <CatalogoCombobox
                                            v-else-if="campo.key === 'id_color'"
                                            :input-id="`axis-${campo.key}`"
                                            v-model="form.id_color"
                                            :options="listaColores"
                                            value-key="id_color"
                                            tipo="color"
                                            placeholder="Buscar o crear color..."
                                            :required="true"
                                            :dark="true"
                                            @created="({ lista }) => (listaColores = lista)"
                                            @update:texto-nuevo="(val) => (form.nombre_color_nuevo = val)"
                                        />
                                        <input
                                            v-else
                                            :id="`axis-${campo.key}`"
                                            v-model="form[campo.key]"
                                            :type="campo.key === 'anio' ? 'number' : 'text'"
                                            :min="campo.key === 'anio' ? 1980 : undefined"
                                            :max="campo.key === 'anio' ? new Date().getFullYear() + 1 : undefined"
                                            :maxlength="campo.key === 'id_vehiculo' ? 20 : 100"
                                            :placeholder="campo.key === 'id_vehiculo' ? 'Confirma la placa leída en la matrícula' : `Ingresa ${campo.label.toLowerCase()}`"
                                            required
                                            class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm"
                                        />
                                        <p v-if="form.errors[campo.key]" class="mt-1 text-xs text-red-300" role="alert">
                                            {{ form.errors[campo.key] }}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <dl class="grid grid-cols-1 gap-3 text-sm text-gray-200 sm:grid-cols-2 lg:grid-cols-3">
                                <div v-for="campo in camposAxisInformativos" :key="campo.key">
                                    <dt class="text-xs text-gray-400">{{ campo.label }}</dt>
                                    <dd :class="['id_vehiculo', 'motor', 'chasis'].includes(campo.key) ? 'font-mono' : ''">
                                        {{ resultadoAuditoria.datos_oficiales[campo.field] || 'No informado' }}
                                    </dd>
                                </div>
                            </dl>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <label for="ultima-fecha-revision" class="block text-sm font-medium text-gray-200">
                                        Última fecha de revisión
                                    </label>
                                    <input
                                        id="ultima-fecha-revision"
                                        v-model="form.ultima_fecha_revision"
                                        type="text"
                                        maxlength="100"
                                        placeholder="DD-MM-AAAA HH:MM:SS"
                                        required
                                        class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm"
                                    />
                                    <p v-if="form.errors.ultima_fecha_revision" class="mt-1 text-xs text-red-300">
                                        {{ form.errors.ultima_fecha_revision }}
                                    </p>
                                </div>
                                <div>
                                    <label for="lugar-revision" class="block text-sm font-medium text-gray-200">
                                        Lugar de revisión (opcional)
                                    </label>
                                    <input
                                        id="lugar-revision"
                                        v-model="form.lugar_revision"
                                        type="text"
                                        maxlength="150"
                                        class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm"
                                    />
                                    <p v-if="form.errors.lugar_revision" class="mt-1 text-xs text-red-300">
                                        {{ form.errors.lugar_revision }}
                                    </p>
                                </div>
                            </div>

                            <div>
                                <label for="comentario-auditoria" class="block text-sm font-medium text-gray-200">
                                    Comentario para revisión (opcional)
                                </label>
                                <textarea
                                    id="comentario-auditoria"
                                    v-model="form.comentario_solicitud"
                                    rows="3"
                                    maxlength="2000"
                                    class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-sm text-white shadow-sm"
                                    placeholder="Agrega información útil para quien revisará la solicitud..."
                                />
                                <p v-if="form.errors.comentario_solicitud" class="mt-1 text-xs text-red-300">
                                    {{ form.errors.comentario_solicitud }}
                                </p>
                            </div>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <div>
                                    <label for="combustible-auditoria" class="block text-sm font-medium text-gray-200">Combustible</label>
                                    <select id="combustible-auditoria" v-model="form.id_tipo_combustible" required class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm">
                                        <option value="" disabled>Seleccione...</option>
                                        <option v-for="item in listaCombustibles" :key="item.id_tipo_combustible" :value="item.id_tipo_combustible">{{ item.nombre }}</option>
                                    </select>
                                    <p v-if="form.errors.id_tipo_combustible" class="mt-1 text-xs text-red-300">{{ form.errors.id_tipo_combustible }}</p>
                                </div>
                                <div>
                                    <label for="transmision-auditoria" class="block text-sm font-medium text-gray-200">Transmisión</label>
                                    <select id="transmision-auditoria" v-model="form.id_transmision" required class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm">
                                        <option value="" disabled>Seleccione...</option>
                                        <option v-for="item in listaTransmisiones" :key="item.id_transmision" :value="item.id_transmision">{{ item.nombre }}</option>
                                    </select>
                                    <p v-if="form.errors.id_transmision" class="mt-1 text-xs text-red-300">{{ form.errors.id_transmision }}</p>
                                </div>
                                <div>
                                    <label for="costo-auditoria" class="block text-sm font-medium text-gray-200">Costo de adquisición</label>
                                    <input id="costo-auditoria" v-model="form.costo_adquisicion" type="number" min="0" step="0.01" required class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm" />
                                    <p v-if="form.errors.costo_adquisicion" class="mt-1 text-xs text-red-300">{{ form.errors.costo_adquisicion }}</p>
                                </div>
                                <div v-if="categoriaSeleccionada === 'particular'" class="rounded-md border border-gray-700 bg-gray-800/70 p-3">
                                    <label for="tiene-descuento-multas-auditoria" class="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-gray-200">
                                        <input
                                            id="tiene-descuento-multas-auditoria"
                                            v-model="form.tiene_descuento_multas"
                                            type="checkbox"
                                            class="h-4 w-4 rounded border-gray-500 bg-gray-900 text-yellow-500 focus:ring-yellow-500"
                                        />
                                        <span>¿Existe descuento por multas?</span>
                                    </label>
                                    <div v-if="form.tiene_descuento_multas" class="mt-2.5">
                                        <div class="flex items-center justify-between gap-2">
                                            <label for="descuento-multas-auditoria" class="block text-xs font-medium text-gray-300">
                                                Valor del descuento por multas ($) *
                                            </label>
                                            <button
                                                v-if="Number(resultadoAuditoria?.total_deudas || 0) > 0"
                                                type="button"
                                                class="text-[11px] font-semibold text-amber-300 underline hover:text-amber-200"
                                                @click="form.descuento_multas = Number(resultadoAuditoria.total_deudas).toFixed(2)"
                                            >
                                                Usar detectado (${{ Number(resultadoAuditoria.total_deudas).toFixed(2) }})
                                            </button>
                                        </div>
                                        <input
                                            id="descuento-multas-auditoria"
                                            v-model="form.descuento_multas"
                                            type="number"
                                            min="0"
                                            :max="form.costo_adquisicion || undefined"
                                            step="0.01"
                                            required
                                            placeholder="0.00"
                                            class="mt-1 block w-full rounded-md border-gray-600 bg-gray-900 text-white shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                        />
                                        <p v-if="excedeCostoAdquisicion" role="alert" class="mt-1 text-xs font-semibold text-red-400">
                                            El descuento por multas no puede ser mayor al costo de adquisición (${{ Number(form.costo_adquisicion || 0).toFixed(2) }}).
                                        </p>
                                        <p v-else-if="form.errors.descuento_multas" class="mt-1 text-xs text-red-300">{{ form.errors.descuento_multas }}</p>
                                    </div>
                                </div>
                                <div v-if="categoriaSeleccionada === 'particular'">
                                    <label for="forma-pago-auditoria" class="block text-sm font-medium text-gray-200">
                                        Forma de Pago *
                                    </label>
                                    <select
                                        id="forma-pago-auditoria"
                                        v-model="form.forma_pago"
                                        required
                                        class="mt-1 block w-full rounded-md border-gray-600 bg-gray-800 text-white shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                    >
                                        <option value="" disabled>Seleccione método de pago...</option>
                                        <option value="contado">De contado</option>
                                        <option value="credito">Crédito</option>
                                        <option value="cuotas_contado">Cuotas de contado</option>
                                    </select>
                                    <p v-if="form.errors.forma_pago" class="mt-1 text-xs text-red-300">{{ form.errors.forma_pago }}</p>
                                </div>
                            </div>

                            <div>
                                <label for="imagenes-auditoria" class="block text-sm font-medium text-gray-200">Imágenes del vehículo (opcional)</label>
                                <input
                                    id="imagenes-auditoria"
                                    ref="imagenesInput"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    multiple
                                    class="mt-1 block w-full text-sm text-gray-300"
                                    @input="form.imagenes = Array.from($event.target.files ?? [])"
                                />
                                <p v-if="form.errors.imagenes" class="mt-1 text-xs text-red-300">{{ form.errors.imagenes }}</p>
                                <p v-for="(error, index) in erroresImagenes" :key="index" class="mt-1 text-xs text-red-300">{{ error }}</p>
                            </div>

                            <div class="flex justify-end">
                                <button
                                    type="submit"
                                    :disabled="form.processing || excedeCostoAdquisicion"
                                    class="rounded-md bg-emerald-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {{ form.processing ? 'Enviando a revisión...' : 'Enviar a revisión manual' }}
                                </button>
                            </div>
                        </form>
                </EscanerAuditoriaMatricula>

                <!-- FORMULARIO SIMPLIFICADO EXCLUSIVO PARA VEHÍCULOS NUEVOS (INGRESO DIRECTO A INVENTARIO) -->
                <form
                    v-if="categoriaSeleccionada === 'nuevos'"
                    @submit.prevent="enviarFormulario"
                    class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg"
                >
                    <div class="rounded-md border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-900">
                        <strong>Ingreso categoría Nuevos:</strong> Al guardar, el expediente se envía a <strong>Validación de Documentos</strong>. Desde allí, Administración podrá marcarlo como <strong>Listo para retirar</strong> para enviarlo a Alistamiento y asignar un Conductor.
                    </div>

                    <!-- Alertas de error de validación en Laravel -->
                    <div v-if="Object.keys(form.errors).length > 0" class="mb-4 border-l-4 border-red-500 bg-red-50 p-4">
                        <p class="font-bold text-red-700">Por favor corrige los siguientes errores:</p>
                        <ul class="list-inside list-disc text-sm text-red-600">
                            <li v-for="(error, campo) in form.errors" :key="campo">{{ error }}</li>
                        </ul>
                    </div>

                    <!-- BARRA DE AUTOCOMPLETADO POR PLACA (OPCIONAL / NO BLOQUEANTE) -->
                    <div class="rounded-lg bg-gray-900 p-5 text-white shadow-md">
                        <div class="flex flex-col items-center justify-between gap-4 md:flex-row">
                            <div>
                                <h3 class="text-sm font-extrabold uppercase tracking-wider text-yellow-400">
                                    Autocompletar Datos por Placa (Opcional)
                                </h3>
                                <p class="mt-0.5 text-xs text-gray-300">
                                    Si el vehículo ya cuenta con placa, puedes buscarla para rellenar Marca, Modelo, Año y Color. Si no existe o falla, todos los campos permanecen editables.
                                </p>
                            </div>

                            <div class="flex w-full items-center gap-2 md:w-auto">
                                <input
                                    id="placa-nuevos"
                                    v-model="form.id_vehiculo"
                                    @keyup.enter.prevent="buscarPorPlaca"
                                    type="text"
                                    maxlength="20"
                                    placeholder="Placa opcional (ej. PFY2582)"
                                    :disabled="cargandoPlaca"
                                    aria-label="Placa del vehículo (opcional)"
                                    class="w-full rounded-md border-gray-600 bg-gray-800 px-3 py-2 font-mono text-sm uppercase text-white focus:border-yellow-500 focus:ring-yellow-500 md:w-52"
                                />
                                <button
                                    type="button"
                                    @click="buscarPorPlaca"
                                    :disabled="cargandoPlaca"
                                    class="whitespace-nowrap rounded-md bg-yellow-500 px-5 py-2 text-sm font-bold text-black shadow transition hover:bg-yellow-600 disabled:opacity-50"
                                >
                                    {{ cargandoPlaca ? 'Buscando datos...' : 'Buscar Placa' }}
                                </button>
                            </div>
                        </div>

                        <div
                            v-if="cargandoPlaca"
                            role="progressbar"
                            aria-label="Buscando información de la placa"
                            class="mt-4 h-1.5 overflow-hidden rounded-full bg-gray-700"
                        >
                            <div class="loading-bar__indicator h-full w-1/3 rounded-full bg-yellow-400" />
                        </div>

                        <div
                            v-if="mensajePlaca"
                            class="mt-3 border-t border-gray-700 pt-3 text-xs font-semibold"
                            :class="tipoMensaje === 'exito' ? 'text-green-400' : 'text-amber-400'"
                        >
                            {{ mensajePlaca }}
                        </div>
                    </div>

                    <!-- CAMPOS SIMPLIFICADOS PARA NUEVOS -->
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <label for="nuevo-placa-campo" class="block text-sm font-medium text-gray-700">
                                Placa <span class="text-xs font-normal text-gray-400">(opcional)</span>
                            </label>
                            <div class="mt-1 flex gap-2">
                                <input
                                    id="nuevo-placa-campo"
                                    v-model="form.id_vehiculo"
                                    type="text"
                                    maxlength="10"
                                    placeholder="Dejar vacío o generar (ej. NVO4821)"
                                    class="block w-full rounded-md border-gray-300 font-mono uppercase shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                />
                                <button
                                    type="button"
                                    class="shrink-0 rounded-md border border-gray-300 bg-gray-100 px-2.5 py-1.5 text-xs font-bold text-gray-800 transition hover:bg-gray-200"
                                    title="Generar placa temporal de 7 caracteres (NVO + 4 dígitos)"
                                    @click="form.id_vehiculo = `NVO${String(Math.floor(Math.random() * 10000)).padStart(4, '0')}`"
                                >
                                    Generar
                                </button>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">
                                Si se deja vacío, se asignará automáticamente un código único de 7 caracteres (ej. NVO4821).
                            </p>
                            <p v-if="form.errors.id_vehiculo" class="mt-1 text-xs text-red-600">
                                {{ form.errors.id_vehiculo }}
                            </p>
                        </div>

                        <div>
                            <label for="nuevo-marca" class="block text-sm font-medium text-gray-700">
                                Marca
                            </label>
                            <input
                                id="nuevo-marca"
                                v-model="form.marca_nombre"
                                type="text"
                                list="datalist-marcas-nuevos"
                                maxlength="100"
                                required
                                placeholder="Selecciona o escribe una marca..."
                                class="mt-1 block w-full rounded-md border-gray-300 uppercase shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                            <datalist id="datalist-marcas-nuevos">
                                <option
                                    v-for="item in listaMarcas"
                                    :key="item.id_marca"
                                    :value="item.nombre"
                                />
                            </datalist>
                            <p class="mt-1 text-xs text-gray-500">
                                Puedes elegir una marca existente o escribir una nueva.
                            </p>
                            <p v-if="form.errors.marca_nombre" class="mt-1 text-xs text-red-600">
                                {{ form.errors.marca_nombre }}
                            </p>
                        </div>

                        <div>
                            <label for="nuevo-modelo" class="block text-sm font-medium text-gray-700">
                                Modelo
                            </label>
                            <input
                                id="nuevo-modelo"
                                v-model="form.modelo"
                                type="text"
                                maxlength="100"
                                required
                                placeholder="Ej: Corolla / Hilux / Tracker"
                                class="mt-1 block w-full rounded-md border-gray-300 uppercase shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                            <p v-if="form.errors.modelo" class="mt-1 text-xs text-red-600">
                                {{ form.errors.modelo }}
                            </p>
                        </div>

                        <div>
                            <label for="nuevo-anio" class="block text-sm font-medium text-gray-700">
                                Año
                            </label>
                            <input
                                id="nuevo-anio"
                                v-model="form.anio"
                                type="number"
                                min="1980"
                                :max="new Date().getFullYear() + 1"
                                required
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                            <p v-if="form.errors.anio" class="mt-1 text-xs text-red-600">
                                {{ form.errors.anio }}
                            </p>
                        </div>

                        <div>
                            <label for="nuevo-color" class="block text-sm font-medium text-gray-700">
                                Color
                            </label>
                            <input
                                id="nuevo-color"
                                v-model="form.color_nombre"
                                type="text"
                                list="datalist-colores-nuevos"
                                maxlength="100"
                                required
                                placeholder="Selecciona o escribe un color..."
                                class="mt-1 block w-full rounded-md border-gray-300 uppercase shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            />
                            <datalist id="datalist-colores-nuevos">
                                <option
                                    v-for="item in listaColores"
                                    :key="item.id_color"
                                    :value="item.nombre"
                                />
                            </datalist>
                            <p class="mt-1 text-xs text-gray-500">
                                Puedes elegir un color existente o escribir uno nuevo.
                            </p>
                            <p v-if="form.errors.color_nombre" class="mt-1 text-xs text-red-600">
                                {{ form.errors.color_nombre }}
                            </p>
                        </div>
                    </div>

                    <!-- PROVEEDOR Y LUGAR DE RETIRO (CATEGORÍA NUEVOS) -->
                    <div class="rounded-lg border border-emerald-200 bg-emerald-50/40 p-4">
                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-emerald-200 pb-2">
                            <div>
                                <h3 class="text-sm font-bold text-emerald-950">
                                    📍 Proveedor y Lugar de Retiro
                                </h3>
                                <p class="text-[11px] text-emerald-800/80">
                                    Selecciona el proveedor e indica el punto exacto donde se retirará el vehículo nuevo. El conductor se asignará posteriormente desde Alistamiento.
                                </p>
                            </div>
                            <a
                                :href="route('proveedores.index')"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-1 rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                            >
                                + Gestionar / Crear Proveedor ↗
                            </a>
                        </div>

                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label for="nuevos-proveedor" class="block text-sm font-medium text-gray-800">
                                    Proveedor *
                                </label>
                                <select
                                    id="nuevos-proveedor"
                                    v-model="form.id_proveedor"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 bg-white text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="" disabled>Seleccione un proveedor...</option>
                                    <option
                                        v-for="prov in proveedores"
                                        :key="prov.id_proveedor"
                                        :value="prov.id_proveedor"
                                    >
                                        {{ prov.nombre }} — {{ prov.ruc_cedula || prov.cedula }}{{ prov.ciudad ? ` (${prov.ciudad})` : '' }}
                                    </option>
                                </select>
                                <p v-if="!proveedores.length" class="mt-1 text-xs text-amber-700">
                                    No hay proveedores registrados aún. Crea uno desde el botón superior y recarga la página.
                                </p>
                                <p v-if="form.errors.id_proveedor" class="mt-1 text-xs text-red-600">
                                    {{ form.errors.id_proveedor }}
                                </p>
                            </div>

                            <div>
                                <label for="nuevos-lugar-retiro" class="block text-sm font-medium text-gray-800">
                                    Lugar a retirar el vehículo *
                                </label>
                                <select
                                    id="nuevos-lugar-retiro"
                                    v-model="form.lugar_retiro"
                                    required
                                    :disabled="!form.id_proveedor || !lugaresRetiroProveedor.length"
                                    class="mt-1 block w-full rounded-md border-gray-300 bg-white text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500 disabled:cursor-not-allowed disabled:bg-gray-100"
                                >
                                    <option value="" disabled>
                                        {{
                                            !form.id_proveedor
                                                ? 'Seleccione primero un proveedor...'
                                                : lugaresRetiroProveedor.length
                                                    ? 'Seleccione un lugar de retiro...'
                                                    : 'Sin lugares de retiro configurados en este proveedor'
                                        }}
                                    </option>
                                    <option
                                        v-for="(lugar, idx) in lugaresRetiroProveedor"
                                        :key="`nuevo-lugar-${idx}`"
                                        :value="lugar"
                                    >
                                        {{ lugar }}
                                    </option>
                                </select>
                                <p
                                    v-if="form.id_proveedor && !lugaresRetiroProveedor.length"
                                    class="mt-1 text-xs text-amber-700"
                                >
                                    Este proveedor no tiene lugares de retiro registrados. Edítalo en
                                    <a
                                        :href="route('proveedores.index')"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="font-bold underline hover:text-amber-900"
                                    >
                                        Proveedores ↗
                                    </a>
                                    y recarga la página.
                                </p>
                                <p v-if="form.errors.lugar_retiro" class="mt-1 text-xs text-red-600">
                                    {{ form.errors.lugar_retiro }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- FOTOS COMERCIALES OPCIONALES -->
                    <div>
                        <label for="imagenes-nuevos" class="block text-sm font-medium text-gray-700">
                            Fotos del vehículo (opcional, máximo 10)
                        </label>
                        <div class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-center">
                            <input
                                id="imagenes-nuevos"
                                ref="imagenesInput"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                multiple
                                aria-describedby="imagenes-nuevos-ayuda"
                                class="peer sr-only"
                                @input="form.imagenes = Array.from($event.target.files ?? [])"
                            />
                            <label
                                for="imagenes-nuevos"
                                class="inline-flex w-fit cursor-pointer items-center gap-2 rounded-lg bg-yellow-500 px-4 py-2.5 text-sm font-bold text-gray-900 shadow-sm transition hover:bg-yellow-400 peer-focus-visible:ring-2 peer-focus-visible:ring-yellow-500 peer-focus-visible:ring-offset-2"
                            >
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    class="h-5 w-5"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                    stroke-width="1.8"
                                    aria-hidden="true"
                                >
                                    <rect x="3" y="3" width="18" height="18" rx="2" />
                                    <circle cx="8.5" cy="8.5" r="1.5" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 15-5-5L5 21" />
                                </svg>
                                Añadir fotos
                            </label>
                            <p id="imagenes-nuevos-ayuda" class="text-xs text-gray-500">
                                JPG, PNG o WebP; máximo 5 MB por imagen.
                            </p>
                        </div>
                        <p v-if="form.imagenes.length" class="mt-1 text-xs text-gray-600">
                            {{ form.imagenes.length }} foto(s) seleccionada(s).
                        </p>
                        <p v-if="form.errors.imagenes" class="mt-1 text-sm text-red-600">
                            {{ form.errors.imagenes }}
                        </p>
                        <p
                            v-for="(error, index) in erroresImagenes"
                            :key="index"
                            class="mt-1 text-sm text-red-600"
                        >
                            {{ error }}
                        </p>
                    </div>

                    <div class="flex justify-end">
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="rounded-md bg-emerald-600 px-5 py-2.5 text-sm font-bold text-white shadow transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ form.processing ? 'Enviando a validación...' : 'Enviar vehículo nuevo a Validación de Documentos' }}
                        </button>
                    </div>
                </form>

                <!-- FORMULARIO MANUAL CON AUTOCOMPLETADO POR PLACA (EMPRESA O FALLBACK DE GEMINI) -->
                <form
                    v-if="mostrarFormularioIngreso"
                    @submit.prevent="enviarFormulario"
                    class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg"
                >
                    <div v-if="categoriaSeleccionada === 'empresa'" class="space-y-4">
                        <div class="rounded-md border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                            <strong>Ingreso categoría Empresa:</strong> Al guardar, el vehículo se enviará directamente a revisión manual, donde podrás escanear y comparar la matrícula.
                        </div>

                        <!-- DATOS DE PROVEEDOR Y LUGAR DE RETIRO (EXCLUSIVO EMPRESA) -->
                        <div class="rounded-lg border border-indigo-200 bg-indigo-50/40 p-4">
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-indigo-200 pb-2">
                                <div>
                                    <h3 class="text-sm font-bold text-indigo-950">
                                        Proveedor y Lugar de Retiro
                                    </h3>
                                    <p class="text-[11px] text-indigo-800/80">
                                        Selecciona la empresa proveedora e indica el punto exacto donde se retirará el vehículo.
                                    </p>
                                </div>
                                <a
                                    :href="route('proveedores.index')"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 rounded-md bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 shadow-xs transition hover:bg-gray-800"
                                >
                                    + Gestionar / Crear Proveedor ↗
                                </a>
                            </div>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-12">
                                <div class="md:col-span-5">
                                    <label for="empresa-proveedor" class="block text-sm font-medium text-gray-800">
                                        Proveedor *
                                    </label>
                                    <select
                                        id="empresa-proveedor"
                                        v-model="form.id_proveedor"
                                        required
                                        class="mt-1 block w-full rounded-md border-gray-300 bg-white text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                    >
                                        <option value="" disabled>Seleccione un proveedor...</option>
                                        <option
                                            v-for="prov in proveedores"
                                            :key="prov.id_proveedor"
                                            :value="prov.id_proveedor"
                                        >
                                            {{ prov.nombre }} — {{ prov.ruc_cedula || prov.cedula }}{{ prov.ciudad ? ` (${prov.ciudad})` : '' }}
                                        </option>
                                    </select>
                                    <p v-if="!proveedores.length" class="mt-1 text-xs text-amber-700">
                                        No hay proveedores registrados aún. Crea uno desde el botón superior y recarga la página.
                                    </p>
                                    <p v-if="form.errors.id_proveedor" class="mt-1 text-xs text-red-600">
                                        {{ form.errors.id_proveedor }}
                                    </p>
                                </div>

                                <div class="md:col-span-3">
                                    <span class="block text-sm font-medium text-gray-800">
                                        Modalidad de agrupación
                                    </span>
                                    <label
                                        for="empresa-es-ingreso-lote"
                                        class="mt-1 flex cursor-pointer items-start gap-2.5 rounded-md border px-3 py-2 transition"
                                        :class="
                                            form.es_ingreso_lote
                                                ? 'border-indigo-300 bg-indigo-50/70'
                                                : 'border-amber-300 bg-amber-50/80'
                                        "
                                    >
                                        <input
                                            id="empresa-es-ingreso-lote"
                                            v-model="form.es_ingreso_lote"
                                            type="checkbox"
                                            class="mt-0.5 h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <span class="text-xs leading-snug">
                                            <span class="block font-bold text-gray-900">
                                                Ingreso por lote
                                            </span>
                                            <span class="mt-0.5 block text-[11px] text-gray-600">
                                                Si se desmarca, en Documentos se permitirá subir comprobante de pago y dejar la factura pendiente.
                                            </span>
                                        </span>
                                    </label>
                                    <p v-if="form.errors.es_ingreso_lote" class="mt-1 text-xs text-red-600">
                                        {{ form.errors.es_ingreso_lote }}
                                    </p>
                                </div>

                                <div class="md:col-span-4">
                                    <label for="empresa-lugar-retiro" class="block text-sm font-medium text-gray-800">
                                        Lugar a retirar el vehículo *
                                    </label>
                                    <select
                                        id="empresa-lugar-retiro"
                                        v-model="form.lugar_retiro"
                                        required
                                        :disabled="!form.id_proveedor || !lugaresRetiroProveedor.length"
                                        class="mt-1 block w-full rounded-md border-gray-300 bg-white text-sm shadow-sm focus:border-yellow-500 focus:ring-yellow-500 disabled:cursor-not-allowed disabled:bg-gray-100"
                                    >
                                        <option value="" disabled>
                                            {{
                                                !form.id_proveedor
                                                    ? 'Seleccione primero un proveedor...'
                                                    : lugaresRetiroProveedor.length
                                                        ? 'Seleccione un lugar de retiro...'
                                                        : 'Sin lugares de retiro configurados en este proveedor'
                                            }}
                                        </option>
                                        <option
                                            v-for="(lugar, idx) in lugaresRetiroProveedor"
                                            :key="`empresa-lugar-${idx}`"
                                            :value="lugar"
                                        >
                                            {{ lugar }}
                                        </option>
                                    </select>
                                    <p
                                        v-if="form.id_proveedor && !lugaresRetiroProveedor.length"
                                        class="mt-1 text-xs text-amber-700"
                                    >
                                        Este proveedor no tiene lugares de retiro registrados. Edítalo en
                                        <a
                                            :href="route('proveedores.index')"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="font-bold underline hover:text-amber-900"
                                        >
                                            Proveedores ↗
                                        </a>
                                        y recarga la página.
                                    </p>
                                    <p v-if="form.errors.lugar_retiro" class="mt-1 text-xs text-red-600">
                                        {{ form.errors.lugar_retiro }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Alertas de error de validación en Laravel -->
                    <div v-if="Object.keys(form.errors).length > 0" class="mb-4 border-l-4 border-red-500 bg-red-50 p-4">
                        <p class="font-bold text-red-700">Por favor corrige los siguientes errores:</p>
                        <ul class="list-inside list-disc text-sm text-red-600">
                            <li v-for="(error, campo) in form.errors" :key="campo">{{ error }}</li>
                        </ul>
                    </div>

                    <!-- BARRA DE AUTOCOMPLETADO POR PLACA -->
                    <div class="mb-6 rounded-lg bg-gray-900 p-5 text-white shadow-md">
                        <div class="flex flex-col items-center justify-between gap-4 md:flex-row">
                            <div>
                                <h3 class="text-sm font-extrabold uppercase tracking-wider text-yellow-400">
                                    Autocompletar Datos por Placa
                                </h3>
                                <p class="mt-0.5 text-xs text-gray-300">
                                    Ingresa la placa del vehículo para rellenar Chasis, Motor, Marca, Modelo, Año y País automáticamente.
                                </p>
                            </div>

                            <div class="flex w-full items-center gap-2 md:w-auto">
                                <input
                                    v-model="form.id_vehiculo"
                                    @keyup.enter="buscarPorPlaca"
                                    type="text"
                                    placeholder="Placa (ej. PFY2582)"
                                    :disabled="cargandoPlaca"
                                    aria-label="Placa del vehículo"
                                    required
                                    class="w-full rounded-md border-gray-600 bg-gray-800 px-3 py-2 font-mono text-sm uppercase text-white focus:border-yellow-500 focus:ring-yellow-500 md:w-48"
                                />
                                <button
                                    type="button"
                                    @click="buscarPorPlaca"
                                    :disabled="cargandoPlaca"
                                    class="whitespace-nowrap rounded-md bg-yellow-500 px-5 py-2 text-sm font-bold text-black shadow transition hover:bg-yellow-600 disabled:opacity-50"
                                >
                                    {{ cargandoPlaca ? 'Buscando datos...' : 'Buscar Placa' }}
                                </button>
                            </div>
                        </div>

                        <div
                            v-if="cargandoPlaca"
                            role="progressbar"
                            aria-label="Buscando información de la placa"
                            class="mt-4 h-1.5 overflow-hidden rounded-full bg-gray-700"
                        >
                            <div class="loading-bar__indicator h-full w-1/3 rounded-full bg-yellow-400" />
                        </div>

                        <div
                            v-if="mensajePlaca"
                            class="mt-3 border-t border-gray-700 pt-3 text-xs font-semibold"
                            :class="tipoMensaje === 'exito' ? 'text-green-400' : 'text-amber-400'"
                        >
                            {{ mensajePlaca }}
                        </div>
                    </div>

                    <!-- SECCIÓN 1: Identificación de serie -->
                    <div>
                        <h3 class="mb-4 border-b pb-2 text-lg font-bold text-gray-800">1. Identificación Técnica</h3>
                        <div class="mb-4">
                            <label for="imagenes" class="block text-sm font-medium text-gray-700">
                                Imágenes del vehículo (opcional, máximo 10)
                            </label>
                            <div class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-center">
                                <input
                                    id="imagenes"
                                    ref="imagenesInput"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    multiple
                                    aria-describedby="imagenes-ayuda"
                                    class="peer sr-only"
                                    @input="form.imagenes = Array.from($event.target.files ?? [])"
                                />
                                <label
                                    for="imagenes"
                                    class="inline-flex w-fit cursor-pointer items-center gap-2 rounded-lg bg-yellow-500 px-4 py-2.5 text-sm font-bold text-gray-900 shadow-sm transition hover:bg-yellow-400 peer-focus-visible:ring-2 peer-focus-visible:ring-yellow-500 peer-focus-visible:ring-offset-2"
                                >
                                    <svg
                                        xmlns="http://www.w3.org/2000/svg"
                                        class="h-5 w-5"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.8"
                                        aria-hidden="true"
                                    >
                                        <rect x="3" y="3" width="18" height="18" rx="2" />
                                        <circle cx="8.5" cy="8.5" r="1.5" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 15-5-5L5 21" />
                                    </svg>
                                    Añadir imágenes
                                </label>
                                <p id="imagenes-ayuda" class="text-xs text-gray-500">
                                    JPG, PNG o WebP; máximo 5 MB por imagen.
                                </p>
                            </div>
                            <p v-if="form.imagenes.length" class="mt-1 text-xs text-gray-600">
                                {{ form.imagenes.length }} imagen(es) seleccionada(s).
                            </p>
                            <p v-if="form.errors.imagenes" class="mt-1 text-sm text-red-600">
                                {{ form.errors.imagenes }}
                            </p>
                            <p
                                v-for="(error, index) in erroresImagenes"
                                :key="index"
                                class="mt-1 text-sm text-red-600"
                            >
                                {{ error }}
                            </p>
                        </div>
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Chasis (VIN)</label>
                                <input v-model="form.chasis" type="text" class="mt-1 block w-full rounded-md border-gray-300 font-mono uppercase shadow-sm" required />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Número de Motor</label>
                                <input v-model="form.motor" type="text" class="mt-1 block w-full rounded-md border-gray-300 font-mono uppercase shadow-sm" required />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Cilindraje (cc)</label>
                                <input v-model="form.cilindraje" type="text" placeholder="Ej: 1600" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" required />
                            </div>
                        </div>
                    </div>

                    <!-- SECCIÓN 2: Catálogos y Características -->
                    <div>
                        <h3 class="mb-4 border-b pb-2 text-lg font-bold text-gray-800">2. Características del Vehículo</h3>
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Marca</label>
                                <CatalogoCombobox
                                    v-model="form.id_marca"
                                    :options="listaMarcas"
                                    value-key="id_marca"
                                    tipo="marca"
                                    placeholder="Buscar o crear marca..."
                                    :required="true"
                                    @created="({ lista }) => (listaMarcas = lista)"
                                    @update:texto-nuevo="(val) => (form.nombre_marca_nuevo = val)"
                                />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Modelo</label>
                                <input v-model="form.modelo" type="text" placeholder="Ej: Hilux / Gol" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" required />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Tipo de Vehículo</label>
                                <CatalogoCombobox
                                    v-model="form.tipo_vehiculo"
                                    :options="listaTiposVehiculo"
                                    value-key="nombre"
                                    tipo="tipo_vehiculo"
                                    placeholder="Ej: SEDAN / SUV / CAMIONETA"
                                    @created="({ lista }) => (listaTiposVehiculo = lista)"
                                />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Tipo de Servicio</label>
                                <CatalogoCombobox
                                    v-model="form.servicio"
                                    :options="listaServicios"
                                    value-key="nombre"
                                    tipo="tipo_servicio"
                                    placeholder="Ej: USO PARTICULAR"
                                    @created="({ lista }) => (listaServicios = lista)"
                                />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Clase</label>
                                <CatalogoCombobox
                                    v-model="form.id_clase"
                                    :options="listaClases"
                                    value-key="id_clase"
                                    tipo="clase"
                                    placeholder="Buscar o crear clase..."
                                    :required="true"
                                    @created="({ lista }) => (listaClases = lista)"
                                    @update:texto-nuevo="(val) => (form.nombre_clase_nuevo = val)"
                                />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Año</label>
                                <input v-model="form.anio" type="number" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" required />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Color</label>
                                <CatalogoCombobox
                                    v-model="form.id_color"
                                    :options="listaColores"
                                    value-key="id_color"
                                    tipo="color"
                                    placeholder="Buscar o crear color..."
                                    :required="true"
                                    @created="({ lista }) => (listaColores = lista)"
                                    @update:texto-nuevo="(val) => (form.nombre_color_nuevo = val)"
                                />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">País de Origen</label>
                                <CatalogoCombobox
                                    v-model="form.id_pais"
                                    :options="listaPaises"
                                    value-key="id_pais"
                                    tipo="pais"
                                    placeholder="Buscar o crear país..."
                                    :required="true"
                                    @created="({ lista }) => (listaPaises = lista)"
                                    @update:texto-nuevo="(val) => (form.nombre_pais_nuevo = val)"
                                />
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Combustible</label>
                                <select v-model="form.id_tipo_combustible" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" required>
                                    <option value="" disabled>Seleccione...</option>
                                    <option v-for="item in listaCombustibles" :key="item.id_tipo_combustible" :value="item.id_tipo_combustible">
                                        {{ item.nombre }}
                                    </option>
                                </select>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Transmisión</label>
                                <select v-model="form.id_transmision" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" required>
                                    <option value="" disabled>Seleccione...</option>
                                    <option v-for="item in listaTransmisiones" :key="item.id_transmision" :value="item.id_transmision">
                                        {{ item.nombre }}
                                    </option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- SECCIÓN 3: Negociación y Ubicación -->
                    <div>
                        <h3 class="mb-4 border-b pb-2 text-lg font-bold text-gray-800">3. Datos de Compra y Recepción</h3>
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Costo Adquisición ($)</label>
                                <input v-model="form.costo_adquisicion" type="number" step="0.01" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" required />
                            </div>
                            <div v-if="categoriaSeleccionada === 'particular'" class="rounded-md border border-gray-200 bg-gray-50 p-3">
                                <label for="tiene-descuento-multas-manual" class="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-gray-700">
                                    <input
                                        id="tiene-descuento-multas-manual"
                                        v-model="form.tiene_descuento_multas"
                                        type="checkbox"
                                        class="h-4 w-4 rounded border-gray-300 text-yellow-600 focus:ring-yellow-500"
                                    />
                                    <span>¿Existe descuento por multas?</span>
                                </label>
                                <div v-if="form.tiene_descuento_multas" class="mt-2.5">
                                    <label for="descuento-multas-manual" class="block text-xs font-medium text-gray-700">
                                        Valor del descuento por multas ($) *
                                    </label>
                                    <input
                                        id="descuento-multas-manual"
                                        v-model="form.descuento_multas"
                                        type="number"
                                        min="0"
                                        :max="form.costo_adquisicion || undefined"
                                        step="0.01"
                                        required
                                        placeholder="0.00"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                    />
                                    <p v-if="excedeCostoAdquisicion" role="alert" class="mt-1 text-xs font-semibold text-red-600">
                                        El descuento por multas no puede ser mayor al costo de adquisición (${{ Number(form.costo_adquisicion || 0).toFixed(2) }}).
                                    </p>
                                    <p v-else-if="form.errors.descuento_multas" class="mt-1 text-xs text-red-600">{{ form.errors.descuento_multas }}</p>
                                </div>
                            </div>
                            <div v-if="categoriaSeleccionada === 'particular'">
                                <label for="forma-pago-manual" class="block text-sm font-medium text-gray-700">
                                    Forma de Pago *
                                </label>
                                <select
                                    id="forma-pago-manual"
                                    v-model="form.forma_pago"
                                    required
                                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                                >
                                    <option value="" disabled>Seleccione método de pago...</option>
                                    <option value="contado">De contado</option>
                                    <option value="credito">Crédito</option>
                                    <option value="cuotas_contado">Cuotas de contado</option>
                                </select>
                                <p v-if="form.errors.forma_pago" class="mt-1 text-xs text-red-600">{{ form.errors.forma_pago }}</p>
                            </div>
                            <div v-if="categoriaSeleccionada === 'empresa'">
                                <label class="block text-sm font-medium text-gray-700">Comentario para revisión (opcional)</label>
                                <input v-model="form.comentario_solicitud" type="text" maxlength="2000" placeholder="Observaciones para quien revisa..." class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
                            </div>
                        </div>
                    </div>

                    <div class="flex justify-end">
                        <button
                            type="submit"
                            :disabled="form.processing || excedeCostoAdquisicion"
                            class="rounded-md bg-indigo-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-800 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ form.processing
                                ? 'Enviando...'
                                : (categoriaSeleccionada === 'empresa' || form.documento_matricula)
                                    ? 'Enviar a revisión manual'
                                    : 'Registrar vehículo manualmente' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
@keyframes loading-bar {
    from {
        transform: translateX(-100%);
    }

    to {
        transform: translateX(300%);
    }
}

.loading-bar__indicator {
    animation: loading-bar 1.4s ease-in-out infinite;
}

@media (prefers-reduced-motion: reduce) {
    .loading-bar__indicator {
        animation: none;
        width: 100%;
    }
}
</style>