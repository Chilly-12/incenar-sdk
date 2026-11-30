import http from 'node:http';

export const KEY = 'ink_dev_testkey123';
export const ID = '11111111-1111-4111-8111-111111111111';
export const book = (n) => ({ id: ID, title: `Book ${n}`, price: 4.5, currency: 'USD' });

// Mirrors the real API's shapes, headers and error bodies.
export function startMock() {
  const state = { hits: {}, seen: [] };
  const count = (k) => (state.hits[k] = (state.hits[k] || 0) + 1);
  const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://x');
    state.seen.push({ method: req.method, path: url.pathname, auth: req.headers.authorization, ua: req.headers['user-agent'] });
    const send = (status, body, headers = {}) => { res.writeHead(status, { 'content-type': 'application/json', ...headers }); res.end(JSON.stringify(body)); };
    const rl = { 'x-ratelimit-limit': '100', 'x-ratelimit-remaining': '97', 'x-ratelimit-reset': '2026-11-25T00:00:00.000Z' };

    if (url.pathname === '/v1/meta') return send(200, { currencies: 27, rateSources: 3, ratesCacheSeconds: 300, booksMaxPerRequest: 100, tiers: {}, measured: null });
    if (url.pathname === '/v1/rates' && req.method === 'GET') {
      if (count('rates') === 1) return send(503, { error: 'Service Unavailable', message: 'Exchange rate service temporarily unavailable' }, { 'retry-after': '0' });
      return send(200, { rates: { USD: 1, EUR: 0.9 }, timestamp: 1, source: 's', confidence: 'high', cached: false });
    }
    if (url.pathname === '/v1/rates' && req.method === 'POST') {
      let b = ''; req.on('data', (c) => (b += c)); req.on('end', () => {
        const j = JSON.parse(b); state.lastConvert = j;
        if (!j.to) return send(400, { error: 'Bad Request', message: 'Missing amount or target currency' });
        send(200, { original: { amount: j.amount, currency: j.from }, converted: { amount: j.amount * 0.9, currency: j.to }, rate: 0.9, timestamp: 1, confidence: 'high' });
      });
      return;
    }
    // authenticated from here
    const a = req.headers.authorization || '';
    if (!a.startsWith('Bearer ')) return send(401, { error: 'Unauthorized', message: 'Missing API key. Format: Bearer ink_xxx' });
    if (a.slice(7) === 'ink_dev_revoked') return send(401, { error: 'Unauthorized', message: 'API key revoked' });
    if (a.slice(7) === 'ink_dev_quota') return send(429, { error: 'Too Many Requests', message: 'Quota exceeded', resetAt: '2026-11-25T00:00:00.000Z' }, { 'retry-after': '3600' });
    if (a.slice(7) === 'ink_dev_burst' && count('burst') === 1) return send(429, { error: 'Too Many Requests', message: 'Quota exceeded' }, { 'retry-after': '0' });

    if (url.pathname === '/v1/books') {
      if (url.searchParams.get('q') === 'bad') return send(400, { error: 'Bad Request', message: 'One or more query parameters are invalid.' });
      const page = Number(url.searchParams.get('page') || 1);
      return send(200, { data: [book(page * 2 - 1), book(page * 2)], meta: { page, limit: 2, maxLimit: 20, total: 6, totalPages: 3, hasMore: page < 3 } }, rl);
    }
    if (url.pathname === `/v1/books/${ID}`) return send(200, { data: book(1) }, rl);
    if (url.pathname.startsWith('/v1/books/')) return send(404, { error: 'Not Found', message: 'Resource not found.' }, rl);
    if (url.pathname === '/v1/keys/me') return send(200, { data: { id: 'k', tier: 'basic' } }, rl);
    if (url.pathname === '/v1/webhooks') {
      let b = ''; req.on('data', (c) => (b += c)); req.on('end', () => {
        count('webhook');
        if (JSON.parse(b).event === 'boom') return send(503, { error: 'Service Unavailable' });
        send(200, { success: true, message: 'Webhook triggered' }, rl);
      });
      return;
    }
    send(404, { error: 'Not Found', message: 'Resource not found.' });
  });
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve({ server, state, url: `http://127.0.0.1:${server.address().port}` })));
}
