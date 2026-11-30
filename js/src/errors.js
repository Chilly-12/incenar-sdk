export class InceNarError extends Error {
  constructor(message, { status = 0, code = 'error', retryAfter = null, resetAt = null, rateLimit = null } = {}) {
    super(message);
    this.name = 'InceNarError';
    this.status = status;
    this.code = code;
    this.retryAfter = retryAfter;
    this.resetAt = resetAt;
    this.rateLimit = rateLimit;
  }
}
export class AuthenticationError extends InceNarError { constructor(m, o) { super(m, o); this.name = 'AuthenticationError'; } }
export class PermissionError extends InceNarError { constructor(m, o) { super(m, o); this.name = 'PermissionError'; } }
export class NotFoundError extends InceNarError { constructor(m, o) { super(m, o); this.name = 'NotFoundError'; } }
export class ValidationError extends InceNarError { constructor(m, o) { super(m, o); this.name = 'ValidationError'; } }
export class RateLimitError extends InceNarError { constructor(m, o) { super(m, o); this.name = 'RateLimitError'; } }
export class NetworkError extends InceNarError { constructor(m, o) { super(m, o); this.name = 'NetworkError'; } }

export function errorFor(status, body, headers) {
  const message = (body && typeof body.message === 'string' && body.message) || (body && body.error) || `Request failed (${status})`;
  const ra = Number(headers.get('retry-after'));
  const opts = {
    status,
    code: (body && typeof body.error === 'string' && body.error) || 'error',
    retryAfter: Number.isFinite(ra) && ra >= 0 && headers.get('retry-after') !== null ? ra : null,
    resetAt: (body && typeof body.resetAt === 'string' && body.resetAt) || null,
  };
  if (status === 401) return new AuthenticationError(message, opts);
  if (status === 403) return new PermissionError(message, opts);
  if (status === 404) return new NotFoundError(message, opts);
  if (status === 400 || status === 422) return new ValidationError(message, opts);
  if (status === 429) return new RateLimitError(message, opts);
  return new InceNarError(message, opts);
}
