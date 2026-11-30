import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

/**
 * Asks before the user leaves a page with unsaved work: the browser's own
 * prompt on reload or close, a confirmation before an Inertia visit.
 * `question()` returns what to ask, or null while leaving is safe.
 * `getOnly` ignores form submissions of the page itself.
 */
export function useLeaveGuard(
    question: () => string | null,
    options: { getOnly?: boolean } = {},
) {
    const beforeUnload = (event: BeforeUnloadEvent) => {
        if (question() === null) return;
        event.preventDefault();
        event.returnValue = '';
    };
    let removeVisitGuard: (() => void) | undefined;
    onMounted(() => {
        window.addEventListener('beforeunload', beforeUnload);
        removeVisitGuard = router.on('before', (event) => {
            if (options.getOnly && event.detail.visit.method !== 'get') return;
            const ask = question();
            if (ask !== null && !window.confirm(ask)) event.preventDefault();
        });
    });
    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', beforeUnload);
        removeVisitGuard?.();
    });
}
