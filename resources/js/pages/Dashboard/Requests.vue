<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowUpDown,
    ArrowUp,
    ArrowDown,
    Trash2,
    Undo2,
} from 'lucide-vue-next';
import { ref, computed } from 'vue';
import CreateRequestMenu from '@/components/CreateRequestMenu.vue';
import FilterBar from '@/components/FilterBar.vue';
import type { FilterField } from '@/components/FilterBar.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import ListLoadError from '@/components/patterns/ListLoadError.vue';
import ListPagination from '@/components/patterns/ListPagination.vue';
import ListResultCount from '@/components/patterns/ListResultCount.vue';
import MoneyAmount from '@/components/patterns/MoneyAmount.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import RequestDeleteAction from '@/components/patterns/RequestDeleteAction.vue';
import RequestListItem from '@/components/patterns/RequestListItem.vue';
import RequestStatusBadge from '@/components/patterns/RequestStatusBadge.vue';
import RequestTypeLabel from '@/components/patterns/RequestTypeLabel.vue';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useListFeedback } from '@/composables/useListFeedback';
import AppLayout from '@/layouts/AppLayout.vue';
import { requestDetailHref } from '@/lib/request-detail';
import {
    RequestStatus,
    requestStatusOptions,
    requestTypeFilterOptions,
} from '@/lib/requestLabels';
import { requestListBreadcrumbs } from '@/lib/requestLists';
import { requests as requestsRoute } from '@/routes';
import {
    deleteMethod as requestDeleteRoute,
    restore as requestRestoreRoute,
} from '@/routes/requests';
import type {
    ApprovalListRow,
    BreadcrumbItem,
    PaginatedData,
    ProjectOption,
} from '@/types';

interface RequestItem extends ApprovalListRow {
    deleted_at: string | null;
}

const requestListPage = usePage();
const validationErrors = computed(() =>
    Object.values(requestListPage.props.errors ?? {}),
);

const props = defineProps<{
    requests: PaginatedData<RequestItem>;
    projects: ProjectOption[];
    filters: Record<string, string>;
    showingDeleted: boolean;
    canSeeDeleted: boolean;
    deletedCount: number;
}>();

const breadcrumbs: BreadcrumbItem[] = requestListBreadcrumbs(
    requestsRoute().url,
);

const attention = ref(props.filters.attention ?? '');
const attentionLabels: Record<string, string> = {
    'overdue-payment': 'Просрочена оплата',
    'payment-rejected': 'Отказано в оплате',
    'overdue-supply': 'Задержана поставка',
    'stuck-approval': 'Задержано согласование',
};
const attentionSections: Record<string, string> = {
    'overdue-payment': 'payments',
    'payment-rejected': 'payments',
    'overdue-supply': 'supply',
    'stuck-approval': 'approval',
};
const detailSection = computed(
    () => attentionSections[attention.value] ?? 'overview',
);
const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? 'all');
const projectId = ref(props.filters.project_id ?? 'all');
const type = ref(props.filters.type ?? 'all');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
const sortField = ref(props.filters.sort ?? 'created_at');
const sortDir = ref(props.filters.direction ?? 'desc');
const showDeleted = ref(props.showingDeleted);

const filtersBar = ref<InstanceType<typeof FilterBar> | null>(null);

function applyFilters() {
    filtersBar.value?.cancelPending();
    const params: Record<string, string> = {};
    if (attention.value) params.attention = attention.value;
    if (search.value) params.search = search.value;
    if (status.value && status.value !== 'all') params.status = status.value;
    if (projectId.value && projectId.value !== 'all')
        params.project_id = projectId.value;
    if (type.value && type.value !== 'all') params.type = type.value;
    if (dateFrom.value) params.date_from = dateFrom.value;
    if (dateTo.value) params.date_to = dateTo.value;
    if (sortField.value !== 'created_at') params.sort = sortField.value;
    if (sortDir.value !== 'desc') params.direction = sortDir.value;
    if (showDeleted.value) params.deleted = '1';
    router.get(requestsRoute().url, params, {
        preserveState: true,
        replace: true,
    });
}

function toggleDeleted() {
    showDeleted.value = !showDeleted.value;
    applyFilters();
}

function toggleSort(field: string) {
    if (sortField.value === field) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortField.value = field;
        sortDir.value = 'desc';
    }
    applyFilters();
}

function resetFilters() {
    filtersBar.value?.cancelPending();
    attention.value = '';
    search.value = '';
    status.value = 'all';
    projectId.value = 'all';
    type.value = 'all';
    dateFrom.value = '';
    dateTo.value = '';
    sortField.value = 'created_at';
    sortDir.value = 'desc';
    showDeleted.value = false;
    router.get(requestsRoute().url, {}, { preserveState: true, replace: true });
}

