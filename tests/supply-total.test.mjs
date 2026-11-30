import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import ts from 'typescript';
import { loadMoneyHelpers } from './Support/load-money.mjs';

const { draft: helpers } = loadMoneyHelpers();

test('supply conversion sums rounded lines like the server', () => {
    const source = readFileSync('resources/js/components/requests/RequestSupplyPanel.vue', 'utf8');
    const total = source.slice(source.indexOf('const grandTotal ='), source.indexOf('function openConvertForm'));
    const code = ts.transpileModule(total + '\nexport { grandTotal };', {
        compilerOptions: { module: ts.ModuleKind.CommonJS },
    }).outputText;
    const exports = {};
    new Function('exports', 'computed', 'convertItems', 'lineTotalCents', code)(exports, (fn) => fn(), {
        value: [{ quantity: 1.5, price_per_unit: 0.01 }, { quantity: 1.5, price_per_unit: 0.01 }],
    }, helpers.lineTotalCents);
    assert.equal(exports.grandTotal, 0.04);
});

test('40000 decimal products round half cents up using an independent integer oracle', () => {
    for (let price = 1; price <= 200; price++) {
        for (let quantity = 1; quantity <= 200; quantity++) {
            assert.equal(
                helpers.lineTotalCents(quantity / 100, price / 100),
                Math.floor((price * quantity + 50) / 100),
                `price=${price / 100}, quantity=${quantity / 100}`,
            );
        }
    }
});

test('decimal totals handle thousandths, localized prices and invalid precision', () => {
    assert.equal(helpers.lineTotalCents('0.001', '5'), 1);
    assert.equal(helpers.lineTotalCents('0.001', '4.99'), 0);
    assert.equal(helpers.lineTotalCents('1.005', '1 000,00'), 100500);
    assert.equal(helpers.lineTotalCents('9999999.999', '1000000'), 999999999900000);
    for (const [quantity, price] of [['-1', '1'], ['1.0001', '1'], ['1', '0.001'], ['NaN', '1'], ['1', 'Infinity']]) {
        assert.ok(Number.isNaN(helpers.lineTotalCents(quantity, price)));
    }
});
