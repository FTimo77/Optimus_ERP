import { computed, ref } from 'vue';

const normalizarTexto = (texto) =>
    String(texto ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase();

export const estadoVisualExpediente = (validacion) => {
    if (
        validacion.estado_revision === 'aprobada' &&
        Array.isArray(validacion.puntos_pendientes) &&
        validacion.puntos_pendientes.length > 0
    ) {
        return 'aprobada_con_pendientes';
    }

    if (
        validacion.categoria_ingreso !== 'empresa' &&
        validacion.categoria_ingreso !== 'nuevos' &&
        validacion.estado_revision === 'aprobada' &&
        !validacion.tiene_contrato
    ) {
        return 'pendiente_constancia';
    }

    return validacion.estado_revision;
};

export const tieneAlertaExpediente = (validacion) =>
    Number(validacion.alertas_criticas || 0) > 0 || Number(validacion.total_deudas || 0) > 0.009;

export const useValidacionFiltros = (obtenerValidaciones) => {
    const busqueda = ref('');
    const filtroMarca = ref('');
    const filtroAnio = ref('');
    const filtroCategoria = ref('');
    const filtroEstado = ref('');
    const filtroAlerta = ref('');

    const marcasDisponibles = computed(() => {
        const unicas = new Set();
        for (const item of obtenerValidaciones() || []) {
            if (item.marca && item.marca !== 'No detectada') {
                unicas.add(item.marca);
            }
        }
        return Array.from(unicas).sort((a, b) => a.localeCompare(b, 'es'));
    });

    const aniosDisponibles = computed(() => {
        const unicos = new Set();
        for (const item of obtenerValidaciones() || []) {
            if (item.anio) {
                unicos.add(String(item.anio));
            }
        }
        return Array.from(unicos).sort((a, b) => Number(b) - Number(a));
    });

    const estadosDisponibles = computed(() => {
        const unicos = new Set();
        for (const item of obtenerValidaciones() || []) {
            const estado = estadoVisualExpediente(item);
            if (estado) {
                unicos.add(estado);
            }
        }
        return Array.from(unicos);
    });

    const hayFiltrosActivos = computed(
        () =>
            busqueda.value.trim() !== '' ||
            filtroMarca.value !== '' ||
            filtroAnio.value !== '' ||
            filtroCategoria.value !== '' ||
            filtroEstado.value !== '' ||
            filtroAlerta.value !== '',
    );

    const limpiarFiltros = () => {
        busqueda.value = '';
        filtroMarca.value = '';
        filtroAnio.value = '';
        filtroCategoria.value = '';
        filtroEstado.value = '';
        filtroAlerta.value = '';
    };

    const validacionesFiltradas = computed(() => {
        const termino = normalizarTexto(busqueda.value);

        return (obtenerValidaciones() || []).filter((item) => {
            if (termino !== '') {
                const campos = [
                    item.placa,
                    item.marca,
                    item.modelo,
                    `${item.marca || ''} ${item.modelo || ''}`,
                    item.propietario,
                    item.cedula_propietario,
                    `#${item.id}`,
                    String(item.id ?? ''),
                    item.subido_por,
                ];

                const coincideBusqueda = campos.some((campo) =>
                    normalizarTexto(campo).includes(termino),
                );
                if (!coincideBusqueda) {
                    return false;
                }
            }

            if (filtroMarca.value !== '' && item.marca !== filtroMarca.value) {
                return false;
            }

            if (filtroAnio.value !== '' && String(item.anio || '') !== filtroAnio.value) {
                return false;
            }

            if (
                filtroCategoria.value !== '' &&
                (item.categoria_ingreso || 'particular') !== filtroCategoria.value
            ) {
                return false;
            }

            if (
                filtroEstado.value !== '' &&
                estadoVisualExpediente(item) !== filtroEstado.value
            ) {
                return false;
            }

            if (filtroAlerta.value === 'con_alertas' && !tieneAlertaExpediente(item)) {
                return false;
            }

            if (filtroAlerta.value === 'sin_alertas' && tieneAlertaExpediente(item)) {
                return false;
            }

            return true;
        });
    });

    return {
        busqueda,
        filtroMarca,
        filtroAnio,
        filtroCategoria,
        filtroEstado,
        filtroAlerta,
        marcasDisponibles,
        aniosDisponibles,
        estadosDisponibles,
        hayFiltrosActivos,
        limpiarFiltros,
        validacionesFiltradas,
    };
};
