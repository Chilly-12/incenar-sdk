from __future__ import annotations

import hashlib
import hmac
import json
import re
import time
from typing import Any, Optional, Union

_SIG_RE = re.compile(r"^sha256=([0-9a-f]{64})$", re.I)


def verify_webhook(raw_body: Union[bytes, str], signature_header: Optional[str], secret: str,
                   tolerance_seconds: float = 300, now: Optional[float] = None) -> Any:
    """Verify an InceNar webhook. Pass the RAW request body exactly as received, the X-Webhook-Signature
    header and your endpoint secret. Returns the parsed payload or raises ValueError.
    tolerance_seconds rejects old payloads using the payload's own timestamp (milliseconds); 0 skips the check."""
    if not isinstance(secret, str) or not secret:
        raise ValueError("secret is required")
    body = raw_body.encode() if isinstance(raw_body, str) else raw_body
    if not isinstance(body, (bytes, bytearray)):
        raise ValueError("raw_body must be the raw bytes or string, not parsed JSON")
    m = _SIG_RE.match(signature_header or "")
    if not m:
        raise ValueError("Invalid webhook signature")
    expected = hmac.new(secret.encode(), bytes(body), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected, m.group(1).lower()):
        raise ValueError("Invalid webhook signature")
    try:
        payload = json.loads(body)
    except ValueError:
        raise ValueError("Invalid webhook payload") from None
    if tolerance_seconds > 0:
        ts = payload.get("timestamp") if isinstance(payload, dict) else None
        if not isinstance(ts, (int, float)) or abs((now if now is not None else time.time()) - ts / 1000) > tolerance_seconds:
            raise ValueError("Webhook timestamp outside tolerance")
    return payload
