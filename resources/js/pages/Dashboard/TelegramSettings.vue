<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormActions from '@/components/patterns/FormActions.vue';
import FormField from '@/components/patterns/FormField.vue';
import FormSection from '@/components/patterns/FormSection.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    edit as telegramSettingsRoute,
    test as telegramSettingsTestRoute,
} from '@/routes/telegram-settings';

interface Settings {
    channel_enabled: boolean;
    channel_invite_url: string | null;
    deploy_notifications_enabled: boolean;
    deploy_chat_id: string | null;
}
const props = defineProps<{
    settings: Settings;
    configured: boolean;
    unavailable: boolean;
    botConfigured: boolean;
    notice?: string | null;
}>();
const form = useForm({
    channel_enabled: props.settings.channel_enabled,
    channel_invite_url: props.settings.channel_invite_url ?? '',
    deploy_notifications_enabled: props.settings.deploy_notifications_enabled,
    deploy_chat_id: props.settings.deploy_chat_id ?? '',
});
const testForm = useForm<{ telegram_test?: string }>({});
const formElement = ref<HTMLFormElement>();
const testError = ref<HTMLElement>();
const errorSummary = ref<HTMLElement>();
const saveError = computed(
    () => (form.errors as Record<string, string>).settings,
);

function save() {
    testForm.clearErrors();
    form.put(telegramSettingsRoute().url, {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
        onError: async () => {
            await nextTick();
            const target =
                formElement.value?.querySelector<HTMLElement>(
                    '[aria-invalid="true"]',
                ) ?? errorSummary.value;
            target?.focus();
        },
    });
}

function sendTest() {
    testForm.post(telegramSettingsTestRoute().url, {
        preserveScroll: true,
        onError: async () => {
            await nextTick();
            testError.value?.focus();
        },
    });
}
</script>

