import assert from 'node:assert/strict';
import { test } from 'node:test';
import { ESLint } from 'eslint';

const eslint = new ESLint();
const filePath = 'resources/js/import-rules-regression.ts';

test('import checks reject reversed groups and inline type specifiers', async () => {
    const [result] = await eslint.lintText(`
import { type Ref } from 'vue';
import { readFileSync } from 'node:fs';
export { readFileSync };
export type { Ref };
`, { filePath });

    const rules = result.messages.map(({ ruleId }) => ruleId);
    assert.ok(rules.includes('import-x/order'), JSON.stringify(result.messages));
    assert.ok(rules.includes('import-x/consistent-type-specifier-style'), JSON.stringify(result.messages));
});

test('import checks accept ordered imports with separate type declarations', async () => {
    const [result] = await eslint.lintText(`
import { readFileSync } from 'node:fs';
import type { Ref } from 'vue';
export { readFileSync };
export type { Ref };
`, { filePath });

    assert.deepEqual(result.messages, []);
});
