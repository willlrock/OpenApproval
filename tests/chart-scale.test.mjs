import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import ts from 'typescript';

const source = readFileSync(
    new URL('../resources/js/lib/chartScale.ts', import.meta.url),
    'utf8',
);
const module = { exports: {} };
new Function(
    'module',
    'exports',
    ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.CommonJS },
    }).outputText,
)(module, module.exports);
const { niceScale, compactNumber } = module.exports;

test('axis maximum rounds up to clean steps and ticks start at zero', () => {
    assert.deepEqual(niceScale(1_720_000_000), {
        max: 2_000_000_000,
        ticks: [0, 500_000_000, 1_000_000_000, 1_500_000_000, 2_000_000_000],
    });
    assert.deepEqual(niceScale(4.2), { max: 6, ticks: [0, 2, 4, 6] });
    assert.deepEqual(niceScale(7), { max: 8, ticks: [0, 2, 4, 6, 8] });
    assert.deepEqual(niceScale(0), { max: 1, ticks: [0, 1] });
});

test('ticks are written in full under ten thousand and compact above', () => {
    assert.equal(compactNumber(7500), (7500).toLocaleString('ru-RU'));
    assert.match(compactNumber(25_000), /^25\sтыс\.$/u);
    assert.match(compactNumber(1_500_000_000), /^1,5\sмлрд$/u);
});
