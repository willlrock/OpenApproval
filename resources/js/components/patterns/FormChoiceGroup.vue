<script setup lang="ts" generic="Value extends string">
import { ref } from 'vue';

defineProps<{
    name: string;
    options: readonly { value: Value; label: string }[];
    disabled?: boolean;
}>();

const selected = defineModel<Value>({ required: true });
const legend = ref<HTMLLegendElement | null>(null);

defineExpose({
    focusLegend: () => legend.value?.focus(),
});
</script>

<template>
    <fieldset :disabled="disabled" class="min-w-0">
        <legend
            ref="legend"
            tabindex="-1"
            class="mb-2 max-w-full text-sm font-medium [overflow-wrap:anywhere] focus:outline-none"
        >
            <slot name="legend" />
        </legend>
        <div class="grid gap-2">
            <label
                v-for="option in options"
                :key="option.value"
                class="flex min-h-11 min-w-0 cursor-pointer items-center gap-3 rounded-lg border border-border p-3 text-sm text-foreground hover:bg-muted/40 has-checked:border-primary has-checked:bg-muted has-focus-visible:inset-ring-2 has-focus-visible:inset-ring-ring has-disabled:cursor-default"
            >
                <input
                    v-model="selected"
                    type="radio"
                    :name="name"
                    :value="option.value"
                    class="size-4 shrink-0 accent-current focus:outline-none"
                />
                <span class="min-w-0 [overflow-wrap:anywhere]">
                    {{ option.label }}
                </span>
            </label>
        </div>
    </fieldset>
</template>
