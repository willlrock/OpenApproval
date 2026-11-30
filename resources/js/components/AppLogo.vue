<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
</script>

<template>
    <!-- Expanded sidebar (and the phone drawer): the wordmark at a readable
         size next to the product name. -->
    <span
        class="flex min-w-0 items-center gap-2.5 group-data-[collapsible=icon]:hidden"
    >
        <AppLogoIcon class="size-6 shrink-0 text-sidebar-foreground" />
        <span
            class="truncate text-sm leading-tight font-semibold text-sidebar-foreground"
            >OpenApproval</span
        >
    </span>
    <!-- Collapsed sidebar shows only a 32px square: the foreground color follows the sidebar theme. -->
    <span
        class="hidden aspect-square size-8 shrink-0 items-center justify-center rounded-md p-1.5 text-sidebar-foreground ring-1 ring-sidebar-border group-data-[collapsible=icon]:flex"
    >
        <AppLogoIcon class="h-auto w-full" />
    </span>
</template>
