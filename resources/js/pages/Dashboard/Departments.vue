<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    Plus,
    Pencil,
    Trash2,
    Building2,
    Users,
    FolderOpen,
    MoreHorizontal,
} from 'lucide-vue-next';
import { ref } from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormDialog from '@/components/patterns/FormDialog.vue';
import FormField from '@/components/patterns/FormField.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCount } from '@/lib/formatCount';
import { departments as departmentsRoute } from '@/routes';
import {
    deleteMethod as departmentDeleteRoute,
    update as departmentUpdateRoute,
} from '@/routes/departments';
import type { BreadcrumbItem, ProjectOption } from '@/types';

interface Department {
    id: number;
    name: string;
    is_active: boolean;
    project_id: number | null;
    project_name: string | null;
    users_count: number;
}

const props = defineProps<{
    departments: Department[];
    projects: ProjectOption[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Департаменты', href: departmentsRoute().url },
];

const dialogOpen = ref(false);
const isEditing = ref(false);
const form = useForm({ id: 0, name: '', project_id: '', is_active: true });
const deleting = ref<Department | null>(null);
const deleteForm = useForm({});
const pendingRow = ref<number | null>(null);
const rowError = ref('');
const deleteOrigin = ref<number | null>(null);
function restoreDeleteFocus(event: Event) {
    event.preventDefault();
    (
        document.getElementById(`department-menu-${deleteOrigin.value}`) ??
        document.getElementById('department-add')
    )?.focus();
}

function openCreate() {
    if (form.processing) return;
    isEditing.value = false;
    form.defaults({ id: 0, name: '', project_id: '', is_active: true });
    form.reset();
    form.project_id = props.projects.length ? String(props.projects[0].id) : '';
    form.clearErrors();
    dialogOpen.value = true;
}

function openEdit(dept: Department) {
    if (form.processing) return;
    isEditing.value = true;
    Object.assign(form, {
        id: dept.id,
        name: dept.name,
        project_id: dept.project_id ? String(dept.project_id) : '',
        is_active: Boolean(dept.is_active),
    });
    form.clearErrors();
    dialogOpen.value = true;
}

function submit() {
    if (form.processing) return;
    form.clearErrors();
    if (!form.name.trim())
        form.setError('name', 'Укажите название департамента.');
    if (!form.project_id) form.setError('project_id', 'Выберите проект.');
    if (form.hasErrors) return;
    form.transform((data) => ({
        ...data,
        name: data.name.trim(),
        project_id: Number(data.project_id),
    })).submit(
        isEditing.value ? 'put' : 'post',
        isEditing.value
            ? departmentUpdateRoute(form.id).url
            : departmentsRoute().url,
        {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
            },
        },
    );
}

function confirmDelete(dept: Department) {
    if (deleteForm.processing || pendingRow.value !== null) return;
    deleteOrigin.value = dept.id;
    deleteForm.clearErrors();
    deleting.value = dept;
}
function deleteDept() {
    if (!deleting.value || deleteForm.processing) return;
    deleteForm.delete(departmentDeleteRoute(deleting.value.id).url, {
        preserveScroll: true,
        onError: (errors) => {
            if (!deleting.value)
                rowError.value = Object.values(errors).join(' ');
        },
        onSuccess: () => {
            deleting.value = null;
        },
    });
}

