<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { computed } from 'vue';
import type { HTMLAttributes } from 'vue';
import { cn } from '@/lib/utils';
import type { PaginationLink } from '@/types';

const props = withDefaults(
    defineProps<{
        paginator: {
            links: PaginationLink[];
            current_page?: number;
            last_page?: number;
            total?: number;
        };
        label: string;
        summary?: boolean;
        preserveState?: boolean;
        preserveScroll?: boolean;
        class?: HTMLAttributes['class'];
    }>(),
    { summary: true, preserveState: false, preserveScroll: false },
);

// Laravel sends English "« Previous" / "Next »" labels; the interface names
// the edge links itself and renders page numbers as text, without v-html.
const items = computed(() => {
    const links = props.paginator.links ?? [];
    return links.map((link, index) => {
        const kind =
            index === 0
                ? 'previous'
                : index === links.length - 1
                  ? 'next'
                  : /^\d+$/.test(link.label.trim())
                    ? 'page'
                    : 'gap';
        return { ...link, kind, label: link.label.trim() };
    });
});

const visible = computed(
    () => (props.paginator.last_page ?? 1) > 1 && items.value.length > 3,
);

const control =
    'inline-flex min-h-11 min-w-11 items-center justify-center gap-1 rounded-md px-3 text-sm font-medium tabular-nums transition-colors sm:min-h-9 sm:min-w-9';
</script>

<template>
    <div
        v-if="visible"
        :class="
            cn(
                'flex min-w-0 flex-wrap items-center justify-between gap-3',
                $props.class,
            )
        "
    >
        <p
            v-if="summary && paginator.current_page && paginator.last_page"
            class="text-sm text-muted-foreground"
        >
            <template v-if="paginator.total != null"
                >Всего: {{ paginator.total }} · </template
            >Страница {{ paginator.current_page }} из {{ paginator.last_page }}
        </p>
        <nav
            :aria-label="label"
            class="flex max-w-full min-w-0 flex-wrap items-center gap-1"
            :class="!summary && 'mx-auto justify-center'"
        >
            <template v-for="(item, index) in items" :key="index">
                <template
                    v-if="item.kind === 'previous' || item.kind === 'next'"
                >
                    <Link
                        v-if="item.url"
                        :href="item.url"
                        :preserve-state="preserveState"
                        :preserve-scroll="preserveScroll"
                        :rel="item.kind === 'previous' ? 'prev' : 'next'"
                        :aria-label="
                            item.kind === 'previous'
                                ? 'Предыдущая страница'
                                : 'Следующая страница'
                        "
                        :class="
                            cn(
                                control,
                                'border border-border bg-card text-foreground hover:bg-accent',
                            )
                        "
                    >
                        <ChevronLeft
                            v-if="item.kind === 'previous'"
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="max-sm:sr-only">{{
                            item.kind === 'previous' ? 'Назад' : 'Вперёд'
                        }}</span>
                        <ChevronRight
                            v-if="item.kind === 'next'"
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                    </Link>
                    <span
                        v-else
                        aria-disabled="true"
                        :class="
                            cn(
                                control,
                                'border border-border text-muted-foreground opacity-50',
                            )
                        "
                    >
                        <ChevronLeft
                            v-if="item.kind === 'previous'"
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="max-sm:sr-only">{{
                            item.kind === 'previous' ? 'Назад' : 'Вперёд'
                        }}</span>
                        <ChevronRight
                            v-if="item.kind === 'next'"
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                    </span>
                </template>
                <span
                    v-else-if="item.kind === 'gap'"
                    aria-hidden="true"
                    class="inline-flex min-h-9 min-w-6 items-end justify-center px-1 pb-1 text-sm text-muted-foreground"
                    >…</span
                >
                <span
                    v-else-if="item.active || !item.url"
                    aria-current="page"
                    :class="cn(control, 'bg-primary text-primary-foreground')"
                    ><span class="sr-only">Страница </span
                    >{{ item.label }}</span
                >
                <Link
                    v-else
                    :href="item.url"
                    :preserve-state="preserveState"
                    :preserve-scroll="preserveScroll"
                    :aria-label="`Страница ${item.label}`"
                    :class="
                        cn(
                            control,
                            'border border-border bg-card text-muted-foreground hover:bg-accent hover:text-foreground',
                        )
                    "
                    >{{ item.label }}</Link
                >
            </template>
        </nav>
    </div>
</template>
