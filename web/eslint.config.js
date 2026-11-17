import js from '@eslint/js'
import vueI18n from '@intlify/eslint-plugin-vue-i18n'
import prettier from 'eslint-config-prettier'
import pluginVue from 'eslint-plugin-vue'
import globals from 'globals'
import tseslint from 'typescript-eslint'

export default tseslint.config(
  {
    ignores: [
      'dist',
      'dist-e2e',
      'android',
      'ios',
      'dev-dist',
      'node_modules',
      'coverage',
      'playwright-report',
      'test-results',
      'test-results-*',
      'tests/e2e/zz-*',
    ],
  },
  js.configs.recommended,
  ...tseslint.configs.recommended,
  ...pluginVue.configs['flat/recommended'],
  {
    files: ['**/*.vue'],
    languageOptions: { parserOptions: { parser: tseslint.parser } },
  },
  { languageOptions: { globals: { ...globals.browser, ...globals.node } } },
  { rules: { 'vue/multi-word-component-names': 'off' } },
  // 05 §9: no hard-coded user-visible strings in components (all text goes through vue-i18n).
  {
    files: ['src/**/*.vue'],
    plugins: { '@intlify/vue-i18n': vueI18n },
    rules: {
      '@intlify/vue-i18n/no-raw-text': ['error', { ignorePattern: '^[-#:()&/|·•—–+×%0-9.,\\s]+$' }],
    },
  },
  prettier,
)
