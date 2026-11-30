<script setup lang="ts">
import { FileText, Package, Receipt } from 'lucide-vue-next';
import { requestTypeShortLabel } from '@/lib/requestLabels';

// Short type under a request name in list tables: icon + label.
defineProps<{ type: string }>();
</script>

<template>
    <span
        class="mt-1 inline-flex items-center gap-1 text-xs text-muted-foreground"
    >
        <Package v-if="type === 'supply'" class="h-3 w-3" aria-hidden="true" />
        <FileText
            v-else-if="type === 'management_document'"
            class="h-3 w-3"
            aria-hidden="true"
        />
        <Receipt v-else class="h-3 w-3" aria-hidden="true" />
        {{ requestTypeShortLabel(type) }}
    </span>
</template>
