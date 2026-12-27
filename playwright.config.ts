import 'dotenv/config';
import fs from 'node:fs';
import path from 'node:path';
import { defineConfig, devices } from '@playwright/test';

const runtimeFile = path.resolve('.worktree/runtime.json');
let runtime: { url?: string } = {};
try {
  runtime = JSON.parse(fs.readFileSync(runtimeFile, 'utf8')) as { url?: string };
} catch {
  // The environment has not started yet; retain the default URL for diagnostics.
}
const configuredBaseURL = process.env.BASE_URL?.trim();
const explicitNonDefaultBaseURL = configuredBaseURL && configuredBaseURL !== 'http://localhost:8888';
const baseURL = process.env.USE_WORKTREE_RUNTIME === '0' || explicitNonDefaultBaseURL
  ? configuredBaseURL || 'http://localhost:8888'
  : runtime.url || 'http://localhost:8888';
const chromiumLaunchOptions = {
  launchOptions: {
    // The login page is intentionally exercised with known fixture
    // credentials. Prevent Chromium's password manager from carrying a
    // saved value between projects and overwriting the test fields.
    args: [
      '--disable-save-password-bubble',
      '--disable-features=PasswordManagerOnboarding,AutofillServerCommunication',
      ...(process.env.LOCAL_LINUX_QEMU === '1' ? ['--disable-gpu', '--no-zygote'] : [])
    ]
  }
};

export default defineConfig({
  testDir: './tests/e2e',
  timeout: process.env.LOCAL_LINUX_QEMU === '1' ? 60_000 : 30_000,
  globalSetup: './scripts/playwright-global-setup.mjs',
  outputDir: 'test-results',
  // Parallelize independent spec files while keeping stateful tests within
  // each file in order. RSVP tests reset shared RSVP/user data after each test.
  fullyParallel: false,
  forbidOnly: Boolean(process.env.CI),
  retries: process.env.CI ? 2 : 0,
  workers: 3,
  reporter: [['html', { open: 'never' }], ['list']],
  expect: { timeout: 10_000, toHaveScreenshot: { animations: 'disabled' } },
  use: {
    baseURL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    actionTimeout: 10_000,
    navigationTimeout: 30_000
  },
  projects: [
    { name: 'desktop-chromium', testMatch: /smoke\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions } },
    { name: 'mobile-safari', testMatch: /smoke\.spec\.ts/, use: { ...devices['iPhone 13'] } },
    { name: 'login', testMatch: /login\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions } },
    { name: 'accessibility', testMatch: /a11y\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions } },
    { name: 'visual', testMatch: /visual\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions } },
    { name: 'member', testMatch: /member\.spec\.ts/, dependencies: ['rsvp-mobile'], use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions } },
    { name: 'forum', testMatch: /(?:forum|topic-subscription)\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions } },
    {
      name: 'rsvp',
      testMatch: /rsvp\.spec\.ts/,
      // RSVP and invitation specs share one disposable WordPress database.
      workers: 1,
      use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions }
    },
    {
      name: 'rsvp-mobile',
      testMatch: /rsvp\.spec\.ts/,
      dependencies: ['rsvp'],
      workers: 1,
      use: { ...devices['iPhone 13'] }
    },
    {
      name: 'admin',
      testMatch: /admin\.spec\.ts/,
      dependencies: ['desktop-chromium', 'mobile-safari', 'login', 'accessibility', 'member', 'forum', 'rsvp', 'rsvp-mobile'],
      use: { ...devices['Desktop Chrome'], ...chromiumLaunchOptions }
    }
  ]
});
