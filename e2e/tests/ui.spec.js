// @ts-check
// The web app in a browser. Every API call goes through nginx to PHP to the ML service.
const { test, expect } = require('@playwright/test');

test('the dashboard loads and shows every service online', async ({ page }) => {
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto('/');

  await expect(page.getByText('Smell Risk Dashboard')).toBeVisible();
  await expect(page.getByRole('status', { name: 'API online, ML service online' })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Sections' }).getByRole('link')).toHaveCount(7);
  expect(errors).toEqual([]);
});

test('each example gives its risk tier and a new row in the history', async ({ page }) => {
  await page.goto('/#/predict');
  const newest = page.getByRole('region', { name: 'Recent predictions' }).getByRole('row').nth(1);

  // Two runs with different results, so the newest row has to change each time.
  for (const [example, tier] of [['clean', 'low'], ['smelly', 'critical']]) {
    await page.getByRole('button', { name: `Load typical ${example} example` }).click();
    const [response] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/api/predict')),
      page.getByRole('button', { name: 'Run prediction' }).click(),
    ]);
    const { probability, risk_tier, request_id } = await response.json();
    const percent = `${Math.round(probability * 100)}%`;

    expect(risk_tier).toBe(tier);
    await expect(page.locator('.result')).toContainText(percent);
    await expect(newest.getByLabel(`Risk: ${tier}`)).toBeVisible();
    await expect(newest).toContainText(percent);

    const history = await (await page.request.get('/api/history?limit=1')).json();
    expect(history.items[0].request_id).toBe(request_id);
  }
});

test('a missing API shows the offline state, and the research pages still work', async ({ page }) => {
  await page.route('**/api/**', (route) => route.abort());
  await page.goto('/#/predict');

  await expect(page.getByRole('status', { name: 'API offline' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Run prediction' })).toBeDisabled();

  await page.getByRole('link', { name: 'Models' }).click();
  await expect(page.getByText('XGBoost').first()).toBeVisible();
});
