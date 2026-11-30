import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createAppModuleLoader } from './Support/app-modules.mjs';

const { requestListBreadcrumbs } =
    createAppModuleLoader()('@/lib/requestLists');

test('request lists are top-level sections, not pages under «Обзор»', () => {
    assert.deepEqual(requestListBreadcrumbs('/dashboard/requests'), [
        { title: 'Все заявки', href: '/dashboard/requests' },
    ]);
    assert.deepEqual(requestListBreadcrumbs('/dashboard/my-approvals'), [
        { title: 'На согласование', href: '/dashboard/my-approvals' },
    ]);
    assert.deepEqual(requestListBreadcrumbs('/request-drafts'), [
        { title: 'Мои заявки', href: '/request-drafts' },
    ]);
    assert.deepEqual(requestListBreadcrumbs('/dashboard/my-requests'), [
        { title: 'Мои заявки', href: '/request-drafts' },
        { title: 'Отправленные мной', href: '/dashboard/my-requests' },
    ]);
    assert.deepEqual(requestListBreadcrumbs('/supply/requests'), [
        { title: 'Снабжение', href: '/supply' },
        { title: 'Заявки', href: '/supply/requests' },
    ]);
    assert.deepEqual(requestListBreadcrumbs('/finance/requests'), [
        { title: 'Оплаты', href: '/finance/requests' },
    ]);
});

test('the list crumb keeps its filters and an unknown list falls back to «Все заявки»', () => {
    assert.deepEqual(
        requestListBreadcrumbs('/supply/requests?status=pending_supply'),
        [
            { title: 'Снабжение', href: '/supply' },
            { title: 'Заявки', href: '/supply/requests?status=pending_supply' },
        ],
    );
    assert.deepEqual(requestListBreadcrumbs('/elsewhere'), [
        { title: 'Все заявки', href: '/dashboard/requests' },
    ]);
});
