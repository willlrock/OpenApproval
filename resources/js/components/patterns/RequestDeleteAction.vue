<script setup lang="ts">
import { Trash2 } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';

// Two-step delete in request lists: the first tap arms the row, the second
// confirms. "table" keeps the compact desktop row, "card" the 44 px mobile card.
defineProps<{ requestId: number; armed: boolean; layout: 'table' | 'card' }>();
defineEmits<{ arm: []; confirm: [] }>();
</script>

<template>
    <template v-if="layout === 'table'">
        <Button
            type="button"
            v-if="armed"
            variant="destructive"
            size="sm"
            @click="$emit('confirm')"
        >
            Подтвердить
        </Button>
        <Button
            type="button"
            v-else
            variant="outline"
            size="icon-sm"
            class="text-destructive hover:bg-destructive/10"
            title="Удалить заявку"
            :aria-label="`Удалить заявку #${requestId}`"
            @click="$emit('arm')"
        >
            <Trash2 class="h-3.5 w-3.5" />
        </Button>
    </template>
    <template v-else>
        <Button
            type="button"
            v-if="armed"
            variant="destructive"
            class="min-h-11"
            @click="$emit('confirm')"
        >
            Подтвердить удаление
        </Button>
        <Button
            type="button"
            v-else
            variant="ghost"
            class="min-h-11 gap-1.5 text-muted-foreground hover:text-destructive"
            :aria-label="`Удалить заявку #${requestId}`"
            @click="$emit('arm')"
        >
            <Trash2 class="h-3.5 w-3.5" />
            Удалить
        </Button>
    </template>
</template>
