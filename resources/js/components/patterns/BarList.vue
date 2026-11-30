<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

export type BarListItem = {
    label: string;
    value: number;
    href?: string;
    /** Colour override for one bar, e.g. an overdue amount. */
    color?: string;
};

// Horizontal bars of one series, ranked or in their natural order: the name
// wraps above its bar, the value sits at the bar's tip, the longest bar fills
// the row. Long names stay whole at any width.
const props = defineProps<{
    items: BarListItem[];
    format: (value: number) => string;
    color?: string;
}>();
const max = computed(() => Math.max(...props.items.map((i) => i.value), 0));
</script>
<template>
    <ul class="space-y-1">
        <li v-for="item in items" :key="item.label">
            <component
                :is="item.href ? Link : 'div'"
                :href="item.href"
                class="block rounded-md px-2 py-1.5 outline-offset-2 hover:bg-muted/60 focus-visible:outline-2"
                :class="item.href && 'min-h-11'"
            >
                <span class="block text-sm [overflow-wrap:anywhere]">{{
                    item.label
                }}</span>
                <span class="mt-1 flex items-center gap-2">
                    <span
                        class="h-3 rounded-r-[4px]"
                        :style="{
                            width: max
                                ? `max(2px, calc((100% - 9rem) * ${item.value / max}))`
                                : '0',
                            background:
                                item.color ?? color ?? 'var(--viz-series-1)',
                        }"
                        aria-hidden="true"
                    />
                    <span
                        class="shrink-0 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                        >{{ format(item.value) }}</span
                    >
                </span>
            </component>
        </li>
    </ul>
</template>
