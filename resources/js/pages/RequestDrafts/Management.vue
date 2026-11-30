<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowUp, ArrowDown } from 'lucide-vue-next';
import {
    ref,
    computed,
    watch,
    onBeforeUnmount,
    onMounted,
    nextTick,
} from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormDialog from '@/components/patterns/FormDialog.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import AppLayout from '@/layouts/AppLayout.vue';
import { sendJson } from '@/lib/http';
import { approverLabel } from '@/lib/utils';
import {
    preview as managementPreviewRoute,
    template as managementTemplateRoute,
} from '@/routes/management-drafts';
import {
    index as requestDraftsRoute,
    removeFile as requestDraftRemoveFileRoute,
    submit as requestDraftSubmitRoute,
    update as requestDraftUpdateRoute,
    upload as requestDraftUploadRoute,
} from '@/routes/request-drafts';
const props = defineProps<{
    draft: any;
    files: any[];
    projects: any[];
    signers: Record<string, any[]>;
}>();
const payload = ref(JSON.parse(JSON.stringify(props.draft.payload)));
const backupKey = `management-draft:${usePage().props.auth.user.id}:${props.draft.id}`;
const backup = ref<{
    payload: Record<string, unknown>;
    version: number;
} | null>(null);
const version = ref(props.draft.version),
    files = ref(props.files),
    busy = ref(false),
    dirty = ref(false),
    conflict = ref(false);
const errors = ref<string[]>([]),
    status = ref('Сохранено');
const errorSummary = ref<HTMLElement>();
const pendingAction = ref('');
const signerSearch = ref('');
const previewUrl = ref(
    props.draft.preview_version === props.draft.version
        ? managementPreviewRoute(props.draft.id).url
        : '',
);
const confirmed = ref(false);
const fileTarget = ref<{ id: number; name: string } | null>(null);
const deleteErrors = computed(() =>
    Object.fromEntries(
        errors.value.map((message, index) => [String(index), message]),
    ),
);
const available = computed(
    () => props.signers[String(payload.value.project_id)] || [],
);
const filteredSigners = computed(() =>
    available.value.filter((person) =>
        approverLabel(person)
            .toLocaleLowerCase('ru')
            .includes(signerSearch.value.trim().toLocaleLowerCase('ru')),
    ),
);
function signerName(id: number): string {
    return approverLabel(
        available.value.find((person) => person.id === id),
        'Недоступный подписант',
    );
}
watch(errors, async (messages) => {
    if (!messages.length || fileTarget.value) return;
    await nextTick();
    errorSummary.value?.focus();
});
let timer: ReturnType<typeof setTimeout>,
    queue = Promise.resolve(),
    completed = false;
