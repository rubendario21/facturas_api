<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { session, logout } from './session';

const route = useRoute();
const router = useRouter();
const me = computed(() => session.me);
const showShell = computed(() => !route.meta.public && me.value);

const links = computed(() => {
    if (!me.value) return [];
    if (me.value.user.is_superadmin) {
        const items = [
            { to: '/plataforma/suscripciones', label: 'Suscripciones' },
            { to: '/plataforma/planes', label: 'Planes y ofertas' },
        ];
        // También administra su negocio: si no está exento, también lo paga.
        if (me.value.user.role === 'admin' && !me.value.subscription.exempt) {
            items.push({ to: '/suscripcion', label: 'Mi suscripción' });
        }
        return items;
    }
    const items = [{ to: '/suscripcion', label: 'Mi suscripción' }];
    if (me.value.user.role === 'admin' && me.value.subscription.onboarding_pending) {
        items.push({ to: '/configurar', label: 'Configurar negocio' });
    }
    return items;
});

// Portal de negocios (facturas, inventario, equipo...): sigue en /admin.
const portalUrl = (document.getElementById('app')?.dataset.base ?? '') + '/admin/';
const showPortal = computed(() => !!me.value && (me.value.user.is_superadmin || me.value.user.web_access));

function exit() {
    logout();
    router.push('/entrar');
}
</script>

<template>
    <div v-if="showShell" class="min-h-screen">
        <header class="bg-ink text-white">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3">
                <div class="flex items-center gap-2 font-bold tracking-tight">
                    <span class="grid h-8 w-8 place-items-center rounded-lg bg-accent text-sm">V</span>
                    Vendora
                </div>
                <nav class="flex flex-1 flex-wrap gap-1 text-sm">
                    <RouterLink v-for="l in links" :key="l.to" :to="l.to"
                        class="rounded-md px-3 py-1.5 text-white/80 hover:bg-white/10 hover:text-white"
                        active-class="!bg-white/15 !text-white">{{ l.label }}</RouterLink>
                    <a v-if="showPortal" :href="portalUrl"
                        class="rounded-md px-3 py-1.5 text-white/80 hover:bg-white/10 hover:text-white">Portal de negocios ↗</a>
                </nav>
                <div class="flex items-center gap-3 text-sm">
                    <span class="text-white/80">{{ me!.user.name }} · {{ me!.business.name }}</span>
                    <button class="rounded-md px-3 py-1.5 text-white/80 hover:bg-white/10 hover:text-white" @click="exit">Salir</button>
                </div>
            </div>
        </header>
        <main class="mx-auto max-w-6xl px-4 py-6">
            <RouterView />
        </main>
    </div>
    <RouterView v-else />
</template>
