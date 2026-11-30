<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

export type Segment = {
    label: string;
    value: number;
    color: string;
    /** Near-black share label for light fills (amber), white otherwise. */
    darkInk?: boolean;
    href?: string;
};

// One whole split into parts: each block's width is its share and prints it
// when the block is wide enough; the legend below names the parts in block
// order with their counts. A part at zero draws no block but stays listed.
const props = defineProps<{ segments: Segment[]; empty: string }>();
const total = computed(() =>
    props.segments.reduce((sum, s) => sum + s.value, 0),
);
const share = (value: number) =>
    total.value ? Math.round((value / total.value) * 100) : 0;
</script>
<template>
    <div>
        <div
            v-if="total"
            class="flex h-7 gap-0.5"
            role="img"
            :aria-label="
                segments
                    .map((s) => `${s.label}: ${s.value} (${share(s.value)}%)`)
                    .join('; ')
            "
        >
            <div
                v-for="segment in segments.filter((s) => s.value)"
                :key="segment.label"
                :title="`${segment.label}: ${segment.value} (${share(segment.value)}%)`"
                class="flex min-w-0.5 items-center rounded-[4px] px-1.5 text-xs font-medium"
                :class="segment.darkInk ? 'text-neutral-950' : 'text-white'"
                :style="{ flexGrow: segment.value, background: segment.color }"
            >
                <span v-if="share(segment.value) >= 9"
                    >{{ share(segment.value) }}%</span
                >
            </div>
        </div>
        <p v-else class="text-sm text-muted-foreground">{{ empty }}</p>
        <ul class="mt-3 grid gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
            <li v-for="segment in segments" :key="segment.label">
                <component
                    :is="segment.href ? Link : 'div'"
                    :href="segment.href"
                    class="flex min-h-11 items-center gap-2 rounded-md px-2 text-sm outline-offset-2 hover:bg-muted/60 focus-visible:outline-2"
                >
                    <span
                        class="size-2.5 shrink-0 rounded-sm"
                        :style="{ background: segment.color }"
                        aria-hidden="true"
                    />
                    <span class="min-w-0 flex-1">{{ segment.label }}</span>
                    <span
                        class="tabular-nums"
                        :class="
                            segment.value
                                ? 'font-semibold'
                                : 'text-muted-foreground'
                        "
                        >{{ segment.value }}</span
                    >
                </component>
            </li>
        </ul>
    </div>
</template>
