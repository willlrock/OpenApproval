import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import ts from 'typescript';
import * as Vue from 'vue';
import { createAppModuleLoader } from './Support/app-modules.mjs';

const require = createRequire(import.meta.url);
function lib(file) {
    const source = readFileSync(new URL('../resources/js/lib/' + file, import.meta.url), 'utf8');
    const code = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const module = { exports: {} };
    new Function('require', 'module', 'exports', code)(require, module, module.exports);
    return module.exports;
}
const requestLabels = lib('requestLabels.ts');
function component(file, props, respond = async () => ({ ok: true, json: async () => ({}) }), storage = new Map(), actorRole = '') {
    const scope = Vue.effectScope(), calls = [], focused = [], timers = new Map(), mounted = [];
    let timer = 0;
    const router = {
        on: () => () => {},
        reload: (options) => { calls.push({ method: 'reload', options }); options.onStart?.(); },
        put: (url, body) => { calls.push({ method: 'put', url, body }); },
        visit() {},
    };
    function useForm(initial) {
        let transform = (value) => value;
        const form = Vue.reactive({ ...initial, processing: false, errors: {},
            clearErrors(...keys) { if (!keys.length) form.errors = {}; else keys.forEach((key) => delete form.errors[key]); },
            setError(key, value) { form.errors[key] = value; },
            reset() { Object.assign(form, initial); },
            transform(fn) { transform = fn; return form; },
            post(url, options) { send('post', url, options); },
            put(url, options) { send('put', url, options); },
            delete(url, options) { send('delete', url, options); },
        });
        function send(method, url, options) {
            form.processing = true;
            const body = transform(Object.fromEntries(Object.keys(initial).map((key) => [key, form[key]])));
            calls.push({ method, url, body, options: { ...options,
                onError(errors) { form.errors = errors; return options.onError?.(errors); },
                onFinish() { form.processing = false; return options.onFinish?.(); },
            } });
        }
        return form;
    }
    const source = readFileSync(new URL('../resources/js/' + file, import.meta.url), 'utf8');
    const script = compileScript(parse(source).descriptor, { id: 'web-forms' });
    const code = ts.transpileModule(script.content, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const module = { exports: {} };
    const pageDocument = { cookie: '', getElementById: (id) => ({ focus: () => focused.push(id) }) };
    const pageFetch = async (url, options) => { calls.push({ method: options?.method ?? 'GET', url, body: typeof options?.body === 'string' ? JSON.parse(options.body) : options?.body }); return respond(url, options); };
    const pageSetTimeout = (fn) => { timers.set(++timer, fn); return timer; };
    const pageClearTimeout = (id) => timers.delete(id);
    const appModules = createAppModuleLoader({ document: pageDocument, fetch: pageFetch, setTimeout: pageSetTimeout, clearTimeout: pageClearTimeout });
    new Function('require', 'module', 'exports', 'document', 'window', 'fetch', 'setTimeout', 'clearTimeout', 'sessionStorage', code)(
        (name) => {
            if (name === 'vue') return { ...Vue, onMounted: (callback) => mounted.push(callback), onBeforeUnmount() {} };
            if (name === '@inertiajs/vue3') return { router, useForm, usePage: () => ({ url: '/dashboard/requests/1', props: { auth: { user: { id: 1, role: actorRole } } } }) };
            if (name === '@vueuse/core') return { useResizeObserver() {} };
            if (name === '@/composables/useListFeedback') return { useListFeedback: () => ({}) };
            if (name === '@/lib/requestLabels') return requestLabels;
            if (name.startsWith('@/')) return appModules(name) ?? {};
            return require(name);
        }, module, module.exports,
        pageDocument,
        { addEventListener() {}, removeEventListener() {}, confirm: () => false },
        pageFetch,
        pageSetTimeout, pageClearTimeout,
        { getItem: (key) => storage.get(key), setItem: (key, value) => storage.set(key, value), removeItem: (key) => storage.delete(key) },
    );
    const state = scope.run(() => module.exports.default.setup(Vue.reactive(props), { expose() {} }));
    mounted.forEach((callback) => callback());
    return { state, calls, focused, dispose: () => scope.stop() };
}
const tranche = (id) => ({ id, can_manage: true, status: 'pending', state_token: String(id).repeat(64), amount: 100 });
const request = () => ({ id: 1, revision: 1, tranches: [], approvals: [], attachments: [], items: [], route_unavailable: [] });

test('ordinary administrators see assignable roles and preserve a peer’s unchanged access', (t) => {
    const roles = ['requester', 'approver', 'admin', 'superadmin'].map((name, id) => ({ name, id }));
    const { state, calls, dispose } = component('pages/Dashboard/Users.vue', {
        users: { data: [], links: [] }, roles, projects: [], departments: [], filters: {},
    }, undefined, new Map(), 'admin');
    t.after(dispose);
    state.openEdit({ id: 2, role: 'requester' });
    assert.deepEqual(state.availableRolesForEdit.value.map(({ name }) => name), ['requester', 'approver']);
    assert.equal(state.canChangeEditedRole.value, true);
    state.openEdit({ id: 3, role: 'admin', project_ids: [1], department_ids: [2] });
    assert.equal(state.canChangeEditedRole.value, false);
    state.editForm.title = 'Corrected title';
    state.saveUser();
    assert.deepEqual(calls[0].body, { title: 'Corrected title' });
});

test('financial cards with only paid and failed tranches show the rejection', (t) => {
    const { state, dispose } = component('pages/Finance/Requests.vue', {
        requests: { data: [], links: [] }, projects: [], filters: {}, role: 'treasurer',
    });
    t.after(dispose);
    const row = { status: 'approved', tranches_total: 2, tranches_paid: 1, tranches_failed: 1, tranches_pending: 0 };
    assert.equal(state.statusLabel(row).variant, 'destructive');
    assert.equal(state.statusLabel({ ...row, tranches_pending: 1 }).label, 'Частично');
    assert.equal(state.statusLabel({ ...row, status: 'paid' }).label, 'Оплачено');
});

test('the payments panel only displays a rejection reason for the current failed status', (t) => {
    const { state, dispose } = component('components/requests/RequestPaymentsPanel.vue', { request: request() });
    t.after(dispose);
    const snapshot = { ...tranche(1), failure_reason: 'Previous decision' };
    assert.equal(state.activeFailureReason({ ...snapshot, status: 'failed' }), 'Previous decision');
    assert.equal(state.activeFailureReason({ ...snapshot, status: 'paid' }), null);
    assert.equal(snapshot.failure_reason, 'Previous decision');
});

test('backup history renders relative age and retains an explicit missing state', (t) => {
    const { state, dispose } = component('pages/Dashboard/Backups.vue', {
        settings: {}, timezone: 'Asia/Tashkent', driver: 'docker', scheduler: null,
    });
    t.after(dispose);
    const yesterday = new Date(Date.now() - 25 * 60 * 60 * 1000).toISOString();
    assert.match(state.backupAge(yesterday), /вчера/);
    assert.match(state.backupAge(null), /данных об успешной копии пока нет/);
});

test('switching payment actions clears the selected proof and cannot submit an invisible old file', async (t) => {
    const { state, calls, dispose } = component('components/requests/RequestPaymentsPanel.vue', { request: request() });
    t.after(dispose);
    state.openEditTranche(tranche(1));
    const input = { value: 'old.pdf', files: [{ name: 'old.pdf' }] };
    state.proofInput.value = input;
    state.onPaymentProofFileChange({ target: input });
    state.paymentTask.value = 'promise';
    await Vue.nextTick();
    assert.equal(state.trancheForm.payment_proof_file, null);
    assert.equal(input.value, '');
    state.paymentTask.value = 'payment';
    await Vue.nextTick();
    state.saveTranche();
    assert.equal(calls[0].body.payment_proof_file, null);
});

test('clearing a file selection and reopening another tranche removes both file representations', (t) => {
    const { state, dispose } = component('components/requests/RequestPaymentsPanel.vue', { request: request() });
    t.after(dispose);
    state.openEditTranche(tranche(1));
    const input = { value: 'old.pdf', files: [{ name: 'old.pdf' }] };
    state.proofInput.value = input;
    state.onPaymentProofFileChange({ target: input });
    state.onPaymentProofFileChange({ target: { files: [] } });
    assert.equal(state.trancheForm.payment_proof_file, null);
    state.onPaymentProofFileChange({ target: input });
    state.setEditDialog(false);
    state.openEditTranche(tranche(2));
    assert.equal(state.trancheForm.payment_proof_file, null);
    assert.equal(input.value, '');
});

test('an in-flight payment locks the dialog and blocks another tranche and duplicate submission', (t) => {
    const { state, calls, dispose } = component('components/requests/RequestPaymentsPanel.vue', { request: request() });
    t.after(dispose);
    state.openEditTranche(tranche(1));
    state.saveTranche();
    state.setEditDialog(false);
    state.openEditTranche(tranche(2));
    state.saveTranche();
    assert.equal(state.editDialog.value, true);
    assert.equal(state.editingTranche.value.id, 1);
    assert.equal(calls.length, 1);
    calls[0].options.onSuccess();
    calls[0].options.onFinish();
    state.openEditTranche(tranche(2));
    calls[0].options.onSuccess();
    assert.equal(state.editDialog.value, true, 'a late completion for A cannot close B');
    assert.equal(state.editingTranche.value.id, 2);
});

test('a tranche refresh also locks closing and switching until it finishes', (t) => {
    const { state, calls, dispose } = component('components/requests/RequestPaymentsPanel.vue', { request: request() });
    t.after(dispose);
    state.openEditTranche(tranche(1));
    state.refreshTranche();
    state.setEditDialog(false);
    state.openEditTranche(tranche(2));
    state.saveTranche();
    assert.equal(state.editDialog.value, true);
    assert.equal(state.editingTranche.value.id, 1);
    assert.equal(calls.length, 1);
    calls[0].options.onFinish();
    state.setEditDialog(false);
    assert.equal(state.editDialog.value, false);
});

test('server refusal to delete keeps the dialog and reason, then a successful retry closes it', async (t) => {
    const { state, calls, focused, dispose } = component('pages/Dashboard/RequestDetail.vue', { request: request(), section: 'overview', back_url: '/dashboard/requests' });
    t.after(dispose);
    state.openDelete();
    state.submitDelete();
    state.submitDelete();
    assert.equal(calls.length, 1);
    await calls[0].options.onError({ error: 'Заявка уже утверждена. Удаление запрещено.' });
    calls[0].options.onFinish();
    assert.equal(state.deleteDialog.value, true);
    assert.match(state.deleteForm.errors.error, /Удаление запрещено/);
    assert.ok(focused.includes('request-delete-errors'));
    state.submitDelete();
    calls[1].options.onSuccess();
    calls[1].options.onFinish();
    assert.equal(state.deleteDialog.value, false);
});

function documentProps() {
    return { draft: { id: 'doc', version: 1, preview_version: 1, payload: { type: 'management_document', source_file_id: 10, title: 'Приказ', approvers: [] } },
        files: [{ id: 10, name: 'old.docx', file_type: 'docx' }, { id: 11, name: 'spare.docx', file_type: 'docx' }], projects: [], signers: {} };
}

test('management field edits survive reopening after a failed save and require an explicit restore', async (t) => {
    const storage = new Map();
    const file = 'pages/RequestDrafts/Management.vue';
    const first = component(file, documentProps(), async () => { throw new Error('offline'); }, storage);
    first.state.payload.value.title = 'Unsaved offline title';
    await Vue.nextTick();
    await assert.rejects(first.state.save(), /offline/);
    first.dispose();

    const reopened = component(file, documentProps(), async () => ({ ok: true, json: async () => ({ version: 2 }) }), storage);
    t.after(reopened.dispose);
    assert.equal(reopened.state.payload.value.title, 'Приказ');
    assert.equal(reopened.state.backup.value.payload.title, 'Unsaved offline title');
    reopened.state.restoreBackup();
    await Vue.nextTick();
    assert.equal(reopened.state.payload.value.title, 'Unsaved offline title');
    assert.equal(reopened.state.previewUrl.value, '');
    await reopened.state.save();
    assert.equal(storage.size, 0);
});

test('approval route guards actual edits and refuses to save them with a newer server sequence', (t) => {
    const props = Vue.reactive({ request: {
        id: 1, revision: 1, sequence: 1, draft: null,
        route: [{ id: 2 }], eligible: [{ id: 2 }, { id: 3 }],
    } });
    const { state, calls, dispose } = component('pages/RequestDrafts/ApprovalRoute.vue', props);
    t.after(dispose);
    assert.equal(state.leaveQuestion(), null);
    assert.equal(state.needsSave.value, true);
    state.form.approvers.push(3);
    assert.notEqual(state.leaveQuestion(), null);

    props.request.sequence = 2;
    state.save();
    assert.equal(calls.length, 0);
    assert.deepEqual(state.form.approvers, [2, 3]);
});

test('a saved management draft warns before leaving during submission', async (t) => {
    let complete;
    const response = new Promise((resolve) => { complete = resolve; });
    const { state, dispose } = component('pages/RequestDrafts/Management.vue', documentProps(), () => response);
    t.after(dispose);
    state.confirmed.value = true;
    state.previewUrl.value = '/preview';
    const submission = state.submit();
    assert.equal(state.leaveQuestion(), 'Документ ещё отправляется. Уйти со страницы?');

    complete({ ok: true, json: async () => ({ url: '/submitted' }) });
    await submission;
    assert.equal(state.leaveQuestion(), null);
});

test('management upload selects the file identified by the response regardless of list order', async (t) => {
    const props = documentProps();
    const uploaded = { id: 12, name: 'new.docx', file_type: 'docx' };
    const { state, calls, dispose } = component('pages/RequestDrafts/Management.vue', props, async (url, options) => ({
        ok: true, json: async () => options.method === 'POST'
            ? { version: 2, uploaded_file_id: uploaded.id, files: [uploaded, ...props.files] }
            : { version: 3 },
    }));
    t.after(dispose);
    await state.upload({ target: { files: [new File(['test'], 'new.docx')], value: 'new.docx' } });
    assert.equal(state.payload.value.source_file_id, uploaded.id);
    assert.equal(calls.find(({ method }) => method === 'PUT').body.payload.source_file_id, uploaded.id);
});

test('schedule edits clear relevant errors and row removal clears stale indexes', (t) => {
    const { state, dispose } = component('components/requests/RequestSupplyPanel.vue', { request: request() });
    t.after(dispose);
    state.convertForm.errors = {
        tranches: 'Суммы не совпадают',
        'tranches.0': 'Неверный платёж',
        'tranches.0.amount': 'Неверная сумма',
        'tranches.1.due_date': 'Неверная дата',
        supplier_name: 'Выберите поставщика',
    };
    state.clearScheduleErrors('tranches.0.amount');
    assert.deepEqual({ ...state.convertForm.errors }, {
        'tranches.1.due_date': 'Неверная дата', supplier_name: 'Выберите поставщика',
    });
    state.clearScheduleErrors('tranches');
    assert.deepEqual({ ...state.convertForm.errors }, { supplier_name: 'Выберите поставщика' });
});

test('supply conversion keeps edits visible and blocks submission after the request changes', async (t) => {
    const line = (quantity) => ({ id: 8, name: 'Parts', quantity, price_per_unit: 100 });
    const props = Vue.reactive({ request: { ...request(), items: [line(5)] } });
    const { state, calls, dispose } = component(
        'components/requests/RequestSupplyPanel.vue', props,
        async () => ({ ok: true, json: async () => [] }),
    );
    t.after(dispose);
    state.openConvertForm();
    state.convertItems.value[0].quantity = 6;
    props.request = { ...props.request, revision: 2, items: [line(8)] };
    state.submitConvert();
    assert.equal(state.convertItems.value[0].quantity, 6);
    assert.equal(calls.filter(({ method }) => method === 'post').length, 0);

    state.showConvertForm.value = false;
    state.openConvertForm();
    state.submitConvert();
    const post = calls.find(({ method }) => method === 'post');
    assert.equal(post.body.revision, 2);
    assert.equal(post.body.items[0].quantity, 8);
});
test('removing the selected document clears its choice and invalidates preview before further submission', async (t) => {
    const { state, calls, dispose } = component('pages/RequestDrafts/Management.vue', documentProps(), async (url, options) => ({ ok: true, json: async () => options.method === 'DELETE'
        ? { version: 2, files: [{ id: 11, name: 'spare.docx', file_type: 'docx' }] } : { version: 3 } }));
    t.after(dispose);
    state.confirmed.value = true;
    state.openRemoveFile(state.files.value[0]);
    await state.removeFile();
    assert.equal(state.payload.value.source_file_id, '');
    assert.equal(state.previewUrl.value, '');
    assert.equal(state.confirmed.value, false);
    assert.equal(state.files.value.length, 1);
    assert.equal(state.fileTarget.value, null);
    assert.deepEqual(calls.map((c) => [c.method, c.body.version]), [['DELETE', 1], ['PUT', 2]]);
});

test('failed document removal retains the source and deletion dialog with recoverable error', async (t) => {
    const { state, dispose } = component('pages/RequestDrafts/Management.vue', documentProps(), async () => ({ ok: false, status: 503, json: async () => ({ message: 'Хранилище временно недоступно.' }) }));
    t.after(dispose);
    state.openRemoveFile(state.files.value[0]);
    await state.removeFile();
    assert.equal(state.files.value.length, 2);
    assert.equal(state.payload.value.source_file_id, 10);
    assert.equal(state.version.value, 1);
    assert.equal(state.fileTarget.value.id, 10);
    assert.match(Object.values(state.deleteErrors.value).join(' '), /Хранилище/);
    assert.equal(state.busy.value, false);
});
