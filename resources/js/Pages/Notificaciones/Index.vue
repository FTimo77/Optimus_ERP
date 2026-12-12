<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    notificaciones: {
        type: Object,
        required: true,
    },
    filtros: {
        type: Object,
        default: () => ({ estado: 'todas', categoria: '' }),
    },
    categorias: {
        type: Array,
        default: () => [],
    },
    noLeidasCount: {
        type: Number,
        default: 0,
    },
    recibirCorreo: {
        type: Boolean,
        default: true,
    },
    correoHabilitadoGlobal: {
        type: Boolean,
        default: false,
    },
    success: {
        type: String,
        default: null,
    },
});

const estadoFiltro = ref(props.filtros.estado || 'todas');
const categoriaFiltro = ref(props.filtros.categoria || '');
const preferenciaCorreo = ref(Boolean(props.recibirCorreo));
const guardando = ref(false);

const aplicarFiltros = () => {
    router.get(
        route('notificaciones.index'),
        {
            estado: estadoFiltro.value,
            categoria: categoriaFiltro.value || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const abrirYMarcar = (item) => {
    router.post(route('notificaciones.leer', item.id), { redirigir: true });
};

const marcarSoloLeida = (item) => {
    router.post(route('notificaciones.leer', item.id), {}, { preserveScroll: true });
};

const marcarTodasLeidas = () => {
    guardando.value = true;
    router.post(
        route('notificaciones.leer-todas'),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                guardando.value = false;
            },
        },
    );
};

const togglePreferenciaCorreo = () => {
    router.patch(
        route('notificaciones.preferencia-correo'),
        { recibir_notificaciones_correo: preferenciaCorreo.value },
        { preserveScroll: true },
    );
};
</script>

<template>
    <Head title="Centro de Notificaciones" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-extrabold leading-tight text-gray-900">
                        🔔 Centro de Notificaciones
                    </h2>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Historial completo de alertas operativas, documentales y comerciales asignadas a tu usuario o rol.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        v-if="noLeidasCount > 0"
                        type="button"
                        :disabled="guardando"
                        class="rounded-lg bg-gray-900 px-3.5 py-2 text-xs font-bold text-yellow-400 shadow-sm hover:bg-gray-800 disabled:opacity-50"
                        @click="marcarTodasLeidas"
                    >
                        ✓ Marcar todas como leídas ({{ noLeidasCount }})
                    </button>
                </div>
            </div>
        </template>

        <div class="py-6">
            <div class="mx-auto max-w-5xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="success"
                    role="status"
                    class="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900"
                >
                    ✅ {{ success }}
                </div>

                <!-- Filtros + preferencia correo -->
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <select
                            v-model="estadoFiltro"
                            class="rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            @change="aplicarFiltros"
                        >
                            <option value="todas">Todas</option>
                            <option value="no_leidas">Solo no leídas</option>
                            <option value="leidas">Solo leídas</option>
                        </select>

                        <select
                            v-model="categoriaFiltro"
                            class="rounded-lg border-gray-300 text-xs shadow-sm focus:border-yellow-500 focus:ring-yellow-500"
                            @change="aplicarFiltros"
                        >
                            <option value="">Todas las categorías</option>
                            <option v-for="cat in categorias" :key="cat.clave" :value="cat.clave">
                                {{ cat.icono }} {{ cat.etiqueta }}
                            </option>
                        </select>
                    </div>

                    <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-gray-700">
                        <input
                            v-model="preferenciaCorreo"
                            type="checkbox"
                            class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            @change="togglePreferenciaCorreo"
                        />
                        <span>Recibir copias por correo electrónico</span>
                        <span
                            v-if="!correoHabilitadoGlobal"
                            class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-gray-500"
                            title="El canal mail se habilitará globalmente desde configuración cuando se requiera"
                        >
                            Canal mail en espera
                        </span>
                    </label>
                </div>

                <!-- Listado -->
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div
                        v-if="(notificaciones.data || []).length === 0"
                        class="px-6 py-12 text-center text-sm text-gray-500"
                    >
                        No hay notificaciones para los filtros seleccionados.
                    </div>

                    <ul v-else class="divide-y divide-gray-100">
                        <li
                            v-for="item in notificaciones.data"
                            :key="item.id"
                            class="flex flex-col justify-between gap-3 border-l-4 px-5 py-4 transition sm:flex-row sm:items-center"
                            :class="
                                !item.leida
                                    ? item.data?.prioridad === 'alta'
                                        ? 'border-red-500 bg-red-50/40'
                                        : 'border-yellow-500 bg-yellow-50/40'
                                    : 'border-transparent bg-white'
                            "
                        >
                            <div class="flex min-w-0 items-start gap-3">
                                <span class="mt-0.5 text-xl leading-none">{{ item.data?.icono || '🔔' }}</span>
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="text-sm font-bold text-gray-900">
                                            {{ item.data?.titulo || 'Notificación' }}
                                        </p>
                                        <span
                                            v-if="item.data?.prioridad === 'alta'"
                                            class="rounded-full bg-red-100 px-2 py-0.5 text-[10px] font-extrabold uppercase text-red-700"
                                        >
                                            Prioridad Alta
                                        </span>
                                        <span
                                            v-if="item.data?.referencia_placa"
                                            class="rounded bg-gray-900 px-2 py-0.5 font-mono text-[11px] font-bold text-yellow-400"
                                        >
                                            {{ item.data.referencia_placa }}
                                        </span>
                                        <span
                                            v-if="!item.leida"
                                            class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-900"
                                        >
                                            Nueva
                                        </span>
                                    </div>
                                    <p class="mt-1 text-xs text-gray-700">
                                        {{ item.data?.mensaje }}
                                    </p>
                                    <p class="mt-1 text-[11px] text-gray-400">
                                        {{ item.data?.categoria_etiqueta || item.data?.categoria }}
                                        · Originado por <strong>{{ item.data?.actor_nombre || 'Sistema' }}</strong>
                                        · {{ item.created_at_fecha }} ({{ item.created_at_relativo }})
                                    </p>
                                </div>
                            </div>

                            <div class="flex shrink-0 items-center gap-2">
                                <button
                                    v-if="!item.leida"
                                    type="button"
                                    class="rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-gray-700 hover:bg-gray-100"
                                    @click="marcarSoloLeida(item)"
                                >
                                    Marcar leída
                                </button>
                                <button
                                    type="button"
                                    class="rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-bold text-yellow-400 hover:bg-gray-800"
                                    @click="abrirYMarcar(item)"
                                >
                                    Abrir →
                                </button>
                            </div>
                        </li>
                    </ul>

                    <!-- Paginación -->
                    <div
                        v-if="(notificaciones.links || []).length > 3"
                        class="flex flex-wrap items-center justify-center gap-1 border-t border-gray-200 bg-gray-50 px-4 py-3"
                    >
                        <template v-for="(link, idx) in notificaciones.links" :key="idx">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                class="rounded-md border px-3 py-1 text-xs font-semibold"
                                :class="link.active ? 'border-gray-900 bg-gray-900 text-yellow-400' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'"
                                v-html="link.label"
                            />
                            <span
                                v-else
                                class="rounded-md border border-gray-200 bg-gray-100 px-3 py-1 text-xs text-gray-400"
                                v-html="link.label"
                            />
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
