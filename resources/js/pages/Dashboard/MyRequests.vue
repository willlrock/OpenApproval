<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FilterBar from '@/components/FilterBar.vue';
import type { FilterField } from '@/components/FilterBar.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import ListLoadError from '@/components/patterns/ListLoadError.vue';
import ListPagination from '@/components/patterns/ListPagination.vue';
import ListResultCount from '@/components/patterns/ListResultCount.vue';
import ListTableHead from '@/components/patterns/ListTableHead.vue';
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
    requestStatusLabels,
    requestTypeFilterOptions,
} from '@/lib/requestLabels';
import { requestListBreadcrumbs } from '@/lib/requestLists';
import { myRequests as myRequestsRoute } from '@/routes';
import { deleteMethod as requestDeleteRoute } from '@/routes/requests';
import type { ApprovalListRow, BreadcrumbItem, PaginatedData } from '@/types';

type RequestItem = ApprovalListRow;

const requestListPage = usePage();

const props = defineProps<{
    requests: PaginatedData<RequestItem>;
    filters: Record<string, string>;
}>();

const breadcrumbs: BreadcrumbItem[] = requestListBreadcrumbs(
    myRequestsRoute().url,
);

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? 'all');
const type = ref(props.filters.type ?? 'all');

const filtersBar = ref<InstanceType<typeof FilterBar> | null>(null);

function applyFilters() {
    filtersBar.value?.cancelPending();
    const params: Record<string, string> = {};
    if (search.value) params.search = search.value;
    if (status.value && status.value !== 'all') params.status = status.value;
    if (type.value && type.value !== 'all') params.type = type.value;
    router.get(myRequestsRoute().url, params, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filtersBar.value?.cancelPending();
    search.value = '';
    status.value = 'all';
    type.value = 'all';
    router.get(
        myRequestsRoute().url,
        {},
        { preserveState: true, replace: true },
    );
}

const filterFields: FilterField[] = [
    {
        key: 'search',
        label: 'Поиск',
        type: 'search',
        placeholder: 'ID, название, поставщик…',
    },
    {
        key: 'status',
        label: 'Статус',
        options: [
            { value: 'all', label: 'Все статусы' },
            ...Object.entries(requestStatusLabels)
                .filter(([key]) => key !== RequestStatus.DRAFT)
                .map(([value, label]) => ({ value, label })),
        ],
    },
    {
        key: 'type',
        label: 'Тип',
        options: requestTypeFilterOptions,
    },
];
const filterValues = computed({
    get: () => ({
        search: search.value,
        status: status.value,
        type: type.value,
    }),
    set: (values) => {
        search.value = values.search;
        status.value = values.status;
        type.value = values.type;
    },
});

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

const { loading: listLoading, error: listError } = useListFeedback(
    myRequestsRoute().url,
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage
            ><PageHeader title="Отправленные мной"
                ><template #meta
                    ><ListResultCount
                        :loading="listLoading"
                        :total="requests.total" /></template
            ></PageHeader>
            <ListLoadError :message="listError" @retry="applyFilters" />
            <FilterBar
                ref="filtersBar"
                v-model:values="filterValues"
                :fields="filterFields"
                @apply="applyFilters"
                @reset="resetFilters"
            />

            <!-- Table -->
            <Card class="@container">
                <div class="hidden overflow-x-auto @min-[64rem]:block">
                    <table
                        class="w-full text-sm"
                        aria-label="Отправленные мной"
                    >
                        <ListTableHead
                            :columns="[
                                'ID',
                                'Наименование',
                                'Проект',
                                'Сумма',
                                'Статус',
                                'Дата',
                                { label: 'Действия', align: 'right' },
                            ]"
                        />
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
                                                'overview',
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium text-foreground hover:underline"
                                        >#{{ req.id }}</Link
                                    >
                                </td>
                                <td
                                    class="max-w-sm min-w-60 px-3 py-3 text-foreground"
                                >
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                'overview',
                                                requestListPage.url,
                                            )
                                        "
                                        class="block font-medium [overflow-wrap:anywhere] hover:underline"
                                        >{{ req.name }}</Link
                                    >
                                    <RequestTypeLabel :type="req.type" />
                                </td>
                                <td
                                    class="max-w-48 min-w-32 px-3 py-3 text-muted-foreground"
                                    :title="req.project ?? undefined"
                                >
                                    <span
                                        class="line-clamp-2 [overflow-wrap:anywhere]"
                                        >{{ req.project ?? '—' }}</span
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
                                </td>
                                <td
                                    class="px-3 py-3 text-right whitespace-nowrap"
                                >
                                    <template v-if="req.can_delete">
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
                    aria-label="Отправленные мной"
                >
                    <RequestListItem
                        v-for="req in requests.data"
                        :key="req.id"
                        :href="
                            requestDetailHref(
                                req.id,
                                'overview',
                                requestListPage.url,
                            )
                        "
                        :id="req.id"
                        :name="req.name"
                        :status="req.status"
                        :type="req.type"
                        :project="req.project"
                        :amount="req.total_price"
                        :currency="req.currency"
                        :date="req.created_at"
                        :note="
                            req.approvals_count
                                ? `Согласовано ${req.approved_count}/${req.approvals_count}`
                                : null
                        "
                    >
                        <template v-if="req.can_delete" #actions>
                            <RequestDeleteAction
                                :request-id="req.id"
                                :armed="showDeleteConfirm === req.id"
                                layout="card"
                                @arm="confirmDelete(req.id)"
                                @confirm="deleteRequest(req.id)"
                            />
                        </template>
                    </RequestListItem>
                </ul>
                <div v-if="!requests.data.length">
                    <ContentState>
                        <p class="text-sm">
                            {{
                                search || status !== 'all' || type !== 'all'
                                    ? 'По выбранным фильтрам заявки не найдены'
                                    : 'У вас пока нет заявок'
                            }}
                        </p>
                        <template
                            v-if="search || status !== 'all' || type !== 'all'"
                            #actions
                        >
                            <Button variant="outline" @click="resetFilters"
                                >Сбросить фильтры</Button
                            >
                        </template>
                    </ContentState>
                </div>
                <ListPagination
                    :paginator="requests"
                    label="Страницы моих заявок"
                    preserve-state
                    class="border-t border-border px-4 py-3"
                />
            </Card>
        </AppPage>
    </AppLayout>
</template>
