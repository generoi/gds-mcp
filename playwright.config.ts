import { defineConfig } from '@playwright/test';

/**
 * End-to-end tests against wp-env's development site (`pnpm run env:start`
 * first). Port defaults to 8888 unless .wp-env.override.json or WP_BASE_URL
 * overrides it.
 */
export default defineConfig({
  testDir: 'tests/e2e',
  timeout: 60_000,
  workers: 1,
  use: {
    // Use the system Chrome (preinstalled on GitHub runners) rather than
    // downloading a bundled browser binary.
    channel: 'chrome',
    headless: true,
    baseURL: process.env.WP_BASE_URL ?? 'http://localhost:8888',
  },
});
