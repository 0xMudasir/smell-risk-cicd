// @ts-check
// The PHP API, called directly on its own port.
const { test, expect } = require('@playwright/test');

const API = process.env.API_URL ?? 'http://localhost:8000';

/** The median of every feature: a valid request body. */
async function medians(request) {
  const schema = await (await request.get(`${API}/api/schema`)).json();
  return Object.fromEntries(schema.features.map((f) => [f.name, f.median]));
}

test('health covers PHP, the ML service and the database', async ({ request }) => {
  const response = await request.get(`${API}/api/health`);

  expect(response.status()).toBe(200);
  expect(await response.json()).toMatchObject({
    status: 'ok',
    model_loaded: true,
    api: { service: 'php-api' },
    ml: { status: 'ok', model_loaded: true },
    db: 'ok',
  });
});

test('a valid prediction returns a tier and is added to the history', async ({ request }) => {
  const before = await (await request.get(`${API}/api/stats`)).json();
  const response = await request.post(`${API}/api/predict`, { data: { metrics: await medians(request) } });
  const prediction = await response.json();

  expect(response.status()).toBe(200);
  expect(['low', 'elevated', 'critical']).toContain(prediction.risk_tier);

  const history = await (await request.get(`${API}/api/history?limit=1`)).json();
  expect(history.items[0]).toMatchObject({ request_id: prediction.request_id, risk_tier: prediction.risk_tier });
  const after = await (await request.get(`${API}/api/stats`)).json();
  expect(after.total).toBe(before.total + 1);
});

test('an invalid prediction returns 400 and names the fields', async ({ request }) => {
  const metrics = { ...(await medians(request)), Volume: -1 };
  delete metrics['Logical Lines'];
  const response = await request.post(`${API}/api/predict`, { data: { metrics } });

  expect(response.status()).toBe(400);
  expect(await response.json()).toEqual({
    error: 'validation_error',
    fields: { 'Logical Lines': 'required', Volume: 'must be a non-negative number' },
  });
});

test('a CSV file is scored row by row', async ({ request }) => {
  const metrics = await medians(request);
  const row = Object.values(metrics).join(',');
  const csv = [Object.keys(metrics).join(','), row, row].join('\n');
  const response = await request.post(`${API}/api/predict/batch`, {
    multipart: { file: { name: 'rows.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) } },
  });

  expect(response.status()).toBe(200);
  expect((await response.json()).count).toBe(2);
});

for (const [origin, allowed] of /** @type {const} */ ([
  ['http://localhost:4200', true],
  ['http://evil.example', false],
])) {
  test(`CORS preflight from ${origin} is ${allowed ? 'allowed' : 'refused'}`, async ({ request }) => {
    const response = await request.fetch(`${API}/api/predict`, {
      method: 'OPTIONS',
      headers: { Origin: origin, 'Access-Control-Request-Method': 'POST' },
    });

    expect(response.status()).toBe(204);
    expect(response.headers()['access-control-allow-origin']).toBe(allowed ? origin : undefined);
  });
}
