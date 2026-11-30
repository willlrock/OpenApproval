<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { requestListBreadcrumbs } from '@/lib/requestLists';
import {
    create as managementDraftCreateRoute,
    store as managementDraftStoreRoute,
    template as managementTemplateRoute,
} from '@/routes/management-drafts';
import { index as requestDraftsRoute } from '@/routes/request-drafts';
const form = useForm<{ draft?: string }>({});
</script>
<template>
    <AppLayout
        :breadcrumbs="[
            ...requestListBreadcrumbs(requestDraftsRoute().url),
            {
                title: 'Приказ / постановление',
                href: managementDraftCreateRoute().url,
            },
        ]"
        ><AppPage width="form">
            <PageHeader
                title="Приказ / постановление"
                description="Заполните шаблон Word, загрузите его и выберите подписантов. Перед отправкой вы увидите PDF. После утверждения документ получит номер и лист подписей."
            />
            <p class="text-sm text-muted-foreground">
                Инициатору и подписантам нужна подпись в профиле.
            </p>
            <div class="flex flex-wrap gap-4">
                <a
                    :href="managementTemplateRoute('order').url"
                    class="inline-flex min-h-11 items-center underline"
                    >Шаблон приказа</a
                ><a
                    :href="managementTemplateRoute('resolution').url"
                    class="inline-flex min-h-11 items-center underline"
                    >Шаблон постановления</a
                >
            </div>
            <p
                v-if="form.errors.draft"
                class="text-sm text-destructive"
                role="alert"
            >
                {{ form.errors.draft }}
            </p>
            <ActionButton
                :busy="form.processing"
                busy-label="Создаём черновик…"
                class="w-fit max-w-full"
                @click="
                    !form.processing &&
                    form.post(managementDraftStoreRoute().url)
                "
                >Начать черновик</ActionButton
            >
        </AppPage></AppLayout
    >
</template>
