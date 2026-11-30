<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { CheckCircle, XCircle, Clock } from 'lucide-vue-next';
import { ref, computed } from 'vue';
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
import RequestListItem from '@/components/patterns/RequestListItem.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useListFeedback } from '@/composables/useListFeedback';
import AppLayout from '@/layouts/AppLayout.vue';
import { requestDetailHref } from '@/lib/request-detail';
import { requestListBreadcrumbs } from '@/lib/requestLists';
import { myApprovals as myApprovalsRoute } from '@/routes';
import type { BreadcrumbItem, PaginatedData } from '@/types';

interface ActiveItem {
    id: number;
    type: string;
    name: string;
    currency: string | null;
    total_price: number | null;
    status: string;
    created_at: string;
    project: string | null;
    applicant: string | null;
    approvals_count: number;
    approved_count: number;
}

interface HistoryItem {
    decision_id: number;
    version: number;
    id: number;
    type: string;
    name: string;
    currency: string | null;
    total_price: number | null;
    status: string;
    project: string | null;
    applicant: string | null;
    approval_status: string;
    approval_date: string | null;
    approval_comment: string | null;
    level: number;
}

const requestListPage = usePage();

const props = defineProps<{
    active: PaginatedData<ActiveItem>;
    history: PaginatedData<HistoryItem>;
    filters: Record<string, string>;
    activeCount: number;
}>();

const breadcrumbs: BreadcrumbItem[] = requestListBreadcrumbs(
    myApprovalsRoute().url,
);

const tab = ref(props.filters.tab ?? 'active');
const search = ref(props.filters.search ?? '');

const filtersBar = ref<InstanceType<typeof FilterBar> | null>(null);

function applyFilters() {
    filtersBar.value?.cancelPending();
    const params: Record<string, string> = {};
    if (search.value) params.search = search.value;
    if (tab.value !== 'active') params.tab = tab.value;
    router.get(myApprovalsRoute().url, params, {
        preserveState: true,
        replace: true,
    });
}

function switchTab(newTab: string) {
    tab.value = newTab;
    applyFilters();
}

function resetFilters() {
    filtersBar.value?.cancelPending();
    search.value = '';
    tab.value = 'active';
    router.get(
        myApprovalsRoute().url,
        {},
        { preserveState: true, replace: true },
    );
}

