<?php
declare(strict_types=1);
require __DIR__ . '/../src/Errors.php';
require __DIR__ . '/../src/Webhook.php';
require __DIR__ . '/../src/Client.php';

use InceNar\{Client, Webhook, InceNarException, ValidationException, NotFoundException, AuthenticationException, RateLimitException, NetworkException};

const KEY = 'ink_dev_testkey123';
const ID = '11111111-1111-4111-8111-111111111111';

$port = random_int(20000, 60000);
$proc = proc_open([PHP_BINARY, __DIR__ . '/mock_server.php', (string)$port], [1 => ['file', '/dev/null', 'w'], 2 => STDERR], $pipes);
register_shutdown_function(static function () use ($proc) { proc_terminate($proc); });
for ($i = 0; $i < 50; $i++) { $s = @fsockopen('127.0.0.1', $port); if ($s) { fclose($s); break; } usleep(100000); }
$url = "http://127.0.0.1:$port";
$slept = [];
$client = static fn(array $o = []) => new Client($o + ['apiKey' => KEY, 'baseUrl' => $url, 'sleeper' => static function ($s) use (&$slept) { $slept[] = $s; }]);
$state = static fn() => json_decode(file_get_contents("$url/__state"), true);

$pass = 0; $fail = 0;
function t(string $name, callable $fn): void {
    global $pass, $fail;
    try { $fn(); $pass++; echo "ok   $name\n"; } catch (Throwable $e) { $fail++; echo "FAIL $name: " . $e->getMessage() . "\n"; }
}
function eq(mixed $a, mixed $b, string $m = ''): void { if ($a !== $b) throw new RuntimeException($m . ' expected ' . var_export($b, true) . ' got ' . var_export($a, true)); }
function throws(string $cls, callable $fn): Throwable {
    try { $fn(); } catch (Throwable $e) { if ($e instanceof $cls) return $e; throw new RuntimeException("wrong exception " . $e::class . ': ' . $e->getMessage()); }
    throw new RuntimeException("expected $cls");
}

t('rejects bad construction', function () {
    throws(InvalidArgumentException::class, fn() => new Client(['apiKey' => 'nope']));
    $e = throws(InvalidArgumentException::class, fn() => new Client(['apiKey' => KEY, 'baseUrl' => 'http://api.example.com']));
    if (!str_contains($e->getMessage(), 'https')) throw new RuntimeException('message');
});
t('sends bearer key and user agent; records rate limit', function () use ($client, $state) {
    $c = $client();
    eq($c->getBook(ID)['data']['id'], ID);
    $all = $state()['seen']; $seen = end($all);
    eq($seen['auth'], 'Bearer ' . KEY);
    if (!str_starts_with($seen['ua'], 'incenar-php/')) throw new RuntimeException('ua');
    eq($c->rateLimit, ['limit' => 100, 'remaining' => 97, 'resetAt' => '2026-11-25T00:00:00.000Z']);
});
t('iterateBooks walks every page', function () use ($client) {
    $titles = [];
    foreach ($client()->iterateBooks(['limit' => 2]) as $b) $titles[] = $b['title'];
    eq($titles, ['Book 1', 'Book 2', 'Book 3', 'Book 4', 'Book 5', 'Book 6']);
});
t('maps errors', function () use ($client) {
    $e = throws(ValidationException::class, fn() => $client()->listBooks(['q' => 'bad']));
    eq($e->status, 400);
    throws(NotFoundException::class, fn() => $client()->getBook('22222222-2222-4222-8222-222222222222'));
    $e = throws(AuthenticationException::class, fn() => $client(['apiKey' => 'ink_dev_revoked'])->keyInfo());
    eq($e->getMessage(), 'API key revoked');
    throws(InvalidArgumentException::class, fn() => $client()->getBook('not-an-id'));
});
t('daily quota 429 is thrown, not waited out', function () use ($client, &$slept) {
    $slept = [];
    $e = throws(RateLimitException::class, fn() => $client(['apiKey' => 'ink_dev_quota'])->keyInfo());
    eq($e->retryAfter, 3600.0); eq($e->resetAt, '2026-11-25T00:00:00.000Z'); eq($slept, []);
});
t('short 429 and 503 are retried for GET', function () use ($client) {
    eq($client(['apiKey' => 'ink_dev_burst'])->keyInfo()['data']['id'], 'k');
    eq($client()->getRates()['rates']['EUR'], 0.9);
});
t('convert omits from by default, sends it when given, validates', function () use ($client, $state) {
    $r = $client()->convert(10, 'EUR');
    eq($r['converted']['currency'], 'EUR');
    eq(array_key_exists('from', $state()['lastConvert']), false);
    eq($client()->convert(10, 'EUR', 'GBP')['original']['currency'], 'GBP');
    throws(InvalidArgumentException::class, fn() => $client()->convert(-1, 'EUR'));
});
t('triggerWebhook is never retried', function () use ($client, $state) {
    $before = $state()['hits']['webhook'] ?? 0;
    $e = throws(InceNarException::class, fn() => $client()->triggerWebhook('boom'));
    eq($e->status, 503);
    eq(($state()['hits']['webhook'] ?? 0) - $before, 1);
});
t('unauthenticated calls work without a key; authed calls refuse', function () use ($url) {
    $c = new Client(['baseUrl' => $url]);
    eq($c->meta()['baseCurrency'], 'BASE');
    throws(InvalidArgumentException::class, fn() => $c->listBooks());
});
t('network failure surfaces a short error and retries GET', function () use (&$slept) {
    $slept = [];
    $c = new Client(['baseUrl' => 'http://127.0.0.1:1', 'maxRetries' => 1, 'sleeper' => function ($s) use (&$slept) { $slept[] = $s; }]);
    $e = throws(NetworkException::class, fn() => $c->meta());
    eq($e->getMessage(), 'Could not reach the API'); eq(count($slept), 1);
});
t('Webhook::verify', function () {
    $secret = 's3cret';
    $body = json_encode(['event' => 'book.published', 'timestamp' => (int)(microtime(true) * 1000), 'data' => ['id' => 1]]);
    $sig = 'sha256=' . hash_hmac('sha256', $body, $secret);
    eq(Webhook::verify($body, $sig, $secret)['event'], 'book.published');
    throws(InvalidArgumentException::class, fn() => Webhook::verify($body, 'sha256=' . str_repeat('0', 64), $secret));
    throws(InvalidArgumentException::class, fn() => Webhook::verify($body . ' ', $sig, $secret));
    throws(InvalidArgumentException::class, fn() => Webhook::verify($body, null, $secret));
    $old = json_encode(['event' => 'x', 'timestamp' => 1000]);
    throws(InvalidArgumentException::class, fn() => Webhook::verify($old, 'sha256=' . hash_hmac('sha256', $old, $secret), $secret));
    eq(Webhook::verify($old, 'sha256=' . hash_hmac('sha256', $old, $secret), $secret, 0)['event'], 'x');
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