// Two-step delete: first tap arms the row, second tap confirms.
const showDeleteConfirm = ref<number | null>(null);

function confirmDelete(id: number) {
    showDeleteConfirm.value = id;
}

function deleteRequest(id: number) {
    router.delete(requestDeleteRoute(id).url, {
        preserveState: false,
        onFinish: () => {
            showDeleteConfirm.value = null;
        },
    });
}

function restoreRequest(id: number) {
    router.post(requestRestoreRoute(id).url, {}, { preserveState: false });
}

function SortIcon(field: string) {
    if (sortField.value !== field) return ArrowUpDown;
    return sortDir.value === 'asc' ? ArrowUp : ArrowDown;
}
const filterFields = computed<FilterField[]>(() => [
    {
        key: 'search',
        label: 'Поиск',
        type: 'search',
        placeholder: 'ID, автор, название, поставщик',
    },
    {
        key: 'status',
        label: 'Статус',
        options: [
            { value: 'all', label: 'Все статусы' },
            ...requestStatusOptions([
                RequestStatus.PENDING_APPROVAL,
                RequestStatus.APPROVAL_PAUSED,
                RequestStatus.APPROVED,
                RequestStatus.REVISION_REQUESTED,
                RequestStatus.REJECTED,
                RequestStatus.PENDING_SUPPLY,
                RequestStatus.PAID,
                RequestStatus.CANCELLED,
                RequestStatus.DRAFT,
            ]),
            // Not a stored status: supply requests sent on to approval.
            { value: 'forwarded', label: 'Передана' },
        ],
    },
    {
        key: 'project_id',
        label: 'Проект',
        options: [
            { value: 'all', label: 'Все проекты' },
            ...props.projects.map((p) => ({
                value: String(p.id),
                label: p.name,
            })),
        ],
    },
    {
        key: 'type',
        label: 'Тип заявки',
        options: requestTypeFilterOptions,
    },
    { key: 'date_from', label: 'Созданы с', type: 'date', advanced: true },
    { key: 'date_to', label: 'Созданы по', type: 'date', advanced: true },
]);
const filterValues = computed({
    get: () => ({
        search: search.value,
        status: status.value,
        project_id: projectId.value,
        type: type.value,
        date_from: dateFrom.value,
        date_to: dateTo.value,
    }),
    set: (values) => {
        search.value = values.search;
        status.value = values.status;
        projectId.value = values.project_id;
        type.value = values.type;
        dateFrom.value = values.date_from;
        dateTo.value = values.date_to;
    },
});
const { loading: listLoading, error: listError } = useListFeedback(
    requestsRoute().url,
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage>
            <PageHeader
                :title="showingDeleted ? 'Удалённые заявки' : 'Все заявки'"
                ><template #actions><CreateRequestMenu /></template
                ><template #meta
                    ><ListResultCount
                        :loading="listLoading"
                        :total="requests.total" /></template
            ></PageHeader>
            <div
                v-if="attention"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-amber-600/40 bg-amber-50 px-4 py-1 text-sm dark:bg-amber-950/30"
            >
                <p class="min-w-0 py-2">
                    Показаны заявки из блока «Требует внимания»:
                    <span class="font-medium">{{
                        attentionLabels[attention]
                    }}</span>
                </p>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="min-h-9"
                    @click="
                        attention = '';
                        applyFilters();
                    "
                    >Снять фильтр</Button
                >
            </div>
            <ListLoadError :message="listError" @retry="applyFilters" />
            <!-- Filters -->
            <ContentState
                v-if="validationErrors.length"
                kind="error"
                layout="notice"
                message="Не удалось обновить данные. Проверьте параметры запроса."
            >
                <ul class="mt-2 list-inside list-disc">
                    <li v-for="(error, index) in validationErrors" :key="index">
                        {{ error }}
                    </li>
                </ul>
            </ContentState>
            <FilterBar
                ref="filtersBar"
                v-model:values="filterValues"
                :fields="filterFields"
                @apply="applyFilters"
                @reset="resetFilters"
                ><template #actions
                    ><Button
                        type="button"
                        v-if="canSeeDeleted"
                        variant="outline"
                        @click="toggleDeleted"
                        ><Trash2 class="size-4" />{{
                            showingDeleted
                                ? 'К активным'
                                : `Удалённые (${deletedCount})`
                        }}</Button
                    ></template
                ></FilterBar
            >

            <!-- Table -->
            <Card class="@container">
                <!-- The card's own width decides (sidebar open or closed): a
                     wide card shows the table, a narrow one the cards below,
                     so the name, amount and status never need sideways
                     scrolling. -->
                <div class="hidden overflow-x-auto @min-[64rem]:block">
                    <table class="w-full text-sm" aria-label="Заявки">
                        <thead>
                            <tr class="border-b border-border bg-muted/50">
                                <th
                                    :aria-sort="
                                        sortField === 'id'
                                            ? sortDir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    "
                                    class="px-3 py-1 text-left text-xs font-medium text-muted-foreground"
                                >
                                    <button
                                        type="button"
                                        aria-label="Сортировать по ID"
                                        class="inline-flex min-h-11 items-center gap-1 rounded-sm text-left hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        @click="toggleSort('id')"
                                    >
                                        ID
                                        <component
                                            :is="SortIcon('id')"
                                            class="h-3 w-3"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                                <th
                                    :aria-sort="
                                        sortField === 'name'
                                            ? sortDir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    "
                                    class="px-3 py-1 text-left text-xs font-medium text-muted-foreground"
                                >
                                    <button
                                        type="button"
                                        aria-label="Сортировать по наименованию"
                                        class="inline-flex min-h-11 items-center gap-1 rounded-sm text-left hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        @click="toggleSort('name')"
                                    >
                                        Наименование
                                        <component
                                            :is="SortIcon('name')"
                                            class="h-3 w-3"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                                <th
                                    class="px-3 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Проект и заявитель
                                </th>
                                <th
                                    :aria-sort="
                                        sortField === 'total_price'
                                            ? sortDir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    "
                                    class="px-3 py-1 text-left text-xs font-medium text-muted-foreground"
                                >
                                    <button
                                        type="button"
                                        aria-label="Сортировать по сумме"
                                        class="inline-flex min-h-11 items-center gap-1 rounded-sm text-left hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        @click="toggleSort('total_price')"
                                    >
                                        Сумма
                                        <component
                                            :is="SortIcon('total_price')"
                                            class="h-3 w-3"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                                <th
                                    :aria-sort="
                                        sortField === 'status'
                                            ? sortDir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    "
                                    class="px-3 py-1 text-left text-xs font-medium text-muted-foreground"
                                >
                                    <button
                                        type="button"
                                        aria-label="Сортировать по статусу"
                                        class="inline-flex min-h-11 items-center gap-1 rounded-sm text-left hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        @click="toggleSort('status')"
                                    >
                                        Статус
                                        <component
                                            :is="SortIcon('status')"
                                            class="h-3 w-3"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                                <th
                                    :aria-sort="
                                        sortField === 'created_at'
                                            ? sortDir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    "
                                    class="px-3 py-1 text-left text-xs font-medium text-muted-foreground"
                                >
                                    <button
                                        type="button"
                                        aria-label="Сортировать по дате создания"
                                        class="inline-flex min-h-11 items-center gap-1 rounded-sm text-left hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        @click="toggleSort('created_at')"
                                    >
                                        Создана<component
                                            :is="SortIcon('created_at')"
                                            class="h-3 w-3"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                                <th
                                    class="px-3 py-3 text-right text-xs font-medium text-muted-foreground"
                                >
                                    Действия
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="req in requests.data"
                                :key="req.id"
                                class="border-b border-border/50 transition-colors hover:bg-accent"
                            >
                                <td class="px-3 py-3">
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                detailSection,
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium text-foreground hover:underline"
                                        >#{{ req.id }}</Link
                                    >
                                </td>
                                <td
                                    class="max-w-sm min-w-52 px-3 py-3 text-foreground"
                                >
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                detailSection,
                                                requestListPage.url,
                                            )
                                        "
                                        class="block font-medium [overflow-wrap:anywhere] hover:underline"
                                        >{{ req.name }}</Link
                                    >
                                    <!-- Type sits under the name instead of a
                                         column of its own, so the table fits. -->
                                    <RequestTypeLabel :type="req.type" />
                                </td>
                                <td
                                    class="max-w-56 min-w-36 px-3 py-3 text-muted-foreground"
                                    :title="
                                        [req.project, req.applicant]
                                            .filter(Boolean)
                                            .join(' · ') || undefined
                                    "
                                >
                                    <span
                                        class="line-clamp-2 [overflow-wrap:anywhere]"
                                        >{{ req.project ?? '—' }}</span
                                    >
                                    <span
                                        class="mt-1 line-clamp-2 text-xs [overflow-wrap:anywhere]"
                                        >{{ req.applicant ?? '—' }}</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-3 font-medium whitespace-nowrap"
                                >
                                    <MoneyAmount
                                        nowrap
                                        :amount="req.total_price"
                                        :currency="req.currency"
                                        currency-class="text-inherit"
                                    />
                                </td>
                                <td class="px-3 py-3">
                                    <RequestStatusBadge :status="req.status" />
                                    <span
                                        v-if="req.approvals_count"
                                        class="mt-1 block text-xs whitespace-nowrap text-muted-foreground"
                                        >Согласовано {{ req.approved_count }}/{{
                                            req.approvals_count
                                        }}</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-3 text-xs text-muted-foreground"
                                >
                                    {{ req.created_at }}
                                    <!-- Deleted view: the deletion date sits under the
                                         creation date instead of a column of its own,
                                         so «Восстановить» stays inside the table. -->
                                    <span
                                        v-if="showingDeleted"
                                        class="mt-1 block text-foreground"
                                        >Удалена
                                        {{ req.deleted_at ?? '—' }}</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-3 text-right whitespace-nowrap"
                                >
                                    <Button
                                        type="button"
                                        v-if="showingDeleted"
                                        variant="outline"
                                        size="sm"
                                        class="gap-1.5"
                                        title="Восстановить заявку"
                                        @click="restoreRequest(req.id)"
                                    >
                                        <Undo2 class="h-3.5 w-3.5" />
                                        Восстановить
                                    </Button>
                                    <template v-else-if="req.can_delete">
                                        <RequestDeleteAction
                                            :request-id="req.id"
                                            :armed="
                                                showDeleteConfirm === req.id
                                            "
                                            layout="table"
                                            @arm="confirmDelete(req.id)"
                                            @confirm="deleteRequest(req.id)"
                                        />
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <ul
                    v-if="requests.data.length"
                    class="divide-y divide-border @min-[64rem]:hidden"
                    aria-label="Заявки"
                >
                    <RequestListItem
                        v-for="req in requests.data"
                        :key="req.id"
                        :href="
                            requestDetailHref(
                                req.id,
                                detailSection,
                                requestListPage.url,
                            )
                        "
                        :id="req.id"
                        :name="req.name"
                        :status="req.status"
                        :type="req.type"
                        :project="req.project"
                        :applicant="req.applicant"
                        :amount="req.total_price"
                        :currency="req.currency"
                        :date="
                            showingDeleted && req.deleted_at
                                ? 'Удалена ' + req.deleted_at
                                : req.created_at
                        "
                        :note="
                            req.approvals_count
                                ? `Согласовано ${req.approved_count}/${req.approvals_count}`
                                : null
                        "
                    >
                        <template
                            v-if="showingDeleted || req.can_delete"
                            #actions
                        >
                            <Button
                                type="button"
                                v-if="showingDeleted"
                                variant="outline"
                                class="min-h-11 gap-1.5"
                                @click="restoreRequest(req.id)"
                            >
                                <Undo2 class="h-3.5 w-3.5" />
                                Восстановить
                            </Button>
                            <template v-else>
                                <RequestDeleteAction
                                    :request-id="req.id"
                                    :armed="showDeleteConfirm === req.id"
                                    layout="card"
                                    @arm="confirmDelete(req.id)"
                                    @confirm="deleteRequest(req.id)"
                                />
                            </template>
                        </template>
                    </RequestListItem>
                </ul>
                <div v-if="!requests.data.length">
                    <ContentState>
                        <p class="text-base font-medium">
                            {{
                                Object.values(filterValues).some(
                                    (v) => v && v !== 'all',
                                ) || attention
                                    ? 'Нет заявок по выбранным условиям'
                                    : showingDeleted
                                      ? 'Нет удалённых заявок'
                                      : 'Заявок пока нет'
                            }}
                        </p>
                        <p class="mt-2 text-sm text-muted-foreground">
                            {{
                                Object.values(filterValues).some(
                                    (v) => v && v !== 'all',
                                ) || attention
                                    ? 'Измените фильтры или сбросьте их, чтобы увидеть остальные заявки.'
                                    : 'Отправленные на согласование заявки появятся здесь. Новую можно подготовить кнопкой «Новая заявка» в меню.'
                            }}
                        </p>
                        <Button
                            type="button"
                            v-if="
                                Object.values(filterValues).some(
                                    (v) => v && v !== 'all',
                                ) || attention
                            "
                            variant="outline"
                            class="mt-4"
                            @click="resetFilters"
                            >Сбросить фильтры</Button
                        >
                    </ContentState>
                </div>
                <ListPagination
                    :paginator="requests"
                    label="Страницы заявок"
                    preserve-state
                    class="border-t border-border px-4 py-3"
                />
            </Card>
        </AppPage>
    </AppLayout>
</template>
