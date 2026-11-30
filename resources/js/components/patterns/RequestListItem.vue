<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { requestTypeShortLabel } from '@/lib/requestLabels';
import MoneyAmount from './MoneyAmount.vue';
import RequestStatusBadge from './RequestStatusBadge.vue';

// One request as a card for narrow screens, where the list tables would
// scroll sideways. Same facts as the table row, in reading order.
defineProps<{
    href: string;
    id: number;
    name: string;
    status: string;
    type?: string | null;
    project?: string | null;
    applicant?: string | null;
    amount?: number | string | null;
    currency?: string | null;
    date?: string | null;
    // A short extra fact for this list, e.g. "Согласовано 1/3".
    note?: string | null;
}>();
</script>

<template>
    <li class="flex min-w-0 flex-col">
        <Link
            :href="href"
            class="flex min-w-0 flex-col gap-1.5 px-4 py-3 transition-colors hover:bg-muted/50 focus-visible:outline-2 focus-visible:-outline-offset-2"
        >
            <span class="flex min-w-0 items-center justify-between gap-3">
                <span class="min-w-0 truncate text-xs text-muted-foreground">
                    <span class="tabular-nums">#{{ id }}</span>
                    <template v-if="type">
                        · {{ requestTypeShortLabel(type) }}</template
                    >
                </span>
                <!-- A list may show its own badge, e.g. the user's decision. -->
                <slot name="badge"
                    ><RequestStatusBadge :status="status"
                /></slot>
            </span>
            <span class="font-medium break-words text-foreground">{{
                name
            }}</span>
            <span
                v-if="project || applicant"
                class="line-clamp-2 text-xs break-words text-muted-foreground"
                >{{ [project, applicant].filter(Boolean).join(' · ') }}</span
            >
            <span
                v-if="note"
                class="text-xs break-words text-muted-foreground"
                >{{ note }}</span
            >
            <span
                v-if="amount != null || date"
                class="flex min-w-0 flex-wrap items-baseline justify-between gap-x-3 gap-y-1"
            >
                <span v-if="amount != null" class="font-semibold">
                    <MoneyAmount
                        nowrap
                        :amount="amount"
                        :currency="currency"
                        currency-class="text-inherit font-normal text-muted-foreground"
                    />
                </span>
                <span
                    v-if="date"
                    class="ml-auto text-xs whitespace-nowrap text-muted-foreground"
                    >{{ date }}</span
                >
            </span>
        </Link>
        <div
            v-if="$slots.actions"
            class="flex flex-wrap justify-end gap-2 px-4 pb-3"
        >
            <slot name="actions" />
        </div>
    </li>
</template>
