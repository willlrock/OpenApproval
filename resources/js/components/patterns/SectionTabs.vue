<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useCurrentUrl } from '@/composables/useCurrentUrl';

// Underlined page-level tabs between related settings pages (logs, backups).
defineProps<{ label: string; items: { title: string; href: string }[] }>();

const { isCurrentUrl } = useCurrentUrl();
</script>

<template>
    <nav
        :aria-label="label"
        class="flex flex-wrap gap-x-6 border-b border-border text-sm"
    >
        <Link
            v-for="item in items"
            :key="item.href"
            :href="item.href"
            :aria-current="isCurrentUrl(item.href) ? 'page' : undefined"
            :class="
                isCurrentUrl(item.href)
                    ? 'border-foreground font-semibold text-foreground'
                    : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'
            "
            class="-mb-px inline-flex min-h-11 min-w-0 items-center border-b-2 py-2 break-words transition-colors"
            >{{ item.title }}</Link
        >
    </nav>
</template>
