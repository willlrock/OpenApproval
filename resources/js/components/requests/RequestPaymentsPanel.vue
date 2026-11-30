<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    FileText,
    Calendar,
    Check,
    Clock,
    X,
    Package,
    CheckCircle2,
    Paperclip,
} from 'lucide-vue-next';
import { ref, computed, watch, nextTick } from 'vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import FormChoiceGroup from '@/components/patterns/FormChoiceGroup.vue';
import FormDialog from '@/components/patterns/FormDialog.vue';
import FormField from '@/components/patterns/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatMoney as formatNumber } from '@/lib/requestPresentation';
import { update as trancheUpdateRoute } from '@/routes/finance/tranches';
import { cashHandover as cashHandoverRoute } from '@/routes/requests';

import type {
    RequestDetailData,
    RequestTranche as Tranche,
} from '@/types/request-detail';
const props = defineProps<{ request: RequestDetailData }>();
const activeFailureReason = (tranche: Tranche) =>
    tranche.status === 'failed' ? tranche.failure_reason : null;

// Edit tranche dialog
const editDialog = ref(false);
const editingTranche = ref<Tranche | null>(null);
const refreshingTranche = ref(false);
const proofInput = ref<HTMLInputElement | null>(null);
const taskLabels = {
    payment: 'Отметить оплату',
    cash_ready: 'Наличные готовы к выдаче',
    cash_manual: 'Зафиксировать выдачу вручную',
    promise: 'Изменить обещанную дату',
    rejection: 'Отклонить оплату',
};
type PaymentTask = keyof typeof taskLabels;
const paymentTask = ref<PaymentTask>('payment');
const isCash = computed(() => props.request.transaction_type === 'cash');
const availableTasks = computed<PaymentTask[]>(() => [
    ...(isCash.value
        ? editingTranche.value?.cash_handover
            ? (['cash_manual'] as const)
            : (['cash_ready', 'cash_manual'] as const)
        : (['payment'] as const)),
    'promise',
    'rejection',
]);
const paymentChoices = computed(() =>
    availableTasks.value.map((task) => ({
        value: task,
        label: taskLabels[task],
    })),
);
const cashRecipients = computed(() => {
    const { applicant, supply_applicant } = props.request;
    return [
        applicant,
        supply_applicant?.id === applicant?.id ? null : supply_applicant,
    ].filter((person) => person !== null);
});
const selectingCashRecipient = computed(
    () =>
        (paymentTask.value === 'cash_ready' ||
            paymentTask.value === 'cash_manual') &&
        !editingTranche.value?.cash_handover &&
        cashRecipients.value.length > 1,
);

const trancheForm = useForm({
    _method: 'PUT' as string,
    state_token: '',
    payment_proof: '',
    payment_proof_file: null as File | null,
    promised_date: '',
    reschedule_reason: '',
    comment: '',
    failure_reason: '',
    cash_recipient_id: null as number | null,
    pickup_note: '',
    manual_reason: '',
});
const paymentBusy = computed(
    () => trancheForm.processing || refreshingTranche.value,
);
function clearProofFile() {
    trancheForm.payment_proof_file = null;
    if (proofInput.value) proofInput.value.value = '';
}
function setEditDialog(open: boolean) {
    if (paymentBusy.value) return;
    editDialog.value = open;
    if (!open) clearProofFile();
}
watch(paymentTask, () => {
    clearProofFile();
    const conflictError = trancheForm.errors.state_token;
    trancheForm.clearErrors();
    if (conflictError) trancheForm.setError('state_token', conflictError);
});

function openEditTranche(tranche: Tranche) {
    if (paymentBusy.value || !tranche.can_manage) return;
    trancheForm.clearErrors();
    editingTranche.value = tranche;
    trancheForm.state_token = tranche.state_token;
    paymentTask.value = availableTasks.value[0];
    trancheForm.payment_proof = tranche.payment_proof ?? '';
    clearProofFile();
    trancheForm.promised_date = tranche.promised_date ?? '';
    trancheForm.reschedule_reason = '';
    trancheForm.comment = tranche.comment ?? '';
    trancheForm.failure_reason = tranche.failure_reason ?? '';
    trancheForm.cash_recipient_id = cashRecipients.value[0]?.id ?? null;
    trancheForm.pickup_note = '';
    trancheForm.manual_reason = '';
    editDialog.value = true;
}

