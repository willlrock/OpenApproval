<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import BackupNavigation from '@/components/BackupNavigation.vue';
import InputError from '@/components/InputError.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/AppLayout.vue';
import { edit as backupsRoute } from '@/routes/backups';

interface Settings {
    daily_enabled: boolean;
    daily_time: string;
    keep_daily: number;
    keep_deploy: number;
    min_free_mb: number;
    online_attempts: number;
    keep_local?: number;
    keep_offsite?: number;
}

const props = defineProps<{
    settings: Settings;
    configured: boolean;
    unavailable: boolean;
    timezone: string;
    editable: boolean;
    driver: string;
    scheduler: {
        phase: string;
        checked_at: string;
        last_success_at?: string;
        last_local_success_at?: string | null;
        last_offsite_success_at?: string | null;
        offsite_enabled?: boolean;
        stale: boolean;
        settings_applied: boolean;
    } | null;
}>();
const form = useForm({ ...props.settings });
const docker = computed(() => props.driver === 'docker');
const schedulerTime = computed(() =>
    props.scheduler
        ? new Date(props.scheduler.checked_at).toLocaleString('ru-RU', {
              timeZone: props.timezone,
          })
        : null,
);
function backupAge(value?: string | null): string {
    const timestamp = value ? Date.parse(value) : NaN;
    if (!Number.isFinite(timestamp)) return 'данных об успешной копии пока нет';
    const elapsed = Math.max(0, Date.now() - timestamp);
    const format = new Intl.RelativeTimeFormat('ru-RU', { numeric: 'auto' });
    const date = new Date(timestamp).toLocaleString('ru-RU', {
        timeZone: props.timezone,
    });
    const age =
        elapsed >= 86400000
            ? format.format(-Math.floor(elapsed / 86400000), 'day')
            : elapsed >= 3600000
              ? format.format(-Math.floor(elapsed / 3600000), 'hour')
              : format.format(-Math.floor(elapsed / 60000), 'minute');
    return `${date} (${age})`;
}
const saveError = computed(
    () => (form.errors as Record<string, string>).settings,
);
function save() {
    form.clearErrors();
    form.put(backupsRoute().url, { preserveScroll: true });
}
</script>

