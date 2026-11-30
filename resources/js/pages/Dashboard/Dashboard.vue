<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import CreateRequestMenu from '@/components/CreateRequestMenu.vue';
import type { FilterField } from '@/components/FilterBar.vue';
import FilterBar from '@/components/FilterBar.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import BarList from '@/components/patterns/BarList.vue';
import type { BarListItem } from '@/components/patterns/BarList.vue';
import ChartCard from '@/components/patterns/ChartCard.vue';
import ColumnChart from '@/components/patterns/ColumnChart.vue';
import type { ColumnCategory } from '@/components/patterns/ColumnChart.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import MoneyAmount from '@/components/patterns/MoneyAmount.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import SegmentedBar from '@/components/patterns/SegmentedBar.vue';
import type { Segment } from '@/components/patterns/SegmentedBar.vue';
import { Button } from '@/components/ui/button';
import { useListFeedback } from '@/composables/useListFeedback';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCount, pluralForm } from '@/lib/formatCount';
import { RequestStatus } from '@/lib/requestLabels';
import { formatMoney } from '@/lib/requestPresentation';
import {
    dashboard as dashboardRoute,
    myApprovals as myApprovalsRoute,
    requests as requestsRoute,
} from '@/routes';
import type { BreadcrumbItem } from '@/types';

type Money = {
    approved: number;
    paid: number;
    remaining: number;
    overdue: number;
    rejected: number;
};
type DueBucket =
    | 'overdue'
    | 'rejected'
    | 'week1'
    | 'week2'
    | 'week3'
    | 'week4'
    | 'later'
    | 'undated';

interface ProjectStat {
    id: number;
    name: string;
    total_count: number;
    approved_sums: Record<string, number>;
}

const props = defineProps<{
    filters: Record<string, string>;
    projects: { id: number; name: string }[];
    role: string;
    myQueueCount: number;
    counts: Record<string, number>;
    stuckAfterHours: number;
    financialSummary: Record<string, Money>;
    attention: {
        overduePayment: number;
        paymentRejected: number;
        overdueSupply: number;
        stuckApproval: number;
    };
    paymentDataIssues: number;
    undatedPayments: number;
    projectStats: ProjectStat[];
    charts: {
        months: { key: string; label: string }[];
        moneyByMonth: Record<string, { approved: number[]; paid: number[] }>;
        decisionDays: { median: number | null; count: number }[];
        paymentsDue: Record<string, Record<DueBucket, number>>;
    };
}>();

// ── Filters: one row above everything they scope ─────────────────────────
const filters = ref<Record<string, string>>({
    project_id: props.filters.project_id || 'all',
    date_from: props.filters.date_from || '',
    date_to: props.filters.date_to || '',
});
const filterFields = computed<FilterField[]>(() => [
    {
        key: 'project_id',
        label: 'Проект',
        options: [
            { value: 'all', label: 'Все доступные' },
            ...props.projects.map((p) => ({
                value: String(p.id),
                label: p.name,
            })),
        ],
    },
    { key: 'date_from', label: 'Период с', type: 'date' },
    { key: 'date_to', label: 'Период по', type: 'date' },
]);
const { loading: refreshing, error: refreshError } = useListFeedback(
    dashboardRoute().url,
);
const filterErrors = ref<Record<string, string>>({});
const page = usePage();
watch(
    () => props.filters,
    (value) => {
        if (Object.keys(page.props.errors ?? {}).length) return;
        filterErrors.value = {};
        filters.value = {
            project_id: value.project_id || 'all',
            date_from: value.date_from || '',
            date_to: value.date_to || '',
        };
    },
);
function applyFilters() {
    filterErrors.value = {};
    if (
        filters.value.date_from &&
        filters.value.date_to &&
        filters.value.date_from > filters.value.date_to
    ) {
        filterErrors.value = {
            date_to: 'Конец периода должен быть не раньше его начала.',
        };
        return;
    }
    const params = Object.fromEntries(
        Object.entries(filters.value).filter(
            ([, value]) => value && value !== 'all',
        ),
    );
    router.get(dashboardRoute().url, params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onError: (errors) => {
            filterErrors.value = errors;
        },
    });
}
function resetFilters() {
    filters.value = { project_id: 'all', date_from: '', date_to: '' };
    applyFilters();
}
/**
 * «Все заявки» narrowed to what a tile or chart part shows. Current work
 * (attention, what is due) is not limited by the creation period.
 */
