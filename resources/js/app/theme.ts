import { ref } from 'vue';

// Tema del portal (/admin) y de /app: comparten la preferencia guardada en este
// navegador ("theme"). Sin valor, se sigue el tema del sistema. app.blade.php lo
// aplica antes de pintar.
type Theme = 'system' | 'light' | 'dark';
const order: Theme[] = ['system', 'light', 'dark'];
const root = document.documentElement;
const current = (): Theme => (root.dataset.theme as Theme | undefined) ?? 'system';

export const theme = ref<Theme>(current());
export const themeNames: Record<Theme, string> = { system: 'Tema: sistema', light: 'Tema: claro', dark: 'Tema: oscuro' };

function apply(next: Theme) {
    // Sin transiciones mientras cambia, para que todo se repinte a la vez.
    const still = document.createElement('style');
    still.textContent = '*, *::before, *::after { transition: none !important; }';
    document.head.append(still);
    if (next === 'system') delete root.dataset.theme;
    else root.dataset.theme = next;
    theme.value = next;
    // Leer un estilo de cada elemento aplica los colores nuevos antes de quitarlo.
    document.querySelectorAll('body *').forEach((el) => getComputedStyle(el).backgroundColor);
    still.remove();
}

export function nextTheme() {
    const next = order[(order.indexOf(theme.value) + 1) % order.length];
    apply(next);
    try {
        if (next === 'system') localStorage.removeItem('theme');
        else localStorage.setItem('theme', next);
    } catch { /* sin almacenamiento: vale hasta recargar */ }
}

// Si se cambia en otra pestaña, esta se actualiza.
window.addEventListener('storage', (e) => {
    if (e.key === 'theme') apply(order.includes(e.newValue as Theme) ? (e.newValue as Theme) : 'system');
});
