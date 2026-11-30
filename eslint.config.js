import prettier from 'eslint-config-prettier/flat';
import consistentTypeSpecifierStyle from 'eslint-plugin-import-x/rules/consistent-type-specifier-style';
import importOrder from 'eslint-plugin-import-x/rules/order';
import vue from 'eslint-plugin-vue';
import tseslint from 'typescript-eslint';
import vueParser from 'vue-eslint-parser';

export default tseslint.config(
    vue.configs['flat/essential'],
    ...tseslint.configs.recommended.map((config) => ({
        ...config,
        files: ['**/*.ts', '**/*.tsx', '**/*.vue'],
    })),
    {
        files: ['**/*.vue'],
        languageOptions: {
            parser: vueParser,
            parserOptions: { parser: tseslint.parser, extraFileExtensions: ['.vue'] },
        },
    },
    {
        files: ['**/*.ts', '**/*.tsx', '**/*.vue'],
        plugins: {
            '@typescript-eslint': tseslint.plugin,
            // Load only enabled rules: minimatch 11 removed makeRe, used by
            // the plugin's unused no-internal-modules rule and barrel export.
            'import-x': {
                rules: {
                    order: importOrder,
                    'consistent-type-specifier-style': consistentTypeSpecifierStyle,
                },
            },
        },
        settings: {
            'import-x/resolver': {
                typescript: {
                    alwaysTryTypes: true,
                    project: './tsconfig.json',
                },
                node: true,
            },
        },
        rules: {
            'vue/multi-word-component-names': 'off',
            '@typescript-eslint/no-explicit-any': 'off',
            '@typescript-eslint/consistent-type-imports': [
                'error',
                {
                    prefer: 'type-imports',
                    fixStyle: 'separate-type-imports',
                },
            ],
            'import-x/order': [
                'error',
                {
                    groups: ['builtin', 'external', 'internal', 'parent', 'sibling', 'index'],
                    alphabetize: {
                        order: 'asc',
                        caseInsensitive: true,
                    },
                },
            ],
            'import-x/consistent-type-specifier-style': [
                'error',
                'prefer-top-level',
            ],
        },
    },
    {
        ignores: [
            'vendor',
            'node_modules',
            'public',
            'bootstrap/ssr',
            'tailwind.config.js',
            'vite.config.ts',
            'resources/js/components/ui/*',
            'resources/js/actions/**',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
            // Retired Task Tracker implementation is retained as archive code.
            'resources/js/components/tracker/**',
            'resources/js/layouts/tracker/**',
            'resources/js/pages/tracker/**',
            'resources/js/lib/tracker*.ts',
        ],
    },
    prettier, // Turn off all rules that might conflict with Prettier
);
