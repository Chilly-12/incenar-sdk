// Node-only (uses node:crypto). Import from '@incenar/sdk/webhooks'.
import { createHmac, timingSafeEqual } from 'node:crypto';

/**
 * Verifies an InceNar webhook. Pass the RAW request body (string or Buffer), exactly as received,
 * the X-Webhook-Signature header, and your endpoint secret. Returns the parsed payload or throws.
 * tolerance (ms, default 5 minutes) rejects old payloads using the payload's own timestamp; set 0 to skip.
 */
export function verifyWebhook(rawBody, signatureHeader, secret, { toleranceMs = 300000, now = Date.now() } = {}) {
  if (typeof secret !== 'string' || !secret) throw new TypeError('secret is required');
  const body = typeof rawBody === 'string' ? rawBody : Buffer.isBuffer(rawBody) ? rawBody.toString('utf8') : null;
  if (body === null) throw new TypeError('rawBody must be the raw string or Buffer, not parsed JSON');
  const m = /^sha256=([0-9a-f]{64})$/i.exec(String(signatureHeader || ''));
  if (!m) throw new Error('Invalid webhook signature');
  const expected = createHmac('sha256', secret).update(body).digest();
  const given = Buffer.from(m[1], 'hex');
  if (given.length !== expected.length || !timingSafeEqual(given, expected)) throw new Error('Invalid webhook signature');
  let payload;
  try { payload = JSON.parse(body); } catch { throw new Error('Invalid webhook payload'); }
  if (toleranceMs > 0) {
    const ts = Number(payload && payload.timestamp);
    if (!Number.isFinite(ts) || Math.abs(now - ts) > toleranceMs) throw new Error('Webhook timestamp outside tolerance');
  }
  return payload;
}
