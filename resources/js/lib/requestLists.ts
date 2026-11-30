import {
    myApprovals as myApprovalsRoute,
    myRequests as myRequestsRoute,
    requests as requestsRoute,
} from '@/routes';
import { requests as financeRequestsRoute } from '@/routes/finance';
import { index as requestDraftsRoute } from '@/routes/request-drafts';
import {
    dashboard as supplyDashboardRoute,
    requests as supplyRequestsRoute,
} from '@/routes/supply';
import type { BreadcrumbItem } from '@/types';

// Request lists are top-level sections: their breadcrumb starts at the list
// itself, not under «Обзор». A request card opened from a list continues that
// list's trail, and the sidebar highlights the section the trail leads to.
// The paths are the lists AdminController::requestDetail accepts as `back`.
function trails(): [string, BreadcrumbItem[]][] {
    const own = { title: 'Мои заявки', href: requestDraftsRoute().url };
    const supply = { title: 'Снабжение', href: supplyDashboardRoute().url };
    return [
        [
            requestsRoute().url,
            [{ title: 'Все заявки', href: requestsRoute().url }],
        ],
        [
            myApprovalsRoute().url,
            [{ title: 'На согласование', href: myApprovalsRoute().url }],
        ],
        [requestDraftsRoute().url, [own]],
        [
            myRequestsRoute().url,
            [own, { title: 'Отправленные мной', href: myRequestsRoute().url }],
        ],
        [supplyDashboardRoute().url, [supply]],
        [
            supplyRequestsRoute().url,
            [supply, { title: 'Заявки', href: supplyRequestsRoute().url }],
        ],
        [
            financeRequestsRoute().url,
            [{ title: 'Оплаты', href: financeRequestsRoute().url }],
        ],
    ];
}

/**
 * Breadcrumb trail of a request list. `listUrl` may carry the list's filters;
 * the last crumb keeps them so returning restores what the user was looking at.
 * An unknown list falls back to «Все заявки», as the server does.
 */
export function requestListBreadcrumbs(listUrl: string): BreadcrumbItem[] {
    const path = listUrl.split('?')[0];
    const all = trails();
    const trail = all.find(([listPath]) => listPath === path)?.[1] ?? all[0][1];
    return trail.map((crumb) =>
        crumb.href === path ? { ...crumb, href: listUrl } : crumb,
    );
}
