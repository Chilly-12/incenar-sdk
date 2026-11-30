# @incenar/sdk

Zero-dependency client for the InceNar API. Node 18+, Deno, Bun and modern browsers. Types included.

```js
import { InceNar, RateLimitError } from '@incenar/sdk';

const api = new InceNar({ apiKey: process.env.INCENAR_KEY });

const { data, meta } = await api.books.list({ category: 'fiction', limit: 20 });
for await (const book of api.books.iterate({ q: 'ocean' })) console.log(book.title);
const eur = await api.rates.convert({ amount: 10, to: 'EUR' });

try { await api.keys.me(); }
catch (e) { if (e instanceof RateLimitError) console.log('resets', e.resetAt); }
```

Verify webhooks (Node, pass the raw body):

```js
import { verifyWebhook } from '@incenar/sdk/webhooks';
const event = verifyWebhook(rawBody, req.headers['x-webhook-signature'], process.env.WEBHOOK_SECRET);
```

Behaviour: GET and rate conversion retry on network errors, 502/503/504 and short 429s with backoff; a 429 whose `Retry-After` is over `maxRetryAfterSeconds` (default 30, e.g. a daily quota) is thrown, never waited out. `webhooks.trigger` is never retried. `api.rateLimit` holds the latest rate-limit headers. Keys never leave the `Authorization` header and `baseUrl` must be https.

Test: `npm test` (runs against a local mock of the API).
