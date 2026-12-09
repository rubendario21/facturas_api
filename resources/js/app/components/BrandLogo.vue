<script setup lang="ts">
// Logo de Vendora según el tema: el de letras claras sobre fondo oscuro.
defineOptions({ inheritAttrs: false });
const brand = (document.getElementById('app')?.dataset.base ?? '') + '/assets/brand/';
</script>

<template>
    <img :src="brand + 'logo.png'" alt="Vendora" v-bind="$attrs" class="dark:hidden" />
    <img :src="brand + 'logo_on_dark.png'" alt="Vendora" v-bind="$attrs" class="hidden dark:block" />
</template>
