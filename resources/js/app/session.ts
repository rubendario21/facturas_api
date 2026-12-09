import { reactive } from 'vue';
import { api, appPath, loadTokens, portalSession, saveTokens } from './api';
import type { Me } from './types';

/** Sesión del usuario en el frontend web (la misma cuenta de la app). */
export const session = reactive<{ me: Me | null; ready: boolean; portal: boolean }>({
    me: null, ready: false, portal: false, // portal: al entrar se abrió también /admin
});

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

export const login = (username: string, password: string): Promise<Me> => enter('/auth/login', { username, password });

/** "Crear cuenta": negocio nuevo, que debe pagar la suscripción para activarse. */
export const register = (data: { business_name: string; name: string; username: string; password: string }): Promise<Me> =>
    enter('/auth/register', data);

async function enter(path: string, body: Record<string, string>): Promise<Me> {
    const tokens = await api<{ access_token: string; refresh_token: string }>('POST', path, body);
    saveTokens(tokens);
    try {
        // Sin pasar por loadMe, para mostrar el error real si falla.
        session.me = await api<Me>('GET', '/auth/me');
    } catch (e) {
        saveTokens(null);
        throw e;
    }
    session.portal = await portalSession('POST');
    session.ready = true;
    return session.me;
}

export async function logout(): Promise<void> {
    await portalSession('DELETE');
    saveTokens(null);
    // Recarga completa: no queda en memoria nada de la cuenta anterior.
    location.assign(appPath('/entrar'));
}

/** Pantalla inicial según quién es y cómo está su suscripción. */
export function homeFor(me: Me): string {
    if (me.user.is_superadmin) return '/plataforma/suscripciones';
    if (me.user.permissions.includes('emisor') && me.subscription.onboarding_pending && me.subscription.can_configure) return '/configurar';
    return '/suscripcion';
}
