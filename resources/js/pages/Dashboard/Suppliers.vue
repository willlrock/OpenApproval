<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import {
    Plus,
    Search,
    Pencil,
    Trash2,
    Building2,
    Upload,
    MoreHorizontal,
} from 'lucide-vue-next';
import { computed, ref, onBeforeUnmount, nextTick, watch } from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormDialog from '@/components/patterns/FormDialog.vue';
import FormField from '@/components/patterns/FormField.vue';
import ListPagination from '@/components/patterns/ListPagination.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useListFeedback } from '@/composables/useListFeedback';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCount } from '@/lib/formatCount';
import { sendJson } from '@/lib/http';
import { suppliers as suppliersRoute } from '@/routes';
import {
    destroy as supplierDestroyRoute,
    importConfirm as supplierImportConfirmRoute,
    importMethod as supplierImportRoute,
    update as supplierUpdateRoute,
} from '@/routes/suppliers';
import type { BreadcrumbItem } from '@/types';

interface Supplier {
    id: number;
    name: string;
    inn: string | null;
    description: string | null;
    is_active: boolean;
    requests_count: number;
    created_at: string;
}

const props = defineProps<{
    suppliers: {
        data: Supplier[];
        links: any[];
        meta: any;
        total: number;
        last_page: number;
    };
    filters: Record<string, string>;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Поставщики', href: suppliersRoute().url },
];

const page = usePage();
const userRole = computed(() => (page.props.auth as any)?.user?.role ?? '');
const canManage = computed(() =>
    ['superadmin', 'admin'].includes(userRole.value),
);

const search = ref(props.filters.search ?? '');
let searchTimeout: ReturnType<typeof setTimeout>;
onBeforeUnmount(() => clearTimeout(searchTimeout));
const { loading: listLoading, error: listError } = useListFeedback(
    suppliersRoute().url,
);
const rowError = ref('');

function onSearchInput() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(applyFilters, 400);
}

function resetSearch() {
    search.value = '';
    applyFilters();
}

function applyFilters() {
    clearTimeout(searchTimeout);
    router.get(
        suppliersRoute().url,
        { search: search.value || undefined },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

// Create/Edit dialog
const dialog = ref(false);
const editingId = ref<number | null>(null);

const form = useForm({
    name: '',
    inn: '',
    description: '',
    is_active: true,
});

function openCreate() {
    editingId.value = null;
    form.reset();
    form.clearErrors();
    form.is_active = true;
    dialog.value = true;
}

function openEdit(s: Supplier) {
    form.clearErrors();
    editingId.value = s.id;
    form.name = s.name;
    form.inn = s.inn ?? '';
    form.description = s.description ?? '';
    form.is_active = s.is_active;
    dialog.value = true;
}

function save() {
    if (form.processing) return;
    if (editingId.value) {
        form.put(supplierUpdateRoute(editingId.value).url, {
            onSuccess: () => {
                dialog.value = false;
            },
        });
    } else {
        form.post(suppliersRoute().url, {
            onSuccess: () => {
                dialog.value = false;
            },
        });
    }
}

const deleteTarget = ref<Supplier | null>(null);
const deleteDialogOpen = ref(false);
const deleteErrors = ref<Record<string, string>>({});
const deleteProcessing = ref(false);

function confirmDelete(supplier: Supplier) {
    if (deleteProcessing.value) return;
    deleteTarget.value = supplier;
    deleteErrors.value = {};
    deleteDialogOpen.value = true;
}

function restoreDeleteFocus(event: Event) {
    event.preventDefault();
    (
        document.getElementById(`supplier-menu-${deleteTarget.value?.id}`) ??
        document.getElementById('supplier-add')
    )?.focus();
}

function remove() {
    if (
        !deleteDialogOpen.value ||
        !deleteTarget.value ||
        deleteProcessing.value
    )
        return;
    deleteProcessing.value = true;
    deleteErrors.value = {};
    rowError.value = '';
    router.delete(supplierDestroyRoute(deleteTarget.value.id).url, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            deleteDialogOpen.value = false;
        },
        onError: (e) => {
            deleteErrors.value = e;
            if (!deleteDialogOpen.value)
                rowError.value = Object.values(e).join(' ');
        },
        onFinish: () => {
            deleteProcessing.value = false;
        },
    });
}