function onPaymentProofFileChange(e: Event) {
    const input = e.target as HTMLInputElement;
    trancheForm.payment_proof_file = input.files?.[0] ?? null;
}

function saveTranche() {
    if (
        paymentBusy.value ||
        !editDialog.value ||
        !editingTranche.value?.can_manage ||
        !availableTasks.value.includes(paymentTask.value)
    )
        return;
    const trancheId = editingTranche.value.id;
    trancheForm.transform((data) => {
        const common = {
            _method: data._method,
            comment: data.comment,
            state_token: data.state_token,
            operation: paymentTask.value,
        };
        if (paymentTask.value === 'cash_ready')
            return {
                ...common,
                cash_recipient_id: data.cash_recipient_id,
                pickup_note: data.pickup_note,
            };
        if (
            paymentTask.value === 'payment' ||
            paymentTask.value === 'cash_manual'
        )
            return {
                ...common,
                ...(paymentTask.value === 'cash_manual'
                    ? {
                          cash_recipient_id: data.cash_recipient_id,
                          manual_reason: data.manual_reason,
                      }
                    : {}),
                payment_proof: data.payment_proof,
                payment_proof_file: data.payment_proof_file,
            };
        if (paymentTask.value === 'rejection')
            return {
                ...common,
                failure_reason: data.failure_reason,
            };
        return {
            ...common,
            promised_date: data.promised_date,
            reschedule_reason: data.reschedule_reason,
        };
    });
    trancheForm.post(
        trancheUpdateRoute({
            requestId: props.request.id,
            trancheId: trancheId,
        }).url,
        {
            forceFormData: true,
            onSuccess: () => {
                if (editingTranche.value?.id !== trancheId) return;
                editDialog.value = false;
                clearProofFile();
            },
            onError: (errors) => {
                if (editingTranche.value?.id !== trancheId) return;
                const fieldIds: Record<string, string> = {
                    promised_date: 'payment-promise',
                    reschedule_reason: 'payment-promise-reason',
                    payment_proof: 'payment-proof',
                    payment_proof_file: 'payment-file',
                    failure_reason: 'payment-failure',
                    comment: 'payment-comment',
                    cash_recipient_id: 'payment-cash-recipient',
                    pickup_note: 'payment-pickup-note',
                    manual_reason: 'payment-manual-reason',
                };
                void nextTick(() => {
                    const field = Object.keys(errors)[0];
                    document
                        .getElementById(
                            fieldIds[field] ?? 'payment-operation-errors',
                        )
                        ?.focus();
                });
            },
        },
    );
}

function refreshTranche() {
    if (paymentBusy.value || !editingTranche.value || !editDialog.value) return;
    const trancheId = editingTranche.value.id;
    router.reload({
        only: ['request'],
        onStart: () => {
            refreshingTranche.value = true;
        },
        onFinish: () => {
            refreshingTranche.value = false;
        },
        onSuccess: () => {
            if (editingTranche.value?.id !== trancheId) return;
            const current = props.request.tranches.find(
                (tranche) => tranche.id === editingTranche.value?.id,
            );
            if (!current) return;
            for (const field of [
                'comment',
                'payment_proof',
                'failure_reason',
                'promised_date',
            ] as const) {
                if (
                    trancheForm[field] === (editingTranche.value?.[field] ?? '')
                ) {
                    trancheForm[field] = current[field] ?? '';
                }
            }
            editingTranche.value = current;
            if (!availableTasks.value.includes(paymentTask.value)) {
                paymentTask.value = availableTasks.value[0];
            }
            trancheForm.state_token = current.state_token;
            trancheForm.clearErrors('state_token');
        },
    });
}

