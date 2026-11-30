import { ref } from 'vue';
import { approvers as supplyApproversRoute } from '@/routes/supply';

export interface AvailableApprover {
    id: number;
    name: string;
    title: string | null;
}

/**
 * Eligible approvers for a request (SupplyController::approvers), loaded once.
 * purpose "add" — «Добавить согласующего»: people already in the route are
 * excluded, as in the bot. Without it — the route for supply conversion.
 */
export function useRequestApprovers(requestId: () => number, purpose?: 'add') {
    const approvers = ref<AvailableApprover[]>([]);
    const loading = ref(false);
    const error = ref(false);

    async function load() {
        if (approvers.value.length) return;
        loading.value = true;
        error.value = false;
        try {
            const response = await fetch(
                supplyApproversRoute.url({
                    query: { request_id: requestId(), purpose },
                }),
                { headers: { Accept: 'application/json' } },
            );
            if (!response.ok) throw new Error('approvers request failed');
            approvers.value = await response.json();
        } catch {
            error.value = true;
        } finally {
            loading.value = false;
        }
    }

    return { approvers, loading, error, load };
}
