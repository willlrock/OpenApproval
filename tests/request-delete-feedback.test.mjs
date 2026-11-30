import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import ts from 'typescript';
import { reactive } from 'vue';
import { createAppModuleLoader } from './Support/app-modules.mjs';

const require = createRequire(import.meta.url);

function requestDetail() {
    const requests = [];
    const source = readFileSync(new URL('../resources/js/pages/Dashboard/RequestDetail.vue', import.meta.url), 'utf8');
    const script = compileScript(parse(source).descriptor, { id: 'delete-feedback' }).content;
    const code = ts.transpileModule(script, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText;
    const dependencies = {
        '@inertiajs/vue3': {
            router: {},
            useForm: (fields) => {
                const form = reactive({
                    ...fields, errors: {}, processing: false,
                    clearErrors() { form.errors = {}; },
                    reset() {}, post() {},
                    delete(path, callbacks) {
                        form.processing = true;
                        form.errors = {};
                        requests.push([path, callbacks]);
                    },
                });
                return form;
            },
            usePage: () => ({ url: '/dashboard/requests/42' }),
        },
        '@vueuse/core': { useResizeObserver() {} },
    };
    const module = { exports: {} };
    const appModules = createAppModuleLoader();
    new Function('require', 'module', 'exports', code)(
        (name) => name in dependencies ? dependencies[name] : name.startsWith('@/') ? (appModules(name) ?? {}) : require(name),
        module, module.exports,
    );
    const state = module.exports.default.setup({
        request: { id: 42, revision: 1, type: 'approval', approvals: [], tranches: [], attachments: [], items: [] },
        section: 'overview', back_url: '/dashboard/requests',
    }, { expose() {} });

    return { requests, state };
}

test('a refused delete keeps the confirmation and focuses the refusal, while successful retry closes it', async () => {
    const { requests, state } = requestDetail();
    state.openDelete();
    state.submitDelete();
    state.submitDelete();
    assert.equal(requests.length, 1, 'pending deletion is not submitted twice');
    assert.equal(state.deleting.value, true);
    const [path, callbacks] = requests[0];
    assert.equal(path, '/dashboard/requests/42');

    // Inertia's form owns errors/processing; the actual component owns the dialog outcome.
    state.deleteForm.errors = { error: 'Утверждённую заявку удалить нельзя' };
    state.deleteForm.processing = false;
    const previousDocument = globalThis.document;
    const focused = [];
    globalThis.document = { getElementById: (id) => ({ focus: () => focused.push(id) }) };
    try {
        await callbacks.onError(state.deleteForm.errors);
    } finally {
        if (previousDocument === undefined) delete globalThis.document;
        else globalThis.document = previousDocument;
    }
    assert.equal(state.deleteDialog.value, true);
    assert.equal(state.deleting.value, false);
    assert.deepEqual(state.deleteForm.errors, { error: 'Утверждённую заявку удалить нельзя' });
    assert.deepEqual(focused, ['request-delete-errors']);

    state.submitDelete();
    assert.equal(requests.length, 2);
    assert.deepEqual(state.deleteForm.errors, {});
    requests[1][1].onSuccess();
    state.deleteForm.processing = false;
    assert.equal(state.deleteDialog.value, false);
    assert.equal(state.deleting.value, false);

    state.deleteForm.errors = { error: 'Previous refusal' };
    state.openDelete();
    assert.deepEqual(state.deleteForm.errors, {});
});
