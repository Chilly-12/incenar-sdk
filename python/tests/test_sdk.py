import asyncio, hashlib, hmac, json, threading, time, unittest
from http.server import BaseHTTPRequestHandler, HTTPServer

from incenar import (InceNar, AsyncInceNar, AuthenticationError, NotFoundError, RateLimitError,
                     ValidationError, NetworkError, verify_webhook)

KEY = "ink_dev_testkey123"
ID = "11111111-1111-4111-8111-111111111111"
HITS: dict = {}
SEEN: list = []
RL = {"X-RateLimit-Limit": "100", "X-RateLimit-Remaining": "97", "X-RateLimit-Reset": "2026-11-25T00:00:00.000Z"}


def book(n):
    return {"id": ID, "title": f"Book {n}", "price": 4.5, "currency": "USD"}


class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass

    def send(self, status, body, headers=None):
        raw = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(raw)

    def body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return json.loads(self.rfile.read(n) or b"{}")

    def handle_any(self):
        from urllib.parse import urlsplit, parse_qs
        u = urlsplit(self.path); q = parse_qs(u.query)
        SEEN.append({"method": self.command, "path": u.path, "auth": self.headers.get("Authorization"), "ua": self.headers.get("User-Agent")})
        def count(k): HITS[k] = HITS.get(k, 0) + 1; return HITS[k]
        if u.path == "/v1/meta":
            return self.send(200, {"currencies": 27, "rateSources": 3, "ratesCacheSeconds": 300, "booksMaxPerRequest": 100, "tiers": {}, "measured": None})
        if u.path == "/v1/rates" and self.command == "GET":
            if count("rates") == 1:
                return self.send(503, {"error": "Service Unavailable", "message": "down"}, {"Retry-After": "0"})
            return self.send(200, {"rates": {"USD": 1, "EUR": 0.9}, "timestamp": 1, "source": "s", "confidence": "high", "cached": False})
        if u.path == "/v1/rates":
            j = self.body()
            return self.send(200, {"original": {"amount": j["amount"], "currency": j.get("from", "BASE")}, "converted": {"amount": j["amount"] * 0.9, "currency": j["to"]}, "rate": 0.9, "timestamp": 1, "confidence": "high"})
        a = self.headers.get("Authorization") or ""
        if not a.startswith("Bearer "):
            return self.send(401, {"error": "Unauthorized", "message": "Missing API key. Format: Bearer ink_xxx"})
        k = a[7:]
        if k == "ink_dev_revoked": return self.send(401, {"error": "Unauthorized", "message": "API key revoked"})
        if k == "ink_dev_quota": return self.send(429, {"error": "Too Many Requests", "message": "Quota exceeded", "resetAt": "2026-11-25T00:00:00.000Z"}, {"Retry-After": "3600"})
        if k == "ink_dev_burst" and count("burst") == 1: return self.send(429, {"error": "Too Many Requests", "message": "Quota exceeded"}, {"Retry-After": "0"})
        if u.path == "/v1/books":
            if q.get("q") == ["bad"]: return self.send(400, {"error": "Bad Request", "message": "One or more query parameters are invalid."})
            page = int(q.get("page", ["1"])[0])
            return self.send(200, {"data": [book(page * 2 - 1), book(page * 2)], "meta": {"page": page, "limit": 2, "maxLimit": 20, "total": 6, "totalPages": 3, "hasMore": page < 3}}, RL)
        if u.path == f"/v1/books/{ID}": return self.send(200, {"data": book(1)}, RL)
        if u.path.startswith("/v1/books/"): return self.send(404, {"error": "Not Found", "message": "Resource not found."}, RL)
        if u.path == "/v1/keys/me": return self.send(200, {"data": {"id": "k"}}, RL)
        if u.path == "/v1/webhooks":
            count("webhook")
            if self.body().get("event") == "boom": return self.send(503, {"error": "Service Unavailable"})
            return self.send(200, {"success": True, "message": "Webhook triggered"}, RL)
        self.send(404, {"error": "Not Found", "message": "Resource not found."})

    do_GET = do_POST = handle_any


