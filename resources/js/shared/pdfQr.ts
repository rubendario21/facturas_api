// Muestra el QR de pago cuando se configuró como PDF: dibuja la primera
// página con pdf.js y recorta los márgenes blancos para que el código quede
// grande y se pueda escanear con la app del banco desde la pantalla.
import { GlobalWorkerOptions, getDocument } from 'pdfjs-dist';
import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';

GlobalWorkerOptions.workerSrc = workerUrl;

/** Dibuja la primera página del PDF en `target`, recortada a su contenido. */
export async function renderPdfQr(data: ArrayBuffer, target: HTMLCanvasElement): Promise<void> {
    const pdf = await getDocument({ data }).promise;
    const page = await pdf.getPage(1);
    // Alta resolución para que el QR se vea nítido al recortarlo.
    const base = page.getViewport({ scale: 1 });
    const viewport = page.getViewport({ scale: Math.min(4, 2000 / Math.max(base.width, base.height)) });
    const full = document.createElement('canvas');
    full.width = Math.ceil(viewport.width);
    full.height = Math.ceil(viewport.height);
    const ctx = full.getContext('2d', { willReadFrequently: true })!;
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, full.width, full.height);
    await page.render({ canvas: full, canvasContext: ctx, viewport }).promise;

    const box = contentBox(ctx, full.width, full.height);
    const margin = Math.round(Math.max(box.w, box.h) * 0.04);
    const x = Math.max(0, box.x - margin);
    const y = Math.max(0, box.y - margin);
    const w = Math.min(full.width - x, box.w + margin * 2);
    const h = Math.min(full.height - y, box.h + margin * 2);
    target.width = w;
    target.height = h;
    const out = target.getContext('2d')!;
    out.fillStyle = '#fff';
    out.fillRect(0, 0, w, h);
    out.drawImage(full, x, y, w, h, 0, 0, w, h);
    await pdf.cleanup();
}

/** Rectángulo con todo lo que no es blanco (o casi). */
function contentBox(ctx: CanvasRenderingContext2D, width: number, height: number) {
    const { data } = ctx.getImageData(0, 0, width, height);
    let minX = width, minY = height, maxX = -1, maxY = -1;
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const i = (y * width + x) * 4;
            if (data[i] < 235 || data[i + 1] < 235 || data[i + 2] < 235) {
                if (x < minX) minX = x;
                if (x > maxX) maxX = x;
                if (y < minY) minY = y;
                if (y > maxY) maxY = y;
            }
        }
    }
    return maxX < 0 ? { x: 0, y: 0, w: width, h: height } : { x: minX, y: minY, w: maxX - minX + 1, h: maxY - minY + 1 };
}
