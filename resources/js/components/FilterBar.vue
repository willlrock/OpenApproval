<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    ChevronDown,
    RotateCcw,
    Search,
    SlidersHorizontal,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, useId } from 'vue';
import { Button } from '@/components/ui/button';
import { useDebouncedAction } from '@/composables/useDebouncedAction';
export type FilterField = {
    key: string;
    label: string;
    type?: 'search' | 'date';
    placeholder?: string;
    advanced?: boolean;
    options?: { value: string; label: string }[];
};
const props = defineProps<{
    fields: FilterField[];
    values: Record<string, string>;
}>();
const emit = defineEmits<{
    'update:values': [Record<string, string>];
    apply: [];
    reset: [];
}>();
const id = useId();
const expanded = ref(false);
const pending = useDebouncedAction(() => emit('apply'));
// Cancel when navigation starts: a slow response can leave this component
// mounted long enough for the pending search to cancel the user's navigation.
const removeNavigationListener = router.on('before', pending.cancel);
onBeforeUnmount(removeNavigationListener);
defineExpose({ cancelPending: pending.cancel });
const active = computed(() =>
    props.fields.filter(
        (f) => props.values[f.key] && props.values[f.key] !== 'all',
    ),
);
// Phone: search stays visible, the other conditions and the actions slot
// open with «Фильтры» so the list starts on the first screen.
const mobileOpen = ref(false);
const collapsible = computed(() =>
    props.fields.some((f) => f.type !== 'search'),
);
const activeCollapsed = computed(
    () => active.value.filter((f) => f.type !== 'search').length,
);
const mobileHidden = computed(() =>
    collapsible.value && !mobileOpen.value ? 'max-sm:hidden' : undefined,
);
function update(field: FilterField, event: Event) {
    emit('update:values', {
        ...props.values,
        [field.key]: (event.target as HTMLInputElement).value,
    });
    if (field.type === 'search') pending.schedule();
    else pending.run();
}
function reset() {
    pending.cancel();
    emit('reset');
}
function apply() {
    pending.run();
}
</script>
<template>
    <form
        role="search"
        aria-label="Фильтры заявок"
        class="rounded-xl border bg-card p-4"
        @submit.prevent="apply"
    >
        <div class="flex flex-wrap items-end gap-4">
            <slot name="leading" />
            <div
                v-for="field in fields"
                v-show="!field.advanced || expanded"
                :key="field.key"
                class="min-w-40 flex-1"
                :class="
                    field.type === 'search'
                        ? 'basis-64'
                        : ['basis-40', mobileHidden]
                "
            >
                <label
                    :for="id + field.key"
                    class="mb-2 block text-sm font-medium"
                    >{{ field.label }}</label
                >
                <div class="relative">
                    <Search
                        v-if="field.type === 'search'"
                        class="pointer-events-none absolute top-3 left-3 size-4 text-muted-foreground"
                    />
                    <select
                        v-if="field.options"
                        :id="id + field.key"
                        :value="values[field.key] || 'all'"
                        class="filter-control"
                        @change="update(field, $event)"
                    >
                        <option
                            v-for="option in field.options"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                    <input
                        v-else
                        :id="id + field.key"
                        :type="field.type === 'date' ? 'date' : 'search'"
                        :value="values[field.key]"
                        :placeholder="field.placeholder"
                        class="filter-control"
                        :class="field.type === 'search' && 'pl-9'"
                        @input="
                            field.type === 'search' && update(field, $event)
                        "
                        @change="field.type === 'date' && update(field, $event)"
                    />
                </div>
            </div>
            <Button
                v-if="collapsible"
                type="button"
                variant="outline"
                class="min-h-11 gap-2 sm:hidden"
                :aria-expanded="mobileOpen"
                @click="mobileOpen = !mobileOpen"
                ><SlidersHorizontal class="size-4" />Фильтры<span
                    v-if="activeCollapsed"
                    >({{ activeCollapsed }})</span
                ><ChevronDown
                    class="size-4"
                    :class="mobileOpen && 'rotate-180'"
            /></Button>
            <Button
                v-if="fields.some((f) => f.advanced)"
                type="button"
                variant="outline"
                :class="mobileHidden"
                :aria-expanded="expanded"
                @click="expanded = !expanded"
                >{{ expanded ? 'Скрыть даты' : 'Период' }}</Button
            >
            <Button
                v-if="active.length"
                type="button"
                variant="outline"
                @click="reset"
                ><RotateCcw class="size-4" />Сбросить фильтры</Button
            >
            <div
                v-if="$slots.actions"
                class="flex flex-wrap gap-2"
                :class="mobileHidden"
            >
                <slot name="actions" />
            </div>
        </div>
        <div
            v-if="active.length"
            class="mt-3 flex flex-wrap gap-2 text-xs"
            role="status"
        >
            <span
                v-for="field in active"
                :key="field.key"
                class="rounded-md bg-muted px-2 py-1"
                >{{ field.label }}:
                {{
                    field.options?.find((o) => o.value === values[field.key])
                        ?.label || values[field.key]
                }}</span
            >
        </div>
    </form>
</template>
<style scoped>
.filter-control {
    width: 100%;
    min-height: 2.5rem;
    border: 1px solid var(--input);
    border-radius: 0.5rem;
    background: var(--background);
    color: var(--foreground);
    padding: 0.5rem 0.75rem;
    font-size: 0.875rem;
}
.filter-control.pl-9 {
    padding-left: 2.25rem;
}
.filter-control:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
</style>
