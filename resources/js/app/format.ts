const money = new Intl.NumberFormat('es-CO', { minimumFractionDigits: 0, maximumFractionDigits: 2 });

export const fmtMoney = (n: number | null | undefined) => (n === null || n === undefined ? '—' : `$ ${money.format(n)}`);

export function fmtDate(iso: string | null | undefined): string {
    if (!iso) return '—';
    const [y, m, d] = iso.slice(0, 10).split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' });
}

export function fmtDateTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    return new Date(iso.replace(' ', 'T')).toLocaleString('es-CO', {
        day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
}

export function daysText(days: number | null): string {
    if (days === null) return '';
    if (days === 0) return 'vence hoy';
    if (days > 0) return days === 1 ? 'vence mañana' : `vence en ${days} días`;
    return -days === 1 ? 'venció ayer' : `venció hace ${-days} días`;
}

export const today = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
