<script setup lang="ts">
import type { ReadStatus } from '../types';
import { fmtMoney } from '../format';

defineProps<{ status: ReadStatus; amount: number | null }>();
</script>

<template>
    <span v-if="status === 'match'" class="badge bg-paid/10 text-paid">✓ Valor verificado {{ fmtMoney(amount) }}</span>
    <span v-else-if="status === 'mismatch'" class="badge bg-overdue/10 text-overdue">Valor distinto: {{ fmtMoney(amount) }}</span>
    <span v-else-if="status === 'unreadable'" class="badge bg-accent-2/20 text-pending">No se leyó el valor</span>
    <span v-else class="badge bg-accent-2/20 text-pending">Revisar a mano</span>
</template>
