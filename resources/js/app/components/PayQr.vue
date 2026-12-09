<script setup lang="ts">
// QR de pago en grande para escanearlo con la app del banco. Si se
// configuró como PDF, se dibuja su primera página recortada al contenido.
import { onMounted, ref } from 'vue';
import { apiBlob } from '../api';
import { renderPdfQr } from '../../shared/pdfQr';

const props = defineProps<{ path: string }>();
const canvas = ref<HTMLCanvasElement | null>(null);
const imageUrl = ref('');
const state = ref<'loading' | 'ready' | 'error'>('loading');

onMounted(async () => {
    try {
        const blob = await apiBlob(props.path);
        if (blob.type.includes('pdf')) {
            await renderPdfQr(await blob.arrayBuffer(), canvas.value!);
        } else {
            imageUrl.value = URL.createObjectURL(blob);
        }
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
});

function download() {
    const a = document.createElement('a');
    a.href = imageUrl.value || canvas.value!.toDataURL('image/png');
    a.download = 'qr-pago-vendora.png';
    a.click();
}
</script>

<template>
    <!-- El QR siempre sobre blanco, también en el tema oscuro, para que se pueda escanear. -->
    <div class="grid justify-items-center gap-2 rounded-2xl border border-line bg-surface p-4">
        <p v-if="state === 'loading'" class="py-10 text-sm text-muted">Cargando el QR…</p>
        <p v-else-if="state === 'error'" class="py-6 text-sm text-overdue">No se pudo mostrar el QR. Paga con la llave.</p>
        <canvas v-show="state === 'ready' && !imageUrl" ref="canvas" class="rounded-lg bg-white h-auto w-full max-w-[420px]" role="img" aria-label="QR para pagar" />
        <img v-if="imageUrl" :src="imageUrl" alt="QR para pagar" class="rounded-lg bg-white h-auto w-full max-w-[420px]" />
        <template v-if="state === 'ready'">
            <button type="button" class="btn-ghost btn-sm" @click="download">Descargar QR</button>
            <p class="text-center text-xs text-muted">¿Pagas desde este mismo celular? Descarga el QR y cárgalo desde la galería en la app de tu banco.</p>
        </template>
    </div>
</template>
