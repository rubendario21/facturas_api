<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { api } from '../../api';
import { daysText, fmtDate, fmtDateTime, fmtMoney } from '../../format';
import type { BusinessSubscription, Overview, SubscriptionPayment, SubscriptionStatus } from '../../types';
import StatusBadge from '../../components/StatusBadge.vue';
import ReadBadge from '../../components/ReadBadge.vue';
import FileViewer from '../../components/FileViewer.vue';

const overview = ref<Overview | null>(null);
const pending = ref<SubscriptionPayment[]>([]);
const error = ref('');
const notice = ref('');
type Filter = 'todas' | 'activas' | 'por_vencer' | 'inactivas' | 'exentas';
const filter = ref<Filter>('todas');
const filters: { value: Filter; label: string }[] = [
    { value: 'todas', label: 'Todas' },
    { value: 'activas', label: 'Activas' },
    { value: 'por_vencer', label: 'Por vencer' },
    { value: 'inactivas', label: 'Inactivas' },
    { value: 'exentas', label: 'Exentas' },
];
const search = ref('');
const viewer = ref<{ path: string; mime: string; title: string } | null>(null);
// Por pago: nota, confirmación manual y si se está procesando.
const review = reactive<Record<number, { note: string; override: boolean; busy: boolean; error: string }>>({});
const editing = ref<number | null>(null);
const newEnd = ref('');
const newPlan = ref<'monthly' | 'annual'>('monthly');

function editPlan(b: BusinessSubscription) {
    editing.value = b.id;
    newEnd.value = b.ends_on ?? '';
    newPlan.value = b.plan === 'annual' ? 'annual' : 'monthly';
}
// Descuento especial (negociación directa) del negocio que se está editando.
const discountFor = ref<number | null>(null);
const discount = reactive({ type: 'percent' as 'percent' | 'fixed', value: '', until: '', note: '', error: '' });

function editDiscount(b: BusinessSubscription) {
    discountFor.value = discountFor.value === b.id ? null : b.id;
    const d = b.special_discount;
    Object.assign(discount, { type: d?.type ?? 'percent', value: d ? String(d.value) : '', until: d?.until ?? '', note: d?.note ?? '', error: '' });
}

async function saveDiscount(b: BusinessSubscription, remove = false) {
    discount.error = '';
    try {
        await api('PATCH', `/platform/subscriptions/${b.id}`, {
            special_discount: remove ? null : { type: discount.type, value: Number(discount.value), until: discount.until || null, note: discount.note },
        });
        discountFor.value = null;
        notice.value = remove ? `Se quitó el descuento especial de ${b.name}.` : `Descuento especial guardado para ${b.name}. Se aplica desde su próximo pago.`;
        await load();
    } catch (e) {
        discount.error = (e as Error).message;
    }
}

async function load() {
    try {
        const [o, p] = await Promise.all([
            api<Overview>('GET', '/platform/subscriptions'),
            api<{ payments: SubscriptionPayment[] }>('GET', '/platform/payments?status=pending'),
        ]);
        overview.value = o;
        pending.value = p.payments;
        for (const pay of p.payments) review[pay.id] ??= { note: '', override: false, busy: false, error: '' };
    } catch (e) {
        error.value = (e as Error).message;
    }
}
onMounted(load);

const groups: Record<string, SubscriptionStatus[]> = {
    activas: ['activa', 'por_vencer'],
    por_vencer: ['por_vencer', 'en_gracia'],
    inactivas: ['vencida', 'nueva', 'en_gracia'],
    exentas: ['exenta'],
};
const rows = computed<BusinessSubscription[]>(() => {
    const q = search.value.trim().toLowerCase();
    return (overview.value?.businesses ?? [])
        .filter((b) => filter.value === 'todas' || groups[filter.value].includes(b.status))
        .filter((b) => !q || b.name.toLowerCase().includes(q))
        .sort((a, b) => (a.days_left ?? 99999) - (b.days_left ?? 99999));
});

