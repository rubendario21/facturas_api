<script setup lang="ts">
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import BrandLogo from '../components/BrandLogo.vue';
import { adminPath } from '../api';
import { login, homeFor, session } from '../session';

const route = useRoute();
const router = useRouter();
const username = ref('');
const password = ref('');
const error = ref('');
const busy = ref(false);

async function submit() {
    busy.value = true;
    error.value = '';
    try {
        const me = await login(username.value.trim(), password.value);
        // Venía de una página del portal (/admin): vuelve a ella.
        if (route.query.volver && session.portal) location.assign(adminPath(String(route.query.volver)));
        else router.push(homeFor(me));
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="grid min-h-screen place-items-center bg-brand px-4">
        <form class="w-full max-w-sm rounded-2xl bg-surface p-8 shadow-xl" @submit.prevent="submit">
            <div class="mb-6 flex flex-col items-center gap-2 text-center">
                <BrandLogo class="w-56 max-w-[80%]" />
                <h1 class="sr-only">Vendora</h1>
                <p class="text-sm text-muted">Entra con el mismo usuario de la app</p>
            </div>
            <label class="label" for="u">Usuario</label>
            <input id="u" v-model="username" class="field mb-4" autocomplete="username" required autofocus />
            <label class="label" for="p">Contraseña</label>
            <input id="p" v-model="password" type="password" class="field mb-4" autocomplete="current-password" required />
            <p v-if="error" class="mb-4 rounded-lg bg-overdue/10 px-3 py-2 text-sm text-overdue">{{ error }}</p>
            <button class="btn-primary w-full" :disabled="busy">{{ busy ? 'Entrando…' : 'Entrar' }}</button>
            <p class="mt-5 text-center text-sm text-muted">¿No tienes cuenta?
                <RouterLink to="/crear-cuenta" class="font-semibold text-ink underline">Crear cuenta</RouterLink></p>
        </form>
    </div>
</template>
