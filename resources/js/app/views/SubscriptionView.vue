<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api';
import { loadMe, session } from '../session';
import { daysText, fmtDate, fmtDateTime, fmtMoney } from '../format';
import type { MySubscription, Plan, SubscriptionPayment } from '../types';
import StatusBadge from '../components/StatusBadge.vue';
import ReadBadge from '../components/ReadBadge.vue';
import FileViewer from '../components/FileViewer.vue';
import PayQr from '../components/PayQr.vue';

const router = useRouter();
const data = ref<MySubscription | null>(null);
const error = ref('');
const plan = ref<Plan>('monthly');
const file = ref<File | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const sending = ref(false);
const sendError = ref('');
const sent = ref<SubscriptionPayment | null>(null);
const sentMessage = ref('');
// Paga cualquier usuario del negocio (can_pay); is_admin, servidores de antes.
const canPay = computed(() => data.value?.can_pay ?? data.value?.is_admin ?? false);
const viewer = ref<{ path: string; mime: string | null; title: string } | null>(null);
const copied = ref(false);

const sub = computed(() => data.value?.subscription);
/** Le falta configurar el negocio y ya puede (activa, o con el pago en revisión). */
const mustConfigure = computed(() => !!sub.value?.onboarding_pending && !!sub.value.can_configure
    && !!session.me?.user.permissions.includes('emisor'));
const pending = computed(() => data.value?.payments?.find((p) => p.status === 'pending') ?? null);
const quote = computed(() => data.value?.quotes?.[plan.value]);

async function load() {
    try {
        data.value = await api<MySubscription>('GET', '/subscription');
        error.value = '';
    } catch (e) {
        error.value = (e as Error).message;
    }
}
onMounted(load);

function pick(e: Event) {
    file.value = (e.target as HTMLInputElement).files?.[0] ?? null;
    sendError.value = '';
}

async function pay() {
    if (!file.value) {
        sendError.value = 'Adjunta el comprobante del pago (es obligatorio).';
        return;
    }
    sending.value = true;
    sendError.value = '';
    const form = new FormData();
    form.append('plan', plan.value);
    form.append('proof', file.value);
    try {
        const res = await api<{ payment: SubscriptionPayment; message?: string }>('POST', '/subscription/payments', form);
        sent.value = res.payment;
        sentMessage.value = res.message ?? 'Recibimos tu pago. Lo revisaremos y activaremos tu suscripción.';
        file.value = null;
        if (fileInput.value) fileInput.value.value = '';
        await load();
        if (mustConfigure.value) {
            await loadMe();
            router.push('/configurar');
        }
    } catch (e) {
        sendError.value = (e as Error).message;
    } finally {
        sending.value = false;
    }
}

async function copyKey() {
    await navigator.clipboard.writeText(data.value?.payment?.key ?? '');
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
}