function clearBackup() {
    backup.value = null;
    try {
        sessionStorage.removeItem(backupKey);
    } catch {}
}
function storeBackup() {
    try {
        sessionStorage.setItem(
            backupKey,
            JSON.stringify({ payload: payload.value, version: version.value }),
        );
    } catch {}
}
function restoreBackup() {
    if (!backup.value || busy.value || conflict.value) return;
    payload.value = backup.value.payload;
    backup.value = null;
}
async function api(url: string, method: string, body: any) {
    let response: Response;
    let result: any;
    try {
        ({ response, data: result } = await sendJson(url, method, body));
    } catch (error) {
        errors.value = [
            'Нет связи с сервером. Проверьте подключение и повторите сохранение. Введённые данные остаются в форме.',
        ];
        throw error;
    }
    if (result === null) {
        errors.value = [
            'Сервер вернул неожиданный ответ. Повторите сохранение. Введённые данные остаются в форме.',
        ];
        throw new Error('invalid response');
    }
    if (!response.ok) {
        if (response.status === 409) conflict.value = true;
        errors.value = result.errors
            ? (Object.values(result.errors).flat() as string[])
            : [result.message || 'Ошибка сохранения'];
        throw new Error('request failed');
    }
    return result;
}
async function save() {
    if (conflict.value) throw new Error('conflict');
    queue = queue
        .catch(() => {})
        .then(async () => {
            while (dirty.value) {
                const snapshot = JSON.stringify(payload.value);
                status.value = 'Сохраняем…';
                const result = await api(
                    requestDraftUpdateRoute(props.draft.id).url,
                    'PUT',
                    {
                        version: version.value,
                        payload: JSON.parse(snapshot),
                    },
                );
                version.value = result.version;
                dirty.value = snapshot !== JSON.stringify(payload.value);
                if (dirty.value) storeBackup();
                else clearBackup();
                status.value = dirty.value ? 'Есть изменения' : 'Сохранено';
                errors.value = [];
            }
        });
    return queue;
}
watch(
    payload,
    () => {
        dirty.value = true;
        storeBackup();
        previewUrl.value = '';
        confirmed.value = false;
        clearTimeout(timer);
        timer = setTimeout(
            () =>
                save().catch(
                    () =>
                        (status.value = 'Не сохранено — повторите сохранение'),
                ),
            800,
        );
    },
    { deep: true },
);
async function action(fn: () => Promise<void>, kind = 'save') {
    if (busy.value || conflict.value) return;
    busy.value = true;
    pendingAction.value = kind;
    errors.value = [];
    try {
        await save();
        await fn();
    } catch {
        status.value = conflict.value
            ? 'Черновик изменён в другой вкладке. Обновите страницу.'
            : 'Не удалось выполнить действие. Проверьте ошибки.';
    } finally {
        busy.value = false;
        pendingAction.value = '';
    }
}
async function upload(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file || busy.value || conflict.value) return;
    await action(async () => {
        const data = new FormData();
        data.append('version', String(version.value));
        data.append('file', file);
        const result = await api(
            requestDraftUploadRoute(props.draft.id).url,
            'POST',
            data,
        );
        version.value = result.version;
        files.value = result.files;
        payload.value.source_file_id = result.uploaded_file_id;
        await save();
    }, 'upload');
}
function openRemoveFile(file: { id: number; name: string }) {
    if (busy.value || conflict.value) return;
    errors.value = [];
    fileTarget.value = file;
}
async function removeFile() {
    if (!fileTarget.value || busy.value || conflict.value) return;
    const id = fileTarget.value.id;
    await action(async () => {
        const result = await api(
            requestDraftRemoveFileRoute({ id: props.draft.id, fileId: id }).url,
            'DELETE',
            {
                version: version.value,
            },
        );
        version.value = result.version;
        files.value = result.files;
        if (Number(payload.value.source_file_id) === id)
            payload.value.source_file_id = '';
        previewUrl.value = '';
        confirmed.value = false;
        await save();
        fileTarget.value = null;
    }, 'delete');
}
async function preview() {
    await action(async () => {
        const result = await api(
            managementPreviewRoute(props.draft.id).url,
            'POST',
            { version: version.value },
        );
        previewUrl.value = result.url;
        confirmed.value = false;
    }, 'preview');
}
async function submit() {
    if (!confirmed.value || !previewUrl.value) return;
    await action(async () => {
        const result = await api(
            requestDraftSubmitRoute(props.draft.id).url,
            'POST',
            {
                version: version.value,
            },
        );
        completed = true;
        clearBackup();
        router.visit(result.url);
    }, 'submit');
}
function move(index: number, delta: number) {
    const ids = payload.value.approvers;
    const target = index + delta;
    if (target >= 0 && target < ids.length)
        [ids[index], ids[target]] = [ids[target], ids[index]];
}
const leaveQuestion = () =>
    completed || !(dirty.value || pendingAction.value === 'submit')
        ? null
        : pendingAction.value === 'submit'
          ? 'Документ ещё отправляется. Уйти со страницы?'
          : 'Есть несохранённые изменения. Уйти?';
