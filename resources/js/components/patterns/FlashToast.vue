<script lang="ts">
let initialRead = false;
</script>

<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { CheckCircle2, X } from 'lucide-vue-next';
import { onBeforeUnmount, ref } from 'vue';

// Shows the server's ->with('success', …) confirmation after an action.
// Only fresh server responses count: pages restored from browser history
// (Back/Forward) keep their old props and must not repeat the message.
type Flash = { success?: string | null } | undefined;
const page = usePage();
const message = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;
let paused = false;

function clear() {
    if (timer) clearTimeout(timer);
    timer = undefined;
}
function schedule() {
    clear();
    if (!paused) timer = setTimeout(() => (message.value = ''), 6000);
}
function dismiss() {
    clear();
    message.value = '';
}
function pause() {
    paused = true;
    clear();
}
function resume() {
    paused = false;
    if (message.value) schedule();
}

function show(flash: Flash) {
    const text = flash?.success?.trim();
    if (!text) return;
    message.value = text;
    schedule();
}

// The layout remounts on every page, so the first server-rendered page is
// read once per app load; after that only `success` events count.
if (!initialRead) {
    initialRead = true;
    show(page.props.flash as Flash);
}
const stop = router.on('success', (event) =>
    show(event.detail.page.props.flash as Flash),
);
onBeforeUnmount(() => {
    clear();
    stop();
});
</script>

<template>
    <!-- The live region stays mounted so screen readers announce new text. -->
    <div
        role="status"
        aria-live="polite"
        class="pointer-events-none fixed inset-x-4 bottom-4 z-50 flex justify-center sm:inset-x-auto sm:top-20 sm:right-6 sm:bottom-auto"
    >
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="translate-y-2 opacity-0"
            leave-active-class="transition duration-150 ease-in"
            leave-to-class="opacity-0"
        >
            <div
                v-if="message"
                class="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border border-emerald-600/30 bg-card py-2 pr-2 pl-4 text-sm text-card-foreground shadow-lg"
                @mouseenter="pause"
                @mouseleave="resume"
                @focusin="pause"
                @focusout="resume"
            >
                <CheckCircle2
                    class="mt-3 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                    aria-hidden="true"
                />
                <p class="min-w-0 flex-1 py-2.5 break-words">{{ message }}</p>
                <button
                    type="button"
                    class="inline-flex size-11 shrink-0 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-2"
                    aria-label="Закрыть уведомление"
                    @click="dismiss"
                >
                    <X class="size-4" aria-hidden="true" />
                </button>
            </div>
        </Transition>
    </div>
</template>
