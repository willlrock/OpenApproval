<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import FlashToast from '@/components/patterns/FlashToast.vue';
import TemporaryCredentialNotice from '@/components/TemporaryCredentialNotice.vue';
import type { BreadcrumbItem } from '@/types';

const page = usePage();
const approvalInterface = computed(() => !/^\/tracker(?:\/|$)/.test(page.url));

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar :breadcrumbs="breadcrumbs" />
        <AppContent
            variant="sidebar"
            class="overflow-x-hidden"
            :data-approval-interface="approvalInterface ? '' : undefined"
        >
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <TemporaryCredentialNotice />
            <slot />
            <FlashToast v-if="approvalInterface" />
        </AppContent>
    </AppShell>
</template>
