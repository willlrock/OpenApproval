import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import ts from 'typescript';
import * as Vue from 'vue';

// Real implementations of the app modules a page script needs to build URLs
// and send requests: generated Wayfinder routes (created by `npm run build`),
// lib/http, the request-list breadcrumbs built from those routes and the
// request composables. Tests keep stubbing everything else.
const nodeRequire = createRequire(import.meta.url);
const root = new URL('../../resources/js/', import.meta.url);
const HANDLED = /^@\/(routes|wayfinder|actions)(\/|$)|^@\/lib\/(http|requestLists|formatCount)$|^@\/composables\/(useRequestApprovers|useRemoteOptions|useLeaveGuard)$/;

function transpile(source) {
    return ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText;
}

function existing(base, candidates) {
    for (const candidate of candidates) {
        const url = new URL(candidate, base);
        if (existsSync(url)) return url;
    }
    throw new Error(`Cannot resolve ${candidates[0]} — run "npm run build" to generate Wayfinder routes.`);
}

/**
 * Returns a resolver for `require(name)` inside a compiled page script. It
 * yields the real module for routes/http/request composables and undefined
 * for anything else, so the caller keeps its own stubs. `globals` (fetch,
 * document, setTimeout…) are the same stand-ins the test gives the page.
 */
// The Inertia bundle is ESM-only; composables loaded here get an inert router
// unless the test passes its own.
const inertRouter = { router: { on: () => () => {} } };

export function createAppModuleLoader(globals = {}, { vue = Vue, inertia = inertRouter } = {}) {
    const cache = new Map();
    const load = (url) => {
        if (cache.has(url.href)) return cache.get(url.href).exports;
        const module = { exports: {} };
        cache.set(url.href, module);
        const require = (name) => {
            if (name === 'vue') return vue;
            if (name === '@inertiajs/vue3') return inertia;
            if (name.startsWith('.')) return load(existing(url, [`${name}.ts`, `${name}/index.ts`]));
            if (name.startsWith('@/')) return resolve(name) ?? {};
            return nodeRequire(name);
        };
        // Generated route files export names such as `document`; they need no stand-ins.
        const scoped = /\/resources\/js\/(routes|actions|wayfinder)\//.test(url.pathname) ? {} : globals;
        new Function('require', 'module', 'exports', ...Object.keys(scoped), transpile(readFileSync(url, 'utf8')))(
            require, module, module.exports, ...Object.values(scoped),
        );
        return module.exports;
    };
    const resolve = (name) => {
        if (!HANDLED.test(name)) return undefined;
        const path = name.slice(2);
        return load(existing(root, [`${path}.ts`, `${path}/index.ts`]));
    };
    return resolve;
}
