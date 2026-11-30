<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { login as loginRoute } from '@/routes';
</script>
<template>
    <AuthLayout
        title="Вход в кабинет"
        description="Аккаунт подтверждается администратором через Telegram."
        ><Head title="Вход в кабинет" /><Link
            :href="loginRoute().url"
            class="underline"
            >Вернуться ко входу</Link
        ></AuthLayout
    >
</template>
