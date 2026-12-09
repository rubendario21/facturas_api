<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { session, logout } from './session';
import { nextTheme, theme, themeNames } from './theme';
import NavIcon from './components/NavIcon.vue';

const route = useRoute();
const router = useRouter();
const me = computed(() => session.me);
const showShell = computed(() => !route.meta.public && me.value);

// Raíz del sitio: el portal de negocios sigue en /admin (PHP).
const root = document.getElementById('app')?.dataset.base ?? '';
const admin = (path: string) => `${root}/admin${path}`;
const logo = `${root}/assets/brand/logo_on_dark.png`;

/** Enlace del menú: `to` es una ruta de Vue; `href`, una página del portal. */
interface Link { label: string; icon: string; to?: string; href?: string }
interface Group { group: string; icon: string; items: Link[] }
type Entry = Link | Group;

const menu = computed<Entry[]>(() => {
    const m = me.value;
    if (!m) return [];
    const can = (p: string) => m.user.is_superadmin || m.user.permissions.includes(p);
    const entries: Entry[] = [];
    const group = (label: string, icon: string, items: (Link | false)[]) => {
        const list = items.filter((i): i is Link => !!i);
        if (list.length === 1) entries.push(list[0]);
        else if (list.length) entries.push({ group: label, icon, items: list });
    };
    const blocked = m.subscription.blocked;
    const portal = !blocked && (m.user.is_superadmin || m.user.web_access);

    if (portal) {
        entries.push({ label: 'Resumen', icon: 'resumen', href: admin('/resumen') });
        group('Ventas', 'facturas', [
            { label: 'Facturas', icon: 'facturas', href: admin('/facturas') },
            { label: 'Estados de cuenta', icon: 'clientes', href: admin('/clientes') },
        ]);
        group('Inventario', 'inventario', [
            can('inventario') && { label: 'Artículos', icon: 'inventario', href: admin('/inventario') },
            (can('compras') || can('anular_compras')) && { label: 'Compras', icon: 'compras', href: admin('/compras') },
        ]);
        group('Administración', 'ajustes', [
            can('equipo') && { label: 'Equipo', icon: 'equipo', href: admin('/equipo') },
            can('roles') && { label: 'Roles', icon: 'roles', href: admin('/roles') },
            can('emisor') && { label: 'Datos del emisor', icon: 'emisor', href: admin('/emisor') },
        ]);
    }
    if (m.user.is_superadmin) {
        group('Plataforma', 'negocios', [
            { label: 'Negocios', icon: 'negocios', href: admin('/negocios') },
            { label: 'Suscripciones', icon: 'suscripciones', to: '/plataforma/suscripciones' },
            { label: 'Informe de ingresos', icon: 'resumen', to: '/plataforma/ingresos' },
            { label: 'Historial de pagos', icon: 'suscripciones', to: '/plataforma/pagos' },
            { label: 'Planes y ofertas', icon: 'planes', to: '/plataforma/planes' },
        ]);
    }
    if (m.user.permissions.includes('emisor') && m.subscription.onboarding_pending && m.subscription.can_configure) {
        entries.push({ label: 'Configurar negocio', icon: 'emisor', to: '/configurar' });
    }
    // El superadministrador no paga: la gestiona en Plataforma.
    if (!m.user.is_superadmin && !m.subscription.exempt) {
        entries.push({ label: 'Mi suscripción', icon: 'suscripcion', to: '/suscripcion' });
    }
    return entries;
});

const isActive = (l: Link) => !!l.to && route.path.startsWith(l.to);
// Grupos abiertos: el que contiene la página actual se abre solo.
const open = reactive<Record<string, boolean>>({});
watch(
    () => [route.path, menu.value] as const,
    () => {
        for (const e of menu.value) {
            if ('group' in e && e.items.some(isActive)) open[e.group] = true;
        }
    },
    { immediate: true },
);

const initials = computed(() =>
    (me.value?.user.name ?? '').split(' ').filter(Boolean).slice(0, 2).map((p) => p[0].toUpperCase()).join(''),
);
const roleLabel = computed(() => (me.value?.user.is_superadmin ? 'Plataforma' : me.value?.user.role_name ?? ''));

// En el móvil el menú es lateral y se abre con la hamburguesa.
const drawer = ref(false);
watch(() => route.fullPath, () => (drawer.value = false));

function exit() {
    logout();
    router.push('/entrar');
}
</script>

<template>
    <div v-if="showShell" class="vd-shell">
        <header class="vd-topbar">
            <button type="button" class="vd-topbar__menu" aria-label="Abrir menú" @click="drawer = true">
                <NavIcon name="menu" />
            </button>
            <span class="vd-topbar__title">
                <strong>{{ me!.business.name }}</strong>
                <span>by <b>Vendora</b></span>
            </span>
        </header>
        <div v-if="drawer" class="vd-backdrop" @click="drawer = false"></div>

        <aside class="vd-sidebar" :class="{ 'is-open': drawer }" aria-label="Menú">
            <button type="button" class="vd-sidebar__close" aria-label="Cerrar menú" @click="drawer = false">✕</button>
            <img class="vd-sidebar__logo" :src="logo" alt="Vendora" />
            <div class="vd-brand">
                <strong :title="me!.business.name">{{ me!.business.name }}</strong>
                <span>{{ roleLabel }}</span>
            </div>

            <nav class="vd-nav" aria-label="Secciones">
                <template v-for="e in menu" :key="'group' in e ? e.group : e.label">
                    <div v-if="'group' in e" class="vd-nav__group">
                        <button type="button" class="vd-nav__link vd-nav__summary"
                            :class="{ 'has-active': e.items.some(isActive) }" :aria-expanded="!!open[e.group]"
                            @click="open[e.group] = !open[e.group]">
                            <NavIcon :name="e.icon" /><span>{{ e.group }}</span>
                            <NavIcon name="abajo" class="vd-nav__chevron" :class="{ 'is-open': open[e.group] }" />
                        </button>
                        <div v-show="open[e.group]" class="vd-nav__sub">
                            <template v-for="l in e.items" :key="l.label">
                                <RouterLink v-if="l.to" :to="l.to" class="vd-nav__link vd-nav__link--sub"
                                    :class="{ 'is-active': isActive(l) }">{{ l.label }}</RouterLink>
                                <a v-else :href="l.href" class="vd-nav__link vd-nav__link--sub">{{ l.label }}</a>
                            </template>
                        </div>
                    </div>
                    <RouterLink v-else-if="e.to" :to="e.to" class="vd-nav__link" :class="{ 'is-active': isActive(e) }">
                        <NavIcon :name="e.icon" /><span>{{ e.label }}</span>
                    </RouterLink>
                    <a v-else :href="e.href" class="vd-nav__link">
                        <NavIcon :name="e.icon" /><span>{{ e.label }}</span>
                    </a>
                </template>
            </nav>

            <div class="vd-me">
                <a class="vd-me__card" :href="admin('/cuenta')">
                    <span class="vd-avatar">{{ initials }}</span>
                    <span class="vd-me__text"><strong>{{ me!.user.name }}</strong><span>Mi cuenta</span></span>
                </a>
                <button type="button" class="vd-ghost" title="Cambiar tema" @click="nextTheme"><NavIcon name="tema" /><span>{{ themeNames[theme] }}</span></button>
                <button type="button" class="vd-ghost" @click="exit"><NavIcon name="salir" /><span>Salir</span></button>
            </div>
        </aside>

        <main class="vd-main">
            <RouterView />
        </main>
    </div>
    <RouterView v-else />
</template>
