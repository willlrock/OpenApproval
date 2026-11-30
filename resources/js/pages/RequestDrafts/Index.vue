<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Trash2 } from 'lucide-vue-next';
import { ref } from 'vue';
import CreateRequestCards from '@/components/CreateRequestCards.vue';
import CreateRequestMenu from '@/components/CreateRequestMenu.vue';
import ActionButton from '@/components/patterns/ActionButton.vue';
import AppPage from '@/components/patterns/AppPage.vue';
import ContentState from '@/components/patterns/ContentState.vue';
import FormDialog from '@/components/patterns/FormDialog.vue';
import ListPagination from '@/components/patterns/ListPagination.vue';
import PageHeader from '@/components/patterns/PageHeader.vue';
import RequestStatusBadge from '@/components/patterns/RequestStatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import { requestTypeShortLabel } from '@/lib/requestLabels';
import { requestListBreadcrumbs } from '@/lib/requestLists';
import {
    destroy as requestDraftDestroyRoute,
    edit as requestDraftEditRoute,
    index as requestDraftsRoute,
} from '@/routes/request-drafts';
import { show as submissionShowRoute } from '@/routes/request-submissions';

type DraftSummary = {
    id: string;
    name: string;
    type: string;
    updated_at: string;
    version: number;
    expiring: boolean;
};

const props = defineProps<{
    drafts: DraftSummary[];
    submitted: {
        data: any[];
        links: { url: string | null; label: string; active: boolean }[];
        current_page?: number;
        last_page?: number;
        total?: number;
    };
}>();

// Deleting a draft is irreversible, so it is confirmed in the same dialog
// pattern as other deletions and keeps server refusals inside the dialog.
const deleteDialog = ref(false);
const pendingDraft = ref<DraftSummary | null>(null);
const deletingDraft = ref(false);
const deleteErrors = ref<Record<string, string>>({});
// The draft left the list (sent from another tab): nothing to delete any more.
const draftGone = ref(false);
let deleteTrigger: HTMLElement | null = null;

function openDelete(draft: DraftSummary, event: Event) {
    if (deletingDraft.value) return;
    deleteTrigger = event.currentTarget as HTMLElement | null;
    pendingDraft.value = draft;
    deleteErrors.value = {};
    draftGone.value = false;
    deleteDialog.value = true;
}

function submitDelete() {
    const draft = pendingDraft.value;
    if (!draft || deletingDraft.value || draftGone.value) return;
    router.delete(requestDraftDestroyRoute(draft.id).url, {
        data: { version: draft.version },
        preserveScroll: true,
        // Without this Inertia remounts the page on an error response and the
        // dialog closes before the user can read why the deletion failed.
        preserveState: 'errors',
        onStart: () => {
            deletingDraft.value = true;
        },
        onSuccess: () => {
            deleteDialog.value = false;
            deleteTrigger = null;
        },
        onError: (errors) => {
            deleteErrors.value = errors;
            // The refreshed list carries the draft's current version, so a
            // second confirmation deletes what the user now sees.
            const fresh = props.drafts.find((item) => item.id === draft.id);
            draftGone.value = !fresh;
            if (fresh) pendingDraft.value = fresh;
        },
        onFinish: () => {
            deletingDraft.value = false;
        },
    });
}

