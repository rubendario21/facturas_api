<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { api } from '../../api';
import { fmtDate, fmtMoney, today } from '../../format';
import type { Offer, Settings } from '../../types';
import FileViewer from '../../components/FileViewer.vue';

const settings = reactive<Settings>({
    monthly_price: 0, annual_price: 0, grace_days: 3, warn_days: 7,
    payment_key: '', payment_holder: '', has_qr: false, qr_mime: null,
});
const offers = ref<Offer[]>([]);
const msg = reactive({ settings: '', settingsError: '', qr: '', offer: '' });
const qrFile = ref<File | null>(null);
const showQr = ref(false);

type OfferForm = Omit<Offer, 'id' | 'current'> & { id: number | null };
const blank = (): OfferForm => ({
    id: null, name: '', description: '', discount_type: 'percent', discount_value: 10, applies_to: 'all', plan: 'both',
    starts_on: today(), ends_on: today(), active: true,
});
const offer = reactive<OfferForm>(blank());

async function load() {
    try {
        const res = await api<{ settings: Settings; offers: Offer[] }>('GET', '/platform/subscription-settings');
        Object.assign(settings, res.settings);
        offers.value = res.offers;
    } catch (e) {
        msg.settingsError = (e as Error).message;
    }
}
onMounted(load);

async function saveSettings() {
    msg.settings = msg.settingsError = '';
    try {
        Object.assign(settings, (await api<{ settings: Settings }>('PATCH', '/platform/subscription-settings', {
            monthly_price: Number(settings.monthly_price), annual_price: Number(settings.annual_price),
            grace_days: Number(settings.grace_days), warn_days: Number(settings.warn_days),
            payment_key: settings.payment_key, payment_holder: settings.payment_holder,
        })).settings);
        msg.settings = 'Guardado. Los precios nuevos se aplican en el próximo pago de cada negocio.';
    } catch (e) {
        msg.settingsError = (e as Error).message;
    }
}

async function uploadQr() {
    if (!qrFile.value) return;
    const form = new FormData();
    form.append('qr', qrFile.value);
    try {
        Object.assign(settings, (await api<{ settings: Settings }>('POST', '/platform/subscription-settings/qr', form)).settings);
        msg.qr = 'QR actualizado.';
        qrFile.value = null;
    } catch (e) {
        msg.qr = (e as Error).message;
    }
}

async function saveOffer() {
    msg.offer = '';
    const { id, ...body } = offer;
    try {
        await api(id ? 'PATCH' : 'POST', id ? `/platform/offers/${id}` : '/platform/offers',
            { ...body, discount_value: Number(body.discount_value) });
        Object.assign(offer, blank());
        await load();
    } catch (e) {
        msg.offer = (e as Error).message;
    }
}

function edit(o: Offer) {
    Object.assign(offer, { ...o });
}

async function remove(o: Offer) {
    if (!confirm(`¿Eliminar la oferta "${o.name}"? Los pagos ya enviados conservan su descuento.`)) return;
    try {
        await api('DELETE', `/platform/offers/${o.id}`);
        await load();
    } catch (e) {
        msg.offer = (e as Error).message;
    }
}

const appliesText = { all: 'Todos los clientes', new: 'Clientes nuevos', existing: 'Clientes actuales' };
const planText = { both: 'Mensual y anual', monthly: 'Mensual', annual: 'Anual' };
const discountText = (o: Offer) => (o.discount_type === 'percent' ? `${o.discount_value} %` : fmtMoney(o.discount_value));
</script>

