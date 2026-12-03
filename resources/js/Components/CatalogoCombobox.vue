<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import axios from 'axios';

const props = defineProps({
    modelValue: {
        type: [String, Number],
        default: '',
    },
    options: {
        type: Array,
        default: () => [],
    },
    valueKey: {
        type: String,
        required: true,
    },
    labelKey: {
        type: String,
        default: 'nombre',
    },
    tipo: {
        type: String,
        required: true,
        validator: (v) =>
            ['marca', 'tipo_vehiculo', 'tipo_servicio', 'clase', 'color', 'pais'].includes(v),
    },
    placeholder: {
        type: String,
        default: 'Buscar o escribir para crear...',
    },
    required: {
        type: Boolean,
        default: false,
    },
    dark: {
        type: Boolean,
        default: false,
    },
    inputId: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['update:modelValue', 'created', 'update:textoNuevo']);

const containerRef = ref(null);
const abierto = ref(false);
const busqueda = ref('');
const indiceActivo = ref(0);
const creando = ref(false);
const errorMensaje = ref('');

const normalizarTexto = (texto) =>
    String(texto ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase();

const esModoTexto = computed(() => props.valueKey === props.labelKey);

const obtenerNombrePorId = (id) => {
    if (id === '' || id === null || id === undefined) {
        return '';
    }
    if (esModoTexto.value) {
        const encontradoTexto = props.options.find(
            (item) => normalizarTexto(item[props.labelKey]) === normalizarTexto(id),
        );
        return encontradoTexto ? String(encontradoTexto[props.labelKey] ?? '') : String(id);
    }
    const encontrado = props.options.find(
        (item) => String(item[props.valueKey]) === String(id),
    );
    return encontrado ? String(encontrado[props.labelKey] ?? '') : '';
};

// Sincronización bidireccional: cuando el ID cambia externamente (AxisCloud / OCR / reset)
watch(
    [() => props.modelValue, () => props.options],
    ([nuevoId]) => {
        const nombre = obtenerNombrePorId(nuevoId);
        if (nombre !== '') {
            busqueda.value = nombre;
            emit('update:textoNuevo', '');
        } else if (nuevoId === '' || nuevoId === null || nuevoId === undefined) {
            if (!abierto.value) {
                busqueda.value = '';
            }
        }
    },
    { immediate: true, deep: true },
);

const opcionesFiltradas = computed(() => {
    const termino = normalizarTexto(busqueda.value);
    if (!termino) {
        return props.options;
    }
    return props.options.filter((item) =>
        normalizarTexto(item[props.labelKey]).includes(termino),
    );
});

const textoLimpio = computed(() =>
    busqueda.value.trim().replace(/\s+/g, ' '),
);

const existeCoincidenciaExacta = computed(() => {
    const termino = normalizarTexto(busqueda.value);
    if (!termino) return true;
    return props.options.some(
        (item) => normalizarTexto(item[props.labelKey]) === termino,
    );
});

const mostrarOpcionCrear = computed(
    () => textoLimpio.value.length >= 2 && !existeCoincidenciaExacta.value,
);

const totalItemsNavegables = computed(
    () => opcionesFiltradas.value.length + (mostrarOpcionCrear.value ? 1 : 0),
);

watch(opcionesFiltradas, () => {
    indiceActivo.value = 0;
});

const seleccionarItem = (item) => {
    const id = item[props.valueKey];
    busqueda.value = String(item[props.labelKey] ?? '');
    errorMensaje.value = '';
    abierto.value = false;
    emit('update:modelValue', id);
    emit('update:textoNuevo', '');
};

const alEscribir = (event) => {
    const valor = event.target.value;
    busqueda.value = valor;
    abierto.value = true;
    errorMensaje.value = '';

    const exacto = props.options.find(
        (item) => normalizarTexto(item[props.labelKey]) === normalizarTexto(valor),
    );

    if (exacto) {
        emit('update:modelValue', exacto[props.valueKey]);
        emit('update:textoNuevo', '');
    } else if (esModoTexto.value) {
        emit('update:modelValue', valor.trim());
        emit('update:textoNuevo', valor.trim());
    } else {
        emit('update:modelValue', '');
        emit('update:textoNuevo', valor.trim());
    }
};

const alEnfocar = () => {
    abierto.value = true;
    indiceActivo.value = 0;
};

const crearNuevo = async () => {
    if (creando.value || textoLimpio.value.length < 2) {
        return;
    }

    creando.value = true;
    errorMensaje.value = '';

    try {
        const res = await axios.post(route('vehiculos.catalogos.rapido'), {
            tipo: props.tipo,
            nombre: textoLimpio.value,
        });

        const { item, lista } = res.data;
        emit('created', { item, lista });
        emit('update:modelValue', item[props.valueKey] ?? item.id);
        emit('update:textoNuevo', '');
        busqueda.value = item.nombre;
        abierto.value = false;
    } catch (err) {
        errorMensaje.value =
            err.response?.data?.message ||
            'No se pudo crear el registro en el catálogo.';
    } finally {
        creando.value = false;
    }
};

const manejarTecla = (event) => {
    if (!abierto.value && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        abierto.value = true;
        return;
    }

    if (event.key === 'Escape') {
        abierto.value = false;
        return;
    }

    if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (totalItemsNavegables.value > 0) {
            indiceActivo.value = (indiceActivo.value + 1) % totalItemsNavegables.value;
        }
        return;
    }

    if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (totalItemsNavegables.value > 0) {
            indiceActivo.value =
                (indiceActivo.value - 1 + totalItemsNavegables.value) %
                totalItemsNavegables.value;
        }
        return;
    }

    if (event.key === 'Enter' && abierto.value) {
        event.preventDefault();
        const totalOpciones = opcionesFiltradas.value.length;
        if (indiceActivo.value < totalOpciones) {
            const elegido = opcionesFiltradas.value[indiceActivo.value];
            if (elegido) seleccionarItem(elegido);
        } else if (mostrarOpcionCrear.value) {
            crearNuevo();
        }
    }
};

