import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';

const runtime = mkdtempSync(join(tmpdir(), 'teg-browser-'));
for (const directory of ['framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'app/private', 'bootstrap']) {
    mkdirSync(join(runtime, directory), { recursive: true });
}
writeFileSync(join(runtime, '.browser-fixture'), 'synthetic browser test environment\n');
writeFileSync(join(runtime, 'database.sqlite'), '');
const env = { ...process.env, TEG_BROWSER_RUNTIME: runtime };
try {
    const seed = spawnSync('php', ['tests/Browser/fixture.php', 'seed'], { env, stdio: 'inherit' });
    if (seed.status !== 0) throw new Error('Browser fixture preparation failed.');
    const test = spawnSync(process.execPath, ['node_modules/@playwright/test/cli.js', 'test', ...process.argv.slice(2)], { env, stdio: 'inherit' });
    process.exitCode = test.status ?? 1;
} finally {
    rmSync(runtime, { recursive: true, force: true });
}
