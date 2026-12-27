import { expect, test } from '@playwright/test';
import { logIn, logInAsAdmin } from './helpers/auth';
import { spawnSync } from 'node:child_process';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function runWpEval(code: string): string {
  const result = spawnSync(process.execPath, [path.join(root, 'scripts/wp-env.mjs'), 'run', 'cli', 'wp', 'eval', code], {
    cwd: root,
    encoding: 'utf8',
    stdio: 'pipe',
    env: { ...process.env, SKIP_WP_CLI_PACKAGE: '1' },
  });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout || 'Could not update the topic visibility fixture.');
  return result.stdout;
}

test('host controls who sees the topic subscribe button', async ({ page, browser }) => {
  runWpEval("delete_option('at_gathering_topic_subscribe_visibility');");
  const adminContext = await browser.newContext();
  const admin = await adminContext.newPage();
  try {
    await logInAsAdmin(admin);
    await admin.goto('/wp-admin/admin.php?page=at-gathering');
    await expect(admin.getByLabel('Show subscribe button to')).toHaveValue('admin');
    await admin.getByLabel('Show subscribe button to').selectOption('admin');
    await admin.getByRole('button', { name: 'Save forum settings' }).click();
    await expect(admin).toHaveURL(/at_topic_subscribe=saved/);
    await admin.goto('/community/topic/say-hello/');
    await expect(admin.locator('.subscription-toggle')).toBeVisible();

    await logIn(page);
    let firstPostTop: number | undefined;
    for (const [mode, memberSees] of [['admin', false], ['everyone', true], ['off', false]] as const) {
      await admin.goto('/wp-admin/admin.php?page=at-gathering');
      await admin.getByLabel('Show subscribe button to').selectOption(mode);
      await admin.getByRole('button', { name: 'Save forum settings' }).click();
      await page.goto('/community/topic/say-hello/');
      await expect(page.locator('.subscription-toggle')).toHaveCount(memberSees ? 1 : 0);
      if (memberSees) {
        await expect(page.locator('#subscription-toggle')).toContainText('Subscribe');
        await expect(page.locator('#subscription-toggle')).not.toContainText('|');
      }
      const currentFirstPostTop = await page.locator('.bbp-replies').evaluate(element => element.getBoundingClientRect().top);
      if (undefined === firstPostTop) firstPostTop = currentFirstPostTop;
      else expect(currentFirstPostTop).toBe(firstPostTop);
      await admin.goto('/community/topic/say-hello/');
      await expect(admin.locator('.subscription-toggle')).toHaveCount(mode === 'off' ? 0 : 1);
    }
  } finally {
    runWpEval("delete_option('at_gathering_topic_subscribe_visibility');");
    await adminContext.close();
  }
});