<template>
    <AppLayout
        :breadcrumbs="[{ title: 'Резервные копии', href: backupsRoute().url }]"
    >
        <AppPage>
            <PageHeader title="Резервные копии"
                ><template #description
                    ><p class="max-w-3xl">
                        Настройте автоматическое копирование базы данных и
                        закрытых файлов сайта. Раздел доступен только
                        суперадминистраторам.
                    </p></template
                ></PageHeader
            >

            <BackupNavigation />

            <p
                v-if="docker"
                role="status"
                class="max-w-3xl rounded-xl border p-4 text-sm text-muted-foreground"
            >
                <template v-if="!scheduler"
                    >Ожидается первое подтверждение настроек от
                    сервера.</template
                >
                <template v-else>
                    Последняя проверка расписания: {{ schedulerTime }} ({{
                        timezone
                    }}).
                    <span v-if="scheduler.stale" class="text-destructive"
                        >Сервер давно не подтверждал работу расписания.
                        Обратитесь к администратору сервера.</span
                    >
                    <span v-else-if="!scheduler.settings_applied"
                        >Новые настройки ожидают следующей проверки
                        сервера.</span
                    >
                    <span v-else>Сервер подтвердил текущие настройки.</span>
                    <span v-if="scheduler.phase === 'running'"
                        >Создаётся резервная копия.</span
                    >
                    <span
                        v-if="scheduler.phase === 'failed'"
                        class="text-destructive"
                        >Последняя операция завершилась ошибкой. Сервер повторит
                        попытку.</span
                    >
                    <span v-if="scheduler.offsite_enabled === false"
                        >Nextcloud ещё не подключён. Копии сохраняются на
                        сервере.</span
                    >
                    <span class="mt-2 block">
                        Последняя локальная копия —
                        {{
                            backupAge(
                                scheduler.last_local_success_at ??
                                    scheduler.last_success_at,
                            )
                        }}.
                    </span>
                    <span v-if="scheduler.offsite_enabled" class="block">
                        Последняя удалённая копия —
                        {{ backupAge(scheduler.last_offsite_success_at) }}.
                    </span>
                </template>
            </p>
            <p
                v-if="!editable"
                role="status"
                class="max-w-3xl rounded-xl border p-4 text-sm text-muted-foreground"
            >
                Резервным копированием управляет серверный планировщик.
                Изменение расписания и сроков хранения через сайт недоступно.
                Обратитесь к администратору сервера.
            </p>
            <p
                v-else-if="unavailable"
                role="alert"
                class="max-w-3xl rounded-xl border border-destructive p-4 text-sm"
            >
                Сохранённые настройки повреждены или недоступны. Бекапы не
                смогут использовать их. Показаны стандартные значения: проверьте
                их и сохраните настройки заново.
            </p>
            <p
                v-else-if="!configured"
                role="status"
                class="max-w-3xl rounded-xl border p-4 text-sm text-muted-foreground"
            >
                Настройки в сайте ещё не сохранены. Пока действуют серверное
                расписание по умолчанию (02:30) и стандартные параметры
                хранения. Сохраните форму, чтобы применять выбранные здесь
                значения.
            </p>

            <form
                v-if="editable"
                class="max-w-3xl space-y-6"
                @submit.prevent="save"
            >
                <fieldset
                    :disabled="form.processing"
                    class="space-y-6 rounded-xl border p-4 md:p-6"
                >
                    <legend class="px-2 font-semibold">Расписание</legend>
                    <div class="flex items-start justify-between gap-4">
                        <div class="space-y-2">
                            <Label
                                for="daily-enabled"
                                class="inline-flex min-h-11 cursor-pointer items-center"
                                >Ежедневные копии</Label
                            >
                            <p
                                id="daily-enabled-help"
                                class="text-sm text-muted-foreground"
                            >
                                Отключение расписания не влияет на обязательные
                                копии перед обновлением сайта.
                            </p>
                            <InputError :message="form.errors.daily_enabled" />
                        </div>
                        <Switch
                            id="daily-enabled"
                            v-model="form.daily_enabled"
                            aria-describedby="daily-enabled-help"
                        />
                    </div>
                    <div class="space-y-2">
                        <Label for="daily-time">Время копирования</Label>
                        <Input
                            id="daily-time"
                            v-model="form.daily_time"
                            type="time"
                            required
                            class="max-w-48"
                            :aria-invalid="!!form.errors.daily_time"
                            aria-describedby="daily-time-help daily-time-error"
                        />
                        <p
                            id="daily-time-help"
                            class="text-sm text-muted-foreground"
                        >
                            Часовой пояс: {{ timezone }}. Если сервер был
                            выключен, копия будет создана после запуска. При
                            изменении времени повторная копия в тот же день не
                            создаётся.
                        </p>
                        <InputError
                            id="daily-time-error"
                            :message="form.errors.daily_time"
                        />
                    </div>
                </fieldset>

                <fieldset
                    :disabled="form.processing"
                    class="space-y-6 rounded-xl border p-4 md:p-6"
                >
                    <legend class="px-2 font-semibold">Хранение копий</legend>
                    <div class="grid gap-6 sm:grid-cols-2">
                        <div v-if="!docker" class="space-y-2">
                            <Label for="keep-daily">Ежедневных копий</Label>
                            <Input
                                id="keep-daily"
                                v-model="form.keep_daily"
                                type="number"
                                min="1"
                                max="3650"
                                step="1"
                                required
                                :aria-invalid="!!form.errors.keep_daily"
                                aria-describedby="keep-daily-error"
                            />
                            <InputError
                                id="keep-daily-error"
                                :message="form.errors.keep_daily"
                            />
                        </div>
                        <div v-if="!docker" class="space-y-2">
                            <Label for="keep-deploy"
                                >Копий перед обновлением</Label
                            >
                            <Input
                                id="keep-deploy"
                                v-model="form.keep_deploy"
                                type="number"
                                min="1"
                                max="1000"
                                step="1"
                                required
                                :aria-invalid="!!form.errors.keep_deploy"
                                aria-describedby="keep-deploy-error"
                            />
                            <InputError
                                id="keep-deploy-error"
                                :message="form.errors.keep_deploy"
                            />
                        </div>
                        <div v-if="docker" class="space-y-2">
                            <Label for="keep-local">Копий на сервере</Label>
                            <Input
                                id="keep-local"
                                v-model="form.keep_local"
                                type="number"
                                min="1"
                                max="3650"
                                required
                                aria-describedby="keep-local-error"
                                :aria-invalid="!!form.errors.keep_local"
                            />
                            <InputError
                                id="keep-local-error"
                                :message="form.errors.keep_local"
                            />
                        </div>
                        <div v-if="docker" class="space-y-2">
                            <Label for="keep-offsite">Копий в Nextcloud</Label>
                            <Input
                                id="keep-offsite"
                                v-model="form.keep_offsite"
                                type="number"
                                min="1"
                                max="3650"
                                required
                                aria-describedby="keep-offsite-error"
                                :aria-invalid="!!form.errors.keep_offsite"
                            />
                            <InputError
                                id="keep-offsite-error"
                                :message="form.errors.keep_offsite"
                            />
                        </div>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        Старые проверенные копии сверх лимита удаляются после
                        {{
                            docker
                                ? 'успешной отправки в Nextcloud и проверки копии'
                                : 'успешного бекапа'
                        }}. Уменьшение лимита сократит историю восстановления
                        при следующем запуске.
                    </p>
                </fieldset>

                <details
                    :open="
                        !!(
                            form.errors.min_free_mb ||
                            form.errors.online_attempts
                        )
                    "
                    class="rounded-xl border p-4 md:p-6"
                >
                    <summary class="cursor-pointer font-semibold">
                        Дополнительные настройки
                    </summary>
                    <fieldset
                        :disabled="form.processing"
                        class="mt-6 space-y-6"
                    >
                        <div class="space-y-2">
                            <Label for="min-free"
                                >Резерв свободного места, МБ</Label
                            >
                            <Input
                                id="min-free"
                                v-model="form.min_free_mb"
                                type="number"
                                min="1"
                                max="1048576"
                                step="1"
                                required
                                :aria-invalid="!!form.errors.min_free_mb"
                                aria-describedby="min-free-help min-free-error"
                            />
                            <p
                                id="min-free-help"
                                class="text-sm text-muted-foreground"
                            >
                                Помимо места для новой копии. При нехватке места
                                бекап завершится ошибкой, сайт продолжит
                                работать.
                            </p>
                            <InputError
                                id="min-free-error"
                                :message="form.errors.min_free_mb"
                            />
                        </div>
                        <div class="space-y-2">
                            <Label for="attempts"
                                >Попыток создания согласованной копии</Label
                            >
                            <Input
                                id="attempts"
                                v-model="form.online_attempts"
                                type="number"
                                min="1"
                                max="10"
                                step="1"
                                required
                                :aria-invalid="!!form.errors.online_attempts"
                                aria-describedby="attempts-help attempts-error"
                            />
                            <p
                                id="attempts-help"
                                class="text-sm text-muted-foreground"
                            >
                                От 1 до 10. Если файлы меняются во время бекапа,
                                система повторяет попытку без остановки сайта.
                            </p>
                            <InputError
                                id="attempts-error"
                                :message="form.errors.online_attempts"
                            />
                        </div>
                    </fieldset>
                </details>

                <p
                    v-if="form.hasErrors"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{
                        saveError ||
                        'Не удалось сохранить настройки. Проверьте значения полей, включая дополнительные настройки.'
                    }}
                </p>
                <div class="flex flex-wrap items-center gap-4">
                    <Button type="submit" :disabled="form.processing">
                        {{
                            form.processing
                                ? 'Сохранение…'
                                : 'Сохранить настройки'
                        }}
                    </Button>
                    <p
                        v-if="form.recentlySuccessful"
                        role="status"
                        class="text-sm text-muted-foreground"
                    >
                        {{
                            docker && (!scheduler || scheduler.stale)
                                ? 'Настройки сохранены. Ожидается подтверждение от сервера.'
                                : 'Настройки сохранены и применятся при следующей проверке расписания.'
                        }}
                    </p>
                </div>
            </form>
        </AppPage>
    </AppLayout>
</template>
