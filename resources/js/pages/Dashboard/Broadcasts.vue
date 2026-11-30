<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormActions from '@/components/patterns/FormActions.vue';
import FormDialog from '@/components/patterns/FormDialog.vue';
import FormField from '@/components/patterns/FormField.vue';
import FormSection from '@/components/patterns/FormSection.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import StatusBadge from '@/components/patterns/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCount } from '@/lib/formatCount';
import type { StatusTone } from '@/lib/requestPresentation';
import { index as broadcastsRoute } from '@/routes/broadcasts';

interface Broadcast {
    id: number;
    text: string;
    status: string;
    recipients: number;
    sent: number;
    failed: number;
    author: string | null;
    created_at: string | null;
}

const props = defineProps<{
    recipientsCount: number;
    hasTelegram: boolean;
    broadcasts: Broadcast[];
}>();

const MAX_LENGTH = 4096;
const form = useForm({ text: '' });
const confirmOpen = ref(false);
const errorSummary = ref<HTMLElement>();
const length = computed(() => form.text.length);
const canSend = computed(
    () =>
        props.hasTelegram &&
        props.recipientsCount > 0 &&
        form.text.trim() !== '' &&
        length.value <= MAX_LENGTH,
);
const recipientsLabel = computed(() =>
    formatCount(props.recipientsCount, [
        'пользователь',
        'пользователя',
        'пользователей',
    ]),
);

const statusLabels: Record<string, { label: string; tone: StatusTone }> = {
    queued: { label: 'В очереди', tone: 'pending' },
    sending: { label: 'Отправляется', tone: 'pending' },
    completed: { label: 'Отправлена', tone: 'success' },
    cancelled: { label: 'Отменена', tone: 'neutral' },
    access_revoked: { label: 'Остановлена: нет прав', tone: 'danger' },
    failed: { label: 'Ошибка', tone: 'danger' },
};

function send() {
    form.post(broadcastsRoute().url, {
        preserveScroll: true,
        onSuccess: () => {
            confirmOpen.value = false;
            form.reset();
        },
        onError: async () => {
            confirmOpen.value = false;
            await nextTick();
            (
                document.getElementById('broadcast-text') ?? errorSummary.value
            )?.focus();
        },
    });
}
</script>

<template>
    <AppLayout
        :breadcrumbs="[{ title: 'Рассылка', href: broadcastsRoute().url }]"
    >
        <AppPage width="form">
            <PageHeader
                title="Рассылка"
                description="Сообщение в Telegram всем активным пользователям — так же, как «Рассылка» в админ-панели бота."
            />

            <ContentState
                v-if="!hasTelegram"
                kind="error"
                layout="notice"
                message="Привяжите Telegram в профиле: отчёт о доставке приходит отправителю в Telegram, без привязки рассылку отправить нельзя."
            />
            <ContentState
                v-else-if="recipientsCount === 0"
                layout="notice"
                message="Пока нет пользователей с привязанным Telegram — отправлять некому."
            />

            <form class="space-y-6" @submit.prevent="confirmOpen = true">
                <FormSection title="Новое сообщение">
                    <FormField
                        id="broadcast-text"
                        label="Текст"
                        :help="`Получат ${recipientsLabel}. ${length} / ${MAX_LENGTH} символов.`"
                        :error="form.errors.text"
                        v-slot="{ attrs }"
                    >
                        <textarea
                            v-model="form.text"
                            v-bind="attrs"
                            name="text"
                            rows="8"
                            :maxlength="MAX_LENGTH"
                            :disabled="form.processing"
                            class="min-h-40 w-full rounded-md border border-input bg-background px-3 py-2 text-base [overflow-wrap:anywhere] shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:opacity-50 md:text-sm"
                        />
                    </FormField>
                </FormSection>
                <FormActions layout="inline">
                    <Button
                        type="submit"
                        class="min-h-12"
                        :disabled="!canSend || form.processing"
                        >Проверить и отправить</Button
                    >
                </FormActions>
            </form>

            <FormSection title="Последние рассылки">
                <ContentState
                    v-if="!broadcasts.length"
                    kind="empty"
                    layout="inline"
                    message="Рассылок ещё не было."
                />
                <ul v-else class="divide-y">
                    <li
                        v-for="item in broadcasts"
                        :key="item.id"
                        class="space-y-1 py-3 first:pt-0 last:pb-0"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span class="text-sm text-muted-foreground"
                                >{{ item.created_at ?? '—' }} ·
                                {{ item.author ?? '—' }}</span
                            >
                            <StatusBadge
                                :tone="statusLabels[item.status]?.tone"
                                :label="
                                    statusLabels[item.status]?.label ??
                                    item.status
                                "
                            />
                        </div>
                        <p
                            class="line-clamp-2 text-sm [overflow-wrap:anywhere] whitespace-pre-line"
                            :title="item.text"
                        >
                            {{ item.text }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            Доставлено {{ item.sent }} из {{ item.recipients
                            }}<template v-if="item.failed"
                                >, не доставлено {{ item.failed }}</template
                            >
                        </p>
                    </li>
                </ul>
            </FormSection>
        </AppPage>

        <Dialog
            :open="confirmOpen"
            @update:open="!form.processing && (confirmOpen = $event)"
        >
            <FormDialog class="sm:max-w-lg">
                <template #header>
                    <DialogHeader>
                        <DialogTitle>Отправить рассылку?</DialogTitle>
                        <DialogDescription>
                            Сообщение получат {{ recipientsLabel }}. Отменить
                            отправку после подтверждения нельзя.
                        </DialogDescription>
                    </DialogHeader>
                </template>
                <p
                    class="rounded-md bg-muted p-3 text-sm [overflow-wrap:anywhere] whitespace-pre-line"
                >
                    {{ form.text }}
                </p>
                <template #actions>
                    <ActionButton
                        :busy="form.processing"
                        busy-label="Отправляем…"
                        @click="send"
                        >Отправить</ActionButton
                    >
                    <Button
                        variant="outline"
                        :disabled="form.processing"
                        @click="confirmOpen = false"
                        >Отмена</Button
                    >
                </template>
            </FormDialog>
        </Dialog>
    </AppLayout>
</template>
