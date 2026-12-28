<script setup>
import BloquesRepuestosAccesorios from '@/Components/Alistamiento/BloquesRepuestosAccesorios.vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    vehiculo: {
        type: Object,
        required: true,
    },
    catalogoRepuestos: {
        type: Array,
        default: () => [],
    },
    catalogoAccesorios: {
        type: Array,
        default: () => [],
    },
    catalogoTapiceriaPiezas: {
        type: Array,
        default: () => [],
    },
    servicioVolante: {
        type: Object,
        default: null,
    },
    estadosLlantaCatalogo: {
        type: Array,
        default: () => [
            { clave: 'desgastada_lisa', etiqueta: 'Desgastada / Lisa' },
            { clave: 'cortada_golpeada', etiqueta: 'Cortada / Golpeada' },
            { clave: 'faltante_no_tiene', etiqueta: 'Faltante / No tiene' },
            { clave: 'caducada', etiqueta: 'Caducada' },
        ],
    },
    proveedoresEtapa1: {
        type: Object,
        default: () => ({ tapiceria: [], volantes: [], placas: [], plasticos: [] }),
    },
    catalogoOrdenTrabajoInterno: {
        type: Array,
        default: () => [],
    },
});

const CATALOGO_ORDEN_TRABAJO_RESPALDO = [
    {
        area: 'Techo',
        etiqueta: 'Techo (cielo del vehículo)',
        niveles: [
            {
                nivel: 1,
                minutos_estandar: 30,
                descripcion: 'Tapizado casi o nada sucio sin manchas que no toque desarmar o negros.',
            },
            {
                nivel: 2,
                minutos_estandar: 60,
                descripcion: 'Tapizados sucios, manchados o de colores claros y que toque desarmar.',
            },
        ],
    },
    {
        area: 'Asientos',
        etiqueta: 'Asientos',
        niveles: [
            {
                nivel: 1,
                minutos_estandar: 30,
                descripcion: 'Tapizado casi o nada sucio sin manchas o que tengan forros o sean de cuero.',
            },
            {
                nivel: 2,
                minutos_estandar: 60,
                descripcion: 'Tapizados sucios, manchados o de colores claros que toquen fregar.',
            },
            {
                nivel: 3,
                minutos_estandar: 90,
                descripcion: 'Tapizado percudido que toque desarmar.',
            },
        ],
    },
    {
        area: 'Piso',
        etiqueta: 'Piso',
        niveles: [
            {
                nivel: 1,
                minutos_estandar: 30,
                descripcion: 'Tapizado casi o nada sucio sin manchas.',
            },
            {
                nivel: 2,
                minutos_estandar: 60,
                descripcion: 'Tapizados sucios manchados que toquen fregar.',
            },
            {
                nivel: 3,
                minutos_estandar: 90,
                descripcion: 'Que esté manchado y lleno de grasa y toque desarmar.',
            },
        ],
    },
    {
        area: 'Entradas',
        etiqueta: 'Entradas',
        niveles: [
            {
                nivel: 1,
                minutos_estandar: 30,
                descripcion: 'Carros de casa y que no estén sucios (entre las puertas, compuerta y motor), vehículo que venga previamente de lavadora.',
            },
            {
                nivel: 2,
                minutos_estandar: 60,
                descripcion: 'Carros muy sucios (entre las puertas, compuerta y motor), vehículo que venga previamente de lavadora.',
            },
        ],
    },
    {
        area: 'Chasis',
        etiqueta: 'Chasis',
        niveles: [
            {
                nivel: 1,
                minutos_estandar: 30,
                descripcion: 'Vehículo que toque pintar la mesa protector del cárter y hojas que no se necesite lijar.',
            },
            {
                nivel: 2,
                minutos_estandar: 90,
                descripcion: 'Vehículo que toque pintar la mesa protector, tambores, cárter y hojas que necesite lijar.',
            },
        ],
    },
];

const areasOrdenTrabajoInterno = computed(() =>
    props.catalogoOrdenTrabajoInterno && props.catalogoOrdenTrabajoInterno.length > 0
        ? props.catalogoOrdenTrabajoInterno
        : CATALOGO_ORDEN_TRABAJO_RESPALDO,
);

const emit = defineEmits(['ir-etapa2']);

// Catálogos locales reactivos para reflejar al instante ítems creados en BD
const repuestosCatalogoLocal = ref([...props.catalogoRepuestos]);
const accesoriosCatalogoLocal = ref([...props.catalogoAccesorios]);

watch(
    () => props.catalogoRepuestos,
    (nuevos) => {
        repuestosCatalogoLocal.value = [...nuevos];
    },
);
watch(
    () => props.catalogoAccesorios,
    (nuevos) => {
        accesoriosCatalogoLocal.value = [...nuevos];
    },
);

// Control de acordeones compactos
const bloquesAbiertos = reactive({
    ordenInterna: true,
    a: true,
    b: false,
    c: true,
    d: false,
});

const clonarNivelesOrdenInterna = (ordenSrc) => {
    const nivelesOrig = ordenSrc?.niveles ?? ordenSrc ?? {};
    return {
        Techo: nivelesOrig.Techo ? Number(nivelesOrig.Techo) : null,
        Asientos: nivelesOrig.Asientos ? Number(nivelesOrig.Asientos) : null,
        Piso: nivelesOrig.Piso ? Number(nivelesOrig.Piso) : null,
        Entradas: nivelesOrig.Entradas ? Number(nivelesOrig.Entradas) : null,
        Chasis: nivelesOrig.Chasis ? Number(nivelesOrig.Chasis) : null,
    };
};

const clonarInspeccion = (origen) => {
    const src = origen ?? {};
    return {
        cambio_aceite: Boolean(src.cambio_aceite),
        cambio_aceite_observacion: src.cambio_aceite_observacion ?? '',
        refrigerante: Boolean(src.refrigerante),
        refrigerante_observacion: src.refrigerante_observacion ?? '',
        estado_placa: src.estado_placa === 'mal_estado' ? 'mal_estado' : 'buen_estado',
        cantidad_placas: Number(src.cantidad_placas) === 2 ? 2 : 1,
        tipo_trabajo_placa: ['restauracion', 'fabricacion', '1_restauracion_1_fabricacion'].includes(src.tipo_trabajo_placa)
            ? src.tipo_trabajo_placa
            : 'restauracion',
        placa_proveedor_id: src.placa_proveedor_id ?? '',
        placa_observacion: src.placa_observacion ?? '',
        requiere_tapiceria: Boolean(src.requiere_tapiceria),
        tapiceria_proveedor_id: src.tapiceria_proveedor_id ?? '',
        tapiceria_cantidad_piezas: src.tapiceria_cantidad_piezas !== undefined && src.tapiceria_cantidad_piezas !== null
            ? Number(src.tapiceria_cantidad_piezas)
            : 1,
        piezas_esponja: Number(src.piezas_esponja || 0),
        tapiceria_piezas_claves: Array.isArray(src.tapiceria_piezas_claves)
            ? [...src.tapiceria_piezas_claves]
            : [],
        tapiceria_observacion: src.tapiceria_observacion ?? '',
        requiere_volante: Boolean(src.requiere_volante),
        volante_proveedor_id: src.volante_proveedor_id ?? '',
        volante_observacion: src.volante_observacion ?? '',
        requiere_plasticos: Boolean(src.requiere_plasticos),
        plasticos_proveedor_id: src.plasticos_proveedor_id ?? '',
        plasticos_cantidad_piezas: Number(src.plasticos_cantidad_piezas || 1),
        plasticos_detalle: src.plasticos_detalle ?? '',
        requiere_tapacubos: Boolean(src.requiere_tapacubos),
        tapacubos_cantidad: Number(src.tapacubos_cantidad || 1),
        tapacubos_observacion: src.tapacubos_observacion ?? '',
        requiere_lijado_externo: Boolean(
            src.requiere_lijado_externo ?? props.vehiculo?.requiere_lijado_externo ?? false,
        ),
        orden_trabajo_interno: {
            niveles: clonarNivelesOrdenInterna(
                src.orden_trabajo_interno ?? props.vehiculo?.orden_trabajo_interno,
            ),
        },
        repuestos: Array.isArray(src.repuestos)
            ? src.repuestos.map((r) => ({ ...r }))
            : [],
        accesorios: Array.isArray(src.accesorios)
            ? src.accesorios.map((a) => ({ ...a }))
            : [],
    };
};

