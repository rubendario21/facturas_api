<script setup lang="ts">
import { computed } from 'vue';
import type { SubscriptionStatus } from '../types';

const props = defineProps<{ status: SubscriptionStatus; label?: string }>();
const styles: Record<SubscriptionStatus, string> = {
    activa: 'bg-paid/10 text-paid',
    exenta: 'bg-ink-soft text-ink',
    por_vencer: 'bg-accent-2/20 text-pending',
    en_gracia: 'bg-accent/10 text-accent',
    vencida: 'bg-overdue/10 text-overdue',
    nueva: 'bg-slate-200 text-slate-700',
};
const labels: Record<SubscriptionStatus, string> = {
    activa: 'Activa', exenta: 'Exenta', por_vencer: 'Por vencer',
    en_gracia: 'Vencida (en gracia)', vencida: 'Vencida', nueva: 'Nueva (sin activar)',
};
const text = computed(() => props.label ?? labels[props.status]);
</script>

<template>
    <span class="badge" :class="styles[status]">{{ text }}</span>
</template>
