<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api';
import { loadMe, session } from '../session';

// Configuración inicial del negocio: los datos y el logo que salen en las
// facturas. Se puede hacer mientras se revisa el primer pago.
const router = useRouter();
const form = reactive({
    name: '', tax_id: '', address: '', city: '', phone: '', email: '',
    invoice_prefix: 'F-', currency: '$', default_tax_rate: 19 as number | string,
});
const error = ref('');
const saving = ref(false);
/** Logo en base64 (PNG o JPG); solo se envía si se cambió. */
const logo = ref<string | null>(null);
const logoChanged = ref(false);
const logoSrc = computed(() => logo.value && `data:image/${logo.value.startsWith('/9j/') ? 'jpeg' : 'png'};base64,${logo.value}`);

function pickLogo(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    if (!['image/png', 'image/jpeg'].includes(file.type) || file.size > 1024 * 1024) {
        error.value = 'El logo debe ser PNG o JPG y pesar máximo 1 MB.';
        return;
    }
    const reader = new FileReader();
    reader.onload = () => {
        logo.value = String(reader.result).split(',')[1] ?? null;
        logoChanged.value = true;
        error.value = '';
    };
    reader.readAsDataURL(file);
}

onMounted(async () => {
    try {
        const pull = await api<{ issuer: Record<string, unknown> | null }>('GET', '/issuer');
        if (pull.issuer) {
            logo.value = (pull.issuer.logo as string | null) ?? null;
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
        await api('PATCH', '/issuer', {
            ...form,
            default_tax_rate: Number(form.default_tax_rate),
            ...(logoChanged.value ? { logo: logo.value } : {}),
        });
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
            <p class="text-sm text-muted">
                {{ session.me?.subscription.blocked ? 'Recibimos tu comprobante y lo estamos revisando.' : 'Tu cuenta ya está activa.' }}
                Estos datos aparecen en tus facturas y recibos; puedes cambiarlos después.</p>
        </div>
        <form class="card grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="flex items-center gap-4 sm:col-span-2">
                <div class="grid size-24 shrink-0 place-items-center rounded-xl border border-line p-2" :class="logoSrc ? 'bg-white' : 'bg-paper'">
                    <img v-if="logoSrc" :src="logoSrc" alt="Logo del negocio" class="max-h-full max-w-full object-contain" />
                    <span v-else class="text-xs text-muted">Sin logo</span>
                </div>
                <div class="min-w-0 flex-1">
                    <label class="label" for="logo">Logo (PNG o JPG, máximo 1 MB)</label>
                    <input id="logo" type="file" accept="image/png,image/jpeg" class="field" @change="pickLogo" />
                </div>
            </div>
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