async function process(p: SubscriptionPayment) {
    const r = review[p.id];
    r.busy = true;
    r.error = '';
    try {
        const res = await api<{ subscription: { ends_on: string } }>('POST', `/platform/payments/${p.id}/process`,
            { override: r.override, note: r.note });
        notice.value = `${p.business_name}: pago procesado. ${p.is_new_client ? 'Cuenta activada' : 'Suscripción renovada'} hasta el ${fmtDate(res.subscription.ends_on)}.`;
        await load();
    } catch (e) {
        r.error = (e as Error).message;
    } finally {
        r.busy = false;
    }
}

async function reject(p: SubscriptionPayment) {
    const r = review[p.id];
    if (!r.note.trim()) {
        r.error = 'Escribe en la nota el motivo del rechazo; el cliente lo verá.';
        return;
    }
    r.busy = true;
    try {
        await api('POST', `/platform/payments/${p.id}/reject`, { note: r.note });
        notice.value = `${p.business_name}: pago rechazado.`;
        await load();
    } catch (e) {
        r.error = (e as Error).message;
    } finally {
        r.busy = false;
    }
}

async function adjust(b: BusinessSubscription, changes: Record<string, unknown>) {
    try {
        await api('PATCH', `/platform/subscriptions/${b.id}`, changes);
        editing.value = null;
        await load();
    } catch (e) {
        error.value = (e as Error).message;
    }
}
</script>

