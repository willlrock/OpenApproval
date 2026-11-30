import { onBeforeUnmount } from 'vue';

/** One pending action; explicit apply/retry/reset and unmount always cancel it. */
export function useDebouncedAction(action: () => void, delay = 400) {
    let timer: ReturnType<typeof setTimeout> | undefined;
    function cancel() {
        clearTimeout(timer);
        timer = undefined;
    }
    function run() {
        cancel();
        action();
    }
    function schedule() {
        cancel();
        timer = setTimeout(run, delay);
    }
    onBeforeUnmount(cancel);
    return { cancel, run, schedule };
}
