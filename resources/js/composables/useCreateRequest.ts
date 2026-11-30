import { router } from '@inertiajs/vue3';
import type { LucideIcon } from 'lucide-vue-next';
import { FileText, Package, Receipt } from 'lucide-vue-next';
import { ref } from 'vue';
import { create as managementDraftCreateRoute } from '@/routes/management-drafts';
import { index as requestDraftsRoute } from '@/routes/request-drafts';

export type CreateRequestOption = {
    title: string;
    description: string;
    icon: LucideIcon;
} & (
    | { draftType: 'approval' | 'supply'; href?: never }
    | { href: string; draftType?: never }
);

// What a user can start: two request drafts created on the server, and the
// management document, which has its own start page. «Создать» in page
// headers and the cards of an empty «Мои заявки» offer the same choice.
export function useCreateRequest() {
    const options: CreateRequestOption[] = [
        {
            title: 'Расходная заявка',
            description: 'Оплата товаров или услуг',
            icon: Receipt,
            draftType: 'approval',
        },
        {
            title: 'Заявка на снабжение',
            description: 'Закупка и поставка',
            icon: Package,
            draftType: 'supply',
        },
        {
            title: 'Приказ или постановление',
            description: 'Документ на подпись',
            icon: FileText,
            href: managementDraftCreateRoute().url,
        },
    ];
    const pending = ref(false);
    const error = ref('');

    function create(type: 'approval' | 'supply') {
        if (pending.value) return;
        pending.value = true;
        error.value = '';
        router.post(
            requestDraftsRoute().url,
            { type },
            {
                onError: (errors) => {
                    error.value =
                        errors.draft ?? 'Не удалось создать черновик.';
                },
                onFinish: () => (pending.value = false),
            },
        );
    }

    return { options, pending, error, create };
}
