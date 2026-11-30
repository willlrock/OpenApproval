<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, onUnmounted } from 'vue';
import BackupNavigation from '@/components/BackupNavigation.vue';
import InputError from '@/components/InputError.vue';
import LogsNavigation from '@/components/LogsNavigation.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/AppLayout.vue';
import { logs as logsRoute } from '@/routes';
import { edit as backupsRoute } from '@/routes/backups';
import {
    check as infrastructureCheckRoute,
    edit as infrastructureRoute,
    sentryTest as sentryTestRoute,
} from '@/routes/infrastructure';

type Settings = {
    enabled?: boolean;
    url?: string;
    username?: string;
    repository?: string;
    password_configured?: boolean;
    repository_password_configured?: boolean;
    channel?: string;
    level?: string;
    days?: number;
    slow_request_ms?: number;
    sentry_enabled?: boolean;
    backend_dsn_configured?: boolean;
    frontend_dsn_configured?: boolean;
    request_id?: string | null;
};
const props = defineProps<{
    sentryTestId: string | null;
    section: 'logging' | 'remote';
    settings: Settings;
    unavailable: boolean;
    status: { phase: string; checked_at: string; request_id: string } | null;
}>();
const remote = props.section === 'remote';
const title = remote ? 'Nextcloud / WebDAV' : 'Настройки логов и Sentry';
const endpoint = infrastructureRoute(props.section).url;
const form = useForm({
    enabled: props.settings.enabled ?? false,
    url: props.settings.url ?? '',
    username: props.settings.username ?? '',
    repository: props.settings.repository ?? 'teg-approval-restic-v1',
    password: '',
    repository_password: '',
    channel: props.settings.channel ?? 'daily',
    level: props.settings.level ?? 'warning',
    days: props.settings.days ?? 14,
    slow_request_ms: props.settings.slow_request_ms ?? 2000,
    sentry_enabled: props.settings.sentry_enabled ?? false,
    backend_dsn: '',
    frontend_dsn: '',
});
const action = useForm({ action: 'check' });
const errors = computed(() => form.errors as Record<string, string>);
const pending = computed(
    () =>
        !!props.settings.request_id &&
        (props.settings.request_id !== props.status?.request_id ||
            props.status?.phase === 'running'),
);
const fields = computed(() =>
    remote
        ? [
              {
                  key: 'url',
                  label: 'HTTPS-адрес WebDAV папки',
                  type: 'url',
                  placeholder:
                      'https://cloud.example.org/remote.php/dav/files/user/backups/',
              },
              {
                  key: 'username',
                  label: 'Имя пользователя Nextcloud',
                  type: 'text',
                  placeholder: '',
              },
              {
                  key: 'password',
                  label: 'Пароль приложения Nextcloud',
                  type: 'password',
                  placeholder: props.settings.password_configured
                      ? 'Сохранён. Оставьте пустым, чтобы сохранить'
                      : '',
              },
              {
                  key: 'repository',
                  label: 'Имя папки хранилища restic',
                  type: 'text',
                  placeholder: 'teg-approval-restic-v1',
              },
              {
                  key: 'repository_password',
                  label: 'Пароль шифрования restic',
                  type: 'password',
                  placeholder: props.settings.repository_password_configured
                      ? 'Сохранён. Оставьте пустым, чтобы сохранить'
                      : '',
              },
          ]
        : [
              {
                  key: 'days',
                  label: 'Хранить ежедневные логи, дней',
                  type: 'number',
                  placeholder: '14',
              },
              {
                  key: 'slow_request_ms',
                  label: 'Порог медленного запроса, мс',
                  type: 'number',
                  placeholder: '2000',
              },
              {
                  key: 'backend_dsn',
                  label: 'DSN Sentry для сервера',
                  type: 'password',
                  placeholder: props.settings.backend_dsn_configured
                      ? 'Сохранён. Оставьте пустым, чтобы сохранить'
                      : 'https://key@...ingest.sentry.io/project',
              },
              {
                  key: 'frontend_dsn',
                  label: 'DSN Sentry для браузера',
                  type: 'password',
                  placeholder: props.settings.frontend_dsn_configured
                      ? 'Сохранён. Оставьте пустым, чтобы сохранить'
                      : 'https://key@...ingest.sentry.io/project',
              },
          ],
);
const values = computed(
    () => form as unknown as Record<string, string | number>,
);
function save() {
    form.put(endpoint, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset(
                'password',
                'repository_password',
                'backend_dsn',
                'frontend_dsn',
            );
            form.defaults();
        },
    });
}
function check(kind: string) {
    action.action = kind;
    action.post(infrastructureCheckRoute().url, {
        preserveScroll: true,
        onSuccess: () => {
            started = Date.now();
        },
    });
}
// Poll only while an explicitly requested host check is outstanding.
let started = Date.now();
const timer = setInterval(() => {
    if (pending.value && Date.now() - started < 240000)
        router.reload({ only: ['settings', 'status'] });
}, 5000);
onUnmounted(() => clearInterval(timer));
</script>

