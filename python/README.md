# incenar

Dependency-free Python client for the InceNar API (Python 3.9+).

```python
from incenar import InceNar, RateLimitError, verify_webhook

api = InceNar("ink_...")
page = api.list_books(category="fiction", limit=20)
for book in api.iter_books(q="ocean"):
    print(book["title"])
eur = api.convert(10, "EUR")

try:
    api.key_info()
except RateLimitError as e:
    print("resets", e.reset_at)

event = verify_webhook(raw_body, headers["X-Webhook-Signature"], WEBHOOK_SECRET)
```

`AsyncInceNar` has the same methods as coroutines (`async for b in api.iter_books()`), run in worker threads.

Retries, rate-limit handling and webhook safety match the JavaScript SDK. Test: `python -m unittest discover -s tests`.
