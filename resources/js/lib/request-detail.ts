import { detail as requestDetailRoute } from '@/routes/requests';

export function requestDetailHref(
    id: number,
    section: string,
    back: string,
): string {
    return requestDetailRoute.url(id, { query: { section, back } });
}
