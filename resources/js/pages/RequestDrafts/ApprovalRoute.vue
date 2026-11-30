<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { ArrowUp, ArrowDown, Trash2, Plus, Check } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormActions from '@/components/patterns/FormActions.vue';
import FormField from '@/components/patterns/FormField.vue';
import FormSection from '@/components/patterns/FormSection.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import AppLayout from '@/layouts/AppLayout.vue';
import { detail as requestDetailRoute } from '@/routes/requests';
import {
    edit as approvalRouteEditRoute,
    save as approvalRouteSaveRoute,
    submit as approvalRouteSubmitRoute,
} from '@/routes/requests/approval-route';

interface RecoveryRequest {
    id: number;
    name: string;
    revision: number;
    sequence: number;
    unavailable: { id: number; name: string }[];
    route: { id: number; name: string; status: string; unavailable: boolean }[];
    draft: { approvers: number[] } | null;
    eligible: { id: number; full_name: string }[];
}
const props = defineProps<{ request: RecoveryRequest }>();
const form = useForm({
    revision: props.request.revision,
    sequence: props.request.sequence,
    approvers: [
        ...(props.request.draft?.approvers ??
            props.request.route.map((p) => p.id)),
    ],
});
const submit = useForm({
    revision: props.request.revision,
    sequence: props.request.sequence,
});
const selected = ref<number | null>(null);
const errorSummary = ref<HTMLElement>();
const errors = computed(() => ({ ...form.errors, ...submit.errors }));
const busy = computed(() => form.processing || submit.processing);
const dirty = computed(
    () =>
        JSON.stringify(form.approvers) !==
        JSON.stringify(
            props.request.draft?.approvers ??
                props.request.route.map((p) => p.id),
        ),
);
const routeChanged = computed(
    () =>
        form.revision !== props.request.revision ||
        form.sequence !== props.request.sequence,
);
const available = computed(() =>
    props.request.eligible.filter((p) => !form.approvers.includes(p.id)),
);
const unavailableIds = computed(() => form.approvers.filter(unavailable));
const routeReady = computed(
    () => form.approvers.length > 0 && unavailableIds.value.length === 0,
);
const needsSave = computed(() => !props.request.draft || dirty.value);
const step = computed(() => (!routeReady.value ? 1 : needsSave.value ? 2 : 3));
const sendHint = computed(() => {
    if (!form.approvers.length) return 'Добавьте хотя бы одного согласующего.';
    if (unavailableIds.value.length)
        return 'Замените или удалите недоступных участников.';
    if (!props.request.draft || dirty.value)
        return 'Сначала сохраните новый маршрут. После этого станет доступна отправка.';
    return 'Маршрут сохранён. Отправьте заявку, чтобы возобновить согласование.';
});
watch(
    errors,
    async (value) => {
        if (!Object.keys(value).length) return;
        await nextTick();
        errorSummary.value?.focus();
    },
    { deep: true },
);
function person(id: number): string {
    return (
        props.request.eligible.find((p) => p.id === id)?.full_name ??
        props.request.route.find((p) => p.id === id)?.name ??
        `#${id}`
    );
}
function unavailable(id: number): boolean {
    return !props.request.eligible.some((p) => p.id === id);
}
function move(index: number, offset: number) {
    if (busy.value) return;
    const ids = [...form.approvers];
    [ids[index], ids[index + offset]] = [ids[index + offset], ids[index]];
    form.approvers = ids;
}
function add() {
    if (busy.value || !selected.value || form.approvers.length >= 30) return;
    form.approvers.push(selected.value);
    selected.value = null;
}
function save() {
    if (busy.value || routeChanged.value || !routeReady.value) return;
    submit.clearErrors();
    form.put(approvalRouteSaveRoute(props.request.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.revision = props.request.revision;
            form.sequence = props.request.sequence;
        },
    });
}
function resubmit() {
    if (
        busy.value ||
        routeChanged.value ||
        needsSave.value ||
        !routeReady.value
    )
        return;
    form.clearErrors();
    submit.sequence = props.request.sequence;
    submit.post(approvalRouteSubmitRoute(props.request.id).url);
}
const leaveQuestion = () =>
    dirty.value
        ? 'Есть несохранённые изменения маршрута. Уйти со страницы?'
        : null;
