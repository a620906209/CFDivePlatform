import js from '@eslint/js'
import pluginVue from 'eslint-plugin-vue'
import globals from 'globals'

export default [
  { ignores: ['dist/**', 'node_modules/**'] },
  js.configs.recommended,
  // 只開正確性規則；recommended 的排版規則會在既有檔案產生上千個警告，與檢查目的無關
  ...pluginVue.configs['flat/essential'],
  {
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'module',
      globals: { ...globals.browser },
    },
    rules: {
      // CLAUDE.md 禁止以 v-html 渲染使用者輸入；改用機制擋下，而不是靠自律
      'vue/no-v-html': 'error',
      // 既有程式刻意忽略樂觀更新與登出的失敗（catch 留空），不視為錯誤
      'no-empty': ['error', { allowEmptyCatch: true }],
      'no-unused-vars': ['error', { caughtErrors: 'none' }],
    },
  },
  {
    files: ['*.config.js'],
    languageOptions: { globals: { ...globals.node } },
  },
]
