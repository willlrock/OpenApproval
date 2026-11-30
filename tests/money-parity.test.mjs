import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { test } from 'node:test';
import { loadMoneyHelpers } from './Support/load-money.mjs';

const { draft, money } = loadMoneyHelpers();
const maxCents = 999999999999999n;
const overLimit = Number(maxCents + 1n);
function phpTotals(cases) {
    // This value object has no framework dependencies. Load the checkout's
    // exact source rather than a potentially stale optimized Composer classmap.
    const result = spawnSync('php', ['-r', `
        require 'app/Support/RequestAmount.php';
        $cases = json_decode(stream_get_contents(STDIN), true);
        echo json_encode(array_map(fn ($c) => App\\Support\\RequestAmount::lineTotalCents($c[0], $c[1]), $cases));
    `], { input: JSON.stringify(cases), encoding: 'utf8', maxBuffer: 8 * 1024 * 1024, timeout: 15000 });
    assert.equal(result.status, 0, result.error?.message || result.stderr);
    const totals = JSON.parse(result.stdout);
    assert.equal(totals.length, cases.length);
    return totals;
}

function assertBoth(quantity, price, expected, label) {
    assert.equal(draft.lineTotalCents(quantity, price), expected, `draft preview ${label}`);
    assert.equal(money.lineAmountCents(quantity, price), expected, `editor/validation ${label}`);
}

test('PHP and both browser money entrypoints match 60000 exact decimal products', () => {
    const cases = [];
    for (let price = 1; price <= 200; price++) {
        for (let quantity = 1; quantity <= 200; quantity++) cases.push([price, quantity * 10]);
    }
    let seed = 123456789;
    const random = () => {
        seed = (1664525 * seed + 1013904223) >>> 0;
        return seed / 2 ** 32;
    };
    for (let i = 0; i < 20000; i++) {
        cases.push([Math.floor(random() * 100000000000) + 1, Math.floor(random() * 10000000) + 1]);
    }
    const backend = phpTotals(cases.map(([price, quantity]) => [quantity / 1000, price / 100]));
    for (const [index, [price, quantity]] of cases.entries()) {
        const rounded = (BigInt(price) * BigInt(quantity) + 500n) / 1000n;
        const expected = Number(rounded > maxCents ? maxCents + 1n : rounded);
        const label = `price=${price}/100, quantity=${quantity}/1000`;
        assert.equal(backend[index], expected, `PHP ${label}`);
        assertBoth(quantity / 1000, price / 100, expected, label);
    }
});

function decimal(value, places) {
    const text = String(value).padStart(places + 1, '0');
    return text.slice(0, -places) + '.' + text.slice(-places);
}
test('both money entrypoints and PHP agree at rounding, field limits and total-cap boundaries', () => {
    const cases = [
        ['0', '1000000000', 0],
        ['100000000', '0', 0],
        ['0.001', '4.99', 0],
        ['0.001', '5.00', 1],
        ['1.500', '0.01', 2],
        ['+1.500', '+.01', 2],
        ['.001', '5', 1],
        ['0001.500', '000.01', 2],
        ['9999999.999', '1000000', 999999999900000],
        ['10000000', '1000000', overLimit],
        ['100000000', '1000000000', overLimit],
        ['100000000.001', '0', overLimit],
        ['0', '1000000000.01', overLimit],
    ];
    // Adjacent quantity thousandths on opposite sides of the total cap.
    for (let i = 0n; i < 100n; i++) {
        const price = 100000003n + i * 99991n;
        const below = maxCents * 1000n / price;
        for (const units of [below, below + 1n]) {
            const total = (units * price + 500n) / 1000n;
            cases.push([decimal(units, 3), decimal(price, 2), Number(total > maxCents ? maxCents + 1n : total)]);
        }
    }
    const backend = phpTotals(cases.map(([quantity, price]) => [quantity, price]));
    for (const [i, [quantity, price, expected]] of cases.entries()) {
        assert.equal(backend[i], expected, `PHP boundary ${quantity} × ${price}`);
        assertBoth(quantity, price, expected, `boundary ${quantity} × ${price}`);
        assert.ok(Number.isSafeInteger(expected));
    }
});

test('localized draft normalization delegates to the strict calculator without relaxing persisted-input grammar', () => {
    for (const [quantity, price] of [
        ['1.005', '1 000,00'], ['1.005', '1\u00a0000,00'], ['1.005', '1\u202f000,00'],
    ]) {
        assert.equal(draft.lineTotalCents(quantity, price), 100500);
        assert.equal(money.lineAmountCents(quantity, draft.normalizeMoneyInput(price)), 100500);
        assert.ok(Number.isNaN(money.lineAmountCents(quantity, price)));
    }
    assertBoth('', '', 0, 'incomplete blank preview');
    for (const [quantity, price] of [
        ['-1', '1'], ['1', '-1'], ['-1', '-1'], ['1.0001', '1'], ['1', '0.001'],
        ['NaN', '1'], [NaN, '1'], ['1', Infinity], ['1e3', '1'], ['1', '1e2'],
        ['1e300', '1'], ['bad', '1'],
    ]) {
        assert.ok(Number.isNaN(draft.lineTotalCents(quantity, price)), `draft rejects ${quantity} × ${price}`);
        assert.ok(Number.isNaN(money.lineAmountCents(quantity, price)), `strict rejects ${quantity} × ${price}`);
    }
    assert.equal(money.itemsAmount([{ quantity: '1.500', price_per_unit: '0.01' }, { quantity: '1.500', price_per_unit: '0.01' }]), 0.04);
});
