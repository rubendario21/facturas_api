<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { homeFor, register } from '../session';

// "Crear cuenta": el negocio nace sin activar y lo siguiente es pagar.
const router = useRouter();
const form = reactive({ business_name: '', name: '', username: '', password: '' });
const password2 = ref('');
const error = ref('');
const busy = ref(false);
const logo = (document.getElementById('app')?.dataset.base ?? '') + '/assets/brand/logo.png';

async function submit() {
    if (form.password !== password2.value) {
        error.value = 'Las contraseñas no coinciden.';
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        router.push(homeFor(await register({ ...form })));
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="grid min-h-screen place-items-center bg-ink px-4 py-8">
        <form class="w-full max-w-sm rounded-2xl bg-white p-8 shadow-xl" @submit.prevent="submit">
            <div class="mb-6 flex flex-col items-center gap-2 text-center">
                <img :src="logo" alt="Vendora" class="w-44 max-w-[80%]" />
                <h1 class="text-lg font-semibold text-ink">Crea tu cuenta</h1>
                <p class="text-sm text-muted">La misma cuenta te sirve en la app y en la web</p>
            </div>
            <label class="label" for="b">Nombre del negocio</label>
            <input id="b" v-model="form.business_name" class="field mb-4" maxlength="150" autocomplete="organization" required />
            <label class="label" for="n">Tu nombre</label>
            <input id="n" v-model="form.name" class="field mb-4" maxlength="120" autocomplete="name" required />
            <label class="label" for="u">Usuario (letras, números, punto o guion)</label>
            <input id="u" v-model="form.username" class="field mb-4" minlength="3" maxlength="60" autocomplete="username"
                autocapitalize="none" required />
            <label class="label" for="p">Contraseña (mínimo 6 caracteres)</label>
            <input id="p" v-model="form.password" type="password" class="field mb-4" minlength="6" autocomplete="new-password" required />
            <label class="label" for="p2">Repite la contraseña</label>
            <input id="p2" v-model="password2" type="password" class="field mb-4" minlength="6" autocomplete="new-password" required />
            <p v-if="error" class="mb-4 rounded-lg bg-overdue/10 px-3 py-2 text-sm text-overdue">{{ error }}</p>
            <button class="btn-primary w-full" :disabled="busy">{{ busy ? 'Creando…' : 'Crear cuenta' }}</button>
            <p class="mt-5 text-center text-sm text-muted">¿Ya tienes cuenta?
                <RouterLink to="/entrar" class="font-semibold text-ink underline">Iniciar sesión</RouterLink></p>
        </form>
    </div>
</template>
