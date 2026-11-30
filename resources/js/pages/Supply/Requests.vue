<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import FilterBar from '@/components/FilterBar.vue';
import type { FilterField } from '@/components/FilterBar.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import ListLoadError from '@/components/patterns/ListLoadError.vue';
import ListPagination from '@/components/patterns/ListPagination.vue';
import ListResultCount from '@/components/patterns/ListResultCount.vue';
import MoneyAmount from '@/components/patterns/MoneyAmount.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import RequestStatusBadge from '@/components/patterns/RequestStatusBadge.vue';

import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useListFeedback } from '@/composables/useListFeedback';
import AppLayout from '@/layouts/AppLayout.vue';
import { requestDetailHref } from '@/lib/request-detail';
import { RequestStatus, requestStatusOptions } from '@/lib/requestLabels';
import { requestListBreadcrumbs } from '@/lib/requestLists';
import { requests as supplyRequestsRoute } from '@/routes/supply';
import type {
    BreadcrumbItem,
    PaginatedData,
    ProjectOption,
    SupplyListRow,
} from '@/types';

type RequestItem = SupplyListRow;

const requestListPage = usePage();

const props = defineProps<{
    requests: PaginatedData<RequestItem>;
    projects: ProjectOption[];
    filters: Record<string, string>;
}>();

const breadcrumbs: BreadcrumbItem[] = requestListBreadcrumbs(
    supplyRequestsRoute().url,
);

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? 'all');
const projectId = ref(props.filters.project_id ?? 'all');

const hasActiveFilters = computed(() =>
    Boolean(
        search.value || status.value !== 'all' || projectId.value !== 'all',
    ),
);

const filtersBar = ref<InstanceType<typeof FilterBar> | null>(null);

function applyFilters() {
    filtersBar.value?.cancelPending();
    const params: Record<string, string> = {};
    if (search.value) params.search = search.value;
    if (status.value && status.value !== 'all') params.status = status.value;
    if (projectId.value && projectId.value !== 'all')
        params.project_id = projectId.value;
    router.get(supplyRequestsRoute().url, params, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filtersBar.value?.cancelPending();
    search.value = '';
    status.value = 'all';
    projectId.value = 'all';
    router.get(
        supplyRequestsRoute().url,
        {},
        {
            preserveState: true,
            replace: true,
        },
    );
}

const filterFields = computed<FilterField[]>(() => [
    {
        key: 'search',
        label: 'Поиск',
        type: 'search',
        placeholder: 'ID или название',
    },
    {
        key: 'status',
        label: 'Статус',
        options: [
            { value: 'all', label: 'Все' },
            ...requestStatusOptions([
                RequestStatus.PENDING_SUPPLY,
                RequestStatus.APPROVAL_PAUSED,
                RequestStatus.PENDING_APPROVAL,
                RequestStatus.APPROVED,
                RequestStatus.REJECTED,
                RequestStatus.PAID,
                RequestStatus.CANCELLED,
            ]),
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
]);
const filterValues = computed({
    get: () => ({
        search: search.value,
        status: status.value,
        project_id: projectId.value,
    }),
    set: (values) => {
        search.value = values.search;
        status.value = values.status;
        projectId.value = values.project_id;
    },
});
const { loading: listLoading, error: listError } = useListFeedback(
    supplyRequestsRoute().url,
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage>
            <PageHeader
                title="Очередь снабжения"
                description="Заявки для обработки, передачи на согласование и просмотра результата."
                ><template #meta
                    ><ListResultCount
                        :loading="listLoading"
                        :total="requests.total" /></template></PageHeader
            ><ListLoadError :message="listError" @retry="applyFilters" />
            <FilterBar
                ref="filtersBar"
                v-model:values="filterValues"
                :fields="filterFields"
                @apply="applyFilters"
                @reset="resetFilters"
            />

            <!-- Table -->
            <Card :aria-busy="listLoading">
                <div class="overflow-x-auto">
                    <table
                        class="w-full text-sm"
                        aria-label="Очередь снабжения"
                    >
                        <thead>
                            <tr class="border-b border-border bg-muted/50">
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    ID
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Наименование
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Проект
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Заявитель
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Позиций
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Сумма
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Статус
                                </th>
                                <th
                                    class="px-4 py-3 text-left text-xs font-medium text-muted-foreground"
                                >
                                    Дата
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="req in requests.data"
                                :key="req.id"
                                class="border-b border-border/50 transition-colors hover:bg-accent"
                            >
                                <td class="px-4 py-3">
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                'supply',
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium text-foreground hover:underline"
                                        >#{{ req.id }}</Link
                                    >
                                </td>
                                <td
                                    class="max-w-80 min-w-52 px-4 py-3 text-foreground"
                                >
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                'supply',
                                                requestListPage.url,
                                            )
                                        "
                                        class="block font-medium break-words hover:underline"
                                        >{{ req.name }}</Link
                                    >
                                </td>
                                <td class="px-4 py-3 text-muted-foreground">
                                    {{ req.project ?? '—' }}
                                </td>
                                <td class="px-4 py-3 text-muted-foreground">
                                    <div>{{ req.applicant ?? '—' }}</div>
                                    <div
                                        v-if="req.applicant_phone"
                                        class="text-xs"
                                    >
                                        {{ req.applicant_phone }}
                                    </div>
                                </td>
                                <td
                                    class="px-4 py-3 text-center text-muted-foreground"
                                >
                                    {{ req.items_count }}
                                </td>
                                <td class="px-4 py-3 font-medium">
                                    <MoneyAmount
                                        nowrap
                                        :amount="req.total_price"
                                        :currency="req.currency"
                                        currency-class="text-inherit"
                                    />
                                </td>
                                <td class="px-4 py-3">
                                    <RequestStatusBadge :status="req.status" />
                                </td>
                                <td
                                    class="px-4 py-3 text-xs whitespace-nowrap text-muted-foreground"
                                >
                                    {{ req.created_at }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <ContentState v-if="!requests.data.length">
                        <p class="text-sm font-medium text-foreground">
                            {{
                                hasActiveFilters
                                    ? 'По этим фильтрам заявок нет'
                                    : 'Заявок для снабжения пока нет'
                            }}
                        </p>
                        <Button
                            v-if="hasActiveFilters"
                            variant="link"
                            class="mt-2"
                            @click="resetFilters"
                            >Сбросить фильтры</Button
                        >
                    </ContentState>
                </div>
                <ListPagination
                    :paginator="requests"
                    label="Страницы очереди снабжения"
                    preserve-state
                    class="border-t border-border px-4 py-3"
                />
            </Card>
        </AppPage>
    </AppLayout>
</template>