function listUrl(extra: Record<string, string> = {}, withPeriod = true) {
    const scope = { ...props.filters };
    if (!withPeriod) {
        delete scope.date_from;
        delete scope.date_to;
    }
    return requestsRoute.url({ query: { ...scope, ...extra } });
}
const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Обзор', href: dashboardRoute().url },
];

// ── What needs me: only non-zero tiles; a calm line otherwise ────────────
const attentionTiles = computed(() =>
    [
        {
            label: 'Ждут вашего решения',
            count: props.myQueueCount,
            href: myApprovalsRoute().url,
            description: 'Во всех проектах, на вашем этапе согласования.',
        },
        {
            label: 'Просрочена оплата',
            count: props.attention.overduePayment,
            href: listUrl({ attention: 'overdue-payment' }, false),
            description: 'Согласованный срок оплаты истёк.',
        },
        {
            label: 'Отказано в оплате',
            count: props.attention.paymentRejected,
            href: listUrl({ attention: 'payment-rejected' }, false),
            description: 'Есть транши, по которым требуется решение.',
        },
        {
            label: 'Задержана поставка',
            count: props.attention.overdueSupply,
            href: listUrl({ attention: 'overdue-supply' }, false),
            description: 'Срок поставщика истёк, дата получения не указана.',
        },
        {
            label: 'Задержано согласование',
            count: props.attention.stuckApproval,
            href: listUrl({ attention: 'stuck-approval' }, false),
            description: `Текущий этап ждёт решения ${props.stuckAfterHours} ч или дольше.`,
        },
    ].filter((tile) => tile.count > 0),
);

// ── Currency: amounts in different currencies are never added up ─────────
const currencies = computed(() =>
    [
        ...new Set([
            ...Object.keys(props.financialSummary),
            ...Object.keys(props.charts.moneyByMonth),
            ...Object.keys(props.charts.paymentsDue),
        ]),
    ].sort((a, b) => (a === 'UZS' ? -1 : b === 'UZS' ? 1 : a.localeCompare(b))),
);
const currency = ref('');
watch(
    currencies,
    (list) => {
        if (!list.includes(currency.value)) currency.value = list[0] ?? '';
    },
    { immediate: true },
);
const money = (value: number) => `${formatMoney(value)} ${currency.value}`;
const summary = computed<Money>(
    () =>
        props.financialSummary[currency.value] ?? {
            approved: 0,
            paid: 0,
            remaining: 0,
            overdue: 0,
            rejected: 0,
        },
);

// ── Charts ───────────────────────────────────────────────────────────────
// «сен 2026» → «сен» with the year underneath where it changes.
const monthCategories = computed<ColumnCategory[]>(() =>
    props.charts.months.map((month, index) => {
        const [name, year] = month.label.split(' ');
        const previousYear = props.charts.months[index - 1]?.key.slice(0, 4);
        return {
            label: name,
            sublabel: previousYear === month.key.slice(0, 4) ? '' : year,
        };
    }),
);

const moneySeries = computed(() => {
    const data = props.charts.moneyByMonth[currency.value];
    const zero = props.charts.months.map(() => 0);
    return [
        {
            label: 'Согласовано',
            color: 'var(--viz-series-1)',
            values: data?.approved ?? zero,
        },
        {
            label: 'Оплачено',
            color: 'var(--viz-series-2)',
            values: data?.paid ?? zero,
        },
    ];
});

