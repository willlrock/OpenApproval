import { defineConfig } from '@playwright/test';

if (!process.env.TEG_BROWSER_RUNTIME) {
    throw new Error('Run npm run test:e2e; the disposable browser environment is required.');
}

export default defineConfig({
    testDir: './tests/Browser',
    testMatch: '*.spec.mjs',
    workers: 1,
    fullyParallel: false,
    retries: 0,
    timeout: 60000,
    expect: { timeout: 10000 },
    outputDir: 'test-results/browser',
    reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
    use: {
        baseURL: 'http://127.0.0.1:18191',
        viewport: { width: 1440, height: 1000 },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        launchOptions: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH
            ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH }
            : {},
    },
    webServer: {
        command: 'php -d opcache.enable_cli=0 -d opcache.jit=0 -S 127.0.0.1:18191 -t public tests/Browser/server.php',
        url: 'http://127.0.0.1:18191/login',
        reuseExistingServer: false,
        timeout: 30000,
    },
});
