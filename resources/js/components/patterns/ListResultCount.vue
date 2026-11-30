<script setup lang="ts">
import ContentState from './ContentState.vue';

// Result counter for PageHeader #meta: the loading indicator takes the
// counter's place while the list refreshes (docs/ui-patterns.md).
defineProps<{ loading: boolean; total: number }>();
</script>

<template>
    <ContentState
        v-if="loading"
        kind="loading"
        layout="inline"
        message="Обновление списка…"
    />
    <p v-else role="status">Найдено: {{ total }}</p>
</template>