// File validation and preview are read-only; confirmation applies the accepted rows.
const importDialog = ref(false);
const importForm = useForm({ file: null as File | null });
type ImportSummary = {
    imported?: number;
    add_count?: number;
    skip_count: number;
    skipped: { row: number; reason: string }[];
    token?: string;
    examples?: { name: string }[];
    total?: number;
};
const importBusy = ref(false);
const importPreview = ref<ImportSummary | null>(null);
const importResult = ref<ImportSummary | null>(null);
watch(importDialog, (open) => {
    if (open) {
        importForm.reset();
        importForm.clearErrors();
        importPreview.value = null;
        importResult.value = null;
    }
});
function onImportFileChange(event: Event) {
    importForm.file = (event.target as HTMLInputElement).files?.[0] ?? null;
    importPreview.value = null;
    importResult.value = null;
    importForm.clearErrors();
}
async function importApi(path: string, body: FormData | { token: string }) {
    const { response, data: parsed } = await sendJson(path, 'POST', body);
    const data = parsed ?? {};
    if (!response.ok || response.redirected)
        throw new Error(
            data.errors?.file?.join(' ') ||
                data.message ||
                'Не удалось выполнить импорт. Проверьте соединение и повторите.',
        );
    return data as ImportSummary;
}
async function submitImport() {
    if (!importForm.file || importBusy.value) return;
    importBusy.value = true;
    importForm.clearErrors();
    try {
        const data = new FormData();
        data.append('file', importForm.file);
        importPreview.value = await importApi(supplierImportRoute().url, data);
        await nextTick();
        document.getElementById('supplier-import-preview')?.focus();
    } catch (error) {
        importForm.setError(
            'file',
            error instanceof Error
                ? error.message
                : 'Не удалось прочитать файл.',
        );
        await nextTick();
        document.getElementById('supplier-import-file')?.focus();
    } finally {
        importBusy.value = false;
    }
}
async function confirmImport() {
    if (!importPreview.value?.token || importBusy.value || importResult.value)
        return;
    importBusy.value = true;
    importForm.clearErrors();
    try {
        importResult.value = await importApi(supplierImportConfirmRoute().url, {
            token: importPreview.value.token,
        });
        router.reload({ only: ['suppliers'] });
        await nextTick();
        document.getElementById('supplier-import-result')?.focus();
    } catch (error) {
        importForm.setError(
            'file',
            error instanceof Error
                ? error.message
                : 'Не удалось сохранить импорт.',
        );
    } finally {
        importBusy.value = false;
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage>
            <PageHeader
                title="Поставщики"
                :description="
                    formatCount(suppliers.total ?? 0, [
                        'поставщик',
                        'поставщика',
                        'поставщиков',
                    ])
                "
                class="max-sm:flex-col max-sm:gap-3"
            >
                <template v-if="canManage" #actions>
                    <ActionButton
                        density="toolbar"
                        variant="outline"
                        @click="importDialog = true"
                    >
                        <Upload class="mr-2 h-4 w-4" />
                        Импорт Excel
                    </ActionButton>
                    <ActionButton
                        id="supplier-add"
                        density="toolbar"
                        @click="openCreate"
                    >
                        <Plus class="mr-2 h-4 w-4" />
                        Добавить
                    </ActionButton>
                </template>
            </PageHeader>

            <!-- Filters -->
            <Card class="gap-0 py-3 shadow-none">
                <CardContent class="px-3">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-0 basis-full sm:flex-1 sm:basis-auto">
                            <Label
                                for="suppliers-search"
                                class="mb-1 block text-sm text-muted-foreground"
                                >Поиск</Label
                            >
                            <div class="relative">
                                <Search
                                    class="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground"
                                />
                                <Input
                                    id="suppliers-search"
                                    v-model="search"
                                    placeholder="Поиск по названию или ИНН..."
                                    class="min-h-11 pl-9 sm:min-h-9"
                                    @input="onSearchInput"
                                    @keyup.enter="applyFilters"
                                />
                            </div>
                        </div>
                        <div class="min-h-9 content-center sm:w-32">
                            <ContentState
                                v-if="listLoading"
                                kind="loading"
                                layout="inline"
                                message="Обновляем…"
                            />
                            <p
                                v-else
                                role="status"
                                class="text-sm text-muted-foreground"
                            >
                                Всего:
                                <span class="font-medium text-foreground">{{
                                    suppliers.total
                                }}</span>
                            </p>
                        </div>
                    </div>
                </CardContent>
            </Card>
            <ContentState
                v-if="listError"
                kind="error"
                layout="notice"
                :message="listError"
                ><template #actions
                    ><Button
                        variant="outline"
                        class="min-h-11"
                        @click="applyFilters"
                        >Повторить</Button
                    ></template
                ></ContentState
            >
            <ContentState
                v-if="rowError"
                kind="error"
                layout="notice"
                :message="rowError"
            />

            <!-- Table -->
            <Card>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm" aria-label="Поставщики">
                            <thead class="border-b border-border bg-muted/50">
                                <tr>
                                    <th
                                        class="px-4 py-3 text-left font-medium text-muted-foreground"
                                    >
                                        Поставщик
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left font-medium text-muted-foreground"
                                    >
                                        ИНН
                                    </th>
                                    <th
                                        class="px-4 py-3 text-left font-medium text-muted-foreground"
                                    >
                                        Описание
                                    </th>
                                    <th
                                        class="px-4 py-3 text-center font-medium text-muted-foreground"
                                    >
                                        Заявки
                                    </th>
                                    <th
                                        class="px-4 py-3 text-center font-medium text-muted-foreground"
                                    >
                                        Статус
                                    </th>
                                    <th v-if="canManage" class="px-4 py-3"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="s in suppliers.data"
                                    :key="s.id"
                                    class="border-b border-border last:border-0 hover:bg-muted/30"
                                >
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2">
                                            <Building2
                                                class="h-4 w-4 text-muted-foreground"
                                            />
                                            <p
                                                class="font-medium text-foreground"
                                            >
                                                {{ s.name }}
                                            </p>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-muted-foreground">
                                        {{ s.inn ?? '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-muted-foreground">
                                        {{ s.description ?? '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        {{ s.requests_count }}
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <Badge
                                            :variant="
                                                s.is_active
                                                    ? 'default'
                                                    : 'secondary'
                                            "
                                        >
                                            {{
                                                s.is_active
                                                    ? 'Активен'
                                                    : 'Неактивен'
                                            }}
                                        </Badge>
                                    </td>
                                    <td
                                        v-if="canManage"
                                        class="px-4 py-3 text-right"
                                    >
                                        <div class="flex justify-end gap-2">
                                            <Button
                                                variant="outline"
                                                class="min-h-11 px-2"
                                                :aria-label="`Редактировать поставщика: ${s.name}`"
                                                :disabled="deleteProcessing"
                                                @click="openEdit(s)"
                                            >
                                                <Pencil
                                                    class="size-4"
                                                />Редактировать
                                            </Button>
                                            <DropdownMenu>
                                                <DropdownMenuTrigger as-child
                                                    ><Button
                                                        :id="`supplier-menu-${s.id}`"
                                                        variant="outline"
                                                        class="min-h-11 w-20 px-2"
                                                        :aria-label="`Ещё действия: ${s.name}`"
                                                        :disabled="
                                                            deleteProcessing
                                                        "
                                                        ><MoreHorizontal
                                                            class="size-4"
                                                        />Ещё</Button
                                                    ></DropdownMenuTrigger
                                                >
                                                <DropdownMenuContent
                                                    align="end"
                                                    @close-auto-focus="
                                                        (event) => {
                                                            if (
                                                                deleteDialogOpen
                                                            )
                                                                event.preventDefault();
                                                        }
                                                    "
                                                    ><DropdownMenuItem
                                                        variant="destructive"
                                                        class="min-h-11"
                                                        @select="
                                                            confirmDelete(s)
                                                        "
                                                        ><Trash2
                                                            class="size-4"
                                                        />Удалить
                                                        поставщика</DropdownMenuItem
                                                    ></DropdownMenuContent
                                                >
                                            </DropdownMenu>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!suppliers.data.length">
                                    <td
                                        :colspan="canManage ? 6 : 5"
                                        class="px-4 py-8 text-center text-muted-foreground"
                                    >
                                        <template v-if="filters.search">
                                            <p>
                                                По вашему запросу поставщики не
                                                найдены
                                            </p>
                                            <Button
                                                variant="link"
                                                class="mt-2 min-h-11"
                                                @click="resetSearch"
                                                >Сбросить поиск</Button
                                            >
                                        </template>
                                        <template v-else
                                            ><p>Поставщиков пока нет.</p>
                                            <Button
                                                v-if="canManage"
                                                variant="outline"
                                                class="mt-3 min-h-11"
                                                @click="openCreate"
                                                >Добавить поставщика</Button
                                            ></template
                                        >
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <ListPagination
                        :paginator="suppliers"
                        label="Страницы поставщиков"
                        class="border-t border-border p-4"
                    />
                </CardContent>
            </Card>
        </AppPage>

        <Dialog
            :open="deleteDialogOpen"
            @update:open="!deleteProcessing && (deleteDialogOpen = $event)"
        >
            <FormDialog
                :errors="deleteErrors"
                @close-auto-focus="restoreDeleteFocus"
            >
                <template #header
                    ><DialogHeader
                        ><DialogTitle>Удалить поставщика?</DialogTitle
                        ><DialogDescription class="[overflow-wrap:anywhere]"
                            >Поставщик «{{ deleteTarget?.name }}» будет удалён.
                            Это действие нельзя отменить. Поставщика с
                            привязанными заявками удалить нельзя — его можно
                            сделать неактивным в редакторе.</DialogDescription
                        ></DialogHeader
                    ></template
                >
                <template #actions
                    ><Button
                        variant="outline"
                        :disabled="deleteProcessing"
                        @click="deleteDialogOpen = false"
                        >Отмена</Button
                    ><ActionButton
                        variant="destructive"
                        :busy="deleteProcessing"
                        busy-label="Удаляем…"
                        @click="remove"
                        >Удалить поставщика</ActionButton
                    ></template
                >
            </FormDialog>
        </Dialog>

        <!-- Create/Edit Dialog -->
        <Dialog
            :open="dialog"
            @update:open="!form.processing && (dialog = $event)"
        >
            <FormDialog :errors="form.errors">
                <template #header
                    ><DialogHeader>
                        <DialogTitle>{{
                            editingId
                                ? 'Редактировать поставщика'
                                : 'Новый поставщик'
                        }}</DialogTitle>
                        <DialogDescription
                            >Название обязательно. ИНН и описание можно оставить
                            пустыми.</DialogDescription
                        >
                    </DialogHeader></template
                >
                <form
                    id="supplier-form"
                    class="space-y-4"
                    @submit.prevent="save"
                >
                    <FormField
                        id="supplier-name"
                        label="Название *"
                        :error="form.errors.name"
                        v-slot="{ attrs }"
                    >
                        <Input
                            v-model="form.name"
                            :disabled="form.processing"
                            v-bind="attrs"
                            name="name"
                            placeholder="ООО Пример"
                        />
                    </FormField>
                    <FormField
                        id="supplier-inn"
                        label="ИНН"
                        :error="form.errors.inn"
                        v-slot="{ attrs }"
                    >
                        <Input
                            v-model="form.inn"
                            :disabled="form.processing"
                            v-bind="attrs"
                            name="inn"
                            placeholder="123456789"
                        />
                    </FormField>
                    <FormField
                        id="supplier-description"
                        label="Описание"
                        :error="form.errors.description"
                        v-slot="{ attrs }"
                    >
                        <Input
                            v-model="form.description"
                            :disabled="form.processing"
                            v-bind="attrs"
                            name="description"
                            placeholder="Краткое описание..."
                        />
                    </FormField>
                    <div v-if="editingId" class="flex items-center gap-2">
                        <input
                            type="checkbox"
                            v-model="form.is_active"
                            :disabled="form.processing"
                            id="is_active"
                        />
                        <Label for="is_active">Активен</Label>
                    </div>
                </form>
                <template #actions>
                    <Button
                        variant="outline"
                        :disabled="form.processing"
                        @click="dialog = false"
                        >Отмена</Button
                    >
                    <ActionButton
                        type="submit"
                        form="supplier-form"
                        :busy="form.processing"
                        :busy-label="editingId ? 'Сохраняем…' : 'Создаём…'"
                    >
                        {{ editingId ? 'Сохранить' : 'Создать' }}
                    </ActionButton>
                </template>
            </FormDialog>
        </Dialog>

        <Dialog
            :open="importDialog"
            @update:open="!importBusy && (importDialog = $event)"
        >
            <FormDialog
                :errors="importForm.errors"
                summary-id="supplier-import-errors"
            >
                <template #header
                    ><DialogHeader
                        ><DialogTitle>Импорт поставщиков из таблицы</DialogTitle
                        ><DialogDescription
                            >Сначала проверим файл. Записи появятся в
                            справочнике после подтверждения.</DialogDescription
                        ></DialogHeader
                    ></template
                >
                <p class="text-sm text-muted-foreground">
                    До 1000 строк, файл до 5 МБ: XLSX, XLS или CSV (запятая,
                    точка с запятой, табуляция). Заголовки: name / название, inn
                    / ИНН, description / описание. ИНН храните как текст, чтобы
                    сохранить ведущие нули.
                </p>
                <FormField
                    id="supplier-import-file"
                    label="Файл таблицы"
                    :error="importForm.errors.file"
                    v-slot="{ attrs }"
                >
                    <input
                        v-bind="attrs"
                        type="file"
                        accept=".xlsx,.xls,.csv"
                        :disabled="importBusy"
                        class="block max-w-full text-sm"
                        @change="onImportFileChange"
                    />
                </FormField>
                <div
                    v-if="importPreview && !importResult"
                    id="supplier-import-preview"
                    tabindex="-1"
                    class="space-y-3 text-sm"
                >
                    <p class="font-medium">
                        Добавится: {{ importPreview.add_count }} · Пропущено:
                        {{ importPreview.skip_count }} · Всего:
                        {{ importPreview.total }}
                    </p>
                    <ul class="space-y-1">
                        <li
                            v-for="(row, index) in importPreview.examples"
                            :key="index"
                            class="break-words"
                        >
                            {{ row.name }}
                        </li>
                    </ul>
                    <p v-if="(importPreview.add_count ?? 0) > 20">
                        Показаны первые 20 новых поставщиков.
                    </p>
                    <ul class="space-y-1 text-muted-foreground">
                        <li
                            v-for="(row, index) in importPreview.skipped"
                            :key="index"
                            class="break-words"
                        >
                            Строка {{ row.row }}: {{ row.reason }}
                        </li>
                    </ul>
                    <p v-if="importPreview.skip_count > 100">
                        Показаны первые 100 причин пропуска.
                    </p>
                </div>
                <div
                    v-if="importResult"
                    id="supplier-import-result"
                    tabindex="-1"
                    class="space-y-3 text-sm"
                    role="status"
                >
                    <p class="font-medium">
                        Импортировано: {{ importResult.imported }} · Пропущено:
                        {{ importResult.skip_count }}
                    </p>
                    <ul class="space-y-1 text-muted-foreground">
                        <li
                            v-for="(row, index) in importResult.skipped"
                            :key="index"
                            class="break-words"
                        >
                            Строка {{ row.row }}: {{ row.reason }}
                        </li>
                    </ul>
                </div>
                <template #actions>
                    <Button
                        variant="outline"
                        :disabled="importBusy"
                        @click="importDialog = false"
                        >{{ importResult ? 'Закрыть' : 'Отмена' }}</Button
                    >
                    <ActionButton
                        v-if="!importPreview"
                        :busy="importBusy"
                        busy-label="Проверяем…"
                        :disabled="!importForm.file"
                        @click="submitImport"
                        >Проверить файл</ActionButton
                    >
                    <ActionButton
                        v-else-if="!importResult"
                        :busy="importBusy"
                        busy-label="Импортируем…"
                        :disabled="!importPreview.add_count"
                        @click="confirmImport"
                        >Импортировать
                        {{ importPreview.add_count }}</ActionButton
                    >
                </template>
            </FormDialog>
        </Dialog>
    </AppLayout>
</template>
