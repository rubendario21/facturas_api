import { reactive } from 'vue';
import { api, loadTokens, saveTokens } from './api';
import type { Me } from './types';

/** Sesión del usuario en el frontend web (la misma cuenta de la app). */
export const session = reactive<{ me: Me | null; ready: boolean }>({ me: null, ready: false });

export async function loadMe(): Promise<Me | null> {
    if (!loadTokens()) {
        session.me = null;
    } else {
        try {
            session.me = await api<Me>('GET', '/auth/me');
        } catch {
            session.me = null;
        }
    }
    session.ready = true;
    return session.me;
}

export async function login(username: string, password: string): Promise<Me> {
    const tokens = await api<{ access_token: string; refresh_token: string }>('POST', '/auth/login', { username, password });
    saveTokens(tokens);
    try {
        // Sin pasar por loadMe, para mostrar el error real si falla.
        session.me = await api<Me>('GET', '/auth/me');
    } catch (e) {
        saveTokens(null);
        throw e;
    }
    session.ready = true;
    return session.me;
}

export function logout(): void {
    saveTokens(null);
    session.me = null;
}

/** Pantalla inicial según quién es y cómo está su suscripción. */
export function homeFor(me: Me): string {
    if (me.user.is_superadmin) return '/plataforma/suscripciones';
    if (me.user.role === 'admin' && me.subscription.onboarding_pending && !me.subscription.blocked) return '/configurar';
    return '/suscripcion';
}
