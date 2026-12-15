import globals from 'globals';
import wordpress from '@wordpress/eslint-plugin';
import oxlint from 'eslint-plugin-oxlint';

export default [
  {
    ignores: [
      'build/**',
      'packages/*/build/**',
      'packages/*/build-module/**',
      'vendor/**',
      'node_modules/**',
      'dist/**',
      'tests/e2e/env/**',
      'scratch/**',
      'assets/**',
    ],
  },
  ...wordpress.configs.recommended,
  ...oxlint.configs['flat/recommended'],
  {
    languageOptions: {
      globals: {
        ...globals.browser,
        gecxStorefrontConfig: 'readonly',
      },
    },
    rules: {
      'prettier/prettier': 'off',
      'jsdoc/require-returns-description': 'off',
      'jsdoc/check-line-alignment': 'off',
      'jsdoc/no-undefined-types': 'off',
      camelcase: [
        'error',
        {
          properties: 'never',
        },
      ],
      'no-alert': 'off',
      'no-console': ['warn', { allow: ['warn', 'error'] }],
      'no-nested-ternary': 'off',
      'object-shorthand': 'off',
    },
  },
  {
    files: ['packages/**/src/__tests__/**/*.test.ts'],
    rules: {
      'import/no-extraneous-dependencies': [
        'error',
        {
          devDependencies: true,
          packageDir: ['.'],
        },
      ],
    },
  },
];