class T(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.srv = HTTPServer(("127.0.0.1", 0), H)
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        cls.url = f"http://127.0.0.1:{cls.srv.server_port}"

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown()

    def c(self, key=KEY, **kw):
        return InceNar(key, base_url=self.url, **kw)

    def test_construction(self):
        with self.assertRaises(ValueError): InceNar("nope")
        with self.assertRaises(ValueError): InceNar(KEY, base_url="http://api.example.com")

    def test_headers_and_rate_limit(self):
        c = self.c()
        self.assertEqual(c.get_book(ID)["data"]["id"], ID)
        self.assertEqual(SEEN[-1]["auth"], f"Bearer {KEY}")
        self.assertTrue(SEEN[-1]["ua"].startswith("incenar-python/"))
        self.assertEqual(c.rate_limit, {"limit": 100, "remaining": 97, "reset_at": "2026-11-25T00:00:00.000Z"})

    def test_iter_books(self):
        self.assertEqual([b["title"] for b in self.c().iter_books(limit=2)], [f"Book {i}" for i in range(1, 7)])

    def test_errors(self):
        with self.assertRaises(ValidationError) as e: self.c().list_books(q="bad")
        self.assertEqual(e.exception.status, 400)
        with self.assertRaises(NotFoundError): self.c().get_book("22222222-2222-4222-8222-222222222222")
        with self.assertRaises(AuthenticationError) as e: self.c("ink_dev_revoked").key_info()
        self.assertEqual(e.exception.message, "API key revoked")
        with self.assertRaises(ValueError): self.c().get_book("not-an-id")

    def test_daily_quota_not_waited(self):
        t = time.time()
        with self.assertRaises(RateLimitError) as e: self.c("ink_dev_quota").key_info()
        self.assertEqual(e.exception.retry_after, 3600); self.assertTrue(e.exception.reset_at)
        self.assertLess(time.time() - t, 1)

    def test_retries(self):
        self.assertEqual(self.c("ink_dev_burst").key_info()["data"]["id"], "k")
        self.assertEqual(self.c().get_rates()["rates"]["EUR"], 0.9)

    def test_convert(self):
        r = self.c().convert(10, "EUR")
        self.assertEqual(r["converted"]["currency"], "EUR")
        self.assertEqual(r["original"]["currency"], "BASE")  # no `from` sent: the API uses the platform base currency
        self.assertEqual(self.c().convert(10, "EUR", "GBP")["original"]["currency"], "GBP")
        with self.assertRaises(ValueError): self.c().convert(-1, "EUR")

    def test_trigger_never_retried(self):
        before = HITS.get("webhook", 0)
        with self.assertRaises(Exception) as e: self.c().trigger_webhook("boom")
        self.assertEqual(e.exception.status, 503)
        self.assertEqual(HITS.get("webhook", 0) - before, 1)

    def test_no_key(self):
        c = InceNar(base_url=self.url)
        self.assertEqual(c.meta()["currencies"], 27)
        with self.assertRaises(ValueError): c.list_books()

    def test_network(self):
        with self.assertRaises(NetworkError): InceNar(base_url="http://127.0.0.1:1", max_retries=1).meta()

    def test_async(self):
        async def go():
            a = AsyncInceNar(KEY, base_url=self.url)
            self.assertEqual((await a.get_book(ID))["data"]["id"], ID)
            return [b["title"] async for b in a.iter_books(limit=2)]
        self.assertEqual(len(asyncio.run(go())), 6)

    def test_webhook(self):
        secret = "s3cret"
        body = json.dumps({"event": "book.published", "timestamp": int(time.time() * 1000), "data": {"id": 1}}).encode()
        sig = "sha256=" + hmac.new(secret.encode(), body, hashlib.sha256).hexdigest()
        self.assertEqual(verify_webhook(body, sig, secret)["event"], "book.published")
        for bad in (lambda: verify_webhook(body + b" ", sig, secret), lambda: verify_webhook(body, sig, "x"), lambda: verify_webhook(body, "sha256=zz", secret)):
            with self.assertRaises(ValueError): bad()
        old = json.dumps({"event": "x", "timestamp": int(time.time() * 1000) - 3600_000}).encode()
        osig = "sha256=" + hmac.new(secret.encode(), old, hashlib.sha256).hexdigest()
        with self.assertRaises(ValueError): verify_webhook(old, osig, secret)
        self.assertEqual(verify_webhook(old, osig, secret, tolerance_seconds=0)["event"], "x")


if __name__ == "__main__":
    unittest.main()
