import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { promisify } from 'node:util';

test('local setup creates private configuration and preserves existing keys and database', async () => {
    const root = mkdtempSync(join(tmpdir(), 'teg-setup-'));
    try {
        mkdirSync(join(root, 'scripts'));
        mkdirSync(join(root, 'database'));
        cpSync(new URL('../scripts/init-local-env.mjs', import.meta.url), join(root, 'scripts/init-local-env.mjs'));
        cpSync(new URL('../.env.example', import.meta.url), join(root, '.env.example'));
        const run = () => promisify(execFile)(process.execPath, [join(root, 'scripts/init-local-env.mjs')]);
        await run();
        assert.match(readFileSync(join(root, '.env'), 'utf8'), /^DB_CONNECTION=sqlite$/m);
        const existing = 'APP_ENV=local\nAPP_KEY=fixture-existing-key\nDB_CONNECTION=sqlite\n';
        writeFileSync(join(root, '.env'), existing);
        writeFileSync(join(root, 'database/database.sqlite'), 'fixture-existing-data');
        await run();
        assert.equal(readFileSync(join(root, '.env'), 'utf8'), existing);
        assert.equal(readFileSync(join(root, 'database/database.sqlite'), 'utf8'), 'fixture-existing-data');
        writeFileSync(join(root, '.env'), 'APP_ENV=production\nAPP_KEY=fixture-production-key\n');
        await assert.rejects(run());
        assert.equal(readFileSync(join(root, '.env'), 'utf8'), 'APP_ENV=production\nAPP_KEY=fixture-production-key\n');
    } finally {
        rmSync(root, { recursive: true });
    }
});
