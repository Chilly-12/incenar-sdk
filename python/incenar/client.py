from __future__ import annotations

import asyncio
import json
import random
import re
import socket
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Dict, Iterator, Optional

from .errors import InceNarError, NetworkError, error_for

__all__ = ["InceNar", "AsyncInceNar"]

SDK_VERSION = "0.2.0"
DEFAULT_BASE_URL = "https://api.incenar.com"
_KEY_RE = re.compile(r"^ink_[A-Za-z0-9_\-]+$")
_UUID_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$", re.I)
_LOCAL = {"localhost", "127.0.0.1", "::1"}


def _id(name: str, v: Any) -> str:
    if not isinstance(v, str) or not _UUID_RE.match(v):
        raise ValueError(f"{name} must be a valid id")
    return v


def _qs(params: Optional[Dict[str, Any]]) -> str:
    clean = {k: str(v) for k, v in (params or {}).items() if v is not None and v != ""}
    return "?" + urllib.parse.urlencode(clean) if clean else ""


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    # Never forward the Authorization header to another host.
    def redirect_request(self, *a, **k):
        return None


class InceNar:
    """Synchronous client. api_key is optional: meta(), rates and webhook verification need none."""

    def __init__(self, api_key: Optional[str] = None, *, base_url: str = DEFAULT_BASE_URL,
                 timeout: float = 15.0, max_retries: int = 3, max_retry_after: float = 30.0):
        if api_key is not None and not (isinstance(api_key, str) and _KEY_RE.match(api_key)):
            raise ValueError("api_key must look like ink_...")
        u = urllib.parse.urlsplit(base_url)
        if u.scheme != "https" and not (u.scheme == "http" and u.hostname in _LOCAL):
            raise ValueError("base_url must use https")
        path = re.sub(r"/v1$", "", u.path.rstrip("/"))
        self._base = f"{u.scheme}://{u.netloc}{path}"
        self._key = api_key
        self._timeout = timeout
        self._retries = max(0, min(6, max_retries))
        self._max_retry_after = max_retry_after
        self._opener = urllib.request.build_opener(_NoRedirect)
        self.rate_limit: Optional[dict] = None

    # ---- endpoints -------------------------------------------------------
    def list_books(self, **params) -> dict:
        return self._request("GET", f"/v1/books{_qs(params)}", auth=True)

    def get_book(self, book_id: str) -> dict:
        return self._request("GET", f"/v1/books/{_id('book_id', book_id)}", auth=True)

    def iter_books(self, **params) -> Iterator[dict]:
        page = int(params.pop("page", 1) or 1)
        while True:
            res = self.list_books(page=page, **params)
            yield from res["data"]
            if not (res.get("meta") or {}).get("hasMore"):
                return
            page += 1

    def get_author(self, author_id: str) -> dict:
        return self._request("GET", f"/v1/authors/{_id('author_id', author_id)}", auth=True)

    def embed(self, book_id: str, domain: Optional[str] = None) -> dict:
        return self._request("GET", f"/v1/reader/embed{_qs({'bookId': _id('book_id', book_id), 'domain': domain})}", auth=True)

    def get_rates(self) -> dict:
        return self._request("GET", "/v1/rates")

    def convert(self, amount: float, to: str, from_: Optional[str] = None) -> dict:
        if isinstance(amount, bool) or not isinstance(amount, (int, float)) or not amount > 0:
            raise ValueError("amount must be a positive number")
        if not isinstance(to, str) or not to:
            raise ValueError("to is required")
        return self._request("POST", "/v1/rates", body={"amount": amount, "to": to, **({"from": from_} if from_ else {})}, idempotent=True)

    def meta(self) -> dict:
        return self._request("GET", "/v1/meta")

    def key_info(self) -> dict:
        return self._request("GET", "/v1/keys/me", auth=True)

    def trigger_webhook(self, event: str, data: Any = None) -> dict:
        """Sends a test event to your endpoints. Never retried: it would deliver twice."""
        if not isinstance(event, str) or not event:
            raise ValueError("event is required")
        return self._request("POST", "/v1/webhooks", auth=True, body={"event": event, "data": data})

    # ---- transport -------------------------------------------------------
    def _request(self, method: str, path: str, *, auth: bool = False, body: Any = None, idempotent: Optional[bool] = None) -> dict:
        if auth and not self._key:
            raise ValueError("This call needs an api_key")
        idem = (method == "GET") if idempotent is None else idempotent
        headers = {"Accept": "application/json", "User-Agent": f"incenar-python/{SDK_VERSION}"}
        if auth:
            headers["Authorization"] = f"Bearer {self._key}"
        data = None
        if body is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(body).encode()

        attempt = 0
        while True:
            req = urllib.request.Request(self._base + path, data=data, headers=headers, method=method)
            try:
                with self._opener.open(req, timeout=self._timeout) as resp:
                    self._note_limit(resp.headers)
                    raw = resp.read()
                try:
                    return json.loads(raw)
                except ValueError:
                    raise InceNarError("Invalid response from the API", status=resp.status)
            except urllib.error.HTTPError as e:
                rl = self._note_limit(e.headers)
                try:
                    err_body = json.loads(e.read() or b"null")
                except ValueError:
                    err_body = None
                err = error_for(e.code, err_body, e.headers)
                err.rate_limit = rl
                retryable = e.code in (502, 503, 504) or (
                    e.code == 429 and err.retry_after is not None and err.retry_after <= self._max_retry_after)
                if retryable and idem and attempt < self._retries:
                    wait = err.retry_after if err.retry_after is not None else self._backoff(attempt)
                    attempt += 1
                    time.sleep(wait)
                    continue
                raise err from None
            except (urllib.error.URLError, socket.timeout, ConnectionError, OSError) as e:
                if idem and attempt < self._retries:
                    time.sleep(self._backoff(attempt))
                    attempt += 1
                    continue
                timed_out = isinstance(e, socket.timeout) or isinstance(getattr(e, "reason", None), socket.timeout)
                raise NetworkError("Request timed out" if timed_out else "Could not reach the API") from None

    def _note_limit(self, headers) -> Optional[dict]:
        limit, remaining = headers.get("X-RateLimit-Limit"), headers.get("X-RateLimit-Remaining")
        if limit is None and remaining is None:
            return None
        try:
            rl = {"limit": int(limit), "remaining": int(remaining), "reset_at": headers.get("X-RateLimit-Reset")}
        except (TypeError, ValueError):
            return None
        self.rate_limit = rl
        return rl

    @staticmethod
    def _backoff(attempt: int) -> float:
        base = min(8.0, 0.25 * 2 ** attempt)
        return base / 2 + random.random() * base / 2


class AsyncInceNar:
    """Async wrapper: runs the same sync client in worker threads (no extra dependencies)."""

    def __init__(self, *args, **kwargs):
        self._c = InceNar(*args, **kwargs)

    @property
    def rate_limit(self):
        return self._c.rate_limit

    def __getattr__(self, name: str):
        fn = getattr(self._c, name)
        if name.startswith("_") or not callable(fn):
            raise AttributeError(name)
        if name == "iter_books":
            async def aiter(**params):
                page = int(params.pop("page", 1) or 1)
                while True:
                    res = await asyncio.to_thread(self._c.list_books, page=page, **params)
                    for b in res["data"]:
                        yield b
                    if not (res.get("meta") or {}).get("hasMore"):
                        return
                    page += 1
            return aiter
        async def call(*a, **k):
            return await asyncio.to_thread(fn, *a, **k)
        return call
