// Cliente de la API de Vendora (la misma que usa la app): sesión con tokens,
// renovación automática y errores en español tal como los manda el servidor.

const BASE = (document.getElementById('app')?.dataset.base ?? '').replace(/\/$/, '');
const STORAGE_KEY = 'vendora.session';

interface Tokens {
    access_token: string;
    refresh_token: string;
}

export class ApiError extends Error {
    constructor(public status: number, message: string) {
        super(message);
    }
}

export function loadTokens(): Tokens | null {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        return raw ? (JSON.parse(raw) as Tokens) : null;
    } catch {
        return null;
    }
}

export function saveTokens(tokens: Tokens | null): void {
    if (tokens) {
        localStorage.setItem(STORAGE_KEY, JSON.stringify({
            access_token: tokens.access_token,
            refresh_token: tokens.refresh_token,
        }));
    } else {
        localStorage.removeItem(STORAGE_KEY);
    }
}

let refreshing: Promise<boolean> | null = null;

async function refresh(): Promise<boolean> {
    const tokens = loadTokens();
    if (!tokens) return false;
    refreshing ??= fetch(`${BASE}/auth/refresh`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ refresh_token: tokens.refresh_token }),
    })
        .then(async (res) => {
            if (!res.ok) return false;
            saveTokens(await res.json());
            return true;
        })
        .catch(() => false)
        .finally(() => { refreshing = null; });
    return refreshing;
}

async function send(method: string, path: string, body?: unknown, retry = true): Promise<Response> {
    const headers: Record<string, string> = {};
    const tokens = loadTokens();
    if (tokens) headers.Authorization = `Bearer ${tokens.access_token}`;
    let payload: BodyInit | undefined;
    if (body instanceof FormData) {
        payload = body;
    } else if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
    }
    let res: Response;
    try {
        res = await fetch(`${BASE}${path}`, { method, headers, body: payload });
    } catch {
        throw new ApiError(0, 'No hay conexión con el servidor. Revisa tu internet e inténtalo de nuevo.');
    }
    if (res.status === 401 && retry && tokens && path !== '/auth/login' && (await refresh())) {
        return send(method, path, body, false);
    }
    if (!res.ok) {
        let message = 'Ocurrió un error inesperado.';
        try {
            message = (await res.json()).error ?? message;
        } catch { /* respuesta sin JSON */ }
        if (res.status === 401) {
            saveTokens(null);
            window.dispatchEvent(new CustomEvent('vendora:logout'));
        }
        throw new ApiError(res.status, message);
    }
    return res;
}

export async function api<T>(method: string, path: string, body?: unknown): Promise<T> {
    return (await send(method, path, body)).json() as Promise<T>;
}

/** Descarga un archivo protegido (comprobante, QR) como URL local para mostrarlo. */
export async function apiBlob(path: string): Promise<Blob> {
    return (await send('GET', path)).blob();
}

export async function blobUrl(path: string): Promise<string> {
    return URL.createObjectURL(await apiBlob(path));
}

/** Abre o cierra la sesión del portal (/admin) junto con la de /app. Devuelve si lo logró. */
export async function portalSession(method: 'POST' | 'DELETE'): Promise<boolean> {
    const token = loadTokens()?.access_token;
    try {
        const res = await fetch(`${BASE}/admin/sesion`, {
            method, keepalive: true, headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        return res.ok;
    } catch {
        return false;
    }
}

/** Página del portal a la que volver tras entrar; siempre dentro de /admin. */
export const adminPath = (path: string) => `${BASE}/admin${path.startsWith('/') ? path : '/'}`;

export const appPath = (path: string) => `${BASE}/app${path}`;