<template>
    <AppLayout
        :breadcrumbs="[
            remote
                ? { title: 'Резервные копии', href: backupsRoute().url }
                : { title: 'Логи', href: logsRoute().url },
            { title, href: endpoint },
        ]"
    >
        <AppPage>
            <PageHeader :title="title"
                ><template #description
                    ><p class="max-w-3xl">
                        {{
                            remote
                                ? 'Подключение используется для зашифрованных резервных копий. Укажите пароль приложения Nextcloud и пароль существующего restic-хранилища. Смена пароля здесь не меняет пароль самого хранилища.'
                                : 'Управление журналом приложения и отправкой ошибок в Sentry Cloud. Персональные данные по-прежнему скрываются; трассировка и запись сессий отключены.'
                        }}
                    </p></template
                ></PageHeader
            >
            <BackupNavigation v-if="remote" />
            <LogsNavigation v-else />
            <p
                v-if="unavailable"
                role="alert"
                class="max-w-3xl text-destructive"
            >
                Защищённые настройки недоступны. Проверьте ключ приложения и
                хранилище на сервере. Сохранение заблокировано до восстановления
                файла.
            </p>
            <form class="max-w-3xl space-y-6" @submit.prevent="save">
                <fieldset
                    :disabled="form.processing || unavailable"
                    class="space-y-6 rounded-xl border p-4 md:p-6"
                >
                    <legend class="px-2 font-semibold">
                        Настройки подключения
                    </legend>
                    <!-- The whole row is the label, so the switch has a 44px
                         target like the department and project toggles. -->
                    <Label
                        for="infra-enabled"
                        class="flex min-h-11 cursor-pointer items-center justify-between gap-4 rounded-md focus-within:ring-2 focus-within:ring-ring"
                    >
                        <span>{{
                            remote
                                ? 'Отправлять копии в Nextcloud'
                                : 'Отправлять ошибки в Sentry'
                        }}</span>
                        <Switch
                            v-if="remote"
                            id="infra-enabled"
                            v-model="form.enabled"
                        />
                        <Switch
                            v-else
                            id="infra-enabled"
                            v-model="form.sentry_enabled"
                        />
                    </Label>
                    <template v-if="!remote">
                        <div class="space-y-2">
                            <Label for="log-channel"
                                >Куда записывать логи</Label
                            >
                            <select
                                id="log-channel"
                                v-model="form.channel"
                                class="min-h-11 w-full rounded-md border bg-background px-3"
                            >
                                <option value="daily">
                                    Ежедневные файлы с ротацией
                                </option>
                                <option value="stack">
                                    Файлы и вывод контейнера
                                </option>
                                <option value="stderr">
                                    Вывод контейнера (stderr)
                                </option>
                            </select>
                            <InputError :message="form.errors.channel" />
                        </div>
                        <div class="space-y-2">
                            <Label for="log-level">Минимальный уровень</Label>
                            <select
                                id="log-level"
                                v-model="form.level"
                                class="min-h-11 w-full rounded-md border bg-background px-3"
                            >
                                <option
                                    v-for="level in [
                                        'debug',
                                        'info',
                                        'notice',
                                        'warning',
                                        'error',
                                        'critical',
                                        'alert',
                                        'emergency',
                                    ]"
                                    :key="level"
                                    :value="level"
                                >
                                    {{ level }}
                                </option>
                            </select>
                            <InputError :message="form.errors.level" />
                        </div>
                    </template>
                    <div
                        v-for="field in fields"
                        :key="field.key"
                        class="space-y-2"
                    >
                        <Label :for="`infra-${field.key}`">{{
                            field.label
                        }}</Label>
                        <Input
                            :id="`infra-${field.key}`"
                            v-model="values[field.key]"
                            :type="field.type"
                            :placeholder="field.placeholder"
                            :autocomplete="
                                field.type === 'password'
                                    ? 'new-password'
                                    : 'off'
                            "
                            :aria-invalid="!!errors[field.key]"
                            :aria-describedby="`error-${field.key}`"
                            :min="
                                field.key === 'days'
                                    ? 1
                                    : field.key === 'slow_request_ms'
                                      ? 100
                                      : undefined
                            "
                            :max="
                                field.key === 'days'
                                    ? 365
                                    : field.key === 'slow_request_ms'
                                      ? 120000
                                      : undefined
                            "
                        />
                        <InputError
                            :id="`error-${field.key}`"
                            :message="errors[field.key]"
                        />
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{
                            remote
                                ? 'Используйте отдельную папку. Проверка выполняется сервером примерно в течение минуты, даже если ежедневные копии выключены. Отключение отправки не удаляет имеющиеся копии.'
                                : 'Новые запросы и следующие задания очереди применят настройки автоматически. Браузер получит новый DSN после перезагрузки страницы. Срок хранения файлов применяется при следующей записи; логи Docker хранятся по политике Docker.'
                        }}
                    </p>
                </fieldset>
                <InputError
                    :message="
                        errors.settings ||
                        (action.errors as Record<string, string>).settings
                    "
                />
                <div class="flex flex-wrap items-center gap-4">
                    <Button
                        type="submit"
                        :disabled="form.processing || unavailable"
                        >{{
                            form.processing
                                ? 'Сохранение…'
                                : 'Сохранить настройки'
                        }}</Button
                    >
                    <p
                        v-if="form.recentlySuccessful"
                        role="status"
                        class="text-sm"
                    >
                        Настройки сохранены.
                    </p>
                </div>
            </form>
            <section
                v-if="!remote"
                class="max-w-3xl space-y-4 rounded-xl border p-4 md:p-6"
                aria-label="Проверка Sentry"
            >
                <h2 class="font-semibold">Проверка Sentry</h2>
                <p class="text-sm text-muted-foreground">
                    Отправляет тестовую серверную ошибку. После отправки
                    проверьте событие в Sentry и доставку письма по вашим
                    правилам оповещений.
                </p>
                <Button
                    variant="outline"
                    :disabled="action.processing || form.isDirty || unavailable"
                    @click="
                        action.post(sentryTestRoute().url, {
                            preserveScroll: true,
                        })
                    "
                    >Отправить тестовую ошибку</Button
                >
                <InputError
                    :message="
                        (action.errors as Record<string, string>).settings
                    "
                />
                <p v-if="sentryTestId" role="status" class="text-sm break-all">
                    SDK выполнил отправку. ID события: {{ sentryTestId }}.
                    Появление в Sentry и email проверьте отдельно.
                </p>
            </section>
            <section
                v-if="remote"
                class="max-w-3xl space-y-4 rounded-xl border p-4 md:p-6"
                aria-label="Проверка Nextcloud"
            >
                <h2 class="font-semibold">Проверка хранилища</h2>
                <p role="status" class="text-sm">
                    {{
                        pending
                            ? 'Ожидание проверки сервером. Если результат не появляется несколько минут, проверьте работу таймера резервных копий.'
                            : status?.phase === 'ready'
                              ? 'Подключение и доступ к зашифрованному restic-хранилищу проверены.'
                              : status?.phase === 'failed'
                                ? 'Проверка не пройдена. Проверьте адрес, доступы и пароль шифрования; убедитесь, что хранилище существует.'
                                : 'Текущее подключение ещё не проверено.'
                    }}
                </p>
                <p
                    v-if="status?.checked_at"
                    class="text-sm text-muted-foreground"
                >
                    Последняя проверка:
                    {{ new Date(status.checked_at).toLocaleString('ru-RU') }}
                </p>
                <Button
                    :disabled="
                        action.processing ||
                        pending ||
                        form.isDirty ||
                        !settings.url ||
                        unavailable
                    "
                    variant="outline"
                    @click="check('check')"
                    >Проверить подключение</Button
                >
                <details>
                    <summary class="min-h-11 cursor-pointer py-3 text-sm">
                        Первоначальное создание хранилища
                    </summary>
                    <p class="mb-4 text-sm text-muted-foreground">
                        Только для новой пустой папки: создаёт зашифрованное
                        хранилище с указанным паролем. Сохраните пароль отдельно
                        для восстановления. Существующее хранилище эта операция
                        не заменит.
                    </p>
                    <Button
                        :disabled="
                            action.processing ||
                            pending ||
                            form.isDirty ||
                            !settings.url ||
                            unavailable
                        "
                        variant="outline"
                        @click="check('initialize')"
                        >Создать новое хранилище</Button
                    >
                </details>
                <p v-if="form.isDirty" class="text-sm text-muted-foreground">
                    Сначала сохраните изменения.
                </p>
            </section>
        </AppPage>
    </AppLayout>
</template>
