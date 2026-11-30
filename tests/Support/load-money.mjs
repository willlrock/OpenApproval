import { readFileSync } from 'node:fs';
import ts from 'typescript';

function transpile(file) {
    return ts.transpileModule(readFileSync(new URL('../../resources/js/lib/' + file, import.meta.url), 'utf8'), {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText;
}

export function loadMoneyHelpers() {
    const money = {};
    new Function('exports', transpile('requestMoney.ts'))(money);
    const draft = {};
    new Function('exports', 'require', transpile('draftInputs.ts'))(draft, (name) => {
        if (name !== './requestMoney') throw new Error(`Unexpected money dependency ${name}`);
        return money;
    });
    return { money, draft };
}
