<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';

const page = usePage();
const abierto = ref(false);
const contenedorRef = ref(null);
const procesando = ref(false);

const notificaciones = computed(() => page.props.auth?.notificaciones ?? { no_leidas_count: 0, recientes: [] });
const noLeidasCount = computed(() => Number(notificaciones.value.no_leidas_count ?? 0));
const recientes = computed(() => notificaciones.value.recientes ?? []);

const abrirNotificacion = (item) => {
    abierto.value = false;
    router.post(
        route('notificaciones.leer', item.id),
        { redirigir: true },
        { preserveScroll: true },
    );
};

const marcarTodasLeidas = () => {
    if (procesando.value || noLeidasCount.value === 0) return;
    procesando.value = true;
    router.post(
        route('notificaciones.leer-todas'),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                procesando.value = false;
            },
        },
    );
};

const onClickAfuera = (event) => {
    if (abierto.value && contenedorRef.value && !contenedorRef.value.contains(event.target)) {
        abierto.value = false;
    }
};

const onEscape = (event) => {
    if (event.key === 'Escape' && abierto.value) {
        abierto.value = false;
    }
};

onMounted(() => {
    document.addEventListener('click', onClickAfuera);
    document.addEventListener('keydown', onEscape);
});

onUnmounted(() => {
    document.removeEventListener('click', onClickAfuera);
    document.removeEventListener('keydown', onEscape);
});
</script>

<template>
    <div ref="contenedorRef" class="relative">
        <button
            type="button"
            class="relative inline-flex items-center justify-center rounded-full p-2 text-gray-500 transition hover:bg-gray-100 hover:text-gray-800 focus:outline-none"
            :aria-label="`Notificaciones (${noLeidasCount} sin leer)`"
            @click.stop="abierto = !abierto"
        >
            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"
                />
            </svg>
            <span
                v-if="noLeidasCount > 0"
                class="absolute -right-0.5 -top-0.5 inline-flex min-w-[1.15rem] items-center justify-center rounded-full bg-red-600 px-1 py-0.5 text-[10px] font-extrabold leading-none text-white shadow-xs"
            >
                {{ noLeidasCount > 99 ? '99+' : noLeidasCount }}
            </span>
        </button>

        <div
            v-if="abierto"
            class="absolute right-0 z-50 mt-2 w-80 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl sm:w-96"
        >
            <!-- Cabecera -->
            <div class="flex items-center justify-between border-b border-gray-200 bg-gray-900 px-4 py-2.5 text-white">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-extrabold uppercase tracking-wide">🔔 Notificaciones</span>
                    <span
                        v-if="noLeidasCount > 0"
                        class="rounded-full bg-yellow-500 px-2 py-0.5 text-[10px] font-extrabold text-gray-950"
                    >
                        {{ noLeidasCount }} nueva(s)
                    </span>
                </div>
                <button
                    v-if="noLeidasCount > 0"
                    type="button"
                    :disabled="procesando"
                    class="text-[11px] font-semibold text-yellow-400 hover:text-yellow-300 disabled:opacity-50"
                    @click="marcarTodasLeidas"
                >
                    Marcar todas leídas
                </button>
            </div>

            <!-- Lista de recientes -->
            <div class="max-h-96 divide-y divide-gray-100 overflow-y-auto">
                <div v-if="recientes.length === 0" class="px-4 py-8 text-center text-xs text-gray-500">
                    No tienes notificaciones recientes.
                </div>

                <button
                    v-for="item in recientes"
                    :key="item.id"
                    type="button"
                    class="flex w-full items-start gap-2.5 border-l-4 px-3.5 py-2.5 text-left transition hover:bg-gray-50"
                    :class="
                        !item.read_at
                            ? item.data?.prioridad === 'alta'
                                ? 'border-red-500 bg-red-50/40'
                                : 'border-yellow-500 bg-yellow-50/40'
                            : 'border-transparent bg-white opacity-75'
                    "
                    @click="abrirNotificacion(item)"
                >
                    <span class="mt-0.5 text-base leading-none">{{ item.data?.icono || '🔔' }}</span>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center justify-between gap-1">
                            <p class="truncate text-xs font-bold text-gray-900">
                                {{ item.data?.titulo || 'Notificación' }}
                            </p>
                            <span
                                v-if="item.data?.prioridad === 'alta'"
                                class="rounded bg-red-100 px-1.5 py-0.5 text-[9px] font-extrabold uppercase text-red-700"
                            >
                                Alta
                            </span>
                        </div>
                        <p class="mt-0.5 line-clamp-2 text-[11px] text-gray-600">
                            {{ item.data?.mensaje }}
                        </p>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-[10px] text-gray-400">
                            <span
                                v-if="item.data?.referencia_placa"
                                class="rounded bg-gray-900 px-1.5 py-0.5 font-mono font-bold text-yellow-400"
                            >
                                {{ item.data.referencia_placa }}
                            </span>
                            <span>{{ item.created_at_relativo }}</span>
                            <span v-if="!item.read_at" class="font-bold text-amber-600">• Nueva</span>
                        </div>
                    </div>
                </button>
            </div>

            <!-- Pie -->
            <div class="border-t border-gray-200 bg-gray-50 px-4 py-2 text-center">
                <Link
                    :href="route('notificaciones.index')"
                    class="text-xs font-bold text-indigo-700 hover:text-indigo-900"
                    @click="abierto = false"
                >
                    Ver historial completo →
                </Link>
            </div>
        </div>
    </div>
</template>
