<script setup lang="ts">
import { Button } from '@/components/ui/button';
import ContentState from './ContentState.vue';

// List refresh failure from useListFeedback: the previous rows stay visible
// and the user can repeat the same request.
defineProps<{ message: string | null }>();
defineEmits<{ retry: [] }>();
</script>

<template>
    <ContentState v-if="message" kind="error" layout="notice" :message="message"
        ><template #actions
            ><Button variant="outline" @click="$emit('retry')"
                >Повторить</Button
            ></template
        ></ContentState
    >
</template>
