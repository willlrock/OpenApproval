import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import ts from 'typescript';
import * as Vue from 'vue';
import { createAppModuleLoader } from './Support/app-modules.mjs';

const require = createRequire(import.meta.url);
function load(file, dependencies = {}, globals = {}) {
    const source = readFileSync(new URL('../resources/js/' + file, import.meta.url), 'utf8');
    const script = file.endsWith('.vue') ? compileScript(parse(source).descriptor, { id: 'review-fixes' }).content : source;
    const code = ts.transpileModule(script, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const module = { exports: {} };
    const appModules = createAppModuleLoader(globals);
    new Function('require', 'module', 'exports', ...Object.keys(globals), code)(
        (name) => name in dependencies ? dependencies[name] : name.startsWith('@/') ? (appModules(name) ?? {}) : require(name), module, module.exports, ...Object.values(globals),
    );
    return module.exports;
}
const money = load('lib/requestMoney.ts');
test('line totals round each position and half cents without floating point loss', () => {
    assert.equal(money.itemsAmount([{ quantity: 1.5, price_per_unit: 0.01 }, { quantity: 1.5, price_per_unit: 0.01 }]), 0.04);
    assert.equal(money.lineAmountCents('3.5', '0.29'), 102);
    assert.equal(money.lineAmountCents('0.001', '15.00'), 2);
    assert.equal(money.lineAmountCents('1.5', '0.01'), 2);
    assert.equal(money.lineAmountCents('1', '999999999.99'), 99999999999);
    assert.ok(Number.isNaN(money.lineAmountCents('bad', '1')));
    assert.equal(money.paymentProgress(1, 100), 1);
    assert.equal(money.paymentProgress(0, 0), 0);
    assert.equal(money.paymentProgress(101, 100), 100);
});

function timers() {
    const pending = new Map();
    let id = 0;
    return {
        setTimeout: (callback) => { pending.set(++id, callback); return id; },
        clearTimeout: (key) => pending.delete(key),
        flush: () => { const callbacks = [...pending.values()]; pending.clear(); callbacks.forEach((callback) => callback()); },
        pending,
    };
}
test('explicit apply, retry, reset and unmount cancel pending filter searches', () => {
    const clock = timers(), cleanup = [], calls = [];
    const { useDebouncedAction } = load('composables/useDebouncedAction.ts', { vue: { onBeforeUnmount: (fn) => cleanup.push(fn) } }, clock);
    const pending = useDebouncedAction(() => calls.push('request'));
    pending.schedule(); pending.schedule(); pending.run(); clock.flush();
    assert.equal(calls.length, 1);
    pending.schedule(); pending.cancel(); clock.flush();
    assert.equal(calls.length, 1);
    pending.schedule(); cleanup.forEach((fn) => fn()); clock.flush();
    assert.equal(calls.length, 1);
});

test('the leave guard asks only while work is unsaved and stops asking after unmount', () => {
    const hooks = { mounted: [], unmount: [] }, listeners = new Map(), asked = [];
    let visitGuard, answer = false, question = null;
    const window = {
        addEventListener: (name, fn) => listeners.set(name, fn),
        removeEventListener: (name) => listeners.delete(name),
        confirm: (text) => { asked.push(text); return answer; },
    };
    const { useLeaveGuard } = load('composables/useLeaveGuard.ts', {
        vue: { onMounted: (fn) => hooks.mounted.push(fn), onBeforeUnmount: (fn) => hooks.unmount.push(fn) },
        '@inertiajs/vue3': { router: { on: (_, fn) => { visitGuard = fn; return () => { visitGuard = undefined; }; } } },
    }, { window });
    useLeaveGuard(() => question, { getOnly: true });
    hooks.mounted.forEach((fn) => fn());
    const visit = (method) => { let prevented = false; visitGuard({ detail: { visit: { method } }, preventDefault: () => { prevented = true; } }); return prevented; };
    const unload = () => { const event = { preventDefault() { this.prevented = true; } }; listeners.get('beforeunload')(event); return Boolean(event.prevented); };

    assert.equal(visit('get'), false);
    assert.equal(unload(), false);
    question = 'Уйти?';
    assert.equal(visit('post'), false);
    assert.equal(visit('get'), true);
    answer = true;
    assert.equal(visit('get'), false);
    assert.equal(unload(), true);
    assert.deepEqual(asked, ['Уйти?', 'Уйти?']);
    hooks.unmount.forEach((fn) => fn());
    assert.equal(visitGuard, undefined);
    assert.equal(listeners.size, 0);
});

test('My Requests reset sends one request when both select filters are active', async () => {
    const calls = [];
    const component = load('pages/Dashboard/MyRequests.vue', {
        '@inertiajs/vue3': { router: { get: (...args) => calls.push(args) }, usePage: () => ({ props: {} }) },
        '@/composables/useListFeedback': { useListFeedback: () => ({ loading: Vue.ref(false), error: Vue.ref('') }) },
        '@/lib/requestLabels': load('lib/requestLabels.ts'),
    });
    const state = component.default.setup({ requests: { data: [] }, filters: { search: 'Cable', status: 'approved', type: 'approval' } }, { expose() {} });
    state.resetFilters();
    await Vue.nextTick();
    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0][1], {});
});