const filterFields = computed<FilterField[]>(() => [
    {
        key: 'search',
        label: 'Поиск',
        type: 'search',
        placeholder: 'ID или название',
    },
]);
const filterValues = computed({
    get: () => ({ search: search.value }),
    set: (values) => {
        search.value = values.search;
    },
});
const { loading: listLoading, error: listError } = useListFeedback(
    myApprovalsRoute().url,
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage>
            <PageHeader
                title="На согласование"
                :description="`Требуют решения: ${activeCount}`"
                ><template #meta
                    ><ListResultCount
                        :loading="listLoading"
                        :total="
                            tab === 'active' ? active.total : history.total
                        " /></template></PageHeader
            ><ListLoadError :message="listError" @retry="applyFilters" />
            <!-- Tabs + Search -->
            <FilterBar
                ref="filtersBar"
                v-model:values="filterValues"
                :fields="filterFields"
                @apply="applyFilters"
                @reset="resetFilters"
                ><template #leading
                    ><div class="flex gap-2">
                        <Button
                            type="button"
                            :variant="tab === 'active' ? 'default' : 'outline'"
                            @click="switchTab('active')"
                            :aria-pressed="tab === 'active'"
                            class="gap-2"
                        >
                            <Clock class="h-4 w-4" />
                            Активные
                            <Badge
                                v-if="activeCount > 0"
                                variant="secondary"
                                class="ml-1"
                            >
                                {{ activeCount }}
                            </Badge>
                        </Button>
                        <Button
                            type="button"
                            :variant="tab === 'history' ? 'default' : 'outline'"
                            @click="switchTab('history')"
                            :aria-pressed="tab === 'history'"
                            class="gap-2"
                        >
                            <CheckCircle class="h-4 w-4" />
                            История
                        </Button>
                    </div></template
                ></FilterBar
            >

            <!-- Active Tab -->
            <Card v-if="tab === 'active'" class="@container">
                <div class="hidden overflow-x-auto @min-[64rem]:block">
                    <table
                        class="w-full text-sm"
                        aria-label="Активные согласования"
                    >
                        <ListTableHead
                            :columns="[
                                'ID',
                                'Наименование',
                                'Проект',
                                'Заявитель',
                                'Сумма',
                                'Согласовано',
                                'Дата',
                            ]"
                        />
                        <tbody>
                            <tr
                                v-for="req in active.data"
                                :key="req.id"
                                class="border-b border-border/50 transition-colors hover:bg-accent"
                            >
                                <td class="px-3 py-3">
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                'approval',
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium text-foreground hover:underline"
                                    >
                                        #{{ req.id }}
                                    </Link>
                                </td>
                                <td
                                    class="max-w-80 min-w-52 px-3 py-3 text-foreground"
                                >
                                    <Link
                                        :href="
                                            requestDetailHref(
                                                req.id,
                                                'approval',
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium [overflow-wrap:anywhere] hover:underline"
                                        >{{ req.name }}</Link
                                    >
                                </td>
                                <td
                                    class="max-w-56 min-w-36 px-3 py-3 text-muted-foreground"
                                    :title="req.project ?? undefined"
                                >
                                    <span
                                        class="line-clamp-2 [overflow-wrap:anywhere]"
                                        >{{ req.project ?? '—' }}</span
                                    >
                                </td>
                                <td
                                    class="max-w-44 px-3 py-3 text-muted-foreground"
                                    :title="req.applicant ?? undefined"
                                >
                                    <span
                                        class="line-clamp-2 [overflow-wrap:anywhere]"
                                        >{{ req.applicant ?? '—' }}</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-3 font-medium whitespace-nowrap text-foreground"
                                >
                                    <template v-if="req.total_price != null">
                                        <MoneyAmount
                                            nowrap
                                            :amount="req.total_price"
                                            :currency="req.currency"
                                            currency-class="text-inherit"
                                        />
                                    </template>
                                    <template v-else>
                                        <span class="text-muted-foreground"
                                            >—</span
                                        >
                                    </template>
                                </td>
                                <td
                                    class="px-3 py-3 text-xs text-muted-foreground"
                                >
                                    {{ req.approved_count }}/{{
                                        req.approvals_count
                                    }}
                                </td>
                                <td
                                    class="px-3 py-3 text-xs text-muted-foreground"
                                >
                                    {{ req.created_at }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <ul
                    v-if="active.data.length"
                    class="divide-y divide-border @min-[64rem]:hidden"
                    aria-label="Активные согласования"
                >
                    <RequestListItem
                        v-for="req in active.data"
                        :key="req.id"
                        :href="
                            requestDetailHref(
                                req.id,
                                'approval',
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
                        :date="req.created_at"
                        :note="
                            req.approvals_count
                                ? `Согласовано ${req.approved_count}/${req.approvals_count}`
                                : null
                        "
                    />
                </ul>
                <div v-if="!active.data.length">
                    <ContentState>
                        <p class="text-sm">
                            {{
                                search
                                    ? 'Нет результатов по вашему запросу'
                                    : 'Всё разобрано — активных согласований нет'
                            }}
                        </p>
                    </ContentState>
                </div>
                <ListPagination
                    :paginator="active"
                    label="Страницы активных согласований"
                    preserve-state
                    class="border-t border-border px-4 py-3"
                />
            </Card>

            <!-- History Tab -->
            <Card v-if="tab === 'history'" class="@container">
                <div class="hidden overflow-x-auto @min-[64rem]:block">
                    <table
                        class="w-full text-sm"
                        aria-label="История согласований"
                    >
                        <ListTableHead
                            :columns="[
                                'ID',
                                'Наименование',
                                'Проект',
                                'Заявитель',
                                'Сумма',
                                'Решение',
                                'Уровень',
                                'Дата',
                            ]"
                        />
                        <tbody>
                            <tr
                                v-for="item in history.data"
                                :key="item.decision_id"
                                class="border-b border-border/50 transition-colors hover:bg-accent"
                            >
                                <td class="px-3 py-3">
                                    <Link
                                        v-if="item.id"
                                        :href="
                                            requestDetailHref(
                                                item.id,
                                                'approval',
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium text-foreground hover:underline"
                                    >
                                        #{{ item.id }}
                                    </Link>
                                </td>
                                <td
                                    class="max-w-80 min-w-52 px-3 py-3 text-foreground"
                                >
                                    <Link
                                        v-if="item.id"
                                        :href="
                                            requestDetailHref(
                                                item.id,
                                                'approval',
                                                requestListPage.url,
                                            )
                                        "
                                        class="font-medium [overflow-wrap:anywhere] hover:underline"
                                        >{{ item.name ?? '—' }}</Link
                                    >
                                    <span v-else>{{ item.name ?? '—' }}</span>
                                </td>
                                <td
                                    class="max-w-56 min-w-36 px-3 py-3 text-muted-foreground"
                                    :title="item.project ?? undefined"
                                >
                                    <span
                                        class="line-clamp-2 [overflow-wrap:anywhere]"
                                        >{{ item.project ?? '—' }}</span
                                    >
                                </td>
                                <td
                                    class="max-w-44 px-3 py-3 text-muted-foreground"
                                    :title="item.applicant ?? undefined"
                                >
                                    <span
                                        class="line-clamp-2 [overflow-wrap:anywhere]"
                                        >{{ item.applicant ?? '—' }}</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-3 font-medium whitespace-nowrap text-foreground"
                                >
                                    <template v-if="item.total_price != null">
                                        <MoneyAmount
                                            nowrap
                                            :amount="item.total_price"
                                            :currency="item.currency"
                                            currency-class="text-inherit"
                                        />
                                    </template>
                                    <template v-else>
                                        <span class="text-muted-foreground"
                                            >—</span
                                        >
                                    </template>
                                </td>
                                <td class="px-3 py-3">
                                    <span
                                        v-if="
                                            item.approval_status === 'approved'
                                        "
                                        class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-950 dark:text-emerald-400"
                                    >
                                        <CheckCircle class="h-3 w-3" />
                                        Одобрено
                                    </span>
                                    <span
                                        v-else
                                        class="inline-flex items-center gap-1 rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700 dark:bg-red-950 dark:text-red-400"
                                    >
                                        <XCircle class="h-3 w-3" />
                                        Отклонено
                                    </span>
                                    <p
                                        v-if="item.approval_comment"
                                        class="mt-1 text-xs [overflow-wrap:anywhere] text-muted-foreground italic"
                                    >
                                        {{ item.approval_comment }}
                                    </p>
                                </td>
                                <td
                                    class="px-3 py-3 text-center text-xs text-muted-foreground"
                                >
                                    {{ item.level }}
                                    <span class="mt-1 block"
                                        >Версия {{ item.version }}</span
                                    >
                                </td>
                                <td
                                    class="px-3 py-3 text-xs text-muted-foreground"
                                >
                                    {{ item.approval_date ?? '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <ul
                    v-if="history.data.length"
                    class="divide-y divide-border @min-[64rem]:hidden"
                    aria-label="История согласований"
                >
                    <RequestListItem
                        v-for="item in history.data"
                        :key="item.decision_id"
                        :href="
                            item.id
                                ? requestDetailHref(
                                      item.id,
                                      'approval',
                                      requestListPage.url,
                                  )
                                : requestListPage.url
                        "
                        :id="item.id"
                        :name="item.name ?? '—'"
                        :status="item.status"
                        :type="item.type"
                        :project="item.project"
                        :applicant="item.applicant"
                        :amount="item.total_price"
                        :currency="item.currency"
                        :date="item.approval_date"
                        :note="
                            [
                                `Уровень ${item.level} · версия ${item.version}`,
                                item.approval_comment,
                            ]
                                .filter(Boolean)
                                .join(' · ')
                        "
                    >
                        <template #badge>
                            <span
                                v-if="item.approval_status === 'approved'"
                                class="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-emerald-700 dark:bg-emerald-950 dark:text-emerald-400"
                            >
                                <CheckCircle class="h-3 w-3" />
                                Одобрено
                            </span>
                            <span
                                v-else
                                class="inline-flex shrink-0 items-center gap-1 rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-red-700 dark:bg-red-950 dark:text-red-400"
                            >
                                <XCircle class="h-3 w-3" />
                                Отклонено
                            </span>
                        </template>
                    </RequestListItem>
                </ul>
                <div v-if="!history.data.length">
                    <ContentState>
                        <p class="text-sm">История согласований пуста</p>
                    </ContentState>
                </div>
                <ListPagination
                    :paginator="history"
                    label="Страницы истории согласований"
                    preserve-state
                    class="border-t border-border px-4 py-3"
                />
            </Card>
        </AppPage>
    </AppLayout>
</template>
