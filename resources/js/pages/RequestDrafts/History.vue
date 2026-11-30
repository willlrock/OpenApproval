<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppPage from '@/components/patterns/AppPage.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatMoney } from '@/lib/requestPresentation';
import { detail as requestDetailRoute } from '@/routes/requests';
import { revoke as historyDocumentRevokeRoute } from '@/routes/requests/history-document';
const props = defineProps<{
    id: number;
    versions: any[];
    current: any;
    revision: number;
    archivedProofs: {
        id: number;
        saved_at: string;
        url: string | null;
        text: string | null;
    }[];
    documents: {
        id: number;
        issued_at: string;
        revoked_at: string | null;
        url: string;
    }[];
    canRevokeDocuments: boolean;
}>();
const documentToRevoke = ref<number | null>(null);
const revocation = useForm({ reason: '' });

function revokeDocument(publication: number) {
    revocation.post(
        historyDocumentRevokeRoute({ id: props.id, publicationId: publication })
            .url,
        {
            preserveScroll: true,
            onSuccess: () => {
                revocation.reset();
                documentToRevoke.value = null;
            },
        },
    );
}
const selected = ref(
    props.versions.length
        ? props.versions[props.versions.length - 1].version
        : 0,
);
const previous = computed(
    () =>
        props.versions.find((v) => v.version === Number(selected.value))
            ?.data ?? {},
);
function display(value: any, field = ''): string {
    if (Array.isArray(value))
        return value.length
            ? value
                  .map((item, index) => `${index + 1}. ${display(item)}`)
                  .join('\n\n')
            : '—';
    if (value !== null && typeof value === 'object')
        return Object.entries(value)
            .map(([key, item]) => `${key}: ${display(item, key)}`)
            .join('\n');
    if (
        (field === 'Сумма' || field === 'Цена') &&
        value !== null &&
        value !== undefined
    )
        return formatMoney(value);
    return String(value ?? '—');
}
const changedFields = computed(() =>
    props.versions.length
        ? Object.keys(props.current).filter(
              (key) =>
                  display(props.current[key], key) !==
                  display(previous.value[key], key),
          )
        : [],
);
</script>
<template>
    <Head title="История заявки" /><AppLayout
        ><AppPage width="detail">
            <Link
                :href="requestDetailRoute(id).url"
                class="inline-flex min-h-11 w-fit items-center text-sm underline underline-offset-4"
                >К заявке #{{ id }}</Link
            >
            <h1 class="text-2xl font-semibold">
                Заявка #{{ id }} · История изменений
            </h1>
            <p>
                Предыдущие данные и решения сохраняются при повторной отправке.
                Каждая новая версия проходит согласование с первого этапа.
            </p>
            <label v-if="versions.length"
                >Сравнить с версией
                <select
                    v-model="selected"
                    class="rounded border bg-background p-2"
                >
                    <option
                        v-for="v in versions"
                        :key="v.version"
                        :value="v.version"
                    >
                        {{ v.version }} · {{ v.saved_at }}
                    </option>
                </select></label
            >
            <p v-else>Предыдущих версий пока нет.</p>
            <p
                v-if="versions.length"
                role="status"
                class="text-sm text-muted-foreground"
            >
                {{
                    changedFields.length
                        ? `Изменены поля: ${changedFields.join(', ')}.`
                        : 'Различий с выбранной версией нет.'
                }}
            </p>
            <div class="flex flex-wrap gap-3">
                <a
                    v-for="file in versions.find(
                        (v) => v.version === Number(selected),
                    )?.files || []"
                    :key="file.id"
                    :href="file.url"
                    class="min-w-0 break-words underline"
                    >{{ file.name || `Вложение прежней версии №${file.id}` }}</a
                >
            </div>
            <section v-if="archivedProofs.length" class="space-y-3">
                <h2 class="text-lg font-semibold">
                    Предыдущие подтверждения оплаты
                </h2>
                <ul class="space-y-2">
                    <li
                        v-for="proof in archivedProofs"
                        :key="proof.id"
                        class="text-sm break-words"
                    >
                        <time :datetime="proof.saved_at">{{
                            proof.saved_at
                        }}</time>
                        <a
                            v-if="proof.url"
                            :href="proof.url"
                            class="ml-3 underline"
                            >Скачать подтверждение</a
                        >
                        <p v-else class="mt-1 whitespace-pre-wrap">
                            {{ proof.text }}
                        </p>
                    </li>
                </ul>
            </section>
            <section v-if="documents.length" class="space-y-3">
                <h2 class="text-lg font-semibold">Выданные PDF</h2>
                <ul class="space-y-2">
                    <li
                        v-for="document in documents"
                        :key="document.id"
                        class="rounded-md border p-3 text-sm"
                    >
                        <div class="flex flex-wrap items-center gap-3">
                            <a :href="document.url" class="underline"
                                >Скачать PDF</a
                            >
                            <time :datetime="document.issued_at">{{
                                document.issued_at
                            }}</time>
                            <span v-if="document.revoked_at">Отозван</span>
                            <button
                                v-else-if="canRevokeDocuments"
                                type="button"
                                class="min-h-10 px-2 text-destructive"
                                @click="
                                    documentToRevoke = document.id;
                                    revocation.reset();
                                    revocation.clearErrors();
                                "
                            >
                                Отозвать…
                            </button>
                        </div>
                        <form
                            v-if="documentToRevoke === document.id"
                            class="mt-2 space-y-2"
                            @submit.prevent="revokeDocument(document.id)"
                        >
                            <label
                                :for="`revocation-reason-${document.id}`"
                                class="block"
                                >Причина отзыва</label
                            >
                            <input
                                :id="`revocation-reason-${document.id}`"
                                v-model="revocation.reason"
                                required
                                maxlength="1000"
                                class="w-full rounded-md border bg-background p-2"
                            />
                            <p v-if="revocation.errors.reason" role="alert">
                                {{ revocation.errors.reason }}
                            </p>
                            <div class="flex gap-2">
                                <button
                                    type="submit"
                                    class="min-h-10 rounded-md border px-3 text-destructive"
                                    :disabled="revocation.processing"
                                >
                                    Подтвердить отзыв
                                </button>
                                <button
                                    type="button"
                                    class="min-h-10 px-2"
                                    @click="documentToRevoke = null"
                                >
                                    Отмена
                                </button>
                            </div>
                        </form>
                    </li>
                </ul>
            </section>
            <div class="overflow-x-auto">
                <table
                    class="w-full text-sm"
                    aria-label="Сравнение версий заявки"
                >
                    <thead>
                        <tr class="border-b text-left">
                            <th class="p-3">Поле</th>
                            <th class="p-3">Предыдущая версия</th>
                            <th class="p-3">Текущая · {{ revision }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(value, key) in current"
                            :key="key"
                            class="border-b"
                            :class="
                                versions.length &&
                                display(value, String(key)) !==
                                    display(previous[key], String(key))
                                    ? 'bg-amber-50 dark:bg-amber-950/30'
                                    : ''
                            "
                        >
                            <th class="p-3 text-left align-top">{{ key }}</th>
                            <td class="p-3 align-top">
                                <pre
                                    class="font-sans break-words whitespace-pre-wrap"
                                    >{{
                                        display(previous[key], String(key))
                                    }}</pre
                                >
                            </td>
                            <td class="p-3 align-top">
                                <pre
                                    class="font-sans break-words whitespace-pre-wrap"
                                    >{{ display(value, String(key)) }}</pre
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </AppPage></AppLayout
    >
</template>
