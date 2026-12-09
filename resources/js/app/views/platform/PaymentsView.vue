<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api } from '../../api';
import { fmtDate, fmtDateTime, fmtMoney } from '../../format';
import type { IncomeReport, Overview, PaymentHistory, SubscriptionPayment } from '../../types';
import ReadBadge from '../../components/ReadBadge.vue';
import FileViewer from '../../components/FileViewer.vue';

// Historial de pagos de todos los negocios o de uno (?negocio=id).
const route = useRoute();
const router = useRouter();
const businesses = ref<{ id: number; name: string }[]>([]);
const history = ref<PaymentHistory | null>(null);
const error = ref('');
const loading = ref(false);
const viewer = ref<{ path: string; mime: string; title: string } | null>(null);

type Status = '' | SubscriptionPayment['status'];
const day = (v: unknown) => (/^\d{4}-\d{2}-\d{2}$/.test(String(v ?? '')) ? String(v) : '');
const filters = reactive({ status: '' as Status, from: day(route.query.desde), to: day(route.query.hasta) });
const income = ref<IncomeReport | null>(null);
const page = ref(1);
const business = computed({
    get: () => (/^\d+$/.test(String(route.query.negocio ?? '')) ? String(route.query.negocio) : ''),
    set: (id: string) => void router.replace({ query: id ? { negocio: id } : {} }),
});
const pages = computed(() => Math.max(1, Math.ceil((history.value?.total ?? 0) / (history.value?.per_page ?? 50))));

const statuses: { value: Status; label: string }[] = [
    { value: '', label: 'Todos' },
    { value: 'approved', label: 'Aprobados' },
    { value: 'pending', label: 'En revisión' },
    { value: 'rejected', label: 'Rechazados' },
];
const statusBadge: Record<SubscriptionPayment['status'], { label: string; style: string }> = {
    approved: { label: 'Aprobado', style: 'bg-paid/10 text-paid' },
    pending: { label: 'En revisión', style: 'bg-accent-2/20 text-pending' },
    rejected: { label: 'Rechazado', style: 'bg-overdue/10 text-overdue' },
};

let request = 0;
async function load() {
    const mine = ++request;
    const query = new URLSearchParams({ page: String(page.value) });
    if (business.value) query.set('business_id', business.value);
    for (const [key, value] of Object.entries(filters)) if (value) query.set(key, value);
    loading.value = true;
    try {
        const res = await api<PaymentHistory>('GET', `/platform/payments?${query}`);
        // Si se cambió el filtro mientras cargaba, vale la última consulta.
        if (mine !== request) return;
        history.value = res;
        error.value = '';
    } catch (e) {
        if (mine !== request) return;
        history.value = null;
        error.value = (e as Error).message;
    } finally {
        if (mine === request) loading.value = false;
    }
}