const etapa1Form = useForm({
    inspeccion: clonarInspeccion(props.vehiculo?.inspeccion_etapa1),
});

watch(
    () => props.vehiculo?.id_vehiculo,
    () => {
        etapa1Form.inspeccion = clonarInspeccion(props.vehiculo?.inspeccion_etapa1);
        etapa1Form.clearErrors();
    },
);

const togglePiezaTapiceria = (clave) => {
    const lista = etapa1Form.inspeccion.tapiceria_piezas_claves;
    const idx = lista.indexOf(clave);
    if (idx === -1) {
        lista.push(clave);
    } else {
        lista.splice(idx, 1);
    }
    if (lista.length > etapa1Form.inspeccion.tapiceria_cantidad_piezas) {
        etapa1Form.inspeccion.tapiceria_cantidad_piezas = lista.length;
    }
};

// Buscador dinámico de Repuestos (Bloque C)
const busquedaRepuesto = ref('');
const menuRepuestoAbierto = ref(false);
const creandoRepuesto = ref(false);

const repuestosFiltrados = computed(() => {
    const q = busquedaRepuesto.value.trim().toLowerCase();
    const yaAgregados = new Set(
        etapa1Form.inspeccion.repuestos.map((r) => r.nombre.toLowerCase()),
    );
    return repuestosCatalogoLocal.value
        .filter((item) => !yaAgregados.has(item.nombre.toLowerCase()))
        .filter((item) => !q || item.nombre.toLowerCase().includes(q))
        .slice(0, 14);
});

const existeExactoRepuesto = computed(() => {
    const q = busquedaRepuesto.value.trim().toLowerCase();
    if (!q) return true;
    return repuestosCatalogoLocal.value.some((i) => i.nombre.toLowerCase() === q);
});

const agregarRepuestoDeCatalogo = (item) => {
    const esLlanta =
        Boolean(item.requiere_estado_llanta) ||
        item.nombre.toLowerCase().includes('llanta');

    etapa1Form.inspeccion.repuestos.push({
        catalogo_id: item.id ?? null,
        nombre: item.nombre,
        cantidad: 1,
        requiere_estado_llanta: esLlanta,
        estado_llanta: esLlanta ? 'desgastada_lisa' : null,
        observacion: '',
    });
    busquedaRepuesto.value = '';
    menuRepuestoAbierto.value = false;
};

const crearYAgregarRepuesto = async () => {
    const nombre = busquedaRepuesto.value.trim();
    if (!nombre || creandoRepuesto.value) return;

    creandoRepuesto.value = true;
    try {
        const { data } = await axios.post(route('alistamiento.catalogo-repuestos.store'), {
            nombre,
            categoria: 'repuesto',
        });
        if (data?.item) {
            if (!repuestosCatalogoLocal.value.some((i) => i.id === data.item.id)) {
                repuestosCatalogoLocal.value.push(data.item);
            }
            agregarRepuestoDeCatalogo(data.item);
        }
    } finally {
        creandoRepuesto.value = false;
    }
};

const quitarRepuesto = (idx) => {
    etapa1Form.inspeccion.repuestos.splice(idx, 1);
};

// Buscador dinámico de Accesorios (Bloque D)
const busquedaAccesorio = ref('');
const menuAccesorioAbierto = ref(false);
const creandoAccesorio = ref(false);

const accesoriosFiltrados = computed(() => {
    const q = busquedaAccesorio.value.trim().toLowerCase();
    const yaAgregados = new Set(
        etapa1Form.inspeccion.accesorios.map((a) => a.nombre.toLowerCase()),
    );
    return accesoriosCatalogoLocal.value
        .filter((item) => !yaAgregados.has(item.nombre.toLowerCase()))
        .filter((item) => !q || item.nombre.toLowerCase().includes(q))
        .slice(0, 14);
});

const existeExactoAccesorio = computed(() => {
    const q = busquedaAccesorio.value.trim().toLowerCase();
    if (!q) return true;
    return accesoriosCatalogoLocal.value.some((i) => i.nombre.toLowerCase() === q);
});

const agregarAccesorioDeCatalogo = (item) => {
    etapa1Form.inspeccion.accesorios.push({
        catalogo_id: item.id ?? null,
        nombre: item.nombre,
        cantidad: 1,
        observacion: '',
    });
    busquedaAccesorio.value = '';
    menuAccesorioAbierto.value = false;
};

const crearYAgregarAccesorio = async () => {
    const nombre = busquedaAccesorio.value.trim();
    if (!nombre || creandoAccesorio.value) return;

    creandoAccesorio.value = true;
    try {
        const { data } = await axios.post(route('alistamiento.catalogo-repuestos.store'), {
            nombre,
            categoria: 'accesorio',
        });
        if (data?.item) {
            if (!accesoriosCatalogoLocal.value.some((i) => i.id === data.item.id)) {
                accesoriosCatalogoLocal.value.push(data.item);
            }
            agregarAccesorioDeCatalogo(data.item);
        }
    } finally {
        creandoAccesorio.value = false;
    }
};

const quitarAccesorio = (idx) => {
    etapa1Form.inspeccion.accesorios.splice(idx, 1);
};

// Contadores por bloque y resumen en tiempo real de órdenes para Compras
const conteoBloqueA = computed(() => {
    const i = etapa1Form.inspeccion;
    return (
        (i.cambio_aceite ? 1 : 0) +
        (i.refrigerante ? 1 : 0) +
        (i.estado_placa === 'mal_estado' ? 1 : 0)
    );
});

const conteoBloqueB = computed(() => {
    const i = etapa1Form.inspeccion;
    return (
        (i.requiere_tapiceria ? 1 : 0) +
        (i.requiere_volante ? 1 : 0) +
        (i.requiere_plasticos ? 1 : 0) +
        (i.requiere_tapacubos ? 1 : 0)
    );
});

const conteoBloqueC = computed(() => etapa1Form.inspeccion.repuestos.length);
const conteoBloqueD = computed(() => etapa1Form.inspeccion.accesorios.length);

const seleccionarNivelOrdenInterna = (area, nivel) => {
    const actual = etapa1Form.inspeccion.orden_trabajo_interno?.niveles?.[area] ?? null;
    if (!etapa1Form.inspeccion.orden_trabajo_interno) {
        etapa1Form.inspeccion.orden_trabajo_interno = { niveles: {} };
    }
    etapa1Form.inspeccion.orden_trabajo_interno.niveles[area] = actual === nivel ? null : nivel;
};