<template>
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-ink">Planes y ofertas</h1>

        <div class="grid gap-6 lg:grid-cols-2">
            <form class="card space-y-4" @submit.prevent="saveSettings">
                <h2 class="font-semibold text-ink">Precios y vencimiento</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label class="label">Mensual ($)</label><input v-model="settings.monthly_price" type="number" min="0" step="any" class="field" /></div>
                    <div><label class="label">Anual ($)</label><input v-model="settings.annual_price" type="number" min="0" step="any" class="field" /></div>
                    <div><label class="label">Días de gracia</label><input v-model="settings.grace_days" type="number" min="0" max="60" class="field" /></div>
                    <div><label class="label">Avisar "por vencer" con (días)</label><input v-model="settings.warn_days" type="number" min="1" max="60" class="field" /></div>
                </div>
                <h2 class="pt-2 font-semibold text-ink">Pago por llave</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label class="label">Llave</label><input v-model="settings.payment_key" class="field" placeholder="@minegocio o celular" /></div>
                    <div><label class="label">Titular</label><input v-model="settings.payment_holder" class="field" /></div>
                </div>
                <p v-if="msg.settings" class="text-sm text-paid">{{ msg.settings }}</p>
                <p v-if="msg.settingsError" class="text-sm text-overdue">{{ msg.settingsError }}</p>
                <button class="btn-primary w-full sm:w-auto">Guardar</button>
            </form>

            <div class="card space-y-4">
                <h2 class="font-semibold text-ink">QR del banco</h2>
                <p class="text-sm text-muted">El PDF o la imagen con el QR que ven los clientes para pagar.</p>
                <p class="text-sm">{{ settings.has_qr ? 'Hay un QR cargado.' : 'Aún no hay QR.' }}
                    <button v-if="settings.has_qr" class="ml-2 text-ink underline" @click="showQr = true">Ver</button></p>
                <input type="file" accept="application/pdf,image/png,image/jpeg,image/webp" class="field"
                    @change="qrFile = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                <button class="btn-ghost w-full sm:w-auto" :disabled="!qrFile" @click="uploadQr">Subir QR</button>
                <p v-if="msg.qr" class="text-sm text-muted">{{ msg.qr }}</p>
            </div>
        </div>

        <section class="card space-y-4">
            <h2 class="font-semibold text-ink">Ofertas por temporada</h2>
            <p class="text-sm text-muted">Se aplican en el próximo pago de cada negocio mientras estén vigentes. Si hay varias, se usa la de mayor descuento.</p>
            <form class="grid gap-3 rounded-lg bg-paper p-4 sm:grid-cols-2 md:grid-cols-4" @submit.prevent="saveOffer">
                <div class="sm:col-span-2"><label class="label">Nombre</label><input v-model="offer.name" class="field" placeholder="Ej.: Temporada navideña" maxlength="120" required /></div>
                <div class="sm:col-span-2 md:col-span-4"><label class="label" for="offer-description">Descripción para el cliente (opcional)</label>
                    <textarea id="offer-description" v-model="offer.description" class="field" rows="2" maxlength="300"
                        placeholder="Ej.: Bienvenido a Vendora. Empieza a facturar con tu logo pagando menos en tu primer mes."></textarea>
                    <p class="mt-1 text-xs text-muted">Se muestra al crear la cuenta y al pagar. El descuento, el plan y la fecha de fin se explican solos.</p></div>
                <div><label class="label">Tipo</label>
                    <select v-model="offer.discount_type" v-search class="field"><option value="percent">Porcentaje</option><option value="fixed">Valor fijo</option></select></div>
                <div><label class="label">{{ offer.discount_type === 'percent' ? 'Descuento (%)' : 'Descuento ($)' }}</label>
                    <input v-model="offer.discount_value" type="number" min="0" step="any" class="field" required /></div>
                <div><label class="label">Para</label>
                    <select v-model="offer.applies_to" v-search class="field"><option value="all">Todos</option><option value="new">Clientes nuevos</option><option value="existing">Clientes actuales</option></select></div>
                <div><label class="label">Plan</label>
                    <select v-model="offer.plan" v-search class="field"><option value="both">Mensual y anual</option><option value="monthly">Mensual</option><option value="annual">Anual</option></select></div>
                <div><label class="label">Desde</label><input v-model="offer.starts_on" type="date" class="field" required /></div>
                <div><label class="label">Hasta</label><input v-model="offer.ends_on" type="date" class="field" required /></div>
                <label class="flex items-center gap-2 text-sm"><input v-model="offer.active" type="checkbox" /> Activa</label>
                <p v-if="msg.offer" class="text-sm text-overdue sm:col-span-2 md:col-span-4">{{ msg.offer }}</p>
                <div class="flex justify-end gap-2 sm:col-span-2 md:col-span-4">
                    <button v-if="offer.id" type="button" class="btn-ghost flex-1 sm:flex-none" @click="Object.assign(offer, blank())">Cancelar</button>
                    <button class="btn-primary flex-1 sm:flex-none">{{ offer.id ? 'Guardar cambios' : 'Crear oferta' }}</button>
                </div>
            </form>

            <!-- Ofertas: tarjetas en el móvil, filas en pantallas anchas. -->
            <div class="offer-row hidden border-b border-line pb-2 text-xs font-semibold uppercase tracking-wide text-muted xl:grid">
                <span>Oferta</span><span>Descuento</span><span>Para</span><span>Plan</span><span>Vigencia</span><span></span>
            </div>
            <ul class="divide-y divide-line">
                <li v-for="o in offers" :key="o.id" class="offer-row grid gap-2 py-3 text-sm xl:items-center">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold text-ink">{{ o.name }}</span>
                        <span v-if="o.current" class="badge bg-paid/10 text-paid">Vigente</span>
                        <span v-else-if="!o.active" class="badge bg-line text-muted">Pausada</span>
                        <p v-if="o.description" class="w-full text-xs text-muted">{{ o.description }}</p>
                    </div>
                    <dl class="grid grid-cols-2 gap-2 xl:contents">
                        <div><dt class="text-xs text-muted xl:hidden">Descuento</dt><dd class="font-medium">{{ discountText(o) }}</dd></div>
                        <div><dt class="text-xs text-muted xl:hidden">Para</dt><dd>{{ appliesText[o.applies_to] }}</dd></div>
                        <div><dt class="text-xs text-muted xl:hidden">Plan</dt><dd>{{ planText[o.plan] }}</dd></div>
                        <div><dt class="text-xs text-muted xl:hidden">Vigencia</dt><dd>{{ fmtDate(o.starts_on) }} – {{ fmtDate(o.ends_on) }}</dd></div>
                    </dl>
                    <div class="flex gap-2 xl:justify-end">
                        <button class="btn-ghost btn-sm flex-1 xl:flex-none" @click="edit(o)">Editar</button>
                        <button class="btn-danger btn-sm flex-1 xl:flex-none" @click="remove(o)">Eliminar</button>
                    </div>
                </li>
                <li v-if="!offers.length" class="py-4 text-center text-sm text-muted">Aún no hay ofertas.</li>
            </ul>
        </section>

        <FileViewer :path="showQr ? '/platform/subscription-settings/qr' : null" :mime="settings.qr_mime" title="QR del banco" @close="showQr = false" />
    </div>
</template>

<style scoped>
/* Columnas de la lista de ofertas en pantallas anchas. */
@media (min-width: 1280px) {
    .offer-row { grid-template-columns: minmax(0, 1.5fr) 7rem 8rem 8rem minmax(0, 1fr) 11rem; column-gap: 1rem; }
}
</style>
