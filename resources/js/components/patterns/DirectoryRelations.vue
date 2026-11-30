<script setup lang="ts">
import { ChevronDown } from 'lucide-vue-next';
import { computed, ref, useId } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    title: string;
    items: { id: number; name: string; inactive?: boolean }[];
    empty: string;
}>();
const expanded = ref(false);
const contentId = useId();
const remaining = computed(() => props.items.slice(1));
// Long names wrap, so the chip is a rounded rectangle rather than a pill.
// Inactive links keep full contrast: a dashed border and a word, not opacity.
const chipClass = (inactive?: boolean) => [
    'max-w-full rounded-lg text-sm font-normal [overflow-wrap:anywhere] whitespace-normal',
    inactive && 'border-dashed text-muted-foreground',
];
</script>

<template>
    <div class="min-w-0">
        <p class="mb-1 font-medium">{{ title }} ({{ items.length }})</p>
        <div
            v-if="items.length"
            class="flex flex-wrap items-center gap-x-2 gap-y-1 sm:min-h-11"
        >
            <Badge variant="outline" :class="chipClass(items[0].inactive)"
                >{{ items[0].name
                }}<span v-if="items[0].inactive"> · неактивен</span></Badge
            >
            <Button
                v-if="remaining.length"
                variant="ghost"
                class="min-h-11 shrink-0 gap-1 px-2 text-sm"
                :aria-expanded="expanded"
                :aria-controls="contentId"
                :aria-label="`${expanded ? 'Свернуть' : 'Показать все'}: ${title}`"
                @click="expanded = !expanded"
            >
                {{ expanded ? 'Свернуть' : `Ещё ${remaining.length}`
                }}<ChevronDown
                    class="size-4"
                    :class="expanded && 'rotate-180'"
                />
            </Button>
        </div>
        <p v-else class="sm:min-h-11 sm:content-center">{{ empty }}</p>
        <div
            :id="contentId"
            v-show="expanded && remaining.length"
            class="mt-1 flex flex-wrap gap-1.5"
        >
            <Badge
                v-for="item in remaining"
                :key="item.id"
                variant="outline"
                :class="chipClass(item.inactive)"
                >{{ item.name
                }}<span v-if="item.inactive"> · неактивен</span></Badge
            >
        </div>
    </div>
</template>
