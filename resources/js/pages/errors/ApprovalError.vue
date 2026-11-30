<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Home } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { logout as logoutRoute } from '@/routes';

const props = defineProps<{
    status: number;
    title: string;
    description: string;
    homeUrl: string;
    canLogout: boolean;
    signedIn: boolean;
}>();

function goBack() {
    if (window.history.length > 1) window.history.back();
    else window.location.assign(props.homeUrl);
}
</script>

<template>
    <Head :title="title" />
    <main
        data-approval-interface
        class="flex min-h-svh items-center justify-center bg-background px-6 py-12 text-foreground"
    >
        <div class="w-full max-w-lg space-y-6">
            <p class="text-sm font-medium text-muted-foreground">
                Ошибка {{ status }}
            </p>
            <h1 class="text-3xl font-semibold tracking-tight">{{ title }}</h1>
            <p class="text-base leading-7 text-muted-foreground">
                {{ description }}
            </p>
            <div class="flex flex-col gap-3 sm:flex-row">
                <Button v-if="canLogout" as-child class="min-h-11">
                    <Link :href="logoutRoute().url" method="post" as="button"
                        >Выйти из аккаунта</Link
                    >
                </Button>
                <Button v-else as-child class="min-h-11">
                    <a :href="homeUrl"
                        ><Home class="size-4" />{{
                            signedIn ? 'К рабочему разделу' : 'Войти в систему'
                        }}</a
                    >
                </Button>
                <Button variant="outline" class="min-h-11" @click="goBack"
                    ><ArrowLeft class="size-4" />Назад</Button
                >
            </div>
        </div>
    </main>
</template>