const trancheStatusConfig: Record<
    string,
    { label: string; color: string; bg: string }
> = {
    pending: {
        label: 'Ожидает',
        color: 'text-amber-700 dark:text-amber-400',
        bg: 'bg-amber-50 dark:bg-amber-950',
    },
    paid: {
        label: 'Оплачен',
        color: 'text-emerald-700 dark:text-emerald-400',
        bg: 'bg-emerald-50 dark:bg-emerald-950',
    },
    failed: {
        label: 'Оплата отклонена',
        color: 'text-red-700 dark:text-red-400',
        bg: 'bg-red-50 dark:bg-red-950',
    },
    cash_ready: {
        label: 'Готово к выдаче',
        color: 'text-blue-700 dark:text-blue-400',
        bg: 'bg-blue-50 dark:bg-blue-950',
    },
    cash_received: {
        label: 'Наличные выданы',
        color: 'text-emerald-700 dark:text-emerald-400',
        bg: 'bg-emerald-50 dark:bg-emerald-950',
    },
    cash_manual: {
        label: 'Выдача отмечена вручную',
        color: 'text-emerald-700 dark:text-emerald-400',
        bg: 'bg-emerald-50 dark:bg-emerald-950',
    },
    cash_disputed: {
        label: 'Выдача оспорена',
        color: 'text-red-700 dark:text-red-400',
        bg: 'bg-red-50 dark:bg-red-950',
    },
};

function displayStatus(tranche: Tranche) {
    const handover = tranche.cash_handover;
    if (handover?.disputed_at) return 'cash_disputed';
    if (handover?.confirmation === 'manual') return 'cash_manual';
    if (tranche.status === 'paid' && handover?.confirmation)
        return 'cash_received';
    if (tranche.status === 'pending' && handover?.prepared_at)
        return 'cash_ready';
    return tranche.status;
}

const recipientForm = useForm({
    action: 'confirm' as 'confirm' | 'dispute',
    token: '',
});
const recipientTranche = ref<Tranche | null>(null);
let recipientFocusId: number | null = null;
const recipientLabels = {
    confirm: 'Подтвердить получение',
    dispute: 'Я не получал наличные',
};

function recipientAction(tranche: Tranche) {
    const handover = tranche.cash_handover;
    if (!handover?.action_token || handover.disputed_at) return null;
    if (displayStatus(tranche) === 'cash_ready') return 'confirm';
    if (handover.confirmation === 'manual') return 'dispute';
    return null;
}

function openRecipientDialog(tranche: Tranche) {
    const action = recipientAction(tranche);
    if (!action || !tranche.cash_handover?.action_token) return;
    recipientForm.clearErrors();
    recipientForm.action = action;
    recipientForm.token = tranche.cash_handover.action_token;
    recipientFocusId = tranche.id;
    recipientTranche.value = tranche;
}

function restoreRecipientFocus(event: Event) {
    const target =
        document.getElementById(`cash-recipient-action-${recipientFocusId}`) ??
        document.getElementById(`tranche-status-${recipientFocusId}`);
    if (target) {
        event.preventDefault();
        target.focus();
    }
}

function saveRecipientAction() {
    if (!recipientTranche.value || recipientForm.processing) return;
    recipientForm.post(
        cashHandoverRoute.url({
            id: props.request.id,
            trancheId: recipientTranche.value.id,
        }),
        {
            preserveScroll: true,
            onSuccess: () => {
                recipientTranche.value = null;
            },
        },
    );
}

const paidTotal = computed(() =>
    props.request.tranches
        .filter((t: Tranche) => t.status === 'paid')
        .reduce((s: number, t: Tranche) => s + Number(t.amount), 0),
);
const pendingTotal = computed(() =>
    props.request.tranches
        .filter((t: Tranche) => t.status === 'pending')
        .reduce((s: number, t: Tranche) => s + Number(t.amount), 0),
);
const progressPercent = computed(() => {
    const total = Number(props.request.total_price);
    return total > 0
        ? Math.min(100, Math.round((paidTotal.value / total) * 100))
        : 0;
});
</script>