useLeaveGuard(leaveQuestion, { getOnly: true });
</script>

<template>
    <AppLayout
        :breadcrumbs="[
            {
                title: 'Заявка #' + request.id,
                href: requestDetailRoute(request.id).url,
            },
            {
                title: 'Изменить согласующих',
                href: approvalRouteEditRoute(request.id).url,
            },
        ]"
    >
        <AppPage width="form" class="[overflow-wrap:anywhere]">
            <Link
                :href="requestDetailRoute(request.id).url"
                class="inline-flex min-h-11 items-center text-sm underline underline-offset-4"
                >← К заявке #{{ request.id }}</Link
            >
            <PageHeader
                title="Изменить согласующих"
                :description="request.name"
                class="[&_p]:break-words"
            />
            <ContentState
                v-if="routeChanged"
                kind="error"
                layout="notice"
                message="Маршрут изменился. Сверьте свои правки и откройте редактор заново."
            />
            <div
                role="status"
                class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100"
            >
                <p class="font-semibold">Согласование приостановлено</p>
                <p
                    v-for="p in request.unavailable"
                    :key="p.id"
                    class="break-words"
                >
                    {{ p.name }} больше не может участвовать в согласовании.
                </p>
                <p>
                    Повторное согласование начнётся с первого уровня. Прежние
                    решения и подписи останутся в истории. Позиции, документы,
                    сроки и платежи сохранятся.
                </p>
            </div>
            <ol
                aria-label="Шаги изменения маршрута"
                class="grid gap-3 sm:grid-cols-3"
            >
                <li
                    v-for="(title, index) in [
                        'Заменить участников',
                        'Сохранить маршрут',
                        'Отправить повторно',
                    ]"
                    :key="title"
                    :aria-current="step === index + 1 ? 'step' : undefined"
                    class="flex items-center gap-3 rounded-lg border p-3 text-sm"
                    :class="
                        step === index + 1
                            ? 'border-primary bg-primary/5 font-medium'
                            : 'text-muted-foreground'
                    "
                >
                    <span
                        class="flex size-8 shrink-0 items-center justify-center rounded-full"
                        :class="
                            step > index + 1
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200'
                                : 'bg-muted'
                        "
                    >
                        <Check
                            v-if="step > index + 1"
                            class="size-4"
                            aria-hidden="true"
                        /><template v-else>{{ index + 1 }}</template> </span
                    ><span
                        >{{ title
                        }}<span v-if="step > index + 1" class="sr-only">
                            — выполнено</span
                        ></span
                    >
                </li>
            </ol>
            <div
                v-if="Object.keys(errors).length"
                ref="errorSummary"
                tabindex="-1"
                role="alert"
                class="rounded-lg border border-destructive/30 p-4 text-sm text-destructive"
            >
                <p class="font-medium">Не удалось выполнить действие:</p>
                <ul class="mt-2 list-inside list-disc">
                    <li v-for="(error, key) in errors" :key="key">
                        {{ error }}
                    </li>
                </ul>
            </div>
            <FormSection title="Новый маршрут">
                <form class="space-y-4" @submit.prevent="save">
                    <p class="text-sm text-muted-foreground">
                        Согласование идёт сверху вниз. Можно добавить до 30
                        участников.
                    </p>
                    <ContentState
                        v-if="!form.approvers.length"
                        layout="notice"
                        message="Маршрут пока пуст. Добавьте первого согласующего ниже."
                    />
                    <ol class="space-y-3" aria-label="Порядок согласования">
                        <li
                            v-for="(id, i) in form.approvers"
                            :key="id"
                            class="flex flex-wrap items-center gap-3 rounded-lg border p-3"
                            :class="unavailable(id) && 'border-destructive/40'"
                        >
                            <span
                                class="min-w-0 grow basis-full text-sm break-words sm:basis-40"
                                >{{ i + 1 }}. {{ person(id)
                                }}<strong
                                    v-if="unavailable(id)"
                                    class="mt-1 block text-destructive"
                                    >Недоступен — замените или удалите</strong
                                ></span
                            >
                            <div class="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="size-11"
                                    :disabled="busy || i === 0"
                                    :aria-label="`Поднять ${person(id)}`"
                                    @click="move(i, -1)"
                                    ><ArrowUp class="size-4"
                                /></Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="size-11"
                                    :disabled="
                                        busy || i === form.approvers.length - 1
                                    "
                                    :aria-label="`Опустить ${person(id)}`"
                                    @click="move(i, 1)"
                                    ><ArrowDown class="size-4"
                                /></Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="min-h-11"
                                    :disabled="busy"
                                    :aria-label="`Удалить ${person(id)}`"
                                    @click="form.approvers.splice(i, 1)"
                                    ><Trash2 class="size-4" />Удалить</Button
                                >
                            </div>
                        </li>
                    </ol>
                    <FormField
                        id="new-approver"
                        label="Добавить согласующего"
                        v-slot="{ attrs }"
                    >
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <select
                                v-model="selected"
                                v-bind="attrs"
                                :disabled="
                                    busy ||
                                    !available.length ||
                                    form.approvers.length >= 30
                                "
                                class="min-h-11 min-w-0 flex-1 rounded-md border bg-background px-3 text-sm focus-visible:outline-2 focus-visible:outline-ring"
                            >
                                <option :value="null">
                                    Выберите сотрудника
                                </option>
                                <option
                                    v-for="p in available"
                                    :key="p.id"
                                    :value="p.id"
                                >
                                    {{ p.full_name }}
                                </option>
                            </select>
                            <ActionButton
                                type="button"
                                variant="outline"
                                density="toolbar"
                                :disabled="
                                    busy ||
                                    !selected ||
                                    form.approvers.length >= 30
                                "
                                @click="add"
                                ><Plus class="size-4" />Добавить</ActionButton
                            >
                        </div>
                    </FormField>
                    <p
                        v-if="!available.length"
                        class="text-sm text-muted-foreground"
                    >
                        Других доступных согласующих нет.
                    </p>
                    <p
                        v-if="form.approvers.length >= 30"
                        class="text-sm text-muted-foreground"
                    >
                        Достигнут предел: 30 согласующих.
                    </p>
                    <p
                        v-if="unavailableIds.length"
                        id="route-save-hint"
                        class="text-sm text-destructive"
                    >
                        Перед сохранением замените или удалите недоступных
                        участников.
                    </p>
                    <FormActions layout="inline">
                        <ActionButton
                            type="submit"
                            :busy="form.processing"
                            :disabled="
                                submit.processing ||
                                routeChanged ||
                                !routeReady ||
                                !needsSave
                            "
                            :aria-describedby="
                                unavailableIds.length
                                    ? 'route-save-hint'
                                    : undefined
                            "
                            busy-label="Сохраняем маршрут…"
                            >Сохранить маршрут</ActionButton
                        >
                    </FormActions>
                </form>
            </FormSection>
            <FormSection title="Повторное согласование">
                <p
                    id="route-send-hint"
                    role="status"
                    class="mb-4 text-sm text-muted-foreground"
                >
                    {{ sendHint }}
                </p>
                <ActionButton
                    class="w-full sm:w-auto"
                    :busy="submit.processing"
                    :disabled="
                        !request.draft ||
                        dirty ||
                        routeChanged ||
                        form.processing ||
                        !routeReady
                    "
                    aria-describedby="route-send-hint"
                    busy-label="Отправляем…"
                    @click="resubmit"
                    >Отправить на повторное согласование</ActionButton
                >
            </FormSection>
            <details class="rounded-xl border p-4">
                <summary class="cursor-pointer py-2 text-sm font-medium">
                    Прежний маршрут и решения
                </summary>
                <ol class="mt-3 list-inside list-decimal space-y-3 text-sm">
                    <li
                        v-for="p in request.route"
                        :key="p.id"
                        class="break-words"
                    >
                        {{ p.name }} —
                        {{
                            p.status === 'approved'
                                ? 'Согласовано'
                                : p.status === 'rejected'
                                  ? 'Отклонено'
                                  : 'Ожидает'
                        }}<strong v-if="p.unavailable" class="text-destructive">
                            · Недоступен</strong
                        >
                    </li>
                </ol>
            </details>
        </AppPage>
    </AppLayout>
</template>
