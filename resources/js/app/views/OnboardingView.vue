<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api';
import { loadMe } from '../session';

// Configuración inicial del negocio recién activado: los datos que salen en
// las facturas. Se guardan con la misma sincronización que usa la app.
const router = useRouter();
const form = reactive({
    name: '', tax_id: '', address: '', city: '', phone: '', email: '',
    invoice_prefix: 'F-', currency: '$', default_tax_rate: 19 as number | string,
});
const error = ref('');
const saving = ref(false);

onMounted(async () => {
    try {
        const pull = await api<{ issuer: Record<string, unknown> | null }>('POST', '/sync', { cursor: 0, changes: [] });
        if (pull.issuer) {
            for (const key of Object.keys(form) as (keyof typeof form)[]) {
                const value = pull.issuer[key];
                if (value !== undefined && value !== null) (form as Record<string, unknown>)[key] = value;
            }
        }
    } catch (e) {
        error.value = (e as Error).message;
    }
});

async function save() {
    if (!form.name.trim() || !form.tax_id.trim()) {
        error.value = 'Indica al menos el nombre y la identificación (NIT o cédula) del negocio.';
        return;
    }
    saving.value = true;
    error.value = '';
    try {
        const res = await api<{ results: { status: string; message?: string }[] }>('POST', '/sync', {
            cursor: 0,
            changes: [{ type: 'issuer_update', data: { ...form, default_tax_rate: Number(form.default_tax_rate) } }],
        });
        const result = res.results[0];
        if (result?.status !== 'ok') throw new Error(result?.message ?? 'No se pudieron guardar los datos.');
        await api('POST', '/subscription/onboarding');
        await loadMe();
        router.push('/suscripcion');
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        saving.value = false;
    }
}

const fields: { key: keyof typeof form; label: string; type?: string; required?: boolean; wide?: boolean }[] = [
    { key: 'name', label: 'Nombre del negocio', required: true, wide: true },
    { key: 'tax_id', label: 'NIT o cédula', required: true },
    { key: 'phone', label: 'Teléfono' },
    { key: 'address', label: 'Dirección', wide: true },
    { key: 'city', label: 'Ciudad' },
    { key: 'email', label: 'Email', type: 'email' },
    { key: 'invoice_prefix', label: 'Prefijo de factura' },
    { key: 'currency', label: 'Moneda' },
    { key: 'default_tax_rate', label: 'IVA por defecto (%)', type: 'number' },
];
</script>

<template>
    <div class="mx-auto max-w-3xl space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-ink">Configura tu negocio</h1>
            <p class="text-sm text-muted">Tu cuenta ya está activa. Estos datos aparecen en tus facturas y recibos; puedes cambiarlos después.</p>
        </div>
        <form class="card grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div v-for="f in fields" :key="f.key" :class="f.wide ? 'sm:col-span-2' : ''">
                <label class="label" :for="f.key">{{ f.label }} <span v-if="f.required" class="text-overdue">*</span></label>
                <input :id="f.key" v-model="form[f.key]" :type="f.type ?? 'text'" class="field" :required="f.required"
                    :step="f.type === 'number' ? '0.01' : undefined" />
            </div>
            <p v-if="error" class="rounded-lg bg-overdue/10 px-3 py-2 text-sm text-overdue sm:col-span-2">{{ error }}</p>
            <div class="flex justify-end gap-2 sm:col-span-2">
                <button class="btn-primary w-full sm:w-auto" :disabled="saving">{{ saving ? 'Guardando…' : 'Guardar y continuar' }}</button>
            </div>
        </form>
    </div>
</template>