<template>
    <div class="space-y-6">
        <Card>
            <CardHeader>
                <div class="flex items-center justify-between">
                    <CardTitle class="flex items-center gap-2 text-sm">
                        <Package class="h-4 w-4" />
                        Транши оплаты ({{ request.tranches.length }})
                    </CardTitle>
                    <!-- Progress pill -->
                    <span
                        v-if="request.tranches.length > 0"
                        class="text-xs text-muted-foreground"
                    >
                        {{ progressPercent }}% оплачено
                    </span>
                </div>
                <!-- Progress bar -->
                <div
                    v-if="request.tranches.length > 0"
                    class="mt-2 h-1.5 rounded-full bg-muted"
                >
                    <div
                        class="h-1.5 rounded-full transition-all"
                        :class="
                            progressPercent === 100
                                ? 'bg-emerald-500'
                                : 'bg-amber-500'
                        "
                        :style="{
                            width: progressPercent + '%',
                        }"
                    />
                </div>
            </CardHeader>
            <CardContent>
                <div
                    v-if="request.tranches.length === 0"
                    class="py-6 text-center text-sm text-muted-foreground"
                >
                    График платежей не указан
                </div>
                <div v-else class="space-y-3">
                    <div
                        v-for="(tranche, idx) in request.tranches"
                        :key="tranche.id"
                        class="rounded-lg border border-border p-4 transition-colors"
                        :class="
                            tranche.status === 'paid' &&
                            !tranche.cash_handover?.disputed_at
                                ? 'border-emerald-200 bg-emerald-50/50 dark:border-emerald-900 dark:bg-emerald-950/20'
                                : ''
                        "
                    >
                        <div
                            class="flex flex-col items-start justify-between gap-3 sm:flex-row"
                        >
                            <div class="flex gap-3">
                                <div
                                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full"
                                    :class="
                                        trancheStatusConfig[
                                            displayStatus(tranche)
                                        ]?.bg
                                    "
                                >
                                    <CheckCircle2
                                        v-if="
                                            tranche.status === 'paid' &&
                                            !tranche.cash_handover?.disputed_at
                                        "
                                        class="h-4 w-4 text-emerald-700 dark:text-emerald-400"
                                    />
                                    <Clock
                                        v-else-if="tranche.status === 'pending'"
                                        class="h-4 w-4"
                                        :class="
                                            trancheStatusConfig[
                                                displayStatus(tranche)
                                            ]?.color
                                        "
                                    />
                                    <X
                                        v-else
                                        class="h-4 w-4 text-red-700 dark:text-red-400"
                                    />
                                </div>
                                <div>
                                    <p
                                        class="text-sm font-medium text-foreground"
                                    >
                                        Транш {{ idx + 1 }}
                                        <span
                                            v-if="tranche.percent"
                                            class="text-muted-foreground"
                                            >({{ tranche.percent }}%)</span
                                        >
                                    </p>
                                    <p
                                        class="text-base font-bold text-foreground"
                                    >
                                        {{ formatNumber(tranche.amount) }}
                                        {{ request.currency }}
                                    </p>
                                </div>
                            </div>
                            <div
                                class="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:justify-end"
                            >
                                <span
                                    :id="`tranche-status-${tranche.id}`"
                                    tabindex="-1"
                                    class="rounded-full px-2 py-0.5 text-xs font-medium"
                                    :class="[
                                        trancheStatusConfig[
                                            displayStatus(tranche)
                                        ]?.color,
                                        trancheStatusConfig[
                                            displayStatus(tranche)
                                        ]?.bg,
                                    ]"
                                >
                                    {{
                                        trancheStatusConfig[
                                            displayStatus(tranche)
                                        ]?.label
                                    }}
                                </span>
                                <Button
                                    v-if="tranche.can_manage"
                                    size="sm"
                                    variant="outline"
                                    @click="openEditTranche(tranche)"
                                >
                                    Управлять оплатой
                                </Button>
                                <Button
                                    v-if="recipientAction(tranche)"
                                    :id="`cash-recipient-action-${tranche.id}`"
                                    size="sm"
                                    class="min-h-11"
                                    :variant="
                                        recipientAction(tranche) === 'dispute'
                                            ? 'outline'
                                            : 'default'
                                    "
                                    @click="openRecipientDialog(tranche)"
                                >
                                    {{
                                        recipientLabels[
                                            recipientAction(tranche)!
                                        ]
                                    }}
                                </Button>
                            </div>
                        </div>

                        <!-- Details row -->
                        <div
                            class="mt-2 ml-11 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
                        >
                            <span
                                v-if="tranche.promised_date"
                                class="text-amber-700 dark:text-amber-400"
                                >Обещано:
                                {{
                                    tranche.promised_date
                                        ?.split('-')
                                        .reverse()
                                        .join('.')
                                }}</span
                            ><span
                                v-if="tranche.due_date"
                                class="flex items-center gap-1"
                            >
                                <Calendar class="h-3 w-3" />
                                Срок: {{ tranche.due_date }}
                            </span>
                            <span
                                v-if="tranche.paid_at && !tranche.cash_handover"
                                >Оплачено: {{ tranche.paid_at }}</span
                            >
                            <a
                                v-if="tranche.payment_proof_url"
                                :href="tranche.payment_proof_url"
                                target="_blank"
                                class="flex items-center gap-1 text-blue-700 hover:underline dark:text-sky-400"
                            >
                                <Paperclip class="h-3 w-3" />
                                {{
                                    tranche.cash_handover
                                        ? 'Скачать подтверждение выдачи'
                                        : 'Скачать платежку'
                                }}
                            </a>
                            <span
                                v-else-if="tranche.payment_proof"
                                class="flex items-center gap-1 text-blue-700 dark:text-sky-400"
                            >
                                <FileText class="h-3 w-3" />
                                {{ tranche.payment_proof }}
                            </span>
                            <span
                                v-if="tranche.comment"
                                class="text-muted-foreground"
                            >
                                {{ tranche.comment }}
                            </span>
                            <span
                                v-if="activeFailureReason(tranche)"
                                class="text-red-700 dark:text-red-400"
                            >
                                Причина отказа:
                                {{ activeFailureReason(tranche) }}
                            </span>
                        </div>
                        <div
                            v-if="tranche.cash_handover"
                            class="mt-3 space-y-1 border-t border-border pt-3 text-sm text-muted-foreground sm:ml-11"
                        >
                            <p class="break-words">
                                Получатель:
                                {{ tranche.cash_handover.recipient_name }}
                            </p>
                            <p
                                v-if="tranche.cash_handover.prepared_at"
                                class="break-words"
                            >
                                Подготовил
                                {{ tranche.cash_handover.prepared_by }} ·
                                {{ tranche.cash_handover.prepared_at }}
                            </p>
                            <p
                                v-if="
                                    tranche.status === 'pending' &&
                                    tranche.cash_handover.pickup_note
                                "
                                class="break-words"
                            >
                                Где получить:
                                {{ tranche.cash_handover.pickup_note }}
                            </p>
                            <p
                                v-if="tranche.cash_handover.confirmation"
                                class="break-words"
                            >
                                {{
                                    tranche.cash_handover.confirmation ===
                                    'manual'
                                        ? 'Выдачу вручную отметил'
                                        : 'Получение подтвердил'
                                }}
                                {{ tranche.cash_handover.closed_by }} ·
                                {{ tranche.paid_at }}
                            </p>
                            <p
                                v-if="tranche.cash_handover.manual_reason"
                                class="break-words"
                            >
                                Причина ручной отметки:
                                {{ tranche.cash_handover.manual_reason }}
                            </p>
                            <p
                                v-if="tranche.cash_handover.disputed_at"
                                class="text-red-700 dark:text-red-400"
                            >
                                Получатель сообщил, что не получил наличные ·
                                {{ tranche.cash_handover.disputed_at }}
                            </p>
                        </div>
                    </div>

                    <!-- Summary -->
                    <div class="mt-4 rounded-lg bg-muted p-3">
                        <div class="flex justify-between text-sm">
                            <span class="text-muted-foreground">Оплачено:</span>
                            <span
                                class="font-medium text-emerald-700 dark:text-emerald-400"
                                >{{ formatNumber(paidTotal) }}
                                {{ request.currency }}</span
                            >
                        </div>
                        <div class="mt-1 flex justify-between text-sm">
                            <span class="text-muted-foreground">Ожидает:</span>
                            <span
                                class="font-medium text-amber-700 dark:text-amber-400"
                                >{{ formatNumber(pendingTotal) }}
                                {{ request.currency }}</span
                            >
                        </div>
                        <div
                            class="mt-1 flex justify-between border-t border-border pt-1 text-sm"
                        >
                            <span class="font-medium text-foreground"
                                >Итого:</span
                            >
                            <span class="font-bold text-foreground"
                                >{{ formatNumber(request.total_price) }}
                                {{ request.currency }}</span
                            >
                        </div>
                    </div>
                </div>
            </CardContent>
        </Card>
        <Card v-if="request.tranches.some((t) => t.deadline_history?.length)"
            ><CardHeader
                ><CardTitle>История обещанных сроков</CardTitle></CardHeader
            ><CardContent
                ><div v-for="t in request.tranches" :key="t.id">
                    <p
                        v-for="(h, i) in t.deadline_history"
                        :key="i"
                        class="border-b py-2 text-sm"
                    >
                        Транш #{{ t.id }} ·
                        {{ h.previous_date || 'Не задан' }} →
                        {{ h.promised_date || 'Снят' }} · {{ h.reason }} ·
                        {{ h.user_name || 'Удалённый пользователь' }}
                        · {{ h.created_at }}
                    </p>
                </div></CardContent
            ></Card
        >
    </div>
    <Dialog :open="editDialog" @update:open="setEditDialog">
        <FormDialog
            summary-id="payment-operation-errors"
            :errors="trancheForm.errors"
            @escape-key-down="paymentBusy && $event.preventDefault()"
            @interact-outside="paymentBusy && $event.preventDefault()"
            ><template #header
                ><DialogHeader>
                    <DialogTitle>Управление оплатой транша</DialogTitle>
                    <DialogDescription
                        >Транш №{{ editingTranche?.id }} ·
                        {{ formatNumber(editingTranche?.amount ?? 0) }}
                        {{ request.currency }}. Выберите
                        действие.</DialogDescription
                    >
                    <p v-if="editingTranche" class="text-sm">
                        Текущий статус:
                        {{
                            trancheStatusConfig[displayStatus(editingTranche)]
                                ?.label
                        }}<span v-if="activeFailureReason(editingTranche)">
                            · {{ activeFailureReason(editingTranche) }}</span
                        >
                    </p>
                </DialogHeader></template
            >

            <div
                v-if="trancheForm.errors.state_token"
                class="space-y-2"
                role="alert"
            >
                <p class="text-sm">
                    Введённые поля сохранены. Обновите сведения и проверьте
                    действие перед повторной отправкой.
                </p>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="paymentBusy"
                    @click="refreshTranche"
                    >Обновить сведения о транше</Button
                >
            </div>

            <FormChoiceGroup
                v-model="paymentTask"
                name="payment-task"
                :options="paymentChoices"
                :disabled="paymentBusy"
            >
                <template #legend>Действие с платежом</template>
            </FormChoiceGroup>

            <FormField
                v-if="selectingCashRecipient"
                id="payment-cash-recipient"
                label="Получатель наличных"
                :error="trancheForm.errors.cash_recipient_id"
                v-slot="{ attrs }"
            >
                <select
                    v-model="trancheForm.cash_recipient_id"
                    :disabled="paymentBusy"
                    class="h-11 w-full rounded-md border border-input bg-background px-3 text-sm"
                    v-bind="attrs"
                >
                    <option
                        v-for="person in cashRecipients"
                        :key="person.id"
                        :value="person.id"
                    >
                        {{ person.full_name }}
                    </option>
                </select>
            </FormField>
            <p
                v-else-if="
                    paymentTask === 'cash_ready' ||
                    paymentTask === 'cash_manual'
                "
                class="text-sm break-words"
            >
                Получатель:
                {{
                    editingTranche?.cash_handover?.recipient_name ||
                    cashRecipients[0]?.full_name ||
                    '—'
                }}
            </p>
            <template v-if="paymentTask === 'cash_ready'">
                <p class="text-sm text-muted-foreground">
                    Транш закроется после подтверждения получения. Уведомление
                    придёт в подключённый Telegram.
                </p>
                <FormField
                    id="payment-pickup-note"
                    label="Где и у кого забрать (необязательно)"
                    :error="trancheForm.errors.pickup_note"
                    v-slot="{ attrs }"
                >
                    <Input
                        v-model="trancheForm.pickup_note"
                        :disabled="paymentBusy"
                        maxlength="500"
                        v-bind="attrs"
                    />
                </FormField>
            </template>
            <template v-if="paymentTask === 'cash_manual'">
                <p class="text-sm text-muted-foreground">
                    Отметьте выдачу после передачи денег. Получатель сможет
                    оспорить её в карточке или в уведомлении Telegram.
                </p>
                <FormField
                    id="payment-manual-reason"
                    label="Причина ручной отметки (необязательно)"
                    :error="trancheForm.errors.manual_reason"
                    v-slot="{ attrs }"
                >
                    <Input
                        v-model="trancheForm.manual_reason"
                        :disabled="paymentBusy"
                        maxlength="1000"
                        v-bind="attrs"
                    />
                </FormField>
            </template>
            <template v-if="paymentTask === 'promise'">
                <div>
                    <p class="text-sm font-medium">Согласованный срок</p>
                    <p class="text-sm text-muted-foreground">
                        {{
                            editingTranche?.due_date ||
                            request.deadline_date ||
                            'Не указан'
                        }}
                    </p>
                </div>
                <FormField
                    id="payment-promise"
                    label="Новая обещанная дата оплаты"
                    :error="trancheForm.errors.promised_date"
                    help="Не отменяет просрочку по согласованному сроку."
                    v-slot="{ attrs }"
                    ><Input
                        v-model="trancheForm.promised_date"
                        :disabled="paymentBusy"
                        name="promised_date"
                        type="date"
                        v-bind="attrs"
                /></FormField>
                <FormField
                    id="payment-promise-reason"
                    label="Причина изменения обещанного срока"
                    :error="trancheForm.errors.reschedule_reason"
                    v-slot="{ attrs }"
                    ><Input
                        v-model="trancheForm.reschedule_reason"
                        :disabled="paymentBusy"
                        name="reschedule_reason"
                        maxlength="1000"
                        v-bind="attrs"
                /></FormField>
            </template>
            <template
                v-if="
                    paymentTask === 'payment' || paymentTask === 'cash_manual'
                "
            >
                <FormField
                    id="payment-proof"
                    :label="
                        paymentTask === 'cash_manual'
                            ? 'Номер документа о выдаче (необязательно)'
                            : 'Номер платежа или подтверждение'
                    "
                    :error="trancheForm.errors.payment_proof"
                    v-slot="{ attrs }"
                    ><Input
                        v-model="trancheForm.payment_proof"
                        :disabled="paymentBusy"
                        name="payment_proof"
                        :placeholder="
                            paymentTask === 'cash_manual'
                                ? undefined
                                : 'Номер платёжного поручения'
                        "
                        v-bind="attrs"
                /></FormField>
                <FormField
                    id="payment-file"
                    label="Файл подтверждения (необязательно)"
                    :error="trancheForm.errors.payment_proof_file"
                    help="PDF, JPG, PNG, Word — до 10 МБ."
                    v-slot="{ attrs }"
                    ><input
                        ref="proofInput"
                        type="file"
                        :disabled="paymentBusy"
                        name="payment_proof_file"
                        accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                        class="block w-full text-sm file:mr-3 file:rounded file:border-0 file:bg-muted file:px-3 file:py-2 file:text-foreground"
                        @change="onPaymentProofFileChange"
                        v-bind="attrs"
                /></FormField>
            </template>
            <FormField
                v-if="paymentTask === 'rejection'"
                id="payment-failure"
                label="Причина отказа в оплате"
                :error="trancheForm.errors.failure_reason"
                v-slot="{ attrs }"
                ><Input
                    v-model="trancheForm.failure_reason"
                    :disabled="paymentBusy"
                    name="failure_reason"
                    maxlength="1000"
                    v-bind="attrs"
            /></FormField>
            <FormField
                v-if="paymentTask !== 'cash_ready'"
                id="payment-comment"
                label="Комментарий (необязательно)"
                :error="trancheForm.errors.comment"
                v-slot="{ attrs }"
                ><Input
                    v-model="trancheForm.comment"
                    :disabled="paymentBusy"
                    name="comment"
                    maxlength="500"
                    v-bind="attrs"
            /></FormField>

            <template #actions>
                <Button
                    class="min-h-12"
                    variant="outline"
                    :disabled="paymentBusy"
                    @click="setEditDialog(false)"
                    >Закрыть</Button
                >
                <ActionButton
                    class="min-h-12"
                    @click="saveTranche"
                    :disabled="
                        trancheForm.processing ||
                        refreshingTranche ||
                        !editingTranche?.can_manage ||
                        !!trancheForm.errors.state_token ||
                        (paymentTask === 'rejection' &&
                            !trancheForm.failure_reason.trim())
                    "
                    :busy="trancheForm.processing"
                >
                    <Check class="size-4 shrink-0" />{{
                        taskLabels[paymentTask]
                    }}
                </ActionButton>
            </template></FormDialog
        >
    </Dialog>
    <Dialog
        :open="recipientTranche !== null"
        @update:open="
            !$event && !recipientForm.processing && (recipientTranche = null)
        "
    >
        <FormDialog
            :errors="recipientForm.errors"
            @escape-key-down="
                recipientForm.processing && $event.preventDefault()
            "
            @interact-outside="
                recipientForm.processing && $event.preventDefault()
            "
            @close-auto-focus="restoreRecipientFocus"
        >
            <template #header>
                <DialogHeader>
                    <DialogTitle>{{
                        recipientForm.action === 'confirm'
                            ? 'Получение наличных'
                            : 'Оспорить выдачу наличных'
                    }}</DialogTitle>
                    <DialogDescription>
                        Транш №{{ recipientTranche?.id }} ·
                        {{ formatNumber(recipientTranche?.amount ?? 0) }}
                        {{ request.currency }}
                    </DialogDescription>
                </DialogHeader>
            </template>
            <p class="text-sm text-muted-foreground">
                {{
                    recipientForm.action === 'confirm'
                        ? 'Подтвердите получение после того, как вам передали деньги.'
                        : 'Финансовый отдел получит сообщение о том, что вам не выдали деньги.'
                }}
            </p>
            <template #actions>
                <Button
                    variant="outline"
                    :disabled="recipientForm.processing"
                    @click="recipientTranche = null"
                    >Закрыть</Button
                >
                <ActionButton
                    :busy="recipientForm.processing"
                    @click="saveRecipientAction"
                >
                    {{
                        recipientForm.action === 'confirm'
                            ? 'Подтвердить получение'
                            : 'Сообщить в финансовый отдел'
                    }}
                </ActionButton>
            </template>
        </FormDialog>
    </Dialog>
</template>