const resumenOrdenTrabajoInterno = computed(() => {
    const nivelesSel = etapa1Form.inspeccion.orden_trabajo_interno?.niveles ?? {};
    let totalMinutos = 0;
    const seleccionadas = [];

    for (const grupo of areasOrdenTrabajoInterno.value) {
        const niv = Number(nivelesSel[grupo.area] || 0);
        if (!niv) continue;
        const meta = (grupo.niveles || []).find((n) => Number(n.nivel) === niv);
        if (!meta) continue;
        const mins = Number(meta.minutos_estandar || 0);
        totalMinutos += mins;
        seleccionadas.push({
            area: grupo.area,
            etiqueta: grupo.etiqueta,
            nivel: niv,
            minutos: mins,
            descripcion: meta.descripcion,
        });
    }

    const horasDecimal = (totalMinutos / 60).toFixed(1).replace(/\.0$/, '');
    const h = Math.floor(totalMinutos / 60);
    const m = totalMinutos % 60;
    const textoHoras = totalMinutos === 0
        ? '0h'
        : m === 0
          ? `${h}h`
          : h > 0
            ? `${h}h ${m}m (${horasDecimal}h)`
            : `${m} min (${horasDecimal}h)`;

    return {
        items: seleccionadas,
        totalMinutos,
        horasDecimal,
        textoHoras,
    };
});

