<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { compactNumber, niceScale } from '@/lib/chartScale';

export type ColumnCategory = {
    label: string;
    /** A second line under the label, e.g. the year where it changes. */
    sublabel?: string;
    href?: string;
};
export type ColumnSeries = {
    label: string;
    /** CSS colour of the series (a --viz-* variable). */
    color: string;
    values: (number | null)[];
    /** Per-category colour override, e.g. the overdue column. */
    colors?: (string | undefined)[];
};

// Vertical columns from one baseline, grouped when there are several series.
// Each category is one hit target: hover or keyboard focus shows every
// series' value, and a category with `href` opens the matching list.
const props = defineProps<{
    categories: ColumnCategory[];
    series: ColumnSeries[];
    format: (value: number) => string;
    /** What a missing value means in the tooltip, e.g. «нет решений». */
    missing?: string;
    /** Draw a known zero as a baseline stub, so it differs from a missing value. */
    showZero?: boolean;
}>();

const scale = computed(() =>
    niceScale(
        Math.max(
            0,
            ...props.series.flatMap((s) => s.values.map((v) => v ?? 0)),
        ),
    ),
);
function height(value: number | null) {
    if (value == null || (!value && !props.showZero)) return '0';
    return `max(2px, ${(value / scale.value.max) * 100}%)`;
}
function describe(index: number) {
    return props.series
        .map(
            (s) =>
                `${s.label}: ${s.values[index] == null ? (props.missing ?? '—') : props.format(s.values[index]!)}`,
        )
        .join('; ');
}
</script>
<template>
    <div>
        <ul
            v-if="series.length > 1"
            class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
        >
            <li
                v-for="s in series"
                :key="s.label"
                class="inline-flex items-center gap-1.5"
            >
                <span
                    class="size-2.5 rounded-sm"
                    :style="{ background: s.color }"
                    aria-hidden="true"
                />{{ s.label }}
            </li>
        </ul>
        <!-- The top tick is centred on the top gridline: pt-3 keeps it clear of the legend. -->
        <div class="flex pt-3">
            <!-- Y axis: clean ticks; the gridlines span the plot behind the columns. -->
            <div
                class="relative h-44 w-12 shrink-0 text-right text-xs text-muted-foreground tabular-nums"
                aria-hidden="true"
            >
                <span
                    v-for="tick in scale.ticks"
                    :key="tick"
                    class="absolute right-2 -translate-y-1/2"
                    :style="{ bottom: `${(tick / scale.max) * 100}%` }"
                    >{{ compactNumber(tick) }}</span
                >
            </div>
            <div class="relative min-w-0 flex-1">
                <div class="relative h-44" aria-hidden="true">
                    <span
                        v-for="tick in scale.ticks"
                        :key="tick"
                        class="absolute inset-x-0 h-px"
                        :style="{
                            bottom: `${(tick / scale.max) * 100}%`,
                            background: 'var(--viz-grid)',
                        }"
                    />
                </div>
                <ul class="absolute inset-x-0 top-0 flex h-44 items-end">
                    <li
                        v-for="(category, index) in categories"
                        :key="index"
                        class="group relative flex h-full min-w-0 flex-1"
                    >
                        <component
                            :is="category.href ? Link : 'div'"
                            :href="category.href"
                            :tabindex="category.href ? undefined : 0"
                            :aria-label="`${category.label}${category.sublabel ? ' ' + category.sublabel : ''}: ${describe(index)}`"
                            class="flex h-full w-full items-end justify-center gap-0.5 rounded-sm px-0.5 outline-offset-2 hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-2"
                        >
                            <span
                                v-for="s in series"
                                :key="s.label"
                                class="w-full max-w-6 rounded-t-[4px] transition-[filter] group-hover:brightness-110"
                                :style="{
                                    height: height(s.values[index]),
                                    background: s.colors?.[index] ?? s.color,
                                }"
                            />
                        </component>
                        <!-- One tooltip lists every series; values lead. -->
                        <div
                            class="pointer-events-none absolute bottom-full z-10 mb-1 hidden w-max max-w-52 rounded-md border bg-popover px-2.5 py-1.5 text-xs text-popover-foreground shadow-md group-focus-within:block group-hover:block"
                            :class="
                                index === 0
                                    ? 'left-0'
                                    : index === categories.length - 1
                                      ? 'right-0'
                                      : 'left-1/2 -translate-x-1/2'
                            "
                            aria-hidden="true"
                        >
                            <p class="mb-1 text-muted-foreground">
                                {{ category.label }} {{ category.sublabel }}
                            </p>
                            <p
                                v-for="s in series"
                                :key="s.label"
                                class="flex items-center gap-1.5"
                            >
                                <span
                                    class="h-0.5 w-3 rounded-full"
                                    :style="{
                                        background:
                                            s.colors?.[index] ?? s.color,
                                    }"
                                />
                                <span class="font-semibold tabular-nums">{{
                                    s.values[index] == null
                                        ? (missing ?? '—')
                                        : format(s.values[index]!)
                                }}</span>
                                <span
                                    v-if="series.length > 1"
                                    class="text-muted-foreground"
                                    >{{ s.label }}</span
                                >
                            </p>
                        </div>
                    </li>
                </ul>
                <div
                    class="flex border-t pt-1.5 text-xs text-muted-foreground"
                    style="border-color: var(--viz-grid)"
                    aria-hidden="true"
                >
                    <span
                        v-for="(category, index) in categories"
                        :key="index"
                        class="min-w-0 flex-1 px-0.5 text-center leading-tight"
                        ><span
                            class="block [overflow-wrap:anywhere] hyphens-auto"
                            >{{ category.label }}</span
                        ><span class="block min-h-4">{{
                            category.sublabel
                        }}</span></span
                    >
                </div>
            </div>
        </div>
    </div>
</template>
