<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuBadge,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { NavItem } from '@/types';

defineProps<{
    items: NavItem[];
    title?: string;
}>();

const { isCurrentUrl } = useCurrentUrl();
</script>

<template>
    <SidebarGroup class="px-2 py-0">
        <!-- Collapsed, the label fades out and slides over the item above it:
             let clicks pass through to that icon. -->
        <SidebarGroupLabel
            v-if="title"
            class="group-data-[collapsible=icon]:pointer-events-none"
            >{{ title }}</SidebarGroupLabel
        >
        <SidebarMenu>
            <SidebarMenuItem v-for="item in items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="item.isActive ?? isCurrentUrl(item.href)"
                    :tooltip="
                        item.count ? `${item.title}: ${item.count}` : item.title
                    "
                    :class="item.count ? 'pr-11' : undefined"
                >
                    <Link
                        :href="item.href"
                        :aria-label="
                            item.count
                                ? `${item.title}: ${item.count}`
                                : undefined
                        "
                    >
                        <component :is="item.icon" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
                <SidebarMenuBadge
                    v-if="item.count"
                    aria-hidden="true"
                    class="bg-primary/10 text-primary"
                >
                    {{ item.count > 99 ? '99+' : item.count }}
                </SidebarMenuBadge>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