watch([business, filters], () => {
    page.value = 1;
    load();
});
function go(to: number) {
    page.value = to;
    load();
}
onMounted(async () => {
    load();
    api<IncomeReport>('GET', '/platform/income').then((r) => (income.value = r)).catch(() => { /* el historial sirve sin la estimación */ });
    try {
        businesses.value = (await api<Overview>('GET', '/platform/subscriptions')).businesses;
    } catch (e) {
        error.value = (e as Error).message;
    }
});
</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-ink">Historial de pagos</h1>
            <p class="text-sm text-muted">Los pagos de suscripción que ha enviado cada negocio, con su comprobante.</p>
        </div>

        <section class="card grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_11rem_11rem]">
            <label class="sm:col-span-2 lg:col-span-1"><span class="label">Negocio</span>
                <select v-model="business" v-search class="field">
                    <option value="">Todos los negocios</option>
                    <option v-for="b in businesses" :key="b.id" :value="String(b.id)">{{ b.name }} (n.º {{ b.id }})</option>
                </select></label>
            <label><span class="label">Enviados desde</span><input v-model="filters.from" type="date" class="field" /></label>
            <label><span class="label">Hasta</span><input v-model="filters.to" type="date" class="field" /></label>
            <div class="segmented justify-self-start sm:col-span-full" role="radiogroup" aria-label="Filtrar por estado">
                <button v-for="s in statuses" :key="s.value" type="button" role="radio" :aria-checked="filters.status === s.value"
                    class="segment" :class="{ 'segment-active': filters.status === s.value }" @click="filters.status = s.value">{{ s.label }}</button>
            </div>
        </section>

        <p v-if="error" class="card text-overdue">{{ error }}</p>

        <section v-if="history" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="card"><p class="label">Total aprobado</p>
                <p class="text-2xl font-bold text-paid">{{ fmtMoney(history.summary.approved_amount) }}</p></div>
            <RouterLink v-if="income" to="/plataforma/ingresos" class="card transition hover:border-ink/40"><p class="label">Deberías recibir este mes</p>
                <p class="text-2xl font-bold text-ink">{{ fmtMoney(income.current.expected) }}</p>
                <p class="text-xs text-muted">Todos los negocios · <span class="underline">ver informe</span></p></RouterLink>
            <div class="card"><p class="label">Pagos aprobados</p>
                <p class="text-2xl font-bold text-ink">{{ history.summary.approved }}</p></div>
            <div class="card"><p class="label">En revisión · Rechazados</p>
                <p class="text-2xl font-bold text-ink">{{ history.summary.pending }} · {{ history.summary.rejected }}</p></div>
        </section>

        <section v-if="history" class="card" :class="{ 'opacity-60': loading }">
            <div class="hist-row hidden border-b border-line pb-2 text-xs font-semibold uppercase tracking-wide text-muted xl:grid">
                <span>Negocio</span><span>Enviado</span><span>Plan</span><span>Valor</span><span>Estado</span><span>Periodo pagado</span><span></span>
            </div>
            <ul class="divide-y divide-line">
                <!-- Tarjetas en el móvil, filas en pantallas anchas. -->
                <li v-for="p in history.payments" :key="p.id" class="hist-row grid grid-cols-2 gap-x-3 gap-y-2 py-3 text-sm xl:items-center">
                    <div class="col-span-2 min-w-0 xl:col-span-1">
                        <p class="break-words font-semibold text-ink">{{ p.business_name }}</p>
                        <p class="text-xs text-muted">{{ p.submitted_by ? `Enviado por ${p.submitted_by}` : '' }}</p>
                    </div>
                    <span>{{ fmtDateTime(p.submitted_at) }}</span>
                    <span class="text-right xl:text-left">{{ p.plan_label }}</span>
                    <div>
                        <p class="font-semibold">{{ fmtMoney(p.amount_due) }}</p>
                        <p v-if="p.discount_amount > 0" class="text-xs text-muted">−{{ fmtMoney(p.discount_amount) }} {{ p.offer_name }}</p>
                    </div>
                    <div class="space-y-1 text-right xl:text-left">
                        <span class="badge" :class="statusBadge[p.status].style">{{ statusBadge[p.status].label }}</span>
                        <ReadBadge v-if="p.status === 'pending'" :status="p.read_status" :amount="p.read_amount" />
                        <p v-if="p.processed_at" class="text-xs text-muted">{{ fmtDateTime(p.processed_at) }}</p>
                        <p v-if="p.process_note" class="break-words text-xs text-muted">{{ p.process_note }}</p>
                    </div>
                    <span class="col-span-2 text-muted xl:col-span-1">{{ p.period_start ? `${fmtDate(p.period_start)} – ${fmtDate(p.period_end)}` : '—' }}</span>
                    <button class="btn-ghost btn-sm col-span-2 xl:col-span-1"
                        @click="viewer = { path: `/platform/payments/${p.id}/proof`, mime: p.proof_mime, title: `Comprobante · ${p.business_name}` }">Comprobante</button>
                </li>
                <li v-if="!history.payments.length" class="py-6 text-center text-sm text-muted">No hay pagos con estos filtros.</li>
            </ul>
            <div v-if="pages > 1" class="flex items-center justify-between gap-3 border-t border-line pt-4 text-sm text-muted">
                <button class="btn-ghost btn-sm" :disabled="page <= 1 || loading" @click="go(page - 1)">Anterior</button>
                <span>Página {{ page }} de {{ pages }}</span>
                <button class="btn-ghost btn-sm" :disabled="page >= pages || loading" @click="go(page + 1)">Siguiente</button>
            </div>
        </section>

        <FileViewer :path="viewer?.path ?? null" :mime="viewer?.mime ?? null" :title="viewer?.title ?? ''" @close="viewer = null" />
    </div>
</template>

<style scoped>
/* Columnas del historial en pantallas anchas. */
@media (min-width: 1280px) {
    .hist-row { grid-template-columns: minmax(0, 1.3fr) 8rem 4.5rem 8rem minmax(0, 1.1fr) 8rem 7.5rem; column-gap: 1rem; }
}
</style>
