import { InceNarError, NetworkError, errorFor } from './errors.js';

const DEFAULT_BASE_URL = 'https://api.incenar.com';
const SDK_VERSION = '0.2.0';
const KEY_RE = /^ink_[A-Za-z0-9_\-]+$/;
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function readRateLimit(headers) {
  const limit = headers.get('x-ratelimit-limit');
  const remaining = headers.get('x-ratelimit-remaining');
  if (limit === null && remaining === null) return null;
  return { limit: Number(limit), remaining: Number(remaining), resetAt: headers.get('x-ratelimit-reset') };
}

function assertId(name, v) {
  if (typeof v !== 'string' || !UUID_RE.test(v)) throw new TypeError(`${name} must be a valid id`);
  return v;
}

function toQuery(params) {
  const sp = new URLSearchParams();
  for (const [k, v] of Object.entries(params || {})) {
    if (v === undefined || v === null || v === '') continue;
    sp.set(k, String(v));
  }
  const s = sp.toString();
  return s ? `?${s}` : '';
}

export class InceNar {
  /**
   * @param {{ apiKey?: string, baseUrl?: string, timeoutMs?: number, maxRetries?: number, maxRetryAfterSeconds?: number, fetch?: typeof fetch }} [options]
   * apiKey is optional: /v1/meta, /v1/rates and webhook verification do not need one.
   */
  constructor(options = {}) {
    const { apiKey, baseUrl = DEFAULT_BASE_URL, timeoutMs = 15000, maxRetries = 3, maxRetryAfterSeconds = 30 } = options;
    if (apiKey !== undefined && !(typeof apiKey === 'string' && KEY_RE.test(apiKey))) {
      throw new TypeError('apiKey must look like ink_...');
    }
    const url = new URL(baseUrl);
    const local = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
    if (url.protocol !== 'https:' && !local) throw new TypeError('baseUrl must use https');
    this._base = url.origin + url.pathname.replace(/\/+$/, '').replace(/\/v1$/, '');
    this._key = apiKey;
    this._timeout = timeoutMs;
    this._retries = Math.max(0, Math.min(6, maxRetries));
    this._maxRetryAfter = maxRetryAfterSeconds;
    this._fetch = options.fetch || globalThis.fetch;
    if (typeof this._fetch !== 'function') throw new TypeError('No fetch available; pass options.fetch');
    /** Rate-limit headers from the most recent response that had them. */
    this.rateLimit = null;

    this.books = {
      list: (params) => this._request('GET', `/v1/books${toQuery(params)}`, { auth: true }),
      get: async (id) => this._request('GET', `/v1/books/${assertId('id', id)}`, { auth: true }),
      /** Walks every page; stops when the API says there is no more. */
      iterate: (params = {}) => this._iterate(params),
    };
    this.authors = { get: async (id) => this._request('GET', `/v1/authors/${assertId('id', id)}`, { auth: true }) };
    this.reader = {
      embed: async ({ bookId, domain } = {}) =>
        this._request('GET', `/v1/reader/embed${toQuery({ bookId: assertId('bookId', bookId), domain })}`, { auth: true }),
    };
    this.rates = {
      get: () => this._request('GET', '/v1/rates'),
      convert: async ({ amount, from, to }) => {
        if (typeof amount !== 'number' || !Number.isFinite(amount) || amount <= 0) throw new TypeError('amount must be a positive number');
        if (typeof to !== 'string' || !to) throw new TypeError('to is required');
        return this._request('POST', '/v1/rates', { body: from ? { amount, from, to } : { amount, to }, idempotent: true });
      },
    };
    this.meta = { get: () => this._request('GET', '/v1/meta') };
    this.keys = { me: () => this._request('GET', '/v1/keys/me', { auth: true }) };
    this.webhooks = {
      /** Sends a test event to your registered endpoints. Not retried: it would deliver twice. */
      trigger: async ({ event, data } = {}) => {
        if (typeof event !== 'string' || !event) throw new TypeError('event is required');
        return this._request('POST', '/v1/webhooks', { auth: true, body: { event, data } });
      },
    };
  }

  async *_iterate(params) {
    let page = Number(params.page) || 1;
    for (;;) {
      const res = await this.books.list({ ...params, page });
      for (const book of res.data) yield book;
      if (!res.meta || !res.meta.hasMore) return;
      page += 1;
    }
  }

  async _request(method, path, { auth = false, body, idempotent = method === 'GET' } = {}) {
    if (auth && !this._key) throw new TypeError('This call needs an apiKey');
    const headers = { Accept: 'application/json', 'User-Agent': `incenar-js/${SDK_VERSION}` };
    if (auth) headers.Authorization = `Bearer ${this._key}`;
    if (body !== undefined) headers['Content-Type'] = 'application/json';

    let attempt = 0;
    for (;;) {
      let res;
      try {
        res = await this._fetch(this._base + path, {
          method,
          headers,
          body: body === undefined ? undefined : JSON.stringify(body),
          signal: AbortSignal.timeout(this._timeout),
        });
      } catch (e) {
        if (idempotent && attempt < this._retries) { await sleep(this._backoff(attempt++)); continue; }
        throw new NetworkError(e && e.name === 'TimeoutError' ? 'Request timed out' : 'Could not reach the API');
      }

      const rl = readRateLimit(res.headers);
      if (rl) this.rateLimit = rl;

      if (res.ok) {
        try { return await res.json(); } catch { throw new InceNarError('Invalid response from the API', { status: res.status }); }
      }

      let errBody = null;
      try { errBody = await res.json(); } catch { /* not JSON */ }
      const err = errorFor(res.status, errBody, res.headers);
      err.rateLimit = rl;

      const retryable = res.status === 503 || res.status === 502 || res.status === 504 || (res.status === 429 && err.retryAfter !== null && err.retryAfter <= this._maxRetryAfter);
      if (retryable && idempotent && attempt < this._retries) {
        const wait = err.retryAfter !== null ? err.retryAfter * 1000 : this._backoff(attempt);
        attempt += 1;
        await sleep(wait);
        continue;
      }
      throw err;
    }
  }

  _backoff(attempt) {
    const base = Math.min(8000, 250 * 2 ** attempt);
    return Math.round(base / 2 + Math.random() * (base / 2));
  }
}
