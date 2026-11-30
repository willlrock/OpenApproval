import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const fixture = (...args) => JSON.parse(execFileSync('php', ['tests/Browser/fixture.php', ...args], { encoding: 'utf8' }));

async function login(page, user) {
    await page.goto('/login');
    await page.locator('#phone').fill(user.phone);
    await page.locator('#password').fill('Browser-only-468!');
    await page.getByRole('button', { name: 'Войти в систему' }).click();
    await page.waitForURL(url => url.pathname !== '/login');
}

async function actor(browser, user, viewport) {
    const context = await browser.newContext({ viewport, baseURL: 'http://127.0.0.1:18191' });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await login(page, user);
    return { context, page, errors };
}

async function submitDraft(page) {
    await page.getByRole('button', { name: 'Проверить заявку', exact: true }).click();
    const submit = page.getByRole('button', { name: 'Отправить на согласование', exact: true });
    await expect(submit).toBeEnabled();
    let submissions = 0;
    const count = request => {
        if (request.method() === 'POST' && /\/request-drafts\/[^/]+\/submit$/.test(new URL(request.url()).pathname)) submissions++;
    };
    page.on('request', count);
    // Two immediate DOM clicks exercise the handler's synchronous re-entry guard.
    // The real request still crosses HTTP, CSRF/session middleware and the DB.
    await submit.evaluate(button => { button.click(); button.click(); });
    await page.waitForURL(/\/dashboard\/requests\/\d+/);
    page.off('request', count);
    expect(submissions).toBe(1);
    return Number(new URL(page.url()).pathname.split('/').at(-1));
}

async function createExpense(page, ids, name) {
    await page.goto('/request-drafts');
    await page.getByRole('button', { name: 'Создать', exact: true }).click();
    await page.getByRole('menuitem', { name: /Расходная заявка/ }).click();
    await page.waitForURL(/\/request-drafts\/[^/]+$/);
    await expect(page.locator('#draft-field-project_id')).toHaveValue(String(ids.project));
    await page.getByRole('combobox', { name: 'Поставщик', exact: true }).fill('Browser supplier');
    await page.getByRole('option', { name: /Browser supplier/ }).click();
    await page.locator('#draft-field-items-0-name').fill(name);
    await page.locator('#quantity-0').fill('1.5');
    await page.locator('#draft-field-items-0-price_per_unit').fill('10.01');
    await page.getByRole('combobox', { name: 'Добавить согласующего' }).selectOption(String(ids.users.approver.id));
    return submitDraft(page);
}

async function approve(page, id, comment) {
    await page.goto(`/dashboard/requests/${id}`);
    await page.getByRole('button', { name: 'Одобрить', exact: true }).click();
    await page.locator('#approve-comment').fill(comment);
    await page.getByRole('dialog').getByRole('button', { name: 'Одобрить', exact: true }).click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect.poll(() => fixture('snapshot', String(id)).status).toBe('approved');
}

async function noOverflow(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
}