<template>
    <AppLayout
        :breadcrumbs="[
            { title: 'Telegram', href: telegramSettingsRoute().url },
        ]"
    >
        <AppPage width="form">
            <PageHeader
                title="Telegram"
                description="Приглашение для новых пользователей и уведомления о деплое."
            />

            <ContentState
                v-if="
                    notice &&
                    !form.isDirty &&
                    !form.hasErrors &&
                    !testForm.hasErrors
                "
                kind="success"
                layout="notice"
                :message="notice"
            />

            <ContentState
                v-if="unavailable"
                kind="error"
                layout="notice"
                message="Сохранённые настройки недоступны. Приглашение и уведомления временно отключены. Проверьте поля и сохраните настройки заново."
            />
            <ContentState
                v-else-if="!configured"
                layout="notice"
                message="Пока используется начальная настройка сервера. Сохраните форму, чтобы управлять Telegram здесь."
            />
            <form ref="formElement" class="space-y-6" @submit.prevent="save">
                <FormSection title="Приглашение в группу или канал">
                    <FormField
                        id="channel-enabled"
                        label="Приглашение после регистрации"
                        :error="form.errors.channel_enabled"
                        v-slot="{ attrs }"
                        class="mb-4"
                    >
                        <label
                            class="flex min-h-12 cursor-pointer items-center gap-3"
                        >
                            <input
                                v-model="form.channel_enabled"
                                v-bind="attrs"
                                name="channel_enabled"
                                type="checkbox"
                                class="size-5 shrink-0 accent-primary"
                            />
                            <span class="text-sm"
                                >Показывать кнопку «Вступить в канал»</span
                            >
                        </label>
                    </FormField>
                    <FormField
                        id="channel-invite-url"
                        label="Ссылка приглашения"
                        help="Кнопка с этой ссылкой придёт пользователю после одобрения регистрации на сайте или в боте. Переключатель отключает приглашение и сохраняет ссылку для последующего включения."
                        :error="form.errors.channel_invite_url"
                        v-slot="{ attrs }"
                    >
                        <Input
                            v-model="form.channel_invite_url"
                            v-bind="attrs"
                            name="channel_invite_url"
                            type="url"
                            placeholder="https://t.me/+…"
                            autocomplete="off"
                            :maxlength="255"
                            :required="form.channel_enabled"
                            class="min-h-12"
                        />
                    </FormField>
                    <p class="mt-4 text-sm text-muted-foreground">
                        Создайте ссылку в Telegram и вставьте её сюда. При
                        замене отзовите старую ссылку в настройках группы или
                        канала — сохранение на сайте не отзывает её в Telegram.
                    </p>
                </FormSection>

                <FormSection title="Уведомления о деплое">
                    <div class="space-y-4">
                        <p class="text-sm text-muted-foreground">
                            Бот отправляет результат деплоя и ссылки на коммит и
                            запуск GitHub Actions в выбранный чат.
                        </p>
                        <ContentState
                            v-if="!botConfigured"
                            kind="error"
                            layout="notice"
                            message="Токен Telegram-бота не настроен. Администратору сервера нужно указать TELEGRAM_TOKEN, после чего можно включить уведомления."
                        />
                        <FormField
                            id="deploy-notifications-enabled"
                            label="Отправка уведомлений"
                            :error="form.errors.deploy_notifications_enabled"
                            v-slot="{ attrs }"
                        >
                            <label
                                class="flex min-h-12 cursor-pointer items-center gap-3"
                            >
                                <input
                                    v-model="form.deploy_notifications_enabled"
                                    v-bind="attrs"
                                    name="deploy_notifications_enabled"
                                    type="checkbox"
                                    class="size-5 shrink-0 accent-primary"
                                />
                                <span class="text-sm"
                                    >Уведомлять об успехе и ошибке деплоя</span
                                >
                            </label>
                        </FormField>
                        <FormField
                            id="deploy-chat-id"
                            label="Чат для уведомлений"
                            help="ID личного чата, ID группы (обычно начинается с -100) или @имя публичного канала. Для личного чата сначала отправьте боту /start; для группы или канала добавьте бота и разрешите отправку сообщений."
                            :error="form.errors.deploy_chat_id"
                            v-slot="{ attrs }"
                        >
                            <Input
                                v-model="form.deploy_chat_id"
                                v-bind="attrs"
                                name="deploy_chat_id"
                                type="text"
                                placeholder="-1001234567890"
                                autocomplete="off"
                                :maxlength="32"
                                class="min-h-12"
                            />
                        </FormField>
                    </div>
                </FormSection>

                <div v-if="form.hasErrors" ref="errorSummary" tabindex="-1">
                    <ContentState
                        kind="error"
                        layout="notice"
                        :message="
                            saveError ??
                            'Настройки не сохранены. Проверьте отмеченные поля.'
                        "
                    />
                </div>
                <FormActions layout="inline">
                    <ActionButton
                        type="submit"
                        :busy="form.processing"
                        :disabled="testForm.processing"
                        busy-label="Сохраняем…"
                        >Сохранить настройки</ActionButton
                    >
                </FormActions>
            </form>

            <FormSection title="Проверка доставки">
                <p class="mb-4 text-sm text-muted-foreground">
                    Отправьте одно тестовое сообщение в сохранённый чат.
                    Проверка доступна и при выключенных уведомлениях о деплое.
                </p>
                <form @submit.prevent="sendTest">
                    <ActionButton
                        type="submit"
                        variant="outline"
                        :busy="testForm.processing"
                        :disabled="
                            form.processing ||
                            form.isDirty ||
                            !botConfigured ||
                            !settings.deploy_chat_id
                        "
                        busy-label="Отправляем…"
                        >Отправить тест</ActionButton
                    >
                </form>
                <p
                    v-if="form.isDirty"
                    class="mt-3 text-sm text-muted-foreground"
                >
                    Сначала сохраните изменения, затем отправьте тест.
                </p>
                <p
                    v-else-if="!settings.deploy_chat_id"
                    class="mt-3 text-sm text-muted-foreground"
                >
                    Укажите и сохраните чат для проверки доставки.
                </p>
                <div
                    v-if="testForm.errors.telegram_test"
                    ref="testError"
                    tabindex="-1"
                    class="mt-4"
                >
                    <ContentState
                        kind="error"
                        layout="notice"
                        :message="testForm.errors.telegram_test"
                    />
                </div>
            </FormSection>
        </AppPage>
    </AppLayout>
</template>