function restoreDeleteFocus(event: Event) {
    if (!deleteTrigger?.isConnected) return;
    event.preventDefault();
    deleteTrigger.focus();
}
</script>
<template>
    <AppLayout :breadcrumbs="requestListBreadcrumbs(requestDraftsRoute().url)">
        <AppPage width="detail">
            <PageHeader
                title="Мои заявки"
                description="Подготовьте заявку, проверьте данные и отправьте на согласование."
                ><template #actions><CreateRequestMenu /></template
            ></PageHeader>

            <section>
                <h2 class="mb-4 text-lg font-semibold">
                    Черновики · {{ drafts.length }}
                </h2>
                <template v-if="!drafts.length">
                    <p class="mb-3 text-sm text-muted-foreground">
                        Черновиков нет. Выберите, что подготовить, — до отправки
                        черновик видите только вы.
                    </p>
                    <CreateRequestCards />
                </template>
                <div class="grid gap-3 md:grid-cols-2">
                    <div
                        v-for="draft in drafts"
                        :key="draft.id"
                        class="flex min-w-0 flex-col rounded-xl border transition-colors hover:bg-muted/50"
                    >
                        <div class="flex min-w-0 items-start gap-1">
                            <Link
                                :href="requestDraftEditRoute(draft.id).url"
                                class="min-w-0 flex-1 rounded-xl p-5 pr-2 focus-visible:outline-2"
                                ><p class="font-medium break-words">
                                    {{ draft.name || 'Новая заявка' }}
                                </p>
                                <p class="mt-2 text-sm text-muted-foreground">
                                    {{ requestTypeShortLabel(draft.type) }}
                                    · Сохранено {{ draft.updated_at }}
                                </p></Link
                            >
                            <!-- Deletion stays one tap away but no longer outshouts
                                 "continue editing"; the dialog still names the draft. -->
                            <button
                                type="button"
                                class="m-2 inline-flex size-11 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive focus-visible:outline-2"
                                :aria-label="`Удалить черновик «${draft.name || 'Новая заявка'}»`"
                                :title="'Удалить черновик'"
                                @click="openDelete(draft, $event)"
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </button>
                        </div>
                        <p
                            v-if="draft.expiring"
                            class="mx-5 mb-4 text-sm text-amber-700 dark:text-amber-400"
                        >
                            Черновик скоро будет удалён. Сохраните его, чтобы
                            продлить срок хранения.
                        </p>
                    </div>
                </div>
            </section>
            <section>
                <h2 class="mb-4 text-lg font-semibold">Отправленные мной</h2>
                <ContentState
                    v-if="!submitted.data.length"
                    class="rounded-xl border border-dashed py-8"
                    message="Вы ещё не отправляли заявки."
                />
                <div class="divide-y rounded-xl border" v-else>
                    <Link
                        v-for="r in submitted.data"
                        :key="r.id"
                        :href="submissionShowRoute(r.id).url"
                        class="flex min-h-11 flex-wrap items-center justify-between gap-3 p-4 hover:bg-muted focus-visible:outline-2"
                        ><span class="min-w-0 flex-1 break-words"
                            ><span class="text-muted-foreground tabular-nums"
                                >#{{ r.id }}</span
                            >
                            {{ r.name }}</span
                        ><RequestStatusBadge :status="r.status"
                    /></Link>
                </div>
                <ListPagination
                    :paginator="submitted"
                    label="Страницы отправленных заявок"
                    preserve-scroll
                    class="mt-4"
                />
            </section>
        </AppPage>

        <Dialog
            :open="deleteDialog"
            @update:open="!deletingDraft && (deleteDialog = $event)"
        >
            <FormDialog
                :errors="deleteErrors"
                summary-id="draft-delete-errors"
                summary-title="Не удалось удалить:"
                @escape-key-down="deletingDraft && $event.preventDefault()"
                @interact-outside="deletingDraft && $event.preventDefault()"
                @close-auto-focus="restoreDeleteFocus"
                ><template #header
                    ><DialogHeader>
                        <DialogTitle>Удалить черновик?</DialogTitle>
                    </DialogHeader></template
                >
                <DialogDescription class="[overflow-wrap:anywhere]">
                    «{{ pendingDraft?.name || 'Новая заявка' }}» и загруженные в
                    него файлы будут удалены без возможности восстановления.
                </DialogDescription>
                <template #actions>
                    <Button
                        variant="outline"
                        :disabled="deletingDraft"
                        @click="deleteDialog = false"
                        >{{ draftGone ? 'Закрыть' : 'Отмена' }}</Button
                    >
                    <ActionButton
                        v-if="!draftGone"
                        variant="destructive"
                        :busy="deletingDraft"
                        busy-label="Удаляем…"
                        @click="submitDelete"
                    >
                        <Trash2 class="size-4" aria-hidden="true" />
                        Удалить черновик
                    </ActionButton>
                </template></FormDialog
            >
        </Dialog>
    </AppLayout>
</template>
