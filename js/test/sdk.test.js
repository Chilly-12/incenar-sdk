import test, { before, after } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { InceNar, AuthenticationError, NotFoundError, RateLimitError, ValidationError, NetworkError } from '../src/index.js';
import { verifyWebhook } from '../src/webhooks.js';
import { startMock, KEY, ID } from './mock.js';

let m;
before(async () => { m = await startMock(); });
after(() => m.server.close());
const client = (o = {}) => new InceNar({ apiKey: KEY, baseUrl: m.url, ...o });

test('rejects bad construction', () => {
  assert.throws(() => new InceNar({ apiKey: 'nope' }), TypeError);
  assert.throws(() => new InceNar({ apiKey: KEY, baseUrl: 'http://api.example.com' }), /https/);
});

test('sends bearer key and user agent; records rate limit', async () => {
  const c = client();
  const r = await c.books.get(ID);
  assert.equal(r.data.id, ID);
  const seen = m.state.seen.at(-1);
  assert.equal(seen.auth, `Bearer ${KEY}`);
  assert.match(seen.ua, /^incenar-js\//);
  assert.deepEqual(c.rateLimit, { limit: 100, remaining: 97, resetAt: '2026-11-25T00:00:00.000Z' });
});

test('books.iterate walks every page', async () => {
  const titles = [];
  for await (const b of client().books.iterate({ limit: 2 })) titles.push(b.title);
  assert.deepEqual(titles, ['Book 1', 'Book 2', 'Book 3', 'Book 4', 'Book 5', 'Book 6']);
});

test('maps errors', async () => {
  await assert.rejects(client().books.list({ q: 'bad' }), (e) => e instanceof ValidationError && e.status === 400 && /invalid/.test(e.message));
  await assert.rejects(client().books.get('22222222-2222-4222-8222-222222222222'), NotFoundError);
  await assert.rejects(client({ apiKey: 'ink_dev_revoked' }).keys.me(), (e) => e instanceof AuthenticationError && e.message === 'API key revoked');
  await assert.rejects(client().books.get('not-an-id'), TypeError);
});

test('daily quota 429 is thrown, not waited out', async () => {
  const t0 = Date.now();
  await assert.rejects(client({ apiKey: 'ink_dev_quota' }).keys.me(), (e) => e instanceof RateLimitError && e.retryAfter === 3600 && !!e.resetAt);
  assert.ok(Date.now() - t0 < 1000);
});

test('short 429 and 503 are retried for GET', async () => {
  assert.equal((await client({ apiKey: 'ink_dev_burst' }).keys.me()).data.id, 'k');
  assert.equal((await client().rates.get()).rates.EUR, 0.9);
});

test('rates.convert posts, validates, and is idempotent-retryable', async () => {
  const r = await client().rates.convert({ amount: 10, to: 'EUR' });
  assert.equal(r.converted.currency, 'EUR');
  assert.equal('from' in m.state.lastConvert, false); // the API picks the platform base currency
  await assert.rejects(client().rates.convert({ amount: -1, to: 'EUR' }), TypeError);
});

test('webhooks.trigger is never retried', async () => {
  const before = m.state.hits.webhook || 0;
  await assert.rejects(client().webhooks.trigger({ event: 'boom' }), (e) => e.status === 503);
  assert.equal((m.state.hits.webhook || 0) - before, 1);
});

test('unauthenticated calls work without a key; authed calls refuse', async () => {
  const c = new InceNar({ baseUrl: m.url });
  assert.equal((await c.meta.get()).currencies, 27);
  await assert.rejects(c.books.list(), TypeError);
});

test('network failure surfaces a short error and retries GET', async () => {
  const c = new InceNar({ baseUrl: 'http://127.0.0.1:1', maxRetries: 1 });
  await assert.rejects(c.meta.get(), NetworkError);
});

test('verifyWebhook', () => {
  const secret = 's3cret';
  const body = JSON.stringify({ event: 'book.published', timestamp: Date.now(), data: { id: 1 } });
  const sig = 'sha256=' + createHmac('sha256', secret).update(body).digest('hex');
  assert.equal(verifyWebhook(body, sig, secret).event, 'book.published');
  assert.equal(verifyWebhook(Buffer.from(body), sig, secret).data.id, 1);
  assert.throws(() => verifyWebhook(body + ' ', sig, secret), /Invalid webhook signature/);
  assert.throws(() => verifyWebhook(body, sig, 'other'), /Invalid webhook signature/);
  assert.throws(() => verifyWebhook(body, 'sha256=zz', secret), /Invalid webhook signature/);
  assert.throws(() => verifyWebhook({ a: 1 }, sig, secret), TypeError);
  const old = JSON.stringify({ event: 'x', timestamp: Date.now() - 3600_000, data: {} });
  const oldSig = 'sha256=' + createHmac('sha256', secret).update(old).digest('hex');
  assert.throws(() => verifyWebhook(old, oldSig, secret), /tolerance/);
  assert.equal(verifyWebhook(old, oldSig, secret, { toleranceMs: 0 }).event, 'x');
});
