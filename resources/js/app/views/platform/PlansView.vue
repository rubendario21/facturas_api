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
    id: null, name: '', discount_type: 'percent', discount_value: 10, applies_to: 'all', plan: 'both',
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
                <div class="grid grid-cols-2 gap-4">
                    <div><label class="label">Mensual ($)</label><input v-model="settings.monthly_price" type="number" min="0" step="any" class="field" /></div>
                    <div><label class="label">Anual ($)</label><input v-model="settings.annual_price" type="number" min="0" step="any" class="field" /></div>
                    <div><label class="label">Días de gracia</label><input v-model="settings.grace_days" type="number" min="0" max="60" class="field" /></div>
                    <div><label class="label">Avisar "por vencer" con (días)</label><input v-model="settings.warn_days" type="number" min="1" max="60" class="field" /></div>
                </div>
                <h2 class="pt-2 font-semibold text-ink">Pago por llave</h2>
                <div class="grid grid-cols-2 gap-4">
                    <div><label class="label">Llave</label><input v-model="settings.payment_key" class="field" placeholder="@minegocio o celular" /></div>
                    <div><label class="label">Titular</label><input v-model="settings.payment_holder" class="field" /></div>
                </div>
                <p v-if="msg.settings" class="text-sm text-paid">{{ msg.settings }}</p>
                <p v-if="msg.settingsError" class="text-sm text-overdue">{{ msg.settingsError }}</p>
                <button class="btn-primary">Guardar</button>
            </form>

            <div class="card space-y-4">
                <h2 class="font-semibold text-ink">QR del banco</h2>
                <p class="text-sm text-muted">El PDF o la imagen con el QR que ven los clientes para pagar.</p>
                <p class="text-sm">{{ settings.has_qr ? 'Hay un QR cargado.' : 'Aún no hay QR.' }}
                    <button v-if="settings.has_qr" class="ml-2 text-ink underline" @click="showQr = true">Ver</button></p>
                <input type="file" accept="application/pdf,image/png,image/jpeg,image/webp" class="field"
                    @change="qrFile = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                <button class="btn-ghost" :disabled="!qrFile" @click="uploadQr">Subir QR</button>
                <p v-if="msg.qr" class="text-sm text-muted">{{ msg.qr }}</p>
            </div>
        </div>

        <section class="card space-y-4">
            <h2 class="font-semibold text-ink">Ofertas por temporada</h2>
            <p class="text-sm text-muted">Se aplican en el próximo pago de cada negocio mientras estén vigentes. Si hay varias, se usa la de mayor descuento.</p>
            <form class="grid gap-3 rounded-lg bg-paper p-4 md:grid-cols-4" @submit.prevent="saveOffer">
                <div class="md:col-span-2"><label class="label">Nombre</label><input v-model="offer.name" class="field" placeholder="Ej.: Temporada navideña" required /></div>
                <div><label class="label">Tipo</label>
                    <select v-model="offer.discount_type" class="field"><option value="percent">Porcentaje</option><option value="fixed">Valor fijo</option></select></div>
                <div><label class="label">{{ offer.discount_type === 'percent' ? 'Descuento (%)' : 'Descuento ($)' }}</label>
                    <input v-model="offer.discount_value" type="number" min="0" step="any" class="field" required /></div>
                <div><label class="label">Para</label>
                    <select v-model="offer.applies_to" class="field"><option value="all">Todos</option><option value="new">Clientes nuevos</option><option value="existing">Clientes actuales</option></select></div>
                <div><label class="label">Plan</label>
                    <select v-model="offer.plan" class="field"><option value="both">Mensual y anual</option><option value="monthly">Mensual</option><option value="annual">Anual</option></select></div>
                <div><label class="label">Desde</label><input v-model="offer.starts_on" type="date" class="field" required /></div>
                <div><label class="label">Hasta</label><input v-model="offer.ends_on" type="date" class="field" required /></div>
                <label class="flex items-center gap-2 text-sm"><input v-model="offer.active" type="checkbox" /> Activa</label>
                <p v-if="msg.offer" class="text-sm text-overdue md:col-span-3">{{ msg.offer }}</p>
                <div class="flex justify-end gap-2 md:col-span-4">
                    <button v-if="offer.id" type="button" class="btn-ghost" @click="Object.assign(offer, blank())">Cancelar</button>
                    <button class="btn-primary">{{ offer.id ? 'Guardar cambios' : 'Crear oferta' }}</button>
                </div>
            </form>
            <table class="w-full text-sm">
                <thead class="text-left text-xs uppercase text-muted">
                    <tr><th class="py-2">Oferta</th><th>Descuento</th><th>Para</th><th>Plan</th><th>Vigencia</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="o in offers" :key="o.id" class="border-t border-line">
                        <td class="py-2 font-medium">{{ o.name }}
                            <span v-if="o.current" class="badge ml-1 bg-paid/10 text-paid">Vigente</span>
                            <span v-else-if="!o.active" class="badge ml-1 bg-slate-200 text-slate-600">Pausada</span>
                        </td>
                        <td>{{ discountText(o) }}</td>
                        <td>{{ appliesText[o.applies_to] }}</td>
                        <td>{{ planText[o.plan] }}</td>
                        <td>{{ fmtDate(o.starts_on) }} – {{ fmtDate(o.ends_on) }}</td>
                        <td class="space-x-2 text-right"><button class="text-ink underline" @click="edit(o)">Editar</button>
                            <button class="text-overdue underline" @click="remove(o)">Eliminar</button></td>
                    </tr>
                    <tr v-if="!offers.length"><td colspan="6" class="py-4 text-center text-muted">Aún no hay ofertas.</td></tr>
                </tbody>
            </table>
        </section>

        <FileViewer :path="showQr ? '/platform/subscription-settings/qr' : null" :mime="settings.qr_mime" title="QR del banco" @close="showQr = false" />
    </div>
</template>