const statusText: Record<SubscriptionPayment['status'], string> = {
    pending: 'En revisión', approved: 'Aprobado', rejected: 'Rechazado',
};
// Al volver a esta pantalla tras activar, el menú muestra "Configurar negocio".
onMounted(() => loadMe());
</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-ink">Mi suscripción</h1>
            <p class="text-sm text-muted">{{ data?.business?.name }}</p>
        </div>

        <p v-if="error" class="card text-overdue">{{ error }}</p>

        <template v-if="sub">
            <section class="card flex flex-wrap items-center gap-x-6 gap-y-4">
                <div>
                    <p class="label">Estado</p>
                    <StatusBadge :status="sub.status" />
                </div>
                <div v-if="sub.ends_on">
                    <p class="label">Vigente hasta</p>
                    <p class="font-semibold">{{ fmtDate(sub.ends_on) }} <span class="text-sm font-normal text-muted">· {{ daysText(sub.days_left) }}</span></p>
                </div>
                <div v-if="sub.plan">
                    <p class="label">Plan</p>
                    <p class="font-semibold">{{ sub.plan === 'annual' ? 'Anual' : 'Mensual' }}</p>
                </div>
            </section>

            <div v-if="sub.exempt" class="rounded-xl border border-line bg-paper p-4 text-sm text-muted">
                Este negocio está <strong class="text-ink">exento</strong>: no paga suscripción y nunca se bloquea.
            </div>
            <div v-else-if="pending && sub.blocked" class="rounded-xl border border-accent-2/40 bg-accent-2/10 p-4 text-sm">
                <strong>Estamos revisando tu pago.</strong> En cuanto se apruebe se activan todos los módulos.
            </div>
            <div v-else-if="sub.status === 'nueva'" class="rounded-xl border border-accent/30 bg-accent/5 p-4 text-sm">
                <strong class="text-accent">Activa tu cuenta.</strong> Paga la suscripción por llave y adjunta el comprobante.
                Después configuras los datos de tu negocio mientras revisamos el pago.
            </div>
            <div v-else-if="sub.status === 'vencida'" class="rounded-xl border border-overdue/30 bg-overdue/5 p-4 text-sm text-overdue">
                <strong>Tu suscripción venció.</strong> La app está bloqueada hasta que renueves.
            </div>
            <div v-else-if="sub.status === 'en_gracia' || sub.status === 'por_vencer'" class="rounded-xl border border-accent-2/40 bg-accent-2/10 p-4 text-sm text-pending">
                Tu suscripción {{ daysText(sub.days_left) }}. Renueva a tiempo para no perder el acceso; los días se suman a tu vencimiento actual.
            </div>
            <div v-if="mustConfigure" class="rounded-xl border border-paid/30 bg-paid/5 p-4 text-sm">
                <strong class="text-paid">{{ sub.blocked ? 'Recibimos tu comprobante.' : '¡Tu cuenta está activa!' }}</strong> Ahora
                <RouterLink to="/configurar" class="font-semibold text-ink underline">configura los datos de tu negocio</RouterLink>.
            </div>

            <p v-if="!canPay" class="card text-sm text-muted">
                Solo el administrador del negocio puede pagar la suscripción.
            </p>
        </template>

        <template v-if="canPay && !sub?.exempt">
            <section v-if="pending" class="card border-accent-2/50">
                <h2 class="mb-2 font-semibold text-ink">Pago en revisión</h2>
                <p class="text-sm text-muted">
                    Enviaste un pago de {{ fmtMoney(pending.amount_due) }} ({{ pending.plan_label }}) el {{ fmtDateTime(pending.submitted_at) }}.
                    Se activará en cuanto el administrador del aplicativo lo apruebe.
                </p>
                <div class="mt-3"><ReadBadge :status="pending.read_status" :amount="pending.read_amount" /></div>
                <p v-if="pending.read_status !== 'match'" class="mt-3 rounded-lg border border-accent-2/40 bg-accent-2/10 px-3 py-2 text-sm">
                    No pudimos verificar automáticamente el valor del comprobante, pero quedó adjunto.
                    <strong>Valida con el administrador del aplicativo</strong> para que apruebe el pago.
                </p>
            </section>

            <section v-else class="grid gap-6 lg:grid-cols-2">
                <div class="card space-y-4">
                    <h2 class="font-semibold text-ink">1. Elige tu plan</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <button v-for="p in (['monthly', 'annual'] as Plan[])" :key="p" type="button"
                            role="radio" :aria-checked="plan === p"
                            class="relative rounded-2xl border-2 p-4 text-left transition-all duration-150 outline-none focus-visible:ring-4 focus-visible:ring-ink/15 active:scale-[0.99]"
                            :class="plan === p ? 'border-ink bg-ink-soft/70 shadow-[0_8px_20px_-10px_rgb(11_44_110/0.45)]' : 'border-line bg-surface hover:-translate-y-px hover:border-ink/30 hover:shadow-sm'"
                            @click="plan = p">
                            <span class="absolute right-3 top-3 grid size-5 place-items-center rounded-full border-2 transition"
                                :class="plan === p ? 'border-ink bg-ink text-on-ink' : 'border-line'">
                                <svg v-if="plan === p" viewBox="0 0 20 20" class="size-3" fill="none" stroke="currentColor" stroke-width="3"><path d="M5 10.5l3.2 3L15 7" /></svg>
                            </span>
                            <p class="text-sm font-semibold text-muted">{{ data!.quotes![p].plan_label }}</p>
                            <p class="text-2xl font-bold text-ink">{{ fmtMoney(data!.quotes![p].amount_due) }}</p>
                            <p v-if="data!.quotes![p].discount_amount > 0" class="text-sm">
                                <span class="text-muted line-through">{{ fmtMoney(data!.quotes![p].base_amount) }}</span>
                                <span v-if="data!.quotes![p].offer" class="ml-1 font-semibold text-accent">{{ data!.quotes![p].offer?.name }}</span>
                            </p>
                            <p v-if="data!.quotes![p].special" class="text-xs font-semibold text-paid">
                                + Descuento especial {{ data!.quotes![p].special!.label }} (−{{ fmtMoney(data!.quotes![p].special_amount) }})
                            </p>
                        </button>
                    </div>
                    <div v-if="quote?.offer" class="rounded-xl border border-accent/30 bg-accent/5 p-3 text-sm">
                        <p class="font-semibold text-accent">Oferta: {{ quote.offer.name }}</p>
                        <p v-if="quote.offer.description" class="whitespace-pre-line">{{ quote.offer.description }}</p>
                        <p class="text-muted">{{ quote.offer.summary }}</p>
                    </div>
                </div>

                <div class="card space-y-4">
                    <h2 class="font-semibold text-ink">2. Escanea el QR y paga</h2>
                    <PayQr v-if="data?.payment?.has_qr" path="/subscription/qr" />
                    <div v-if="data?.payment?.key" class="flex items-center justify-between gap-3 rounded-lg bg-paper px-4 py-3">
                        <div class="min-w-0 break-words">
                            <p class="label !mb-0">O paga por llave</p>
                            <p class="text-lg font-bold text-ink">{{ data.payment.key }}</p>
                            <p v-if="data.payment.holder" class="text-xs text-muted">{{ data.payment.holder }}</p>
                        </div>
                        <button class="btn-ghost btn-sm" @click="copyKey">{{ copied ? 'Copiada' : 'Copiar' }}</button>
                    </div>
                    <p class="text-sm">Valor a pagar: <strong class="text-ink">{{ fmtMoney(quote?.amount_due) }}</strong></p>

                    <h2 class="pt-2 font-semibold text-ink">3. Adjunta el comprobante <span class="text-overdue">*</span></h2>
                    <input ref="fileInput" type="file" accept="image/png,image/jpeg,image/webp,application/pdf" class="field" @change="pick" />
                    <p class="text-xs text-muted">Captura o PDF del pago. Verificamos que el valor coincida con {{ fmtMoney(quote?.amount_due) }}.</p>
                    <p v-if="sendError" class="rounded-lg bg-overdue/10 px-3 py-2 text-sm text-overdue">{{ sendError }}</p>
                    <button class="btn-accent w-full" :disabled="sending || !file" @click="pay">
                        {{ sending ? 'Verificando comprobante…' : 'Enviar pago' }}
                    </button>
                </div>
            </section>

            <p v-if="sent" class="rounded-xl p-4 text-sm"
                :class="sent.read_status === 'match' ? 'bg-paid/10 text-paid' : 'border border-accent-2/40 bg-accent-2/10 text-ink'">
                {{ sentMessage }}
            </p>

            <section v-if="data?.payments?.length" class="card">
                <h2 class="mb-3 font-semibold text-ink">Historial de pagos</h2>
                <!-- Tarjetas en el móvil, filas en pantallas anchas. -->
                <div class="pay-row hidden border-b border-line pb-2 text-xs font-semibold uppercase tracking-wide text-muted xl:grid">
                    <span>Fecha</span><span>Plan</span><span class="text-right">Valor</span><span>Comprobante</span><span>Estado</span><span>Periodo</span><span></span>
                </div>
                <ul class="divide-y divide-line">
                    <li v-for="p in data.payments" :key="p.id" class="pay-row grid grid-cols-2 gap-x-3 gap-y-1 py-3 text-sm xl:items-center">
                        <span class="text-muted xl:text-inherit">{{ fmtDateTime(p.submitted_at) }}</span>
                        <span class="text-right xl:text-left">{{ p.plan_label }}</span>
                        <span class="font-semibold text-ink xl:text-right">{{ fmtMoney(p.amount_due) }}</span>
                        <span class="text-right xl:text-left"><ReadBadge :status="p.read_status" :amount="p.read_amount" /></span>
                        <span>
                            {{ statusText[p.status] }}
                            <span v-if="p.status === 'rejected' && p.process_note" class="block text-xs text-overdue">{{ p.process_note }}</span>
                        </span>
                        <span class="text-right text-xs text-muted xl:text-left">{{ p.period_start ? `${fmtDate(p.period_start)} – ${fmtDate(p.period_end)}` : '' }}</span>
                        <span class="col-span-2 xl:col-span-1 xl:text-right">
                            <button class="btn-ghost btn-sm w-full xl:w-auto" @click="viewer = { path: `/subscription/payments/${p.id}/proof`, mime: p.proof_mime, title: 'Comprobante' }">Ver comprobante</button>
                        </span>
                    </li>
                </ul>
            </section>
        </template>

        <FileViewer :path="viewer?.path ?? null" :mime="viewer?.mime ?? null" :title="viewer?.title ?? ''" @close="viewer = null" />
    </div>
</template>

<style scoped>
/* Columnas del historial de pagos en pantallas anchas. */
@media (min-width: 1280px) {
    .pay-row { grid-template-columns: 9rem 6rem 7rem minmax(0, 1fr) 7rem 10rem auto; column-gap: 1rem; }
}
</style>