for (const [scenario, viewport] of Object.entries({ desktop: { width: 1440, height: 1000 }, mobile: { width: 360, height: 900 } })) {
    test(`${scenario}: create, submit twice, approve and pay through separate browser sessions`, async ({ browser }) => {
        const ids = fixture('ids').journeys[scenario];
        const owner = await actor(browser, ids.users.requester, viewport);
        const reviewer = await actor(browser, ids.users.approver, viewport);
        const finance = await actor(browser, ids.users.accountant, viewport);
        try {
            const before = fixture('counts').requests;
            const id = await createExpense(owner.page, ids, `Browser lifecycle ${scenario}`);
            const submitted = fixture('snapshot', String(id));
            expect(fixture('counts').requests).toBe(before + 1);
            expect(submitted.status).toBe('pending_approval');
            expect(Number(submitted.total_price)).toBe(15.02);
            expect(submitted.approvals).toHaveLength(1);
            expect(submitted.approvals[0].approver_id).toBe(ids.users.approver.id);
            await noOverflow(owner.page);
            await approve(reviewer.page, id, 'Browser lifecycle approval');
            await finance.page.goto(`/dashboard/requests/${id}?section=payments`);
            await finance.page.getByRole('button', { name: 'Управлять оплатой' }).click();
            await finance.page.locator('input[name=payment-task][value=payment]').check();
            await finance.page.locator('#payment-proof').fill('Browser lifecycle payment');
            await finance.page.getByRole('dialog').getByRole('button', { name: 'Отметить оплату', exact: true }).click();
            await expect(finance.page.getByRole('dialog')).toBeHidden();
            const paid = fixture('snapshot', String(id));
            expect(paid.status).toBe('paid');
            expect(paid.tranches).toHaveLength(1);
            expect(paid.tranches[0].status).toBe('paid');
            expect(Number(paid.tranches[0].amount)).toBe(15.02);
            expect(paid.approvals[0].comment).toBe('Browser lifecycle approval');
            await noOverflow(finance.page);
            for (const session of [owner, reviewer, finance]) expect(session.errors).toEqual([]);
        } finally {
            for (const session of [owner, reviewer, finance]) await session.context.close();
        }
    });

    test(`${scenario}: return, revise and resubmit preserves the request and prior history`, async ({ browser }) => {
        const ids = fixture('ids').journeys[scenario];
        const owner = await actor(browser, ids.users.requester, viewport);
        const reviewer = await actor(browser, ids.users.approver, viewport);
        try {
            const id = await createExpense(owner.page, ids, `Browser revision ${scenario}`);
            const original = fixture('snapshot', String(id));
            await reviewer.page.goto(`/dashboard/requests/${id}`);
            await reviewer.page.getByRole('button', { name: 'На доработку', exact: true }).click();
            await reviewer.page.locator('#revision-reason').fill('Browser: уточните количество');
            await reviewer.page.getByRole('dialog').getByRole('button', { name: 'Вернуть автору', exact: true }).click();
            await expect(reviewer.page.getByRole('dialog')).toBeHidden();
            expect(fixture('snapshot', String(id)).status).toBe('revision_requested');
            await owner.page.reload();
            await owner.page.getByRole('button', { name: 'Исправить заявку', exact: true }).click();
            await owner.page.waitForURL(/\/request-drafts\/[^/]+$/);
            await expect(owner.page.locator('#draft-field-items-0-name')).toHaveValue(original.name);
            await owner.page.locator('#quantity-0').fill('2');
            await owner.page.getByRole('button', { name: 'Проверить заявку', exact: true }).click();
            await expect(owner.page.getByText('Сумма платежей должна точно совпадать с суммой позиций.').first()).toBeVisible();
            expect(fixture('snapshot', String(id)).status).toBe('revision_requested');
            // The previous schedule is retained intentionally; the author must
            // reconcile it with the changed item total before resubmission.
            await owner.page.locator('#draft-field-tranches-0-amount').fill('20.02');
            const count = fixture('counts').requests;
            expect(await submitDraft(owner.page)).toBe(id);
            expect(fixture('counts').requests).toBe(count);
            const revised = fixture('snapshot', String(id));
            expect(revised.revision).toBe(original.revision + 1);
            expect(revised.status).toBe('pending_approval');
            expect(Number(revised.total_price)).toBe(20.02);
            expect(revised.approvals[0].status).toBe('pending');
            const history = fixture('history', String(id));
            expect(history).toHaveLength(1);
            expect(JSON.parse(history[0].snapshot).status).toBe('revision_requested');
            expect(Number(JSON.parse(history[0].snapshot).total_price)).toBe(15.02);
            await approve(reviewer.page, id, 'Browser revised approval');
            await noOverflow(owner.page);
            expect(owner.errors).toEqual([]);
            expect(reviewer.errors).toEqual([]);
        } finally {
            await owner.context.close();
            await reviewer.context.close();
        }
    });

    test(`${scenario}: supplier import preview is read-only and double confirmation writes once`, async ({ browser }) => {
        const ids = fixture('ids').journeys[scenario];
        const admin = await actor(browser, ids.users.admin, viewport);
        try {
            await admin.page.goto('/dashboard/suppliers');
            const before = fixture('counts').suppliers;
            await admin.page.getByRole('button', { name: 'Импорт Excel' }).click();
            await admin.page.locator('#supplier-import-file').setInputFiles({ name: 'browser-suppliers.csv', mimeType: 'text/csv', buffer: Buffer.from(`name,inn\nBrowser imported ${scenario},${scenario === 'desktop' ? '00007001' : '00007002'}\n`) });
            await admin.page.getByRole('dialog').getByRole('button', { name: 'Проверить файл', exact: true }).click();
            await expect(admin.page.locator('#supplier-import-preview')).toContainText('Добавится: 1');
            expect(fixture('counts').suppliers).toBe(before);
            const confirm = admin.page.getByRole('dialog').getByRole('button', { name: 'Импортировать 1', exact: true });
            let confirmations = 0;
            admin.page.on('request', request => {
                if (request.method() === 'POST' && new URL(request.url()).pathname === '/dashboard/suppliers/import/confirm') confirmations++;
            });
            await confirm.evaluate(button => { button.click(); button.click(); });
            await expect(admin.page.locator('#supplier-import-result')).toContainText('Импортировано: 1');
            expect(confirmations).toBe(1);
            expect(fixture('counts').suppliers).toBe(before + 1);
            await admin.page.getByRole('dialog').getByRole('button', { name: 'Закрыть', exact: true }).filter({ hasText: 'Закрыть' }).click();
            await admin.page.reload();
            await expect(admin.page.getByText(`Browser imported ${scenario}`, { exact: true })).toBeVisible();
            await noOverflow(admin.page);
            expect(admin.errors).toEqual([]);
        } finally {
            await admin.context.close();
        }
    });
}