const alClickAfuera = (event) => {
    if (containerRef.value && !containerRef.value.contains(event.target)) {
        abierto.value = false;
        // Si hay un ID seleccionado, restaura su nombre visible
        const nombre = obtenerNombrePorId(props.modelValue);
        if (nombre !== '') {
            busqueda.value = nombre;
            emit('update:textoNuevo', '');
        }
    }
};

onMounted(() => {
    document.addEventListener('mousedown', alClickAfuera);
});

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', alClickAfuera);
});
</script>

<template>
    <div ref="containerRef" class="relative mt-1">
        <div class="relative">
            <input
                :id="inputId || undefined"
                type="text"
                :value="busqueda"
                :placeholder="placeholder"
                :required="required && !modelValue && textoLimpio.length < 2"
                autocomplete="off"
                @input="alEscribir"
                @focus="alEnfocar"
                @keydown="manejarTecla"
                class="block w-full rounded-md pe-9 shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                :class="
                    dark
                        ? 'border-gray-600 bg-gray-800 text-white placeholder-gray-400'
                        : 'border-gray-300 bg-white text-gray-900 placeholder-gray-400'
                "
            />
            <button
                type="button"
                tabindex="-1"
                @click="abierto = !abierto"
                class="absolute inset-y-0 right-0 flex items-center px-2.5 text-gray-400 hover:text-gray-600"
            >
                <svg
                    v-if="creando"
                    class="h-4 w-4 animate-spin text-yellow-500"
                    xmlns="http://www.w3.org/2000/svg"
                    fill="none"
                    viewBox="0 0 24 24"
                >
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z" />
                </svg>
                <svg
                    v-else
                    class="h-4 w-4 transition-transform"
                    :class="{ 'rotate-180': abierto }"
                    xmlns="http://www.w3.org/2000/svg"
                    viewBox="0 0 20 20"
                    fill="currentColor"
                >
                    <path
                        fill-rule="evenodd"
                        d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z"
                        clip-rule="evenodd"
                    />
                </svg>
            </button>
        </div>

        <p v-if="errorMensaje" class="mt-1 text-xs font-medium text-red-600">
            {{ errorMensaje }}
        </p>

        <!-- Lista flotante -->
        <div
            v-if="abierto"
            class="absolute z-40 mt-1 max-h-60 w-full overflow-y-auto rounded-lg border shadow-lg"
            :class="
                dark
                    ? 'border-gray-600 bg-gray-800 text-white'
                    : 'border-gray-200 bg-white text-gray-900'
            "
        >
            <ul class="py-1 text-sm">
                <li
                    v-for="(item, index) in opcionesFiltradas"
                    :key="item[valueKey]"
                    @mousedown.prevent="seleccionarItem(item)"
                    @mouseenter="indiceActivo = index"
                    class="flex cursor-pointer items-center justify-between px-3 py-2 transition"
                    :class="[
                        indiceActivo === index
                            ? dark
                                ? 'bg-gray-700 text-yellow-300'
                                : 'bg-yellow-50 text-gray-900'
                            : '',
                        String(item[valueKey]) === String(modelValue)
                            ? 'font-semibold'
                            : '',
                    ]"
                >
                    <span>{{ item[labelKey] }}</span>
                    <span
                        v-if="String(item[valueKey]) === String(modelValue)"
                        class="text-xs font-bold text-yellow-600"
                    >
                        ✓
                    </span>
                </li>

                <li
                    v-if="opcionesFiltradas.length === 0 && !mostrarOpcionCrear"
                    class="px-3 py-2 text-xs"
                    :class="dark ? 'text-gray-400' : 'text-gray-500'"
                >
                    Escribe al menos 2 caracteres para buscar o crear...
                </li>

                <!-- Opción destacada de creación al vuelo -->
                <li
                    v-if="mostrarOpcionCrear"
                    @mousedown.prevent="crearNuevo"
                    @mouseenter="indiceActivo = opcionesFiltradas.length"
                    class="flex cursor-pointer items-center gap-2 border-t px-3 py-2.5 font-semibold transition"
                    :class="[
                        dark
                            ? 'border-gray-700 text-yellow-300 hover:bg-gray-700'
                            : 'border-gray-100 text-amber-700 hover:bg-amber-50',
                        indiceActivo === opcionesFiltradas.length
                            ? dark
                                ? 'bg-gray-700'
                                : 'bg-amber-50'
                            : '',
                    ]"
                >
                    <span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-yellow-500 text-xs font-bold text-gray-900">
                        +
                    </span>
                    <span v-if="creando">Creando "{{ textoLimpio }}"...</span>
                    <span v-else>Crear "{{ textoLimpio }}"</span>
                </li>
            </ul>
        </div>
    </div>
</template>
