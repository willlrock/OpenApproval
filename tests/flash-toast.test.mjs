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
    const script = compileScript(parse(source).descriptor, { id: 'flash-toast' }).content;
    const code = ts.transpileModule(script, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const module = { exports: {} };
    const appModules = createAppModuleLoader(globals);
    new Function('require', 'module', 'exports', ...Object.keys(globals), code)(
        (name) => name in dependencies ? dependencies[name] : name.startsWith('@/') ? (appModules(name) ?? {}) : require(name), module, module.exports, ...Object.values(globals),
    );
    return module.exports;
}

function harness(initialFlash) {
    const pending = new Map();
    let id = 0;
    const clock = {
        setTimeout: (callback) => { pending.set(++id, callback); return id; },
        clearTimeout: (key) => pending.delete(key),
    };
    const flush = () => { const callbacks = [...pending.values()]; pending.clear(); callbacks.forEach((callback) => callback()); };
    const page = { props: { flash: initialFlash } };
    const listeners = new Map();
    const router = { on: (name, callback) => { listeners.set(name, callback); return () => listeners.delete(name); } };
    let cleanup = [];
    const component = load('components/patterns/FlashToast.vue', {
        vue: { ...Vue, onBeforeUnmount: (callback) => cleanup.push(callback) },
        '@inertiajs/vue3': { router, usePage: () => page },
        'lucide-vue-next': {},
    }, clock);
    // The layout remounts the toast on every page; each mount is one setup().
    const mount = () => { cleanup = []; const state = component.default.setup({}, { expose() {} }); return { state, unmount: () => cleanup.forEach((callback) => callback()) }; };
    const visit = (flash) => listeners.get('success')?.({ detail: { page: { props: { flash } } } });
    return { page, listeners, pending, flush, mount, visit };
}

test('the first server page shows its confirmation and hides it after a while', () => {
    const { mount, flush } = harness({ success: 'Черновик удалён.' });
    const { state } = mount();
    assert.equal(state.message.value, 'Черновик удалён.');
    flush();
    assert.equal(state.message.value, '');
});

test('a page restored from history does not repeat the confirmation', () => {
    const { mount, page } = harness({ success: 'Черновик удалён.' });
    mount().unmount();
    // Back/Forward remounts the layout with the old props and no server visit.
    page.props.flash = { success: 'Черновик удалён.' };
    const { state } = mount();
    assert.equal(state.message.value, '');
});

test('every successful visit with a message shows it, others leave the toast alone', () => {
    const { mount, visit } = harness({ success: null });
    const { state } = mount();
    assert.equal(state.message.value, '');
    visit({ success: 'Заявка согласована. Уведомления поставлены в очередь.' });
    assert.equal(state.message.value, 'Заявка согласована. Уведомления поставлены в очередь.');
    visit({ success: null });
    visit(undefined);
    assert.equal(state.message.value, 'Заявка согласована. Уведомления поставлены в очередь.');
    visit({ success: '   ' });
    assert.equal(state.message.value, 'Заявка согласована. Уведомления поставлены в очередь.');
});

test('hover or focus keeps the message until the user leaves, and close removes it', () => {
    const { mount, visit, flush, pending } = harness(undefined);
    const { state } = mount();
    visit({ success: 'Проект обновлён' });
    state.pause();
    assert.equal(pending.size, 0);
    flush();
    assert.equal(state.message.value, 'Проект обновлён');
    state.resume();
    assert.equal(pending.size, 1);
    state.dismiss();
    assert.equal(state.message.value, '');
    assert.equal(pending.size, 0);
});

test('unmounting stops listening and cancels the timer', () => {
    const { mount, visit, listeners, pending } = harness(undefined);
    const { state, unmount } = mount();
    visit({ success: 'Поставщик добавлен' });
    assert.equal(pending.size, 1);
    unmount();
    assert.equal(listeners.has('success'), false);
    assert.equal(pending.size, 0);
    assert.equal(state.message.value, 'Поставщик добавлен');
});
