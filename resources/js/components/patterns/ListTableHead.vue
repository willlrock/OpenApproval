<script setup lang="ts">
// Header row of the request list tables (my requests, my approvals).
defineProps<{ columns: (string | { label: string; align: 'right' })[] }>();
</script>

<template>
    <thead>
        <tr class="border-b border-border bg-muted/50">
            <th
                v-for="column in columns"
                :key="typeof column === 'string' ? column : column.label"
                class="px-3 py-3 text-xs font-medium text-muted-foreground"
                :class="typeof column === 'string' ? 'text-left' : 'text-right'"
            >
                {{ typeof column === 'string' ? column : column.label }}
            </th>
        </tr>
    </thead>
</template>