useLeaveGuard(leaveQuestion);
onMounted(() => {
    try {
        const saved = JSON.parse(sessionStorage.getItem(backupKey) ?? 'null');
        if (
            saved?.payload?.type === 'management_document' &&
            Array.isArray(saved.payload.approvers) &&
            Number.isInteger(saved.version) &&
            JSON.stringify(saved.payload) !== JSON.stringify(payload.value)
        ) {
            backup.value = saved;
        }
    } catch {}
});
onBeforeUnmount(() => clearTimeout(timer));
</script>
<template>
    <Head title="Черновик документа" /><AppLayout
        ><AppPage width="form">
            <header class="flex flex-wrap justify-between gap-4">
                <h1 class="text-2xl font-semibold">Приказ / постановление</h1>
                <span role="status" class="text-sm">{{ status }}</span>
            </header>
            <p>
                Черновик сохраняется автоматически. Изменение любого поля
                требует нового предпросмотра.
            </p>
            <ContentState v-if="backup" kind="error" layout="notice">
                <p>В этой вкладке остались несохранённые поля черновика.</p>
                <p v-if="backup.version !== version">
                    Серверная версия изменилась. Восстановление заменит значения
                    текущей формы.
                </p>
                <template #actions>
                    <Button
                        type="button"
                        :disabled="busy || conflict"
                        @click="restoreBackup"
                    >
                        Восстановить поля
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="busy"
                        @click="clearBackup"
                    >
                        Удалить локальную копию
                    </Button>
                </template>
            </ContentState>
            <div
                v-if="errors.length"
                ref="errorSummary"
                tabindex="-1"
                role="alert"
                class="rounded border border-red-400 p-4"
            >
                <p v-for="e in errors" :key="e">{{ e }}</p>
                <ActionButton
                    v-if="dirty && !conflict"
                    :busy="pendingAction === 'save'"
                    busy-label="Сохраняем…"
                    @click="action(async () => {})"
                    variant="outline"
                    class="mt-3"
                >
                    Повторить сохранение
                </ActionButton>
            </div>
            <fieldset
                :disabled="busy || conflict"
                class="space-y-5 disabled:opacity-60"
            >
                <section
                    class="grid gap-4 rounded-xl border p-5 sm:grid-cols-2"
                >
                    <label class="grid gap-2"
                        >Вид<select
                            v-model="payload.document_kind"
                            class="field"
                        >
                            <option value="order">Приказ</option>
                            <option value="resolution">Постановление</option>
                        </select></label
                    ><label class="grid gap-2"
                        >Проект<select
                            v-model="payload.project_id"
                            class="field"
                        >
                            <option value="">Выберите проект</option>
                            <option
                                v-for="p in projects"
                                :key="p.id"
                                :value="p.id"
                            >
                                {{ p.name }}
                            </option>
                        </select></label
                    ><label class="grid gap-2 sm:col-span-2"
                        >Название<input
                            v-model="payload.title"
                            maxlength="255"
                            class="field" /></label
                    ><label class="grid gap-2"
                        >Вступает в силу<select
                            v-model="payload.effective_date_mode"
                            class="field"
                        >
                            <option value="approval_date">
                                После утверждения
                            </option>
                            <option value="specific_date">
                                В указанную дату
                            </option>
                        </select></label
                    ><label
                        v-if="payload.effective_date_mode === 'specific_date'"
                        class="grid gap-2"
                        >Дата<input
                            v-model="payload.effective_date"
                            type="date"
                            class="field"
                    /></label>
                </section>
                <section class="space-y-3 rounded-xl border p-5">
                    <h2 class="font-semibold">Исходный документ</h2>
                    <a
                        :href="
                            managementTemplateRoute(payload.document_kind).url
                        "
                        class="inline-flex min-h-11 items-center underline"
                        >Скачать шаблон Word</a
                    >
                    <p class="text-sm">
                        Загрузите заполненный DOCX, до 15 МБ. Номер и подписи
                        система добавит после утверждения.
                    </p>
                    <label
                        for="management-source"
                        class="block text-sm font-medium"
                        >Загрузить DOCX</label
                    >
                    <input
                        id="management-source"
                        type="file"
                        :disabled="files.length >= 20"
                        accept=".docx"
                        class="block w-full min-w-0 text-sm file:mr-3 file:min-h-11 file:rounded-md file:border file:px-3"
                        @change="upload"
                    /><label class="grid gap-2"
                        >Использовать файл<select
                            v-model="payload.source_file_id"
                            class="field"
                        >
                            <option value="">Выберите DOCX</option>
                            <option
                                v-for="f in files.filter(
                                    (f) => f.file_type === 'docx',
                                )"
                                :key="f.id"
                                :value="f.id"
                            >
                                {{ f.name }}
                            </option>
                        </select></label
                    >
                </section>
                <section class="space-y-3 rounded-xl border p-5">
                    <h2 class="font-semibold">Загруженные файлы</h2>
                    <p role="status" class="text-sm text-muted-foreground">
                        Загружено файлов: {{ files.length }} из 20. Чтобы
                        освободить место, удалите ненужную загрузку ниже.
                    </p>
                    <ul
                        v-if="files.length"
                        class="space-y-2"
                        aria-label="Загруженные файлы документа"
                    >
                        <li
                            v-for="file in files"
                            :key="file.id"
                            class="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded border p-3"
                        >
                            <span class="min-w-0 break-words"
                                >{{ file.name
                                }}<span
                                    v-if="
                                        Number(payload.source_file_id) ===
                                        file.id
                                    "
                                    class="ml-2 text-sm text-muted-foreground"
                                    >Выбранный исходник</span
                                ></span
                            >
                            <Button
                                type="button"
                                variant="outline"
                                :aria-label="`Удалить файл ${file.name}`"
                                class="min-h-11"
                                @click="openRemoveFile(file)"
                                >Удалить файл</Button
                            >
                        </li>
                    </ul>
                </section>
                <section class="space-y-3 rounded-xl border p-5">
                    <h2 class="font-semibold">
                        Подписанты в порядке согласования
                    </h2>
                    <label
                        for="management-signer-search"
                        class="block text-sm font-medium"
                        >Найти подписанта</label
                    >
                    <input
                        id="management-signer-search"
                        v-model="signerSearch"
                        type="search"
                        placeholder="Имя или должность"
                        class="field"
                    />
                    <label
                        v-for="u in filteredSigners"
                        :key="u.id"
                        class="flex min-h-11 items-center gap-2 break-words"
                        ><input
                            v-model="payload.approvers"
                            type="checkbox"
                            :value="u.id"
                        />{{ approverLabel(u) }}</label
                    >
                    <p v-if="!available.length">
                        В выбранном проекте нет доступных подписантов с
                        подписью.
                    </p>
                    <p v-else-if="!filteredSigners.length" role="status">
                        Подписанты не найдены. Измените поисковый запрос.
                    </p>
                    <ol>
                        <li
                            v-for="(id, i) in payload.approvers"
                            :key="id"
                            class="flex min-w-0 flex-wrap items-center gap-2 py-2"
                        >
                            <span class="min-w-0 flex-1 basis-40 break-words"
                                >{{ i + 1 }}. {{ signerName(id) }}</span
                            >
                            <Button
                                type="button"
                                variant="outline"
                                class="size-11 shrink-0"
                                @click="move(i, -1)"
                                :disabled="i === 0"
                                :aria-label="`Поднять ${signerName(id)}`"
                            >
                                <ArrowUp
                                    class="size-4"
                                    aria-hidden="true" /></Button
                            ><Button
                                type="button"
                                variant="outline"
                                class="size-11 shrink-0"
                                @click="move(i, 1)"
                                :disabled="i === payload.approvers.length - 1"
                                :aria-label="`Опустить ${signerName(id)}`"
                            >
                                <ArrowDown
                                    class="size-4"
                                    aria-hidden="true" /></Button
                            ><Button
                                @click="payload.approvers.splice(i, 1)"
                                type="button"
                                variant="ghost"
                                class="min-h-11"
                                :aria-label="`Убрать ${signerName(id)}`"
                            >
                                Убрать
                            </Button>
                        </li>
                    </ol>
                    <p class="text-sm text-muted-foreground">
                        Последний подписант окончательно утверждает документ.
                    </p>
                </section>
                <ActionButton
                    type="button"
                    :busy="pendingAction === 'preview'"
                    busy-label="Формируем предпросмотр…"
                    @click="preview"
                    class="max-w-full"
                >
                    Сформировать предпросмотр
                </ActionButton>
                <section v-if="previewUrl" class="space-y-4">
                    <a
                        :href="previewUrl"
                        target="_blank"
                        class="inline-flex min-h-11 items-center underline"
                        >Открыть PDF в новой вкладке</a
                    ><iframe
                        :src="previewUrl"
                        title="Предпросмотр документа"
                        class="h-[600px] w-full rounded border"
                    /><label class="flex gap-2"
                        ><input type="checkbox" v-model="confirmed" />Проверил
                        документ и порядок подписантов</label
                    ><ActionButton
                        type="button"
                        @click="submit"
                        :disabled="!confirmed"
                        :busy="pendingAction === 'submit'"
                        busy-label="Отправляем…"
                        class="max-w-full"
                    >
                        Отправить на согласование
                    </ActionButton>
                </section>
            </fieldset>
            <Dialog
                :open="fileTarget !== null"
                @update:open="!busy && !$event && (fileTarget = null)"
            >
                <FormDialog
                    :errors="deleteErrors"
                    summary-id="management-file-errors"
                    @escape-key-down="busy && $event.preventDefault()"
                    @interact-outside="busy && $event.preventDefault()"
                >
                    <template #header
                        ><DialogHeader>
                            <DialogTitle>Удалить загруженный файл?</DialogTitle>
                            <DialogDescription class="break-words"
                                >{{ fileTarget?.name }}. Файл будет удалён из
                                этого черновика. После удаления потребуется
                                новый предпросмотр.</DialogDescription
                            >
                        </DialogHeader></template
                    >
                    <p
                        v-if="Number(payload.source_file_id) === fileTarget?.id"
                        class="text-sm"
                    >
                        Это выбранный исходник. После удаления выберите другой
                        DOCX или загрузите новый.
                    </p>
                    <template #actions>
                        <Button
                            variant="outline"
                            :disabled="busy"
                            @click="fileTarget = null"
                            >Отмена</Button
                        >
                        <ActionButton
                            variant="destructive"
                            :busy="pendingAction === 'delete'"
                            :disabled="busy || conflict"
                            busy-label="Удаляем…"
                            @click="removeFile"
                            >Удалить файл</ActionButton
                        >
                    </template>
                </FormDialog>
            </Dialog>
            <Link
                :href="requestDraftsRoute().url"
                class="inline-flex min-h-11 items-center underline"
                >К черновикам</Link
            >
        </AppPage></AppLayout
    >
</template>
<style scoped>
.field {
    width: 100%;
    border: 1px solid var(--border);
    border-radius: 0.5rem;
    padding: 0.6rem;
    background: var(--background);
}
</style>
