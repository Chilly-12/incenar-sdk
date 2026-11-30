# incenar/sdk

Dependency-free PHP client for the InceNar API (PHP 8.1+, ext-curl, ext-json).

```php
use InceNar\{Client, Webhook, RateLimitException};

$api = new Client(['apiKey' => getenv('INCENAR_KEY')]);
foreach ($api->iterateBooks(['category' => 'fiction']) as $book) {
    echo $book['title'], "\n";
}
$eur = $api->convert(10, 'EUR');            // `from` defaults to the platform base currency

try {
    $api->keyInfo();
} catch (RateLimitException $e) {
    echo 'resets ', $e->resetAt;
}

$event = Webhook::verify(file_get_contents('php://input'), $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? null, $secret);
```

Retries, rate-limit handling and webhook safety match the JavaScript SDK. Test: `php tests/run.php`.
