import { createRouter, createWebHistory } from 'vue-router';
import { session, loadMe, homeFor } from './session';

const base = (document.getElementById('app')?.dataset.base ?? '') + '/app/';

export const router = createRouter({
    history: createWebHistory(base),
    routes: [
        { path: '/', redirect: () => (session.me ? homeFor(session.me) : '/entrar') },
        { path: '/entrar', component: () => import('./views/LoginView.vue'), meta: { public: true } },
        { path: '/crear-cuenta', component: () => import('./views/RegisterView.vue'), meta: { public: true } },
        { path: '/suscripcion', component: () => import('./views/SubscriptionView.vue'), meta: { client: true } },
        { path: '/configurar', component: () => import('./views/OnboardingView.vue') },
        { path: '/plataforma/suscripciones', component: () => import('./views/platform/SubscriptionsView.vue'), meta: { superadmin: true } },
        { path: '/plataforma/ingresos', component: () => import('./views/platform/IncomeView.vue'), meta: { superadmin: true } },
        { path: '/plataforma/pagos', component: () => import('./views/platform/PaymentsView.vue'), meta: { superadmin: true } },
        { path: '/plataforma/planes', component: () => import('./views/platform/PlansView.vue'), meta: { superadmin: true } },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

router.beforeEach(async (to) => {
    if (!session.ready) await loadMe();
    // Con "volver", el portal (/admin) pide entrar de nuevo: se muestra el login.
    if (to.meta.public) return session.me && !to.query.volver ? homeFor(session.me) : true;
    if (!session.me) return '/entrar';
    if (to.meta.superadmin && !session.me.user.is_superadmin) return homeFor(session.me);
    // "Mi suscripción" es de los clientes; el superadministrador usa Plataforma.
    if (to.meta.client && session.me.user.is_superadmin) return homeFor(session.me);
    return true;
});

window.addEventListener('vendora:logout', () => {
    session.me = null;
    router.push('/entrar');
});
