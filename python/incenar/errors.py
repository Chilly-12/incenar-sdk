from __future__ import annotations
from typing import Any, Optional


class InceNarError(Exception):
    def __init__(self, message: str, *, status: int = 0, code: str = "error",
                 retry_after: Optional[float] = None, reset_at: Optional[str] = None,
                 rate_limit: Optional[dict] = None):
        super().__init__(message)
        self.message = message
        self.status = status
        self.code = code
        self.retry_after = retry_after
        self.reset_at = reset_at
        self.rate_limit = rate_limit


class AuthenticationError(InceNarError): pass
class PermissionError_(InceNarError): pass
class NotFoundError(InceNarError): pass
class ValidationError(InceNarError): pass
class RateLimitError(InceNarError): pass
class NetworkError(InceNarError): pass

# A readable public name that does not shadow the builtin PermissionError inside user code.
PermissionDeniedError = PermissionError_


def error_for(status: int, body: Any, headers) -> InceNarError:
    b = body if isinstance(body, dict) else {}
    message = b.get("message") if isinstance(b.get("message"), str) and b.get("message") else (b.get("error") or f"Request failed ({status})")
    ra_raw = headers.get("Retry-After")
    try:
        retry_after = float(ra_raw) if ra_raw is not None and float(ra_raw) >= 0 else None
    except (TypeError, ValueError):
        retry_after = None
    kw = dict(status=status, code=b.get("error") if isinstance(b.get("error"), str) else "error",
              retry_after=retry_after, reset_at=b.get("resetAt") if isinstance(b.get("resetAt"), str) else None)
    cls = {401: AuthenticationError, 403: PermissionDeniedError, 404: NotFoundError,
           400: ValidationError, 422: ValidationError, 429: RateLimitError}.get(status, InceNarError)
    return cls(str(message), **kw)