function toggleActive(dept: Department) {
    if (pendingRow.value !== null) return;
    pendingRow.value = dept.id;
    rowError.value = '';
    router.put(
        departmentUpdateRoute(dept.id).url,
        {
            name: dept.name,
            project_id: dept.project_id,
            is_active: !dept.is_active,
        },
        {
            preserveScroll: true,
            onError: (errors) => {
                rowError.value = Object.values(errors).join(' ');
            },
            onFinish: () => {
                pendingRow.value = null;
            },
        },
    );
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage>
            <PageHeader
                title="Департаменты"
                description="Управление списком департаментов"
                class="max-sm:flex-col max-sm:gap-3"
            >
                <template #actions
                    ><ActionButton
                        id="department-add"
                        density="toolbar"
                        @click="openCreate"
                        ><Plus class="size-4" />Добавить
                        департамент</ActionButton
                    ></template
                >
            </PageHeader>
            <ContentState
                v-if="pendingRow !== null"
                kind="loading"
                layout="inline"
                message="Сохраняем изменения…"
            />
            <ContentState
                v-if="rowError"
                kind="error"
                layout="notice"
                :message="rowError"
            />
            <!-- List -->
            <Card>
                <CardHeader class="pb-3">
                    <CardTitle
                        class="text-sm font-medium text-muted-foreground"
                    >
                        Всего департаментов: {{ departments.length }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="p-0">
                    <div
                        v-if="departments.length"
                        class="divide-y divide-border"
                    >
                        <div
                            v-for="dept in departments"
                            :key="dept.id"
                            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-3 px-4 py-4 transition-colors hover:bg-muted/30 sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:px-6"
                        >
                            <!-- Info -->
                            <div class="flex min-w-0 items-center gap-3">
                                <div
                                    class="hidden h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-border bg-muted sm:flex"
                                >
                                    <Building2
                                        class="h-5 w-5 text-muted-foreground"
                                    />
                                </div>
                                <div class="min-w-0">
                                    <p
                                        class="text-base font-medium break-words text-foreground"
                                    >
                                        {{ dept.name }}
                                    </p>
                                    <div
                                        class="mt-0.5 flex flex-wrap items-center gap-2"
                                    >
                                        <Badge
                                            v-if="dept.project_name"
                                            variant="outline"
                                            class="max-w-full gap-1 text-sm break-words whitespace-normal"
                                        >
                                            <FolderOpen class="h-3 w-3" />
                                            {{ dept.project_name }}
                                        </Badge>
                                        <span
                                            class="inline-flex items-center gap-1 text-sm text-muted-foreground"
                                        >
                                            <Users class="h-3 w-3" />
                                            {{
                                                formatCount(dept.users_count, [
                                                    'сотрудник',
                                                    'сотрудника',
                                                    'сотрудников',
                                                ])
                                            }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Active toggle -->
                            <Label
                                :for="`department-active-${dept.id}`"
                                class="inline-flex min-h-11 w-[6.5rem] cursor-pointer items-center gap-2 rounded-md pr-2 text-sm text-muted-foreground focus-within:ring-2 focus-within:ring-ring"
                            >
                                <Switch
                                    :id="`department-active-${dept.id}`"
                                    :model-value="Boolean(dept.is_active)"
                                    :aria-label="`Активность департамента ${dept.name}`"
                                    :disabled="
                                        pendingRow !== null ||
                                        deleteForm.processing
                                    "
                                    @update:model-value="toggleActive(dept)"
                                />
                                <span>
                                    {{ dept.is_active ? 'Активен' : 'Скрыт' }}
                                </span>
                            </Label>

                            <!-- Actions -->
                            <div
                                class="col-span-2 ml-auto grid w-full grid-cols-[minmax(0,1fr)_5rem] gap-2 sm:col-span-1 sm:w-auto sm:grid-cols-[auto_5rem]"
                            >
                                <Button
                                    variant="outline"
                                    class="min-h-11 px-2"
                                    :aria-label="`Редактировать департамент ${dept.name}`"
                                    :disabled="
                                        pendingRow !== null ||
                                        deleteForm.processing
                                    "
                                    @click="openEdit(dept)"
                                >
                                    <Pencil
                                        class="size-4 shrink-0"
                                    />Редактировать
                                </Button>
                                <DropdownMenu>
                                    <DropdownMenuTrigger as-child
                                        ><Button
                                            :id="`department-menu-${dept.id}`"
                                            variant="outline"
                                            class="min-h-11 px-2"
                                            :aria-label="`Ещё действия: ${dept.name}`"
                                            :disabled="
                                                pendingRow !== null ||
                                                deleteForm.processing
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
                                                if (deleting)
                                                    event.preventDefault();
                                            }
                                        "
                                        ><DropdownMenuItem
                                            variant="destructive"
                                            class="min-h-11"
                                            @select="confirmDelete(dept)"
                                            ><Trash2 class="size-4" />Удалить
                                            департамент</DropdownMenuItem
                                        ></DropdownMenuContent
                                    >
                                </DropdownMenu>
                            </div>
                        </div>
                    </div>
                    <div v-else class="py-16 text-center text-muted-foreground">
                        <Building2 class="mx-auto mb-3 h-10 w-10 opacity-30" />
                        <p class="text-sm">Департаменты не добавлены</p>
                        <Button
                            variant="outline"
                            class="mt-3"
                            @click="openCreate"
                        >
                            <Plus class="mr-2 h-4 w-4" /> Добавить первый
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </AppPage>
        <Dialog
            :open="dialogOpen"
            @update:open="!form.processing && (dialogOpen = $event)"
        >
            <FormDialog :errors="form.errors" class="sm:max-w-md">
                <template #header
                    ><DialogHeader>
                        <DialogTitle>{{
                            isEditing
                                ? 'Редактировать департамент'
                                : 'Новый департамент'
                        }}</DialogTitle>
                        <DialogDescription
                            >Укажите название и проект, к которому относится
                            департамент.</DialogDescription
                        >
                    </DialogHeader></template
                >
                <form id="department-form" novalidate @submit.prevent="submit">
                    <fieldset
                        :disabled="form.processing"
                        class="min-w-0 space-y-4"
                    >
                        <FormField
                            id="dept-name"
                            label="Название *"
                            :error="form.errors.name"
                            v-slot="{ attrs }"
                        >
                            <Input
                                v-model="form.name"
                                v-bind="attrs"
                                aria-required="true"
                                placeholder="Отдел финансов"
                            />
                        </FormField>
                        <FormField
                            id="dept-project"
                            label="Проект *"
                            :error="form.errors.project_id"
                            v-slot="{ attrs }"
                        >
                            <Select
                                v-model="form.project_id"
                                :disabled="form.processing"
                            >
                                <SelectTrigger
                                    v-bind="attrs"
                                    aria-required="true"
                                    class="w-full"
                                    ><SelectValue placeholder="Выберите проект"
                                /></SelectTrigger>
                                <SelectContent
                                    ><SelectItem
                                        v-for="p in projects"
                                        :key="p.id"
                                        :value="String(p.id)"
                                        >{{ p.name }}</SelectItem
                                    ></SelectContent
                                >
                            </Select>
                        </FormField>
                        <Label
                            for="dept-active"
                            class="inline-flex min-h-11 cursor-pointer items-center gap-3 rounded-md pr-2 focus-within:ring-2 focus-within:ring-ring"
                        >
                            <Switch v-model="form.is_active" id="dept-active" />
                            <span>Активен (отображается в боте)</span>
                        </Label>
                    </fieldset>
                </form>
                <template #actions>
                    <Button
                        variant="outline"
                        :disabled="form.processing"
                        @click="dialogOpen = false"
                        >Отмена</Button
                    >
                    <ActionButton
                        type="submit"
                        form="department-form"
                        :busy="form.processing"
                        :busy-label="isEditing ? 'Сохраняем…' : 'Создаём…'"
                        >{{ isEditing ? 'Сохранить' : 'Создать' }}</ActionButton
                    >
                </template>
            </FormDialog>
        </Dialog>
        <Dialog
            :open="Boolean(deleting)"
            @update:open="
                !$event && !deleteForm.processing && (deleting = null)
            "
        >
            <FormDialog
                :errors="deleteForm.errors"
                class="sm:max-w-md"
                @close-auto-focus="restoreDeleteFocus"
            >
                <template #header
                    ><DialogHeader>
                        <DialogTitle>Удалить департамент?</DialogTitle>
                        <DialogDescription class="break-words"
                            >Департамент «{{ deleting?.name }}» будет удалён из
                            справочника. Это действие нельзя
                            отменить.</DialogDescription
                        >
                    </DialogHeader></template
                >
                <template #actions>
                    <Button
                        variant="outline"
                        :disabled="deleteForm.processing"
                        @click="deleting = null"
                        >Отмена</Button
                    >
                    <ActionButton
                        variant="destructive"
                        :busy="deleteForm.processing"
                        busy-label="Удаляем…"
                        @click="deleteDept"
                        >Удалить департамент</ActionButton
                    >
                </template>
            </FormDialog>
        </Dialog>
    </AppLayout>
</template>