const formatoMoneda = (valor) =>
    `$${Number(valor || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const calcularEstimadoRubro = (rubro, proveedorId, cantidadPiezas = 1) => {
    const lista = props.proveedoresEtapa1?.[rubro] || [];
    const prov = lista.find((p) => Number(p.id) === Number(proveedorId));
    if (!prov) {
        return null;
    }

    const idClase = props.vehiculo?.id_clase ? Number(props.vehiculo.id_clase) : null;
    const piezas = Math.max(1, Number(cantidadPiezas || 1));
    const tarifas = Array.isArray(prov.tarifas) ? prov.tarifas : [];

    let tarifa = idClase !== null
        ? tarifas.find((t) => t.id_clase !== null && Number(t.id_clase) === idClase)
        : null;
    let origenEtiqueta = tarifa ? (tarifa.clase_nombre || props.vehiculo?.clase || 'Clase del vehículo') : '';

    if (!tarifa) {
        tarifa = tarifas.find((t) => t.id_clase === null) || null;
        if (tarifa) origenEtiqueta = 'Tarifa general';
    }

    if (tarifa) {
        const mod = tarifa.modalidad_cobro || prov.modalidad_cobro || 'por_orden';
        const unit = Number(tarifa.precio_unitario || 0);
        const total = mod === 'por_pieza' ? Number((unit * piezas).toFixed(2)) : Number(unit.toFixed(2));
        return {
            proveedorNombre: prov.nombre,
            modalidad: mod,
            precioUnitario: unit,
            piezas: mod === 'por_pieza' ? piezas : 1,
            total,
            origenEtiqueta,
            descripcion: tarifa.descripcion_item || '',
        };
    }

    const modBase = prov.modalidad_cobro || 'por_orden';
    if (prov.tarifa_base !== null && prov.tarifa_base !== undefined) {
        const unit = Number(prov.tarifa_base);
        const total = modBase === 'por_pieza' ? Number((unit * piezas).toFixed(2)) : Number(unit.toFixed(2));
        return {
            proveedorNombre: prov.nombre,
            modalidad: modBase,
            precioUnitario: unit,
            piezas: modBase === 'por_pieza' ? piezas : 1,
            total,
            origenEtiqueta: 'Tarifa base',
            descripcion: '',
        };
    }

    return {
        proveedorNombre: prov.nombre,
        modalidad: modBase,
        precioUnitario: null,
        piezas: modBase === 'por_pieza' ? piezas : 1,
        total: null,
        origenEtiqueta: 'Sin tarifa definida',
        descripcion: '',
    };
};

const seleccionarCantidadPlacas = (cantidad) => {
    etapa1Form.inspeccion.cantidad_placas = cantidad;
    if (cantidad === 1 && etapa1Form.inspeccion.tipo_trabajo_placa === '1_restauracion_1_fabricacion') {
        etapa1Form.inspeccion.tipo_trabajo_placa = 'restauracion';
    }
};

const etiquetaTrabajoPlaca = computed(() => {
    const mapa = {
        restauracion: 'Restauración',
        fabricacion: 'Fabricación desde cero',
        '1_restauracion_1_fabricacion': '1 Restauración + 1 Fabricación desde cero',
    };
    return mapa[etapa1Form.inspeccion.tipo_trabajo_placa] || 'Restauración';
});

const estimadoPlaca = computed(() =>
    calcularEstimadoRubro(
        'placas',
        etapa1Form.inspeccion.placa_proveedor_id,
        etapa1Form.inspeccion.cantidad_placas,
    ),
);
const estimadoTapiceria = computed(() => {
    const lista = props.proveedoresEtapa1?.tapiceria || [];
    const prov = lista.find((p) => Number(p.id) === Number(etapa1Form.inspeccion.tapiceria_proveedor_id));
    if (!prov) {
        return null;
    }

    const idClase = props.vehiculo?.id_clase ? Number(props.vehiculo.id_clase) : null;
    const piezasTap = Math.max(0, Number(etapa1Form.inspeccion.tapiceria_cantidad_piezas || 0));
    const piezasEsp = Math.max(0, Number(etapa1Form.inspeccion.piezas_esponja || 0));
    const tarifas = Array.isArray(prov.tarifas) ? prov.tarifas : [];

    let tarifa = idClase !== null
        ? tarifas.find((t) => t.id_clase !== null && Number(t.id_clase) === idClase)
        : null;
    let origenEtiqueta = tarifa ? (tarifa.clase_nombre || props.vehiculo?.clase || 'Clase del vehículo') : '';

    if (!tarifa) {
        tarifa = tarifas.find((t) => t.id_clase === null) || null;
        if (tarifa) origenEtiqueta = 'Tarifa general';
    }

    if (tarifa) {
        const mod = tarifa.modalidad_cobro || prov.modalidad_cobro || 'por_orden';
        const unitTap = Number(tarifa.precio_unitario || 0);
        const unitEsp = tarifa.precio_esponja !== null && tarifa.precio_esponja !== undefined
            ? Number(tarifa.precio_esponja)
            : (prov.tarifa_esponja_base !== null && prov.tarifa_esponja_base !== undefined
                ? Number(prov.tarifa_esponja_base)
                : unitTap);
        const total = mod === 'por_pieza'
            ? Number(((piezasTap * unitTap) + (piezasEsp * unitEsp)).toFixed(2))
            : Number(unitTap.toFixed(2));
        return {
            proveedorNombre: prov.nombre,
            modalidad: mod,
            precioUnitario: unitTap,
            precioEsponja: unitEsp,
            piezasTapiceria: piezasTap,
            piezasEsponja: piezasEsp,
            total,
            origenEtiqueta,
        };
    }

    const modBase = prov.modalidad_cobro || 'por_orden';
    if (prov.tarifa_base !== null && prov.tarifa_base !== undefined) {
        const unitTap = Number(prov.tarifa_base);
        const unitEsp = prov.tarifa_esponja_base !== null && prov.tarifa_esponja_base !== undefined
            ? Number(prov.tarifa_esponja_base)
            : unitTap;
        const total = modBase === 'por_pieza'
            ? Number(((piezasTap * unitTap) + (piezasEsp * unitEsp)).toFixed(2))
            : Number(unitTap.toFixed(2));
        return {
            proveedorNombre: prov.nombre,
            modalidad: modBase,
            precioUnitario: unitTap,
            precioEsponja: unitEsp,
            piezasTapiceria: piezasTap,
            piezasEsponja: piezasEsp,
            total,
            origenEtiqueta: 'Tarifa base',
        };
    }

    return {
        proveedorNombre: prov.nombre,
        modalidad: modBase,
        precioUnitario: null,
        precioEsponja: null,
        piezasTapiceria: piezasTap,
        piezasEsponja: piezasEsp,
        total: null,
        origenEtiqueta: 'Sin tarifa definida',
    };
});
const estimadoVolante = computed(() =>
    calcularEstimadoRubro('volantes', etapa1Form.inspeccion.volante_proveedor_id, 1),
);
const estimadoPlasticos = computed(() =>
    calcularEstimadoRubro(
        'plasticos',
        etapa1Form.inspeccion.plasticos_proveedor_id,
        etapa1Form.inspeccion.plasticos_cantidad_piezas,
    ),
);

const ordenesResumen = computed(() => {
    const i = etapa1Form.inspeccion;
    const lista = [];

    if (i.cambio_aceite) {
        lista.push({ categoria: 'Fluidos', titulo: 'Cambio de aceite', sub: 'Proveedor por definir' });
    }
    if (i.refrigerante) {
        lista.push({ categoria: 'Fluidos', titulo: 'Refrigerante', sub: 'Proveedor por definir' });
    }
    if (i.estado_placa === 'mal_estado') {
        const est = estimadoPlaca.value;
        const cantPl = Number(i.cantidad_placas) === 2 ? 2 : 1;
        const tituloPl = cantPl === 2 && i.tipo_trabajo_placa === '1_restauracion_1_fabricacion'
            ? 'Placas físicas (2 placas: 1 Restauración + 1 Fabricación desde cero)'
            : `${cantPl === 2 ? 'Placas físicas' : 'Placa física'} (${cantPl} ${cantPl === 1 ? 'placa' : 'placas'} — ${etiquetaTrabajoPlaca.value})`;
        lista.push({
            categoria: 'Placa',
            titulo: tituloPl,
            sub: est
                ? `${est.proveedorNombre}${est.total !== null ? ` · Est. ${formatoMoneda(est.total)} (${est.origenEtiqueta})` : ''}`
                : 'Orden con proveedor por definir',
        });
    }
    if (i.requiere_tapiceria) {
        const est = estimadoTapiceria.value;
        const pTap = Math.max(0, Number(i.tapiceria_cantidad_piezas || 0));
        const pEsp = Math.max(0, Number(i.piezas_esponja || 0));
        const partes = [];
        if (pTap > 0) partes.push(`${pTap} ${pTap === 1 ? 'pieza tapicería' : 'piezas tapicería'}`);
        if (pEsp > 0) partes.push(`${pEsp} ${pEsp === 1 ? 'pieza esponja' : 'piezas esponja'}`);
        const resumenPiezas = partes.length > 0 ? partes.join(' + ') : '1 pieza tapicería';
        lista.push({
            categoria: 'Tapicería',
            titulo: `Tapicería (${resumenPiezas})`,
            sub: est
                ? `${est.proveedorNombre}${est.total !== null ? ` · Est. ${formatoMoneda(est.total)} (${est.origenEtiqueta})` : ''}`
                : i.tapiceria_piezas_claves.length > 0
                  ? `${i.tapiceria_piezas_claves.length} pieza(s) seleccionadas`
                  : 'Proveedor por definir',
        });
    }
    if (i.requiere_volante) {
        const est = estimadoVolante.value;
        const prov = props.servicioVolante?.proveedor_nombre;
        const val = props.servicioVolante?.valor_fijo;
        lista.push({
            categoria: 'Volante',
            titulo: 'Tapizado / arreglo de volante',
            sub: est
                ? `${est.proveedorNombre}${est.total !== null ? ` · Est. ${formatoMoneda(est.total)} (${est.origenEtiqueta})` : ''}`
                : prov
                  ? `Proveedor: ${prov}${val ? ` · $${Number(val).toFixed(2)}` : ''}`
                  : val
                    ? `Valor fijo: $${Number(val).toFixed(2)}`
                    : 'Proveedor por definir',
        });
    }
    if (i.requiere_plasticos) {
        const est = estimadoPlasticos.value;
        lista.push({
            categoria: 'Plásticos',
            titulo: `Plásticos (${i.plasticos_cantidad_piezas} pieza(s))`,
            sub: est
                ? `${est.proveedorNombre}${est.total !== null ? ` · Est. ${formatoMoneda(est.total)} (${est.origenEtiqueta})` : ''}`
                : i.plasticos_detalle || 'Proveedor por definir',
        });
    }
    if (i.requiere_tapacubos) {
        lista.push({ categoria: 'Tapacubos', titulo: `Tapacubos (x${i.tapacubos_cantidad})`, sub: 'Orden genérica sin proveedor definido' });
    }
    for (const r of i.repuestos) {
        const estTexto = r.requiere_estado_llanta
            ? props.estadosLlantaCatalogo.find((e) => e.clave === r.estado_llanta)?.etiqueta || 'Falta elegir estado'
            : null;
        lista.push({
            categoria: 'Repuesto',
            titulo: `${r.nombre} (x${r.cantidad})`,
            sub: estTexto ? `Estado llanta: ${estTexto}` : 'Orden genérica',
        });
    }
    for (const a of i.accesorios) {
        lista.push({
            categoria: 'Accesorio',
            titulo: `${a.nombre} (x${a.cantidad})`,
            sub: a.observacion || 'Orden genérica',
        });
    }

    return lista;
});

const CATEGORIAS_SERVICIO_ETAPA1 = ['Fluidos', 'Placa', 'Tapicería', 'Volante', 'Plásticos'];

const esOrdenDeServicio = (categoria) => CATEGORIAS_SERVICIO_ETAPA1.includes(categoria);

const cantidadServiciosMarcados = computed(() =>
    ordenesResumen.value.filter((ord) => esOrdenDeServicio(ord.categoria)).length,
);

const cantidadComprasMarcadas = computed(() =>
    ordenesResumen.value.filter((ord) => !esOrdenDeServicio(ord.categoria)).length,
);

const textoBotonGuardarEtapa1 = computed(() => {
    if (etapa1Form.processing) {
        return 'Guardando...';
    }
    const srv = cantidadServiciosMarcados.value;
    const comp = cantidadComprasMarcadas.value;

    if (srv > 0 && comp > 0) {
        return `Guardar y enviar a servicios y compras (${srv + comp})`;
    }
    if (srv > 0) {
        return 'Guardar y enviar a servicios';
    }
    if (comp > 0) {
        return 'Guardar y enviar a compras';
    }
    return 'Guardar Etapa 1';
});

const faltaEstadoLlanta = computed(() =>
    etapa1Form.inspeccion.repuestos.some(
        (r) => r.requiere_estado_llanta && !r.estado_llanta,
    ),
);

const guardarEtapa1 = (avanzarEtapa2 = false) => {
    if (!props.vehiculo?.id_vehiculo || etapa1Form.processing || faltaEstadoLlanta.value) {
        return;
    }

    etapa1Form.post(route('alistamiento.etapa1.guardar', props.vehiculo.id_vehiculo), {
        preserveScroll: true,
        onSuccess: () => {
            if (avanzarEtapa2) {
                emit('ir-etapa2');
            }
        },
    });
};

defineExpose({
    guardarYContinuar: () => guardarEtapa1(true),
    guardando: computed(() => etapa1Form.processing),
    deshabilitado: faltaEstadoLlanta,
});
</script>

<template>
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
        <!-- COLUMNA IZQUIERDA: 4 BLOQUES COLAPSABLES COMPACTOS -->
        <div class="space-y-3 lg:col-span-8">
            <div
                v-if="Object.keys(etapa1Form.errors).length > 0"
                class="rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs text-red-800"
            >
                <p class="font-bold">Corrige los siguientes campos:</p>
                <ul class="mt-1 list-inside list-disc">
                    <li v-for="(err, k) in etapa1Form.errors" :key="k">{{ err }}</li>
                </ul>
            </div>

            <!-- BLOQUE 0: ORDEN DE TRABAJO INTERNA Y LIJADO EXTERNO (MÓDULOS INTERNOS) -->
            <div class="overflow-hidden rounded-xl border border-indigo-200 bg-white shadow-xs">
                <button
                    type="button"
                    class="flex w-full items-center justify-between bg-gray-900 px-4 py-2.5 text-left transition hover:bg-gray-800"
                    @click="bloquesAbiertos.ordenInterna = !bloquesAbiertos.ordenInterna"
                >
                    <span class="text-xs font-extrabold uppercase tracking-wide text-yellow-400">
                        🧽 Orden de Trabajo (Alistamiento Interno) y Lijado Externo
                    </span>
                    <div class="flex items-center gap-2">
                        <span
                            v-if="etapa1Form.inspeccion.requiere_lijado_externo"
                            class="rounded-full bg-amber-400/20 px-2 py-0.5 text-[10px] font-bold text-amber-300"
                        >
                            ✨ Con lijado externo
                        </span>
                        <span
                            class="rounded-full px-2.5 py-0.5 text-[10px] font-extrabold"
                            :class="
                                resumenOrdenTrabajoInterno.totalMinutos > 0
                                    ? 'bg-yellow-400 text-gray-950'
                                    : 'bg-gray-700 text-gray-200'
                            "
                        >
                            ⏱ {{ resumenOrdenTrabajoInterno.totalMinutos }} min ({{ resumenOrdenTrabajoInterno.horasDecimal }}h)
                        </span>
                        <span class="text-xs text-gray-300">{{ bloquesAbiertos.ordenInterna ? '▲' : '▼' }}</span>
                    </div>
                </button>

                <div v-show="bloquesAbiertos.ordenInterna" class="space-y-3 border-t border-gray-100 p-3.5 text-xs">
                    <!-- Checkbox Lijado Opcional para Alistamiento Externo -->
                    <div
                        class="rounded-lg border p-3 transition"
                        :class="
                            etapa1Form.inspeccion.requiere_lijado_externo
                                ? 'border-amber-400 bg-amber-50/70'
                                : 'border-gray-200 bg-gray-50/60'
                        "
                    >
                        <label class="flex cursor-pointer items-start justify-between gap-3">
                            <div class="flex items-start gap-2.5">
                                <input
                                    v-model="etapa1Form.inspeccion.requiere_lijado_externo"
                                    type="checkbox"
                                    class="mt-0.5 h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
                                />
                                <div>
                                    <span class="font-extrabold text-gray-900">
                                        Requiere lijado (Alistamiento Externo)
                                    </span>
                                    <p class="mt-0.5 text-[11px] text-gray-600">
                                        Activa el lijado opcional en la orden del módulo interno de <strong>Alistamiento Externo</strong> (previo a pulido, lavado y encerado).
                                    </p>
                                </div>
                            </div>
                            <span
                                class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold"
                                :class="
                                    etapa1Form.inspeccion.requiere_lijado_externo
                                        ? 'bg-amber-200 text-amber-950'
                                        : 'bg-gray-200 text-gray-700'
                                "
                            >
                                {{ etapa1Form.inspeccion.requiere_lijado_externo ? 'Sí requiere lijado' : 'Opcional (No)' }}
                            </span>
                        </label>
                    </div>

                    <!-- Cabecera y totalizador de Orden de Trabajo Interna -->
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-100 bg-indigo-50/70 px-3 py-2">
                        <div>
                            <p class="font-extrabold text-indigo-950">
                                Checklist de Orden de Trabajo — Alistamiento Interno
                            </p>
                            <p class="text-[11px] text-indigo-800/80">
                                Selecciona el nivel requerido por área; el vehículo heredará automáticamente esta orden y sus minutos en Alistamiento Interno.
                            </p>
                        </div>
                        <div class="rounded-lg bg-gray-900 px-3 py-1.5 text-right">
                            <span class="block text-[9px] font-bold uppercase tracking-wider text-gray-400">
                                Tiempo total estimado
                            </span>
                            <span class="text-xs font-extrabold text-yellow-400">
                                {{ resumenOrdenTrabajoInterno.totalMinutos }} min · {{ resumenOrdenTrabajoInterno.textoHoras }}
                            </span>
                        </div>
                    </div>

                    <!-- Las 5 áreas con sus niveles y descripciones cortas -->
                    <div class="space-y-2.5">
                        <div
                            v-for="grupo in areasOrdenTrabajoInterno"
                            :key="grupo.area"
                            class="rounded-lg border border-gray-200 bg-white p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-extrabold text-gray-900">
                                    {{ grupo.etiqueta }}
                                </span>
                                <button
                                    v-if="etapa1Form.inspeccion.orden_trabajo_interno?.niveles?.[grupo.area]"
                                    type="button"
                                    class="text-[10px] font-bold text-gray-500 underline hover:text-red-600"
                                    @click="seleccionarNivelOrdenInterna(grupo.area, etapa1Form.inspeccion.orden_trabajo_interno.niveles[grupo.area])"
                                >
                                    Limpiar selección
                                </button>
                            </div>

                            <div
                                class="mt-2 grid grid-cols-1 gap-2"
                                :class="(grupo.niveles?.length || 0) >= 3 ? 'md:grid-cols-3' : 'md:grid-cols-2'"
                            >
                                <button
                                    v-for="niv in grupo.niveles"
                                    :key="`${grupo.area}-n${niv.nivel}`"
                                    type="button"
                                    class="flex flex-col justify-between rounded-lg border p-2.5 text-left transition"
                                    :class="
                                        Number(etapa1Form.inspeccion.orden_trabajo_interno?.niveles?.[grupo.area]) === Number(niv.nivel)
                                            ? 'border-gray-900 bg-gray-900 text-white ring-2 ring-yellow-400/70'
                                            : 'border-gray-200 bg-gray-50/70 text-gray-800 hover:border-gray-400 hover:bg-white'
                                    "
                                    @click="seleccionarNivelOrdenInterna(grupo.area, Number(niv.nivel))"
                                >
                                    <div class="flex w-full items-center justify-between gap-1.5">
                                        <span
                                            class="text-xs font-extrabold"
                                            :class="
                                                Number(etapa1Form.inspeccion.orden_trabajo_interno?.niveles?.[grupo.area]) === Number(niv.nivel)
                                                    ? 'text-yellow-400'
                                                    : 'text-gray-900'
                                            "
                                        >
                                            Nivel {{ niv.nivel }}
                                        </span>
                                        <span
                                            class="rounded-full px-2 py-0.5 text-[10px] font-extrabold"
                                            :class="
                                                Number(etapa1Form.inspeccion.orden_trabajo_interno?.niveles?.[grupo.area]) === Number(niv.nivel)
                                                    ? 'bg-yellow-400 text-gray-950'
                                                    : 'bg-indigo-100 text-indigo-900'
                                            "
                                        >
                                            {{ niv.minutos_estandar }} min
                                        </span>
                                    </div>
                                    <p
                                        class="mt-1.5 text-[11px] leading-snug"
                                        :class="
                                            Number(etapa1Form.inspeccion.orden_trabajo_interno?.niveles?.[grupo.area]) === Number(niv.nivel)
                                                ? 'text-gray-200'
                                                : 'text-gray-600'
                                        "
                                    >
                                        {{ niv.descripcion }}
                                    </p>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- BLOQUE A: FLUIDOS Y ESTADO DE PLACA -->
            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs">
                <button
                    type="button"
                    class="flex w-full items-center justify-between bg-gray-50 px-4 py-2.5 text-left transition hover:bg-gray-100"
                    @click="bloquesAbiertos.a = !bloquesAbiertos.a"
                >
                    <span class="text-xs font-extrabold uppercase tracking-wide text-gray-800">
                        🛢️ Bloque A — Fluidos y Estado de Placa
                    </span>
                    <div class="flex items-center gap-2">
                        <span
                            class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                            :class="conteoBloqueA > 0 ? 'bg-amber-100 text-amber-900' : 'bg-emerald-100 text-emerald-800'"
                        >
                            {{ conteoBloqueA > 0 ? `${conteoBloqueA} req. a Compras` : '0 novedades' }}
                        </span>
                        <span class="text-xs text-gray-400">{{ bloquesAbiertos.a ? '▲' : '▼' }}</span>
                    </div>
                </button>

                <div v-show="bloquesAbiertos.a" class="space-y-3 border-t border-gray-100 p-3.5 text-xs">
                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                        <div class="rounded-lg border p-2.5" :class="etapa1Form.inspeccion.cambio_aceite ? 'border-amber-300 bg-amber-50/50' : 'border-gray-200'">
                            <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                                <input v-model="etapa1Form.inspeccion.cambio_aceite" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                                <span>Cambio de aceite</span>
                            </label>
                            <input
                                v-if="etapa1Form.inspeccion.cambio_aceite"
                                v-model="etapa1Form.inspeccion.cambio_aceite_observacion"
                                type="text"
                                placeholder="Viscosidad / nota opcional..."
                                class="mt-2 w-full rounded border-gray-300 text-xs"
                            />
                        </div>

                        <div class="rounded-lg border p-2.5" :class="etapa1Form.inspeccion.refrigerante ? 'border-amber-300 bg-amber-50/50' : 'border-gray-200'">
                            <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                                <input v-model="etapa1Form.inspeccion.refrigerante" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                                <span>Refrigerante</span>
                            </label>
                            <input
                                v-if="etapa1Form.inspeccion.refrigerante"
                                v-model="etapa1Form.inspeccion.refrigerante_observacion"
                                type="text"
                                placeholder="Detalle opcional..."
                                class="mt-2 w-full rounded border-gray-300 text-xs"
                            />
                        </div>
                    </div>

                    <div class="rounded-lg border border-gray-200 bg-gray-50/60 p-2.5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-gray-800">🪪 Estado físico de la Placa:</span>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    class="rounded-md border px-3 py-1 text-xs font-bold transition"
                                    :class="etapa1Form.inspeccion.estado_placa === 'buen_estado' ? 'border-emerald-500 bg-emerald-100 text-emerald-900' : 'border-gray-300 bg-white text-gray-600'"
                                    @click="etapa1Form.inspeccion.estado_placa = 'buen_estado'"
                                >
                                    ✓ Buen estado
                                </button>
                                <button
                                    type="button"
                                    class="rounded-md border px-3 py-1 text-xs font-bold transition"
                                    :class="etapa1Form.inspeccion.estado_placa === 'mal_estado' ? 'border-red-500 bg-red-100 text-red-900' : 'border-gray-300 bg-white text-gray-600'"
                                    @click="etapa1Form.inspeccion.estado_placa = 'mal_estado'"
                                >
                                    ⚠ Mal estado (Enviar a Compras)
                                </button>
                            </div>
                        </div>
                        <div v-if="etapa1Form.inspeccion.estado_placa === 'mal_estado'" class="mt-2.5 space-y-2.5">
                            <!-- Cantidad de placas + Tipo de trabajo requerido -->
                            <div class="grid grid-cols-1 gap-2.5 rounded-lg border border-red-200 bg-white p-2.5 sm:grid-cols-2">
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-600">Cantidad de placas requeridas *</label>
                                    <div class="mt-1 grid grid-cols-2 gap-1.5">
                                        <button
                                            type="button"
                                            class="rounded-md border px-2.5 py-1.5 text-[11px] font-bold transition"
                                            :class="etapa1Form.inspeccion.cantidad_placas === 1
                                                ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                                : 'border-gray-300 bg-gray-50 text-gray-700 hover:bg-gray-100'"
                                            @click="seleccionarCantidadPlacas(1)"
                                        >
                                            1 placa
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-md border px-2.5 py-1.5 text-[11px] font-bold transition"
                                            :class="etapa1Form.inspeccion.cantidad_placas === 2
                                                ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                                : 'border-gray-300 bg-gray-50 text-gray-700 hover:bg-gray-100'"
                                            @click="seleccionarCantidadPlacas(2)"
                                        >
                                            2 placas (Del. y Post.)
                                        </button>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-600">Tipo de trabajo requerido *</label>
                                    <select
                                        v-model="etapa1Form.inspeccion.tipo_trabajo_placa"
                                        class="mt-1 w-full rounded-md border-gray-300 bg-white text-xs font-semibold"
                                    >
                                        <option value="restauracion">
                                            {{ etapa1Form.inspeccion.cantidad_placas === 2 ? 'Ambas — Restauración (reparar/pintar)' : 'Restauración (reparar/pintar)' }}
                                        </option>
                                        <option value="fabricacion">
                                            {{ etapa1Form.inspeccion.cantidad_placas === 2 ? 'Ambas — Fabricación desde cero (duplicado)' : 'Fabricación desde cero (duplicado/nueva)' }}
                                        </option>
                                        <option v-if="etapa1Form.inspeccion.cantidad_placas === 2" value="1_restauracion_1_fabricacion">
                                            Mixto — 1 Restauración + 1 Fabricación desde cero
                                        </option>
                                    </select>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Proveedor de Placas (Catálogos)</label>
                                    <select
                                        v-model="etapa1Form.inspeccion.placa_proveedor_id"
                                        class="mt-0.5 w-full rounded border-gray-300 bg-white text-xs"
                                    >
                                        <option value="">Proveedor por definir en Compras</option>
                                        <option v-for="p in proveedoresEtapa1.placas || []" :key="p.id" :value="p.id">
                                            {{ p.nombre }} ({{ p.modalidad_cobro === 'por_pieza' ? 'Por pieza/placa' : 'Por orden' }})
                                        </option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Observación de placa</label>
                                    <input
                                        v-model="etapa1Form.inspeccion.placa_observacion"
                                        type="text"
                                        placeholder="Ej. Placa delantera deteriorada / requiere duplicado..."
                                        class="mt-0.5 w-full rounded border-gray-300 bg-white text-xs"
                                    />
                                </div>
                            </div>
                            <p
                                v-if="estimadoPlaca && estimadoPlaca.total !== null"
                                class="rounded bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-900"
                            >
                                💡 Costo estimado ({{ estimadoPlaca.origenEtiqueta }}):
                                <template v-if="estimadoPlaca.modalidad === 'por_pieza'">
                                    {{ estimadoPlaca.piezas }} placa(s) × {{ formatoMoneda(estimadoPlaca.precioUnitario) }} = {{ formatoMoneda(estimadoPlaca.total) }}
                                </template>
                                <template v-else>
                                    Por orden: {{ formatoMoneda(estimadoPlaca.total) }}
                                </template>
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- BLOQUE B: ESTÉTICA INTERIOR, TAPICERÍA, VOLANTE, PLÁSTICOS Y TAPACUBOS -->
            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs">
                <button
                    type="button"
                    class="flex w-full items-center justify-between bg-gray-50 px-4 py-2.5 text-left transition hover:bg-gray-100"
                    @click="bloquesAbiertos.b = !bloquesAbiertos.b"
                >
                    <span class="text-xs font-extrabold uppercase tracking-wide text-gray-800">
                        💺 Bloque B — Tapicería, Volante, Plásticos y Tapacubos
                    </span>
                    <div class="flex items-center gap-2">
                        <span
                            class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                            :class="conteoBloqueB > 0 ? 'bg-amber-100 text-amber-900' : 'bg-emerald-100 text-emerald-800'"
                        >
                            {{ conteoBloqueB > 0 ? `${conteoBloqueB} req. a Compras` : '0 novedades' }}
                        </span>
                        <span class="text-xs text-gray-400">{{ bloquesAbiertos.b ? '▲' : '▼' }}</span>
                    </div>
                </button>

                <div v-show="bloquesAbiertos.b" class="space-y-3 border-t border-gray-100 p-3.5 text-xs">
                    <!-- Tapicería escalable por piezas -->
                    <div class="rounded-lg border p-2.5" :class="etapa1Form.inspeccion.requiere_tapiceria ? 'border-amber-300 bg-amber-50/40' : 'border-gray-200'">
                        <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                            <input v-model="etapa1Form.inspeccion.requiere_tapiceria" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                            <span>Requiere trabajo de Tapicería</span>
                        </label>
                        <div v-if="etapa1Form.inspeccion.requiere_tapiceria" class="mt-2.5 space-y-2">
                            <div v-if="catalogoTapiceriaPiezas.length > 0" class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="pieza in catalogoTapiceriaPiezas"
                                    :key="pieza.clave"
                                    type="button"
                                    class="rounded-full border px-2.5 py-0.5 text-[11px] font-semibold transition"
                                    :class="
                                        etapa1Form.inspeccion.tapiceria_piezas_claves.includes(pieza.clave)
                                            ? 'border-gray-900 bg-gray-900 text-yellow-400'
                                            : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                    "
                                    @click="togglePiezaTapiceria(pieza.clave)"
                                >
                                    {{ pieza.nombre }}
                                </button>
                            </div>
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-12">
                                <div class="sm:col-span-5">
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Proveedor de Tapicería</label>
                                    <select
                                        v-model="etapa1Form.inspeccion.tapiceria_proveedor_id"
                                        class="mt-0.5 w-full rounded border-gray-300 bg-white text-xs"
                                    >
                                        <option value="">Proveedor por definir</option>
                                        <option v-for="p in proveedoresEtapa1.tapiceria || []" :key="p.id" :value="p.id">
                                            {{ p.nombre }} ({{ p.modalidad_cobro === 'por_pieza' ? 'Por pieza' : 'Por orden' }})
                                        </option>
                                    </select>
                                </div>
                                <div class="space-y-2 sm:col-span-3">
                                    <div>
                                        <label class="block text-[10px] font-bold uppercase text-gray-500">N.° Piezas Tapicería</label>
                                        <input
                                            v-model.number="etapa1Form.inspeccion.tapiceria_cantidad_piezas"
                                            type="number"
                                            min="0"
                                            max="30"
                                            class="mt-0.5 w-full rounded border-gray-300 text-xs"
                                        />
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold uppercase text-sky-700">N.° Piezas Esponja</label>
                                        <input
                                            v-model.number="etapa1Form.inspeccion.piezas_esponja"
                                            type="number"
                                            min="0"
                                            max="30"
                                            class="mt-0.5 w-full rounded border-sky-300 text-xs"
                                        />
                                    </div>
                                </div>
                                <div class="sm:col-span-4">
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Observación de tapicería</label>
                                    <input
                                        v-model="etapa1Form.inspeccion.tapiceria_observacion"
                                        type="text"
                                        placeholder="Detalle de costuras, paños o esponjas..."
                                        class="mt-0.5 w-full rounded border-gray-300 text-xs"
                                    />
                                </div>
                            </div>
                            <p
                                v-if="estimadoTapiceria && estimadoTapiceria.total !== null"
                                class="rounded bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-900"
                            >
                                💡 Costo estimado ({{ estimadoTapiceria.origenEtiqueta }}):
                                <template v-if="estimadoTapiceria.modalidad === 'por_pieza'">
                                    <template v-if="estimadoTapiceria.piezasTapiceria > 0">
                                        {{ estimadoTapiceria.piezasTapiceria }} tapicería × {{ formatoMoneda(estimadoTapiceria.precioUnitario) }}
                                    </template>
                                    <template v-if="estimadoTapiceria.piezasTapiceria > 0 && estimadoTapiceria.piezasEsponja > 0"> + </template>
                                    <template v-if="estimadoTapiceria.piezasEsponja > 0">
                                        {{ estimadoTapiceria.piezasEsponja }} esponja × {{ formatoMoneda(estimadoTapiceria.precioEsponja) }}
                                    </template>
                                    = {{ formatoMoneda(estimadoTapiceria.total) }}
                                </template>
                                <template v-else>
                                    Por orden: {{ formatoMoneda(estimadoTapiceria.total) }}
                                </template>
                            </p>
                        </div>
                    </div>

                    <!-- Volante -->
                    <div class="rounded-lg border p-2.5" :class="etapa1Form.inspeccion.requiere_volante ? 'border-amber-300 bg-amber-50/40' : 'border-gray-200'">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                                <input v-model="etapa1Form.inspeccion.requiere_volante" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                                <span>Requiere tapizado / arreglo de Volante</span>
                            </label>
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-gray-600">
                                {{
                                    servicioVolante?.proveedor_nombre
                                        ? `Proveedor: ${servicioVolante.proveedor_nombre}${servicioVolante.valor_fijo ? ` ($${Number(servicioVolante.valor_fijo).toFixed(2)})` : ''}`
                                        : 'Orden directa a Compras (tarifa fija parametrizable)'
                                }}
                            </span>
                        </div>
                        <div v-if="etapa1Form.inspeccion.requiere_volante" class="mt-2.5 space-y-2">
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Proveedor de Volantes</label>
                                    <select
                                        v-model="etapa1Form.inspeccion.volante_proveedor_id"
                                        class="mt-0.5 w-full rounded border-gray-300 bg-white text-xs"
                                    >
                                        <option value="">Proveedor por definir / tarifa fija</option>
                                        <option v-for="p in proveedoresEtapa1.volantes || []" :key="p.id" :value="p.id">
                                            {{ p.nombre }} ({{ p.modalidad_cobro === 'por_pieza' ? 'Por pieza' : 'Por orden' }})
                                        </option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-gray-500">Observación del volante</label>
                                    <input
                                        v-model="etapa1Form.inspeccion.volante_observacion"
                                        type="text"
                                        placeholder="Observación opcional del volante..."
                                        class="mt-0.5 w-full rounded border-gray-300 text-xs"
                                    />
                                </div>
                            </div>
                            <p
                                v-if="estimadoVolante && estimadoVolante.total !== null"
                                class="rounded bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-900"
                            >
                                💡 Costo estimado ({{ estimadoVolante.origenEtiqueta }} · {{ estimadoVolante.modalidad === 'por_pieza' ? 'Por pieza' : 'Por orden' }}):
                                {{ formatoMoneda(estimadoVolante.total) }}
                            </p>
                        </div>
                    </div>

                    <!-- Plásticos y Tapacubos -->
                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                        <div class="rounded-lg border p-2.5" :class="etapa1Form.inspeccion.requiere_plasticos ? 'border-amber-300 bg-amber-50/40' : 'border-gray-200'">
                            <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                                <input v-model="etapa1Form.inspeccion.requiere_plasticos" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                                <span>Reparación / reposición de Plásticos</span>
                            </label>
                            <div v-if="etapa1Form.inspeccion.requiere_plasticos" class="mt-2 space-y-2">
                                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    <div class="sm:col-span-2">
                                        <label class="block text-[10px] font-bold uppercase text-gray-500">Proveedor de Plásticos</label>
                                        <select
                                            v-model="etapa1Form.inspeccion.plasticos_proveedor_id"
                                            class="mt-0.5 w-full rounded border-gray-300 bg-white text-xs"
                                        >
                                            <option value="">Proveedor por definir</option>
                                            <option v-for="p in proveedoresEtapa1.plasticos || []" :key="p.id" :value="p.id">
                                                {{ p.nombre }} ({{ p.modalidad_cobro === 'por_pieza' ? 'Por pieza' : 'Por orden' }})
                                            </option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold uppercase text-gray-500">Piezas</label>
                                        <input
                                            v-model.number="etapa1Form.inspeccion.plasticos_cantidad_piezas"
                                            type="number"
                                            min="1"
                                            max="30"
                                            class="mt-0.5 w-full rounded border-gray-300 text-xs"
                                        />
                                    </div>
                                </div>
                                <input
                                    v-model="etapa1Form.inspeccion.plasticos_detalle"
                                    type="text"
                                    placeholder="Detalle qué plásticos requiere..."
                                    class="w-full rounded border-gray-300 text-xs"
                                />
                                <p
                                    v-if="estimadoPlasticos && estimadoPlasticos.total !== null"
                                    class="rounded bg-indigo-50 px-2.5 py-1 text-[11px] font-bold text-indigo-900"
                                >
                                    💡 Costo estimado ({{ estimadoPlasticos.origenEtiqueta }}):
                                    <template v-if="estimadoPlasticos.modalidad === 'por_pieza'">
                                        {{ estimadoPlasticos.piezas }} pieza(s) × {{ formatoMoneda(estimadoPlasticos.precioUnitario) }} = {{ formatoMoneda(estimadoPlasticos.total) }}
                                    </template>
                                    <template v-else>
                                        Por orden: {{ formatoMoneda(estimadoPlasticos.total) }}
                                    </template>
                                </p>
                            </div>
                        </div>

                        <div class="rounded-lg border p-2.5" :class="etapa1Form.inspeccion.requiere_tapacubos ? 'border-amber-300 bg-amber-50/40' : 'border-gray-200'">
                            <label class="flex cursor-pointer items-center gap-2 font-bold text-gray-800">
                                <input v-model="etapa1Form.inspeccion.requiere_tapacubos" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500" />
                                <span>Requiere Tapacubos (Orden genérica)</span>
                            </label>
                            <div v-if="etapa1Form.inspeccion.requiere_tapacubos" class="mt-2 flex items-center gap-2">
                                <select v-model.number="etapa1Form.inspeccion.tapacubos_cantidad" class="w-20 rounded border-gray-300 text-xs">
                                    <option :value="1">1 ud.</option>
                                    <option :value="2">2 uds.</option>
                                    <option :value="3">3 uds.</option>
                                    <option :value="4">4 uds.</option>
                                </select>
                                <input
                                    v-model="etapa1Form.inspeccion.tapacubos_observacion"
                                    type="text"
                                    placeholder="Rin / medida..."
                                    class="flex-1 rounded border-gray-300 text-xs"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- BLOQUES C Y D: CATÁLOGOS DINÁMICOS DE REPUESTOS Y ACCESORIOS (COMPONENTE REUTILIZABLE) -->
            <BloquesRepuestosAccesorios
                :repuestos="etapa1Form.inspeccion.repuestos"
                :accesorios="etapa1Form.inspeccion.accesorios"
                :catalogo-repuestos="catalogoRepuestos"
                :catalogo-accesorios="catalogoAccesorios"
                :estados-llanta-catalogo="estadosLlantaCatalogo"
                :abierto-por-defecto="bloquesAbiertos.c || bloquesAbiertos.d"
            />
        </div>

        <!-- COLUMNA DERECHA: RESUMEN EN TIEMPO REAL DE ÓRDENES PARA COMPRAS -->
        <div class="lg:col-span-4">
            <div class="sticky top-0 space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-4 shadow-xs">
                <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
                    <div>
                        <h5 class="text-xs font-extrabold uppercase tracking-wide text-gray-900">
                            📋 Resumen de Requerimientos
                        </h5>
                        <p v-if="vehiculo.etapa1_guardada_en" class="text-[10px] text-emerald-700">
                            ✓ Último guardado: {{ vehiculo.etapa1_guardada_en }}
                        </p>
                    </div>
                    <span
                        class="rounded-full px-2.5 py-0.5 text-xs font-extrabold"
                        :class="ordenesResumen.length > 0 ? 'bg-amber-500 text-white' : 'bg-emerald-100 text-emerald-800'"
                    >
                        {{ ordenesResumen.length }}
                    </span>
                </div>

                <div
                    v-if="resumenOrdenTrabajoInterno.items.length > 0 || etapa1Form.inspeccion.requiere_lijado_externo"
                    class="rounded-lg border border-indigo-200 bg-indigo-50/80 p-2.5 text-[11px] text-indigo-950"
                >
                    <div class="flex items-center justify-between font-extrabold">
                        <span>🧽 Orden Interna / Externo</span>
                        <span>{{ resumenOrdenTrabajoInterno.totalMinutos }} min ({{ resumenOrdenTrabajoInterno.horasDecimal }}h)</span>
                    </div>
                    <p v-if="resumenOrdenTrabajoInterno.items.length > 0" class="mt-1 text-[10px] text-indigo-900">
                        {{ resumenOrdenTrabajoInterno.items.map((it) => `${it.area} N${it.nivel} (${it.minutos}m)`).join(' · ') }}
                    </p>
                    <p v-if="etapa1Form.inspeccion.requiere_lijado_externo" class="mt-1 font-bold text-amber-800">
                        ✨ Requiere lijado en Alistamiento Externo
                    </p>
                </div>

                <div v-if="ordenesResumen.length === 0" class="py-6 text-center text-xs text-gray-500">
                    ✓ Sin novedades marcadas. Si guardas así, no se generarán pedidos de servicios ni compras.
                </div>

                <ul v-else class="max-h-72 space-y-2 overflow-y-auto pr-1 text-xs">
                    <li
                        v-for="(ord, i) in ordenesResumen"
                        :key="i"
                        class="rounded-lg border bg-white p-2.5 shadow-2xs"
                        :class="esOrdenDeServicio(ord.categoria) ? 'border-indigo-200' : 'border-amber-200'"
                    >
                        <div class="flex items-center justify-between gap-1">
                            <span class="rounded bg-gray-900 px-1.5 py-0.5 text-[10px] font-bold text-yellow-400">
                                {{ ord.categoria }}
                            </span>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                                :class="esOrdenDeServicio(ord.categoria) ? 'bg-indigo-100 text-indigo-800' : 'bg-amber-100 text-amber-900'"
                            >
                                {{ esOrdenDeServicio(ord.categoria) ? '→ Servicios' : '→ Compras' }}
                            </span>
                        </div>
                        <p class="mt-1 font-bold text-gray-900">{{ ord.titulo }}</p>
                        <p class="text-[11px] text-gray-500">{{ ord.sub }}</p>
                    </li>
                </ul>

                <p v-if="faltaEstadoLlanta" class="rounded border border-red-300 bg-red-50 px-2.5 py-1.5 text-[11px] font-bold text-red-700">
                    ⚠️ Selecciona el estado actual de cada llanta agregada antes de guardar.
                </p>

                <button
                    type="button"
                    :disabled="etapa1Form.processing || faltaEstadoLlanta"
                    class="w-full rounded-lg bg-gray-900 px-4 py-2.5 text-xs font-extrabold text-yellow-400 shadow-sm transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="guardarEtapa1(true)"
                >
                    {{ etapa1Form.processing ? 'Guardando...' : 'Guardar y continuar a Etapa 2 →' }}
                </button>

                <button
                    type="button"
                    :disabled="etapa1Form.processing || faltaEstadoLlanta"
                    class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-bold text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="guardarEtapa1(false)"
                >
                    {{ etapa1Form.processing ? 'Guardando...' : `Solo guardar borrador (${textoBotonGuardarEtapa1})` }}
                </button>
            </div>
        </div>
    </div>
</template>