// Ordered from what is already late to what has no date. The bars carry no
// links: amounts are per currency, while request lists are not, so a list
// would not explain the bar. The tiles above open the overdue and refused queues.
const dueBuckets: { key: DueBucket; label: string; color?: string }[] = [
    { key: 'overdue', label: 'Просрочено', color: 'var(--viz-critical)' },
    {
        key: 'rejected',
        label: 'Отказ в оплате, ждёт решения',
        color: 'var(--viz-serious)',
    },
    { key: 'week1', label: 'В ближайшие 7 дней' },
    { key: 'week2', label: 'Через 8–14 дней' },
    { key: 'week3', label: 'Через 15–21 день' },
    { key: 'week4', label: 'Через 22–30 дней' },
    { key: 'later', label: 'Позже чем через 30 дней' },
    { key: 'undated', label: 'Без срока', color: 'var(--viz-muted)' },
];
const dueItems = computed<BarListItem[]>(() => {
    const data = props.charts.paymentsDue[currency.value];
    return dueBuckets.map((bucket) => ({
        label: bucket.label,
        value: data?.[bucket.key] ?? 0,
        color: bucket.color,
    }));
});
const dueTotal = computed(() =>
    dueItems.value.reduce((sum, item) => sum + item.value, 0),
);

// One block per status, so each opens exactly the list it counts. Paused
// approval and cancellation share the colour of their family (as the status
// badges do) and appear only when they have requests.
const stageList: {
    status: string;
    label: string;
    color: string;
    darkInk?: boolean;
    optional?: boolean;
}[] = [
    {
        status: RequestStatus.PENDING_APPROVAL,
        label: 'На согласовании',
        color: 'var(--viz-stage-approval)',
        darkInk: true,
    },
    {
        status: RequestStatus.APPROVAL_PAUSED,
        label: 'Согласование приостановлено',
        color: 'var(--viz-stage-approval)',
        darkInk: true,
        optional: true,
    },
    {
        status: RequestStatus.REVISION_REQUESTED,
        label: 'На доработке',
        color: 'var(--viz-stage-revision)',
    },
    {
        status: RequestStatus.PENDING_SUPPLY,
        label: 'В снабжении',
        color: 'var(--viz-stage-supply)',
    },
    {
        status: RequestStatus.APPROVED,
        label: 'Утверждены, ждут оплаты',
        color: 'var(--viz-stage-approved)',
    },
    {
        status: RequestStatus.PAID,
        label: 'Оплачены',
        color: 'var(--viz-stage-paid)',
    },
    {
        status: RequestStatus.REJECTED,
        label: 'Отклонены',
        color: 'var(--viz-stage-stopped)',
    },
    {
        status: RequestStatus.CANCELLED,
        label: 'Отменены',
        color: 'var(--viz-muted)',
        optional: true,
    },
];
const stages = computed<Segment[]>(() =>
    stageList
        .filter((stage) => !stage.optional || props.counts[stage.status])
        .map((stage) => ({
            label: stage.label,
            color: stage.color,
            darkInk: stage.darkInk,
            value: props.counts[stage.status] ?? 0,
            href: listUrl({ status: stage.status }),
        })),
);

// What «за период» means on this page, in words.
const periodText = computed(() => {
    const day = (value: string) =>
        new Date(`${value}T00:00:00`).toLocaleDateString('ru-RU');
    const { date_from: from, date_to: to } = props.filters;
    if (from && to) return `с ${day(from)} по ${day(to)}`;
    if (from) return `с ${day(from)}`;
    if (to) return `по ${day(to)}`;
    return '';
});

// Top projects by approved amount; the tail folds into one row. Bars carry
// no link: a project's list holds every status, not just the approved sums.
const projectBars = computed<BarListItem[]>(() => {
    const ranked = props.projectStats
        .map((project) => ({
            label: project.name,
            value: Number(project.approved_sums[currency.value] ?? 0),
        }))
        .filter((item) => item.value > 0)
        .sort((a, b) => b.value - a.value);
    if (ranked.length <= 7) return ranked;
    const rest = ranked.slice(6);
    return [
        ...ranked.slice(0, 6),
        {
            label: `Другие проекты (${rest.length})`,
            value: rest.reduce((sum, item) => sum + item.value, 0),
        },
    ];
});
const singleProject = computed(() => Boolean(props.filters.project_id));

// Same-day decisions read as zero days: when every median is under a day,
// the chart counts hours instead.
const waitInHours = computed(() =>
    props.charts.decisionDays.every(
        (month) => month.median == null || month.median < 1,
    ),
);
const waitValue = (median: number | null) =>
    median == null ? null : waitInHours.value ? median * 24 : median;
