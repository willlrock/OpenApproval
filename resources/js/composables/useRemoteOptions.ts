import { onBeforeUnmount, ref, shallowRef } from 'vue';

/** Ignore old responses even if the transport cannot abort an in-flight request. */
export function useRemoteOptions<T>(
    initial: T,
    url: (query: string) => string,
) {
    const options = shallowRef<T>(initial);
    const loading = ref(false);
    const error = ref('');
    let generation = 0;
    let controller: AbortController | undefined;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let lastQuery = '';
    function cancel() {
        generation++;
        clearTimeout(timer);
        controller?.abort();
        loading.value = false;
    }
    async function load(query: string) {
        cancel();
        lastQuery = query;
        const current = generation;
        controller = new AbortController();
        loading.value = true;
        error.value = '';
        try {
            const response = await fetch(url(query), {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok || response.redirected) throw new Error('lookup');
            const data = await response.json();
            const valid = Array.isArray(initial)
                ? Array.isArray(data?.options)
                : data?.options &&
                  typeof data.options === 'object' &&
                  Object.entries(initial as Record<string, unknown>).every(
                      ([key, value]) =>
                          Array.isArray(value)
                              ? Array.isArray(data.options[key])
                              : key in data.options,
                  );
            if (!valid) throw new Error('lookup response');
            if (current === generation) options.value = data.options;
        } catch {
            if (current === generation)
                error.value =
                    'Не удалось загрузить список. Проверьте соединение и повторите запрос.';
        } finally {
            if (current === generation) loading.value = false;
        }
    }
    function search(query: string) {
        cancel();
        lastQuery = query;
        error.value = '';
        loading.value = true;
        timer = setTimeout(() => void load(query), 400);
    }
    onBeforeUnmount(cancel);
    return {
        options,
        loading,
        error,
        search,
        load,
        cancel,
        retry: () => load(lastQuery),
    };
}
