import js from '@eslint/js';

export default [
  js.configs.recommended,
  {
    files: ['app/public/assets/app.js', 'app/public/assets/js/**/*.js'],
    languageOptions: {
      ecmaVersion: 2022,
      sourceType: 'module',
      globals: {
        window: 'readonly',
        document: 'readonly',
        history: 'readonly',
        location: 'readonly',
        Element: 'readonly',
        HTMLElement: 'readonly',
        fetch: 'readonly',
        localStorage: 'readonly',
        EventSource: 'readonly',
        Event: 'readonly',
        Option: 'readonly',
        URLSearchParams: 'readonly',
        navigator: 'readonly',
        atob: 'readonly',
        btoa: 'readonly',
        Uint8Array: 'readonly',
        setInterval: 'readonly',
        clearInterval: 'readonly',
        setTimeout: 'readonly',
        clearTimeout: 'readonly',
        console: 'readonly',
        alert: 'readonly',
      },
    },
    rules: {
      // null-only loose equality (`== null`) is a deliberate, common idiom
      // for "null or undefined" — keep it strict everywhere else.
      eqeqeq: ['error', 'always', { null: 'ignore' }],
      'no-var': 'error',
      // 'all': only flag a destructuring declaration if every member of it
      // could be const — several spots here destructure { status, data }
      // together and only reassign one of them.
      'prefer-const': ['error', { destructuring: 'all' }],
      camelcase: ['error', { properties: 'never' }],
    },
  },
];
