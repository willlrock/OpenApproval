import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import ts from 'typescript';

const code = ts.transpileModule(
    readFileSync(
        new URL('../resources/js/lib/monitoring.ts', import.meta.url),
        'utf8',
    ),
    {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    },
).outputText;
const module = { exports: {} };
const initializations = [];
new Function('require', 'module', 'exports', code)(
    () => ({ init: (options) => initializations.push(options) }),
    module,
    module.exports,
);
const { scrubBrowserEvent, initializeMonitoring } = module.exports;

test('browser reports omit form state urls breadcrumbs user details and stack variables', () => {
    const safe = scrubBrowserEvent(
        {
            event_id: 'event-1',
            release: 'release-1',
            request: {
                url: 'https://app/verify/private-hash',
                data: 'private-form',
            },
            user: { email: 'private@example.com' },
            extra: { props: 'private-document' },
            breadcrumbs: [{ message: 'private-navigation' }],
            exception: {
                values: [
                    {
                        type: 'TypeError',
                        value: 'token=private-token',
                        stacktrace: {
                            frames: [
                                {
                                    filename:
                                        'https://app/build/app.js?token=private-query',
                                    lineno: 4,
                                    colno: 2,
                                    vars: { password: 'private-var' },
                                },
                            ],
                        },
                    },
                ],
            },
        },
        '/dashboard',
    );
    const text = JSON.stringify(safe);
    assert.equal(safe.event_id, 'event-1');
    assert.equal(safe.exception.values[0].stacktrace.frames[0].lineno, 4);
    assert.ok(!text.includes('private-'));
    assert.ok(!text.includes('private@example.com'));
    for (const key of ['request', 'user', 'extra', 'breadcrumbs'])
        assert.ok(!(key in safe));
});

test('monitoring does not initialize or send without a dsn', () => {
    globalThis.document = { querySelector: () => null };
    globalThis.window = { location: { pathname: '/dashboard' } };
    initializeMonitoring({});
    assert.equal(initializations.length, 0);
    globalThis.document = {
        querySelector: () => ({ content: 'https://public@example.com/1' }),
    };
    initializeMonitoring({});
    assert.equal(initializations.length, 1);
    assert.equal(initializations[0].tracesSampleRate, 0);
    assert.equal(initializations[0].dataCollection.userInfo, false);
    assert.equal(initializations[0].attachProps, false);
    assert.equal(initializations[0].replaysSessionSampleRate, 0);
    assert.deepEqual(
        initializations[0].integrations([
            { name: 'Breadcrumbs' },
            { name: 'BrowserSession' },
            { name: 'GlobalHandlers' },
        ]),
        [{ name: 'GlobalHandlers' }],
    );
});

test('network failures include only endpoint category method and connection state', () => {
    globalThis.window = { location: { origin: 'https://app.example', pathname: '/dashboard' } };
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { onLine: false } });
    const safe = scrubBrowserEvent(
        { event_id: 'network-1', contexts: { network: { secret: 'private-context' } } },
        '/dashboard',
        {
            isAxiosError: true,
            code: 'ERR_NETWORK',
            config: {
                url: '/request-drafts/private-draft-id/submit?token=private-token',
                method: 'post',
                data: { supplier: 'private-supplier' },
                headers: { Authorization: 'Bearer private-credential' },
            },
            request: { responseURL: 'private-url' },
        },
    );
    assert.deepEqual(safe.contexts.network, {
        route: 'draft-submit', method: 'POST', target: 'same-origin', online: false, http_status: null,
    });
    assert.ok(!JSON.stringify(safe).includes('private-'));
});

test('unknown external and malformed network metadata never leak URL contents or discard the original error', () => {
    globalThis.window = { location: { origin: 'https://app.example' } };
    for (const [url, route, target] of [
        ['/dashboard/requests/2686/approve?comment=private-comment', 'request-decision', 'same-origin'],
        ['/verify/2686/private-hash', 'other', 'same-origin'],
        ['https://private-host.example/request-drafts/private-id/submit', 'other', 'external'],
    ]) {
        const safe = scrubBrowserEvent({ event_id: 'network-2' }, '/dashboard', {
            isAxiosError: true, code: 'ERR_NETWORK', config: { url, method: 'private-method' },
        });
        assert.equal(safe.contexts.network.route, route);
        assert.equal(safe.contexts.network.target, target);
        assert.equal(safe.contexts.network.method, 'unknown');
        assert.ok(!JSON.stringify(safe).includes('private-'));
        assert.ok(!JSON.stringify(safe).includes('2686'));
    }
    const malformed = scrubBrowserEvent({ event_id: 'network-3' }, '/dashboard', {
        isAxiosError: true, code: 'ERR_NETWORK', config: { url: 'https://[' },
    });
    assert.equal(malformed.event_id, 'network-3');
    assert.ok(!('contexts' in malformed));
    const unrelated = scrubBrowserEvent({ event_id: 'other' }, '/dashboard', new Error('ordinary failure'));
    assert.ok(!('contexts' in unrelated));
});

test('the SDK hook reads the original Axios error without accepting arbitrary event contexts', () => {
    globalThis.document = { querySelector: () => ({ content: 'https://public@example.com/1' }) };
    globalThis.window = { location: { origin: 'https://app.example', pathname: '/dashboard' } };
    initializeMonitoring({});
    const safe = initializations.at(-1).beforeSend({ event_id: 'hook' }, {
        originalException: { isAxiosError: true, code: 'ERR_NETWORK', config: { method: 'get', url: '/dashboard/requests' } },
    });
    assert.equal(safe.contexts.network.route, 'request-list');
    assert.equal(safe.contexts.network.method, 'GET');
});