test('navigation cancels a filter search before a slow destination can unmount the component', () => {
    const clock = timers(), cleanup = [], events = [];
    let before, removed = false;
    const vue = { ...Vue, useId: () => 'filter', onBeforeUnmount: (fn) => cleanup.push(fn) };
    const debounce = load('composables/useDebouncedAction.ts', { vue }, clock);
    const component = load('components/FilterBar.vue', {
        vue,
        '@/composables/useDebouncedAction': debounce,
        '@inertiajs/vue3': { router: { on: (name, fn) => { assert.equal(name, 'before'); before = fn; return () => { removed = true; }; } } },
    });
    const state = component.default.setup({ fields: [], values: {} }, { emit: (name) => events.push(name), expose() {} });
    state.update({ type: 'search', key: 'search' }, { target: { value: 'delayed' } });
    before();
    clock.flush();
    assert.deepEqual(events, ['update:values']);
    cleanup.forEach((fn) => fn());
    assert.equal(removed, true);
});

function remote() {
    const clock = timers(), cleanup = [], requests = [];
    const { useRemoteOptions } = load('composables/useRemoteOptions.ts', {
        vue: { ...Vue, onBeforeUnmount: (fn) => cleanup.push(fn) },
    }, { ...clock, fetch: (url, options) => new Promise((resolve, reject) => requests.push({ url, options, resolve, reject })) });
    return { lookup: useRemoteOptions(['saved choice'], (query) => '/options?q=' + query), clock, cleanup, requests };
}
test('remote options ignore old responses, preserve the choice on failure, and retry the latest query', async () => {
    const { lookup, requests } = remote();
    const old = lookup.load('old');
    const current = lookup.load('new');
    requests[1].resolve({ ok: true, json: async () => ({ options: ['new choice'] }) });
    await current;
    requests[0].resolve({ ok: true, json: async () => ({ options: ['old choice'] }) });
    await old;
    assert.deepEqual(lookup.options.value, ['new choice']);
    const failed = lookup.load('failed');
    requests[2].resolve({ ok: false });
    await failed;
    assert.ok(lookup.error.value);
    assert.deepEqual(lookup.options.value, ['new choice']);
    const retried = lookup.retry();
    assert.equal(requests[3].url, '/options?q=failed');
    requests[3].resolve({ ok: true, json: async () => ({ options: ['recovered'] }) });
    await retried;
    assert.equal(lookup.error.value, '');
    assert.deepEqual(lookup.options.value, ['recovered']);
});
test('unmount cancels a scheduled lookup and ignores an in-flight response', async () => {
    const first = remote();
    first.lookup.search('later');
    first.cleanup.forEach((fn) => fn()); first.clock.flush();
    assert.equal(first.requests.length, 0);
    const second = remote();
    const pending = second.lookup.load('now');
    second.cleanup.forEach((fn) => fn());
    assert.equal(second.requests[0].options.signal.aborted, true);
    second.requests[0].resolve({ ok: true, json: async () => ({ options: ['must be ignored'] }) });
    await pending;
    assert.deepEqual(second.lookup.options.value, ['saved choice']);
});

test('malformed lookup payloads become recoverable errors instead of replacing options', async () => {
    const { lookup, requests } = remote();
    const pending = lookup.load('malformed');
    requests[0].resolve({ ok: true, json: async () => ({ options: null }) });
    await pending;
    assert.ok(lookup.error.value);
    assert.deepEqual(lookup.options.value, ['saved choice']);
});
