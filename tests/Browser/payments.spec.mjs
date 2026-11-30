import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const fixture = (...args) => JSON.parse(execFileSync('php', ['tests/Browser/fixture.php', ...args], { encoding: 'utf8' }));
async function login(page, role) {
    const index = { requester: 1, approver: 2, accountant: 3, admin: 4 }[role];
    await page.goto('/login');
    await page.locator('#phone').fill(`99890000000${index}`);
    await page.locator('#password').fill('Browser-only-468!');
    await page.getByRole('button', { name: 'Войти в систему' }).click();
    await page.waitForURL(url => url.pathname !== '/login');
}

test('ordinary login and logout revoke the browser session', async ({ page }) => {
    await login(page, 'requester');
    await page.getByRole('button', { name: 'Меню профиля' }).click();
    await page.locator('[data-test=logout-button]').click();
    await page.waitForURL(url => url.pathname === '/login' || url.pathname === '/');
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/login/);
});

test('finance cards open with the keyboard and support a new tab', async ({ page, context }) => {
    await login(page, 'accountant');
    const { stale } = fixture('ids');
    const destination = (url) =>
        url.pathname === `/dashboard/requests/${stale}` &&
        url.searchParams.get('section') === 'payments' &&
        url.searchParams.get('back') === '/finance/requests';
    await page.goto('/finance/requests');
    const card = page.getByRole('link', { name: 'Открыть оплату: Browser stale payment' });
    const href = await card.getAttribute('href');
    expect(destination(new URL(href, page.url()))).toBe(true);
    const [newTab] = await Promise.all([
        context.waitForEvent('page'),
        card.click({ modifiers: ['ControlOrMeta'] }),
    ]);
    await expect(newTab).toHaveURL(destination);
    await newTab.close();
    await page.setViewportSize({ width: 360, height: 900 });
    await card.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(destination);
});

test('payment persists once and a stale second tab cannot repeat it', async ({ page, context }) => {
    const { stale } = fixture('ids');
    await login(page, 'accountant');
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const path = `/dashboard/requests/${stale}?section=payments`;
    await page.goto(path);
    const other = await context.newPage();
    await other.goto(path);
    for (const tab of [page, other]) {
        await tab.getByRole('button', { name: 'Управлять оплатой' }).click();
        await tab.locator('input[name=payment-task][value=payment]').check();
        await tab.locator('#payment-proof').fill('Synthetic browser payment');
    }
    const submit = page.getByRole('dialog').getByRole('button', { name: 'Отметить оплату', exact: true });
    await submit.click();
    await expect(page.getByRole('dialog')).toBeHidden();
    const before = fixture('snapshot', String(stale));
    expect(before.status).toBe('paid');
    expect(before.tranches[0].status).toBe('paid');
    await other.getByRole('dialog').getByRole('button', { name: 'Отметить оплату', exact: true }).click();
    await expect(other.getByRole('dialog')).toBeVisible();
    await expect(other.getByRole('dialog')).toContainText(/измен|обнов|оплачен/i);
    expect(fixture('snapshot', String(stale))).toEqual(before);
    await page.setViewportSize({ width: 360, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    expect(errors).toEqual([]);
});

test('cash pickup, manual settlement and dispute work on desktop and mobile', async ({ page, browser }) => {
    const { cash } = fixture('ids');
    const path = `/dashboard/requests/${cash}?section=payments`;
    await login(page, 'admin');
    await page.goto(path);
    await page.getByRole('button', { name: 'Управлять оплатой' }).first().click();
    const manage = page.getByRole('dialog');
    await expect(manage.getByRole('radio', { name: 'Наличные готовы к выдаче' })).toBeChecked();
    await manage.locator('#payment-pickup-note').fill('Касса на первом этаже, рядом с приёмной');
    await page.setViewportSize({ width: 320, height: 700 });
    await manage.getByRole('button', { name: 'Наличные готовы к выдаче' }).click();
    await expect(manage).toBeHidden();
    await expect(page.getByText('Готово к выдаче', { exact: true })).toBeVisible();
    expect(fixture('snapshot', String(cash)).tranches[0].status).toBe('pending');

    await page.goto('/finance/requests?tranche_status=cash_ready');
    await expect(page.getByText('Готово к выдаче: 1')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

    const recipientContext = await browser.newContext({ viewport: { width: 360, height: 900 }, colorScheme: 'dark' });
    const recipient = await recipientContext.newPage();
    await login(recipient, 'requester');
    await recipient.goto(path);
    await expect(recipient.getByText(/Касса на первом этаже/)).toBeVisible();
    await recipient.getByRole('button', { name: 'Подтвердить получение' }).click();
    await recipient.getByRole('dialog').getByRole('button', { name: 'Подтвердить получение' }).click();
    await expect(recipient.getByRole('dialog')).toBeHidden();
    await expect(recipient.getByText('Наличные выданы', { exact: true })).toBeVisible();

    await page.goto(path);
    await page.getByRole('button', { name: 'Управлять оплатой' }).click();
    await manage.getByRole('radio', { name: 'Зафиксировать выдачу вручную' }).check();
    const manualSubmit = manage.getByRole('button', { name: 'Зафиксировать выдачу вручную' });
    await expect(manage.getByLabel('Причина ручной отметки (необязательно)')).toBeEmpty();
    await expect(manualSubmit).toBeEnabled();
    await manualSubmit.click();
    await expect(manage).toBeHidden();
    await recipient.reload();
    await expect(recipient.getByText('Выдача отмечена вручную', { exact: true })).toBeVisible();
    await recipient.getByRole('button', { name: 'Я не получал наличные' }).click();
    await recipient.getByRole('dialog').getByRole('button', { name: 'Сообщить в финансовый отдел' }).click();
    await expect(recipient.getByText('Выдача оспорена', { exact: true })).toBeVisible();
    expect(fixture('snapshot', String(cash)).status).toBe('paid');
    expect(await recipient.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await recipientContext.close();
});


test('revoked approver loses detail access in an already open browser', async ({ page }) => {
    const { pending } = fixture('ids');
    await login(page, 'approver');
    await page.goto(`/dashboard/requests/${pending}`);
    await expect(page.getByText('Browser revoked request').first()).toBeVisible();
    execFileSync('php', ['tests/Browser/fixture.php', 'revoke']);
    const response = await page.reload();
    expect([403, 404]).toContain(response.status());
    expect(fixture('snapshot', String(pending)).approvals[0].status).toBe('pending');
});
