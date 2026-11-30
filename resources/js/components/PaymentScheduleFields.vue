<script setup lang="ts">
import { useId } from 'vue';
import FormField from '@/components/patterns/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const rows = defineModel<
    { amount: string; due_date: string; comment: string }[]
>({ required: true });
const props = withDefaults(
    defineProps<{
        currency: string;
        idPrefix?: string;
        errors?: Record<string, string>;
    }>(),
    { errors: () => ({}) },
);
const generatedId = useId();
const emit = defineEmits<{ change: [field: string] }>();
const prefix = () => props.idPrefix ?? generatedId;
const fieldId = (index: number, field: string) =>
    `${prefix()}-${index}-${field}`;
const error = (index: number, field: string) =>
    props.errors[`tranches.${index}.${field}`];
</script>

<template>
    <div
        :id="prefix()"
        tabindex="-1"
        class="space-y-3"
        role="group"
        :aria-labelledby="`${prefix()}-label`"
        :aria-describedby="errors.tranches ? `${prefix()}-error` : undefined"
    >
        <p :id="`${prefix()}-label`" class="text-sm font-medium">
            График платежей
        </p>
        <p class="text-sm text-muted-foreground">
            Без графика будет создан один платёж на всю сумму со сроком оплаты
            заявки.
        </p>
        <p
            v-if="errors.tranches"
            :id="`${prefix()}-error`"
            role="alert"
            class="text-sm text-destructive"
        >
            {{ errors.tranches }}
        </p>
        <fieldset
            v-for="(row, index) in rows"
            :key="index"
            :id="`${prefix()}-${index}`"
            :aria-describedby="
                errors[`tranches.${index}`]
                    ? `${prefix()}-${index}-error`
                    : undefined
            "
            tabindex="-1"
            class="grid min-w-0 gap-2 rounded border p-3 sm:grid-cols-4"
        >
            <legend class="px-1 text-sm font-medium">
                Платёж {{ index + 1 }}
            </legend>
            <p
                v-if="errors[`tranches.${index}`]"
                :id="`${prefix()}-${index}-error`"
                role="alert"
                class="text-sm text-destructive sm:col-span-4"
            >
                {{ errors[`tranches.${index}`] }}
            </p>
            <FormField
                :id="fieldId(index, 'amount')"
                :label="`Сумма платежа ${index + 1}, ${currency}`"
                :error="error(index, 'amount')"
                v-slot="{ attrs }"
            >
                <Input
                    v-model="row.amount"
                    @update:model-value="
                        emit('change', `tranches.${index}.amount`)
                    "
                    v-bind="attrs"
                    type="number"
                    min="0.01"
                    step="0.01"
                    required
            /></FormField>
            <FormField
                :id="fieldId(index, 'due_date')"
                :label="`Дата платежа ${index + 1}`"
                :error="error(index, 'due_date')"
                v-slot="{ attrs }"
            >
                <Input
                    v-model="row.due_date"
                    @update:model-value="
                        emit('change', `tranches.${index}.due_date`)
                    "
                    v-bind="attrs"
                    type="date"
                    required
                />
            </FormField>
            <FormField
                :id="fieldId(index, 'comment')"
                :label="`Комментарий к платежу ${index + 1}`"
                :error="error(index, 'comment')"
                v-slot="{ attrs }"
            >
                <Input
                    v-model="row.comment"
                    v-bind="attrs"
                    maxlength="1000"
                    @update:model-value="
                        emit('change', `tranches.${index}.comment`)
                    "
                />
            </FormField>
            <Button
                type="button"
                variant="outline"
                class="self-end"
                @click="
                    rows.splice(index, 1);
                    emit('change', 'tranches');
                "
                >Удалить платёж {{ index + 1 }}</Button
            >
        </fieldset>
        <Button
            v-if="rows.length < 50"
            type="button"
            variant="outline"
            @click="
                rows.push({ amount: '', due_date: '', comment: '' });
                emit('change', 'tranches');
            "
            >Добавить платёж</Button
        >
    </div>
</template>
