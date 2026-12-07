// Página "Mi suscripción" del portal (/admin/suscripcion): dibuja el QR de
// pago (también si es PDF), copia la llave y previsualiza el comprobante.
import { renderPdfQr } from '../shared/pdfQr';

async function showQr(box: HTMLElement): Promise<void> {
    const src = box.dataset.qrSrc!;
    const status = box.querySelector<HTMLElement>('[data-qr-status]');
    try {
        const res = await fetch(src, { credentials: 'same-origin' });
        if (!res.ok) throw new Error(String(res.status));
        const blob = await res.blob();
        if (blob.type.includes('pdf')) {
            const canvas = document.createElement('canvas');
            canvas.className = 'qr-pay__img';
            canvas.setAttribute('role', 'img');
            canvas.setAttribute('aria-label', 'QR para pagar');
            await renderPdfQr(await blob.arrayBuffer(), canvas);
            box.prepend(canvas);
        } else {
            const img = new Image();
            img.className = 'qr-pay__img';
            img.alt = 'QR para pagar';
            img.src = URL.createObjectURL(blob);
            box.prepend(img);
        }
        status?.remove();
        addDownload(box);
    } catch {
        if (status) status.textContent = 'No se pudo mostrar el QR aquí. Ábrelo con el enlace de abajo.';
    }
}

/** Botón para guardar el QR como imagen (para pagar desde el mismo celular). */
function addDownload(box: HTMLElement): void {
    const shown = box.querySelector<HTMLCanvasElement | HTMLImageElement>('.qr-pay__img');
    const link = box.querySelector<HTMLAnchorElement>('[data-qr-download]');
    if (!shown || !link) return;
    link.hidden = false;
    link.addEventListener('click', (e) => {
        if (shown instanceof HTMLCanvasElement) {
            e.preventDefault();
            const a = document.createElement('a');
            a.href = shown.toDataURL('image/png');
            a.download = 'qr-pago-vendora.png';
            a.click();
        }
    });
}

document.querySelectorAll<HTMLElement>('[data-qr-src]').forEach((box) => void showQr(box));

document.querySelectorAll<HTMLButtonElement>('[data-copy]').forEach((btn) => {
    btn.addEventListener('click', async () => {
        await navigator.clipboard.writeText(btn.dataset.copy ?? '');
        const label = btn.textContent;
        btn.textContent = 'Copiada';
        setTimeout(() => (btn.textContent = label), 1500);
    });
});

// Vista previa del comprobante elegido (imagen) o su nombre (PDF).
document.querySelectorAll<HTMLInputElement>('input[data-proof]').forEach((input) => {
    const preview = document.querySelector<HTMLElement>(input.dataset.proof!);
    input.addEventListener('change', () => {
        if (!preview) return;
        preview.replaceChildren();
        const file = input.files?.[0];
        if (!file) return;
        if (file.type.startsWith('image/')) {
            const img = new Image();
            img.src = URL.createObjectURL(file);
            img.alt = 'Comprobante elegido';
            preview.append(img);
        } else {
            preview.textContent = file.name;
        }
    });
});