const waitSeries = computed(() => [
    {
        label: 'Медиана',
        color: 'var(--viz-series-1)',
        values: props.charts.decisionDays.map((month) =>
            waitValue(month.median),
        ),
    },
]);
const wait = (value: number) =>
    waitInHours.value
        ? value < 1
            ? 'меньше часа'
            : `${Math.round(value)} ч`
        : `${value.toLocaleString('ru-RU', { maximumFractionDigits: 1 })} дн.`;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <AppPage>
            <PageHeader
                title="Обзор"
                description="Текущая работа по проекту и аналитика за выбранный период."
                class="max-sm:flex-col max-sm:gap-3"
            >
                <template #actions><CreateRequestMenu /></template>
                <template #meta
                    ><ContentState
                        v-if="refreshing"
                        kind="loading"
                        layout="inline"
                        message="Обновляем обзор…"
                /></template>
            </PageHeader>
            <FilterBar
                v-model:values="filters"
                :fields="filterFields"
                @apply="applyFilters"
                @reset="resetFilters"
            />
            <ContentState
                v-if="refreshError"
                kind="error"
                layout="notice"
                :message="refreshError"
            >
                <template #actions
                    ><Button
                        variant="outline"
                        :disabled="refreshing"
                        @click="applyFilters"
                        >Повторить</Button
                    ></template
                >
            </ContentState>
            <ContentState
                v-if="Object.keys(filterErrors).length"
                kind="error"
                layout="notice"
            >
                <p>Проверьте фильтры. Показаны предыдущие данные.</p>
                <ul class="mt-2 list-inside list-disc">
                    <li v-for="(error, key) in filterErrors" :key="key">
                        {{ error }}
                    </li>
                </ul>
            </ContentState>

            <div
                v-if="currencies.length > 1"
                class="flex flex-wrap items-center gap-2"
            >
                <span class="text-sm text-muted-foreground">Валюта</span>
                <div
                    role="radiogroup"
                    aria-label="Валюта"
                    class="inline-flex flex-wrap rounded-lg border p-0.5"
                >
                    <button
                        v-for="code in currencies"
                        :key="code"
                        type="button"
                        role="radio"
                        :aria-checked="currency === code"
                        class="min-h-11 rounded-md px-3 text-sm sm:min-h-9"
                        :class="
                            currency === code
                                ? 'bg-primary text-primary-foreground'
                                : 'text-muted-foreground hover:bg-muted'
                        "
                        @click="currency = code"
                    >
                        {{ code }}
                    </button>
                </div>
            </div>

            <!-- Current work: what is open now in the project; the period does not apply. -->
            <section aria-labelledby="work-title" class="space-y-4">
                <div>
                    <h2 id="work-title" class="text-lg font-semibold">
                        Текущая работа
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Что открыто сейчас по выбранному проекту. Период на этот
                        раздел не влияет.
                    </p>
                </div>
                <p
                    v-if="!attentionTiles.length"
                    class="flex items-start gap-2 rounded-xl border bg-muted/20 px-4 py-3 text-sm text-muted-foreground"
                >
                    <CheckCircle2
                        class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                        aria-hidden="true"
                    />
                    Решений от вас не ждут. Нет просроченных оплат, отказов в
                    оплате, задержанных поставок и согласований.
                </p>
                <ul
                    v-else
                    aria-label="Требует внимания"
                    class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5"
                >
                    <li v-for="tile in attentionTiles" :key="tile.label">
                        <Link
                            :href="tile.href"
                            class="group flex h-full flex-col rounded-xl border border-amber-600/50 bg-amber-50 p-4 transition hover:bg-muted focus-visible:outline-2 dark:bg-amber-950/30"
                        >
                            <span class="text-sm group-hover:underline">{{
                                tile.label
                            }}</span>
                            <span class="mt-1 text-2xl font-semibold">{{
                                tile.count
                            }}</span>
                            <span class="mt-1 text-xs text-muted-foreground">{{
                                tile.description
                            }}</span>
                        </Link>
                    </li>
                </ul>
                <ChartCard
                    v-if="currencies.length"
                    title="Что предстоит оплатить"
                    :description="`Остаток по утверждённым заявкам по сроку оплаты, ${currency}. Транши с отказом ждут решения и показаны отдельно.`"
                    :busy="refreshing"
                    :table="{
                        columns: ['Срок', 'К оплате'],
                        rows: dueItems.map((item) => [
                            item.label,
                            formatMoney(item.value),
                        ]),
                    }"
                >
                    <BarList
                        v-if="dueTotal"
                        :items="dueItems"
                        :format="money"
                    />
                    <p v-else class="text-sm text-muted-foreground">
                        Неоплаченных утверждённых заявок нет.
                    </p>
                </ChartCard>
            </section>

            <!-- Analytics: requests created in the period, decisions and payments made in it. -->
            <section aria-labelledby="period-title" class="space-y-4">
                <div>
                    <h2 id="period-title" class="text-lg font-semibold">
                        Аналитика за период{{
                            periodText ? ` ${periodText}` : ''
                        }}
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{
                            periodText
                                ? 'Суммы и этапы — по заявкам, созданным за эти дни. Графики решений и платежей — по дате самого решения или платежа.'
                                : 'Период не задан: суммы и этапы — за всё время, графики по месяцам — за последние полгода.'
                        }}
                    </p>
                </div>

                <template v-if="currencies.length">
                    <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <div
                            v-for="tile in [
                                {
                                    label: 'Согласовано',
                                    value: summary.approved,
                                },
                                {
                                    label: periodText
                                        ? 'Оплачено по заявкам периода'
                                        : 'Оплачено',
                                    value: summary.paid,
                                },
                                {
                                    label: 'Не оплачено',
                                    value: summary.remaining,
                                },
                            ]"
                            :key="tile.label"
                            class="rounded-xl border bg-card p-4"
                        >
                            <dt class="text-sm text-muted-foreground">
                                {{ tile.label }}
                            </dt>
                            <dd class="mt-1 text-xl font-semibold sm:text-2xl">
                                <MoneyAmount
                                    :amount="tile.value"
                                    :currency="currency"
                                    class="normal-nums"
                                />
                            </dd>
                        </div>
                        <div
                            class="rounded-xl border p-4"
                            :class="
                                summary.overdue
                                    ? 'border-red-600/40 bg-red-50 dark:bg-red-950/30'
                                    : 'bg-card'
                            "
                        >
                            <dt
                                class="flex items-center gap-1.5 text-sm text-muted-foreground"
                            >
                                <AlertTriangle
                                    v-if="summary.overdue"
                                    class="size-4 text-red-700 dark:text-red-400"
                                    aria-hidden="true"
                                />Просрочено к оплате
                            </dt>
                            <dd class="mt-1 text-xl font-semibold sm:text-2xl">
                                <MoneyAmount
                                    :amount="summary.overdue"
                                    :currency="currency"
                                    class="normal-nums"
                                />
                            </dd>
                        </div>
                    </dl>
                    <p class="text-sm text-muted-foreground">
                        Суммы — по заявкам, созданным
                        {{ periodText ? 'за эти дни' : 'за всё время' }};
                        согласованная сумма включает уже оплаченные заявки.
                        <template v-if="periodText">
                            «Оплачено по заявкам периода» учитывает все платежи
                            по этим заявкам, в том числе более поздние. График
                            «Сколько согласовали и оплатили» считает платежи,
                            сделанные в эти дни, — в том числе по более ранним
                            заявкам.
                        </template>
                        <template v-if="summary.rejected">
                            В «Не оплачено» входят транши с отказом в оплате:
                            <MoneyAmount
                                :amount="summary.rejected"
                                :currency="currency"
                                class="font-medium text-foreground"
                            />.
                        </template>
                    </p>
                    <p
                        v-if="paymentDataIssues"
                        class="rounded-lg border border-amber-500/50 p-3 text-sm"
                        role="status"
                    >
                        В
                        {{
                            formatCount(paymentDataIssues, [
                                'заявке',
                                'заявках',
                                'заявках',
                            ])
                        }}
                        суммы траншей или отметки оплаты расходятся с заявкой.
                        Данные требуют сверки.
                    </p>
                </template>

                <!-- items-start: an opened table grows its own card, not its neighbour. -->
                <div class="grid items-start gap-4 lg:grid-cols-2">
                    <ChartCard
                        v-if="currencies.length"
                        title="Сколько согласовали и оплатили"
                        :description="`По месяцам, ${currency}. Согласовано — по дате создания заявки, оплачено — по дате платежа.`"
                        :busy="refreshing"
                        :table="{
                            columns: ['Месяц', 'Согласовано', 'Оплачено'],
                            rows: charts.months.map((month, i) => [
                                month.label,
                                formatMoney(moneySeries[0].values[i]),
                                formatMoney(moneySeries[1].values[i]),
                            ]),
                        }"
                    >
                        <ColumnChart
                            :categories="monthCategories"
                            :series="moneySeries"
                            :format="money"
                        />
                        <template v-if="undatedPayments" #footer>
                            <p
                                class="mt-3 text-xs text-amber-700 dark:text-amber-400"
                            >
                                {{
                                    formatCount(undatedPayments, [
                                        'старая отметка',
                                        'старые отметки',
                                        'старых отметок',
                                    ])
                                }}
                                оплаты без даты
                                {{
                                    pluralForm(undatedPayments, [
                                        'не показана',
                                        'не показаны',
                                        'не показаны',
                                    ])
                                }}
                                по месяцам;
                                {{
                                    pluralForm(undatedPayments, [
                                        'её сумма учтена',
                                        'их суммы учтены',
                                        'их суммы учтены',
                                    ])
                                }}
                                в «Оплачено» выше.
                            </p>
                        </template>
                    </ChartCard>

                    <ChartCard
                        title="Сколько ждут решения согласующего"
                        :description="`Медиана ${waitInHours ? 'часов' : 'дней'} от начала этапа до решения, по месяцу решения.`"
                        :busy="refreshing"
                        :table="{
                            columns: ['Месяц', 'Медиана', 'Решений'],
                            rows: charts.months.map((month, i) => [
                                month.label,
                                charts.decisionDays[i].median == null
                                    ? '—'
                                    : wait(
                                          waitValue(
                                              charts.decisionDays[i].median,
                                          )!,
                                      ),
                                charts.decisionDays[i].count,
                            ]),
                        }"
                    >
                        <ColumnChart
                            v-if="charts.decisionDays.some((m) => m.count)"
                            :categories="monthCategories"
                            :series="waitSeries"
                            :format="wait"
                            missing="нет решений"
                            show-zero
                        />
                        <p v-else class="text-sm text-muted-foreground">
                            Решений за период нет.
                        </p>
                    </ChartCard>

                    <ChartCard
                        title="Где заявки сейчас"
                        description="Текущий статус заявок, созданных за период. Каждый блок открывает свой список."
                        :busy="refreshing"
                        class="lg:col-span-2"
                    >
                        <SegmentedBar
                            :segments="stages"
                            empty="Заявок за выбранный период нет."
                        />
                    </ChartCard>

                    <ChartCard
                        v-if="currencies.length"
                        title="Куда уходят деньги"
                        :description="`Согласованные суммы по проектам, ${currency}.`"
                        :busy="refreshing"
                        class="lg:col-span-2"
                        :table="{
                            columns: ['Проект', 'Согласовано'],
                            rows: projectBars.map((item) => [
                                item.label,
                                formatMoney(item.value),
                            ]),
                        }"
                    >
                        <p
                            v-if="singleProject"
                            class="text-sm text-muted-foreground"
                        >
                            Показан один проект. Сбросьте фильтр «Проект», чтобы
                            сравнить проекты.
                        </p>
                        <BarList
                            v-else-if="projectBars.length"
                            :items="projectBars"
                            :format="money"
                        />
                        <p v-else class="text-sm text-muted-foreground">
                            Согласованных расходов в {{ currency }} за период
                            нет.
                        </p>
                    </ChartCard>
                </div>
            </section>
        </AppPage>
    </AppLayout>
</template>
