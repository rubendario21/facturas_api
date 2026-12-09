<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { blobUrl } from '../api';

// Muestra un archivo protegido (comprobante o QR): imagen o PDF.
const props = defineProps<{ path: string | null; mime: string | null; title: string }>();
const emit = defineEmits<{ close: [] }>();
const url = ref<string | null>(null);
const error = ref('');

async function load() {
    if (url.value) URL.revokeObjectURL(url.value);
    url.value = null;
    error.value = '';
    if (!props.path) return;
    try {
        url.value = await blobUrl(props.path);
    } catch (e) {
        error.value = (e as Error).message;
    }
}
watch(() => props.path, load, { immediate: true });
onBeforeUnmount(() => url.value && URL.revokeObjectURL(url.value));
</script>

<template>
    <div v-if="path" class="fixed inset-0 z-[60] grid place-items-center bg-black/50 p-2 sm:p-4" @click.self="emit('close')">
        <div class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl bg-surface shadow-xl">
            <div class="flex items-center justify-between gap-2 border-b border-line px-4 py-3">
                <h3 class="min-w-0 truncate font-semibold text-ink">{{ title }}</h3>
                <div class="flex shrink-0 gap-2">
                    <a v-if="url" :href="url" target="_blank" class="btn-ghost btn-sm">Abrir aparte</a>
                    <button class="btn-ghost btn-sm" @click="emit('close')">Cerrar</button>
                </div>
            </div>
            <div class="min-h-[50vh] flex-1 overflow-auto bg-paper p-3">
                <p v-if="error" class="text-overdue">{{ error }}</p>
                <p v-else-if="!url" class="text-muted">Cargando…</p>
                <iframe v-else-if="mime === 'application/pdf'" :src="url" class="h-[75vh] w-full rounded bg-white" />
                <img v-else :src="url" alt="Archivo" class="mx-auto max-h-[75vh] rounded" />
            </div>
        </div>
    </div>
</template>