<template>
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-ink">Suscripciones</h1>
        <p v-if="error" class="card text-overdue">{{ error }}</p>
        <p v-if="notice" class="rounded-xl bg-paid/10 p-3 text-sm text-paid">{{ notice }}</p>

        <section v-if="overview" class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <button class="card text-left" @click="filter = 'activas'">
                <p class="label">Activas</p><p class="text-3xl font-bold text-paid">{{ overview.summary.active }}</p>
            </button>
            <button class="card text-left" @click="filter = 'por_vencer'">
                <p class="label">Por vencer</p><p class="text-3xl font-bold text-pending">{{ overview.summary.expiring }}</p>
            </button>
            <button class="card text-left" @click="filter = 'inactivas'">
                <p class="label">Inactivas</p><p class="text-3xl font-bold text-overdue">{{ overview.summary.inactive }}</p>
                <p class="text-xs text-muted">{{ overview.summary.by_status.vencida }} vencidas · {{ overview.summary.by_status.nueva }} nuevas · {{ overview.summary.by_status.en_gracia }} en gracia</p>
            </button>
            <a href="#pagos" class="card">
                <p class="label">Pagos por revisar</p><p class="text-3xl font-bold text-accent">{{ overview.summary.pending_payments }}</p>
            </a>
        </section>

        <section id="pagos" class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold text-ink">Pagos por revisar</h2>
                <RouterLink to="/plataforma/pagos" class="text-sm font-semibold text-ink underline">Ver historial de pagos</RouterLink>
            </div>
            <p v-if="!pending.length" class="card text-sm text-muted">No hay pagos pendientes.</p>
            <article v-for="p in pending" :key="p.id" class="card grid gap-4 md:grid-cols-[1fr_auto]">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="font-semibold text-ink">{{ p.business_name }}</h3>
                        <span v-if="p.is_new_client" class="badge bg-ink-soft text-ink">Cliente nuevo</span>
                        <span class="text-sm text-muted">· {{ p.plan_label }} · enviado por {{ p.submitted_by }} el {{ fmtDateTime(p.submitted_at) }}</span>
                    </div>
                    <p class="text-sm">
                        Valor a pagar: <strong>{{ fmtMoney(p.amount_due) }}</strong>
                        <span v-if="p.discount_amount > 0" class="text-muted"> ({{ fmtMoney(p.base_amount) }} − {{ fmtMoney(p.discount_amount) }} {{ p.offer_name }})</span>
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        <ReadBadge :status="p.read_status" :amount="p.read_amount" />
                        <span v-if="p.read_detail" class="text-xs text-muted">{{ p.read_detail }}</span>
                    </div>
                    <input v-model="review[p.id].note" class="field" placeholder="Nota (obligatoria para rechazar o confirmar a mano)" />
                    <label v-if="p.read_status !== 'match'" class="flex items-center gap-2 text-sm">
                        <input v-model="review[p.id].override" type="checkbox" />
                        Revisé el comprobante y el valor es correcto (confirmar a mano)
                    </label>
                    <p v-if="review[p.id].error" class="text-sm text-overdue">{{ review[p.id].error }}</p>
                </div>
                <div class="flex flex-row flex-wrap items-start gap-2 md:flex-col">
                    <button class="btn-ghost w-full" @click="viewer = { path: `/platform/payments/${p.id}/proof`, mime: p.proof_mime, title: `Comprobante · ${p.business_name}` }">Ver comprobante</button>
                    <button class="btn-accent w-full" :disabled="review[p.id].busy || (p.read_status !== 'match' && !review[p.id].override)" @click="process(p)">
                        Procesar pago
                    </button>
                    <button class="btn-danger w-full" :disabled="review[p.id].busy" @click="reject(p)">Rechazar</button>
                </div>
            </article>
        </section>

        <section class="card !p-0">
            <div class="flex flex-col gap-3 border-b border-line p-4 sm:p-5 lg:flex-row lg:items-center">
                <h2 class="text-lg font-semibold text-ink lg:mr-auto">Negocios</h2>
                <input v-model="search" type="search" class="field lg:!w-56" placeholder="Buscar negocio" />
                <div class="-mx-4 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:px-0">
                    <div class="segmented !flex-nowrap" role="radiogroup" aria-label="Filtrar por estado">
                        <button v-for="f in filters" :key="f.value" type="button" role="radio" :aria-checked="filter === f.value"
                            class="segment shrink-0" :class="{ 'segment-active': filter === f.value }" @click="filter = f.value">{{ f.label }}</button>
                    </div>
                </div>
            </div>

            <!-- Encabezado de columnas: solo en pantallas anchas. -->
            <div class="sub-row hidden border-b border-line px-5 py-2 text-xs font-semibold uppercase tracking-wide text-muted xl:grid">
                <span>Negocio</span><span>Estado</span><span>Plan</span><span>Vence</span><span>Último pago</span><span class="text-right">Acciones</span>
            </div>

            <ul>
                <li v-for="b in rows" :key="b.id" class="border-b border-line last:border-0">
                    <!-- En el móvil cada negocio es una tarjeta; en pantallas anchas, una fila. -->
                    <div class="sub-row grid gap-3 p-4 sm:px-5 xl:items-center">
                        <div class="flex items-start justify-between gap-3 xl:block">
                            <div class="min-w-0">
                                <p class="font-semibold text-ink">{{ b.name }}</p>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <span v-if="!b.business_active" class="badge bg-line text-muted">Desactivado</span>
                                    <span v-if="b.pending_payments" class="badge bg-accent/10 text-accent">Pago por revisar</span>
                                    <span v-if="b.special_discount" class="badge bg-paid/10 text-paid" :title="b.special_discount.note">
                                        −{{ b.special_discount.label }} especial{{ b.special_discount.until ? ' · hasta ' + fmtDate(b.special_discount.until) : '' }}
                                    </span>
                                </div>
                            </div>
                            <span class="shrink-0 xl:hidden"><StatusBadge :status="b.status" /></span>
                        </div>
                        <span class="hidden xl:block"><StatusBadge :status="b.status" /></span>
                        <dl class="grid grid-cols-3 gap-2 text-sm xl:contents">
                            <div><dt class="text-xs text-muted xl:hidden">Plan</dt>
                                <dd>{{ b.plan === 'annual' ? 'Anual' : b.plan === 'monthly' ? 'Mensual' : '—' }}</dd></div>
                            <div><dt class="text-xs text-muted xl:hidden">Vence</dt>
                                <dd>{{ fmtDate(b.ends_on) }}<span v-if="!b.exempt && b.ends_on" class="block text-xs text-muted">{{ daysText(b.days_left) }}</span></dd></div>
                            <div><dt class="text-xs text-muted xl:hidden">Último pago</dt>
                                <dd>{{ fmtDateTime(b.last_paid_at) }}</dd></div>
                        </dl>
                        <div class="flex flex-wrap gap-2 xl:justify-end">
                            <RouterLink :to="{ path: '/plataforma/pagos', query: { negocio: b.id } }" class="btn-ghost btn-sm flex-1 xl:flex-none">Pagos</RouterLink>
                            <button v-if="!b.exempt" class="btn-ghost btn-sm flex-1 xl:flex-none" @click="editDiscount(b)">Descuento</button>
                            <button class="btn-ghost btn-sm flex-1 xl:flex-none" @click="editing === b.id ? (editing = null) : editPlan(b)">Plan y vencimiento</button>
                            <button class="btn-ghost btn-sm flex-1 xl:flex-none" @click="adjust(b, { exempt: !b.exempt })">{{ b.exempt ? 'Quitar exención' : 'Exentar' }}</button>
                        </div>
                    </div>

                    <form v-if="editing === b.id" class="grid gap-3 bg-paper/60 p-4 sm:grid-cols-[10rem_12rem_auto] sm:items-end sm:px-5"
                        @submit.prevent="adjust(b, { plan: newPlan, ends_on: newEnd })">
                        <label><span class="label">Plan</span>
                            <select v-model="newPlan" v-search class="field">
                                <option value="monthly">Mensual</option>
                                <option value="annual">Anual</option>
                            </select></label>
                        <label><span class="label">Vence</span>
                            <input v-model="newEnd" type="date" class="field" /></label>
                        <div class="flex gap-2">
                            <button class="btn-primary flex-1 sm:flex-none">Guardar</button>
                            <button type="button" class="btn-ghost flex-1 sm:flex-none" @click="editing = null">Cancelar</button>
                        </div>
                    </form>

                    <div v-if="discountFor === b.id" class="bg-paper/60 p-4 sm:px-5">
                        <form class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-[auto_8rem_10rem_1fr_auto]" @submit.prevent="saveDiscount(b)">
                            <div>
                                <p class="label">Descuento especial</p>
                                <div class="segmented">
                                    <button type="button" class="segment" :class="{ 'segment-active': discount.type === 'percent' }" @click="discount.type = 'percent'">%</button>
                                    <button type="button" class="segment" :class="{ 'segment-active': discount.type === 'fixed' }" @click="discount.type = 'fixed'">$ fijo</button>
                                </div>
                            </div>
                            <label><span class="label">{{ discount.type === 'percent' ? 'Porcentaje' : 'Valor ($)' }}</span>
                                <input v-model="discount.value" type="number" inputmode="decimal" min="0" :max="discount.type === 'percent' ? 100 : undefined" step="any" required class="field" /></label>
                            <label><span class="label">Hasta (opcional)</span>
                                <input v-model="discount.until" type="date" class="field" /></label>
                            <label><span class="label">Nota (motivo de la negociación)</span>
                                <input v-model="discount.note" maxlength="255" class="field" placeholder="Ej.: cliente referido, pago anticipado" /></label>
                            <div class="flex flex-wrap gap-2 sm:col-span-2 xl:col-span-1">
                                <button class="btn-primary flex-1 xl:flex-none">Guardar</button>
                                <button v-if="b.special_discount" type="button" class="btn-danger flex-1 xl:flex-none" @click="saveDiscount(b, true)">Quitar</button>
                                <button type="button" class="btn-ghost flex-1 xl:flex-none" @click="discountFor = null">Cancelar</button>
                            </div>
                        </form>
                        <p class="mt-2 text-xs text-muted">Se suma al descuento de la oferta vigente (se aplica sobre lo que queda) en los próximos pagos de este negocio. Sin fecha, no vence.</p>
                        <p v-if="discount.error" class="mt-2 text-sm text-overdue">{{ discount.error }}</p>
                    </div>
                </li>
                <li v-if="!rows.length" class="p-6 text-center text-sm text-muted">No hay negocios en este filtro.</li>
            </ul>
        </section>

        <FileViewer :path="viewer?.path ?? null" :mime="viewer?.mime ?? null" :title="viewer?.title ?? ''" @close="viewer = null" />
    </div>
</template>

<style scoped>
/* Columnas de la fila de negocios en pantallas anchas. */
@media (min-width: 1280px) {
    .sub-row { grid-template-columns: minmax(0, 1.6fr) 8rem 6rem 9rem 10rem minmax(0, 1.8fr); column-gap: 1rem; }
}
</style>
