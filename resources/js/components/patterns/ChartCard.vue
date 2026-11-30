<script setup lang="ts">
import { useId } from 'vue';

// A chart with its question as the title, an optional control (e.g. currency)
// and a table twin: every value stays readable without colour or hover.
// While the page refetches, `busy` dims the previous render instead of
// replacing it with a skeleton.
defineProps<{
    title: string;
    description?: string;
    busy?: boolean;
    table?: { columns: string[]; rows: (string | number)[][] };
}>();
const titleId = useId();
</script>
<template>
    <section
        class="viz flex min-w-0 flex-col rounded-xl border bg-card p-4 sm:p-5"
        :aria-labelledby="titleId"
    >
        <header class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
                <h2 :id="titleId" class="font-semibold">{{ title }}</h2>
                <p
                    v-if="description"
                    class="mt-1 text-sm text-muted-foreground"
                >
                    {{ description }}
                </p>
            </div>
            <slot name="actions" />
        </header>
        <div
            class="mt-4 flex-1 transition-opacity"
            :class="busy && 'opacity-60'"
            :aria-busy="busy || undefined"
        >
            <slot />
        </div>
        <slot name="footer" />
        <details v-if="table && table.rows.length" class="mt-3 text-sm">
            <summary
                class="inline-flex min-h-11 cursor-pointer items-center text-muted-foreground hover:text-foreground"
            >
                Показать таблицей
            </summary>
            <div class="mt-2 overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="border-b text-left text-muted-foreground">
                            <th
                                v-for="(column, index) in table.columns"
                                :key="column"
                                class="px-2 py-2 font-medium"
                                :class="index > 0 && 'text-right'"
                            >
                                {{ column }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(row, rowIndex) in table.rows"
                            :key="rowIndex"
                            class="border-b last:border-0"
                        >
                            <component
                                :is="index === 0 ? 'th' : 'td'"
                                v-for="(cell, index) in row"
                                :key="index"
                                class="px-2 py-2"
                                :class="
                                    index === 0
                                        ? 'text-left font-normal [overflow-wrap:anywhere]'
                                        : 'text-right whitespace-nowrap tabular-nums'
                                "
                            >
                                {{ cell }}
                            </component>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
</template>
<style>
/* Chart colours, validated for colour-vision deficiency and contrast against
   the card surface in both themes (dataviz palette check, 27.11.2026). */
.viz {
    --viz-series-1: #2a78d6;
    --viz-series-2: #eb6834;
    --viz-critical: #d03b3b;
    --viz-serious: #ec835a;
    --viz-muted: #898781;
    --viz-grid: hsl(0 0% 90%);
    --viz-stage-approval: #f59e0b;
    --viz-stage-revision: #ec4899;
    --viz-stage-supply: #8b5cf6;
    --viz-stage-approved: #10b981;
    --viz-stage-paid: #0ea5e9;
    --viz-stage-stopped: #ef4444;
}
.dark .viz {
    --viz-series-1: #3987e5;
    --viz-series-2: #d95926;
    --viz-critical: #d03b3b;
    --viz-grid: hsl(0 0% 17%);
    --viz-stage-approval: #d97706;
    --viz-stage-revision: #db2777;
    --viz-stage-supply: #8b5cf6;
    --viz-stage-approved: #059669;
    --viz-stage-paid: #0284c7;
    --viz-stage-stopped: #dc2626;
}
</style>
