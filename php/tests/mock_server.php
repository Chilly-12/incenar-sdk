<?php
// Tiny sequential HTTP mock mirroring the real API's shapes, headers and error bodies. Usage: php mock_server.php PORT
$port = (int)($argv[1] ?? 0);
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$srv) { fwrite(STDERR, "listen failed\n"); exit(1); }
$ID = '11111111-1111-4111-8111-111111111111';
$hits = []; $seen = []; $lastConvert = null;
$book = fn($n) => ['id' => $ID, 'title' => "Book $n", 'price' => 4.5, 'currency' => 'BASE'];
$rl = ['x-ratelimit-limit' => '100', 'x-ratelimit-remaining' => '97', 'x-ratelimit-reset' => '2026-11-25T00:00:00.000Z'];

while ($c = @stream_socket_accept($srv, -1)) {
    $reqLine = fgets($c); if ($reqLine === false) { fclose($c); continue; }
    [$method, $target] = explode(' ', trim($reqLine));
    $h = [];
    while (($line = fgets($c)) !== false && trim($line) !== '') { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
    $body = isset($h['content-length']) ? fread($c, (int)$h['content-length']) : '';
    $u = parse_url($target); parse_str($u['query'] ?? '', $q); $path = $u['path'];
    $auth = $h['authorization'] ?? '';
    if ($path !== '/__state') $seen[] = ['method' => $method, 'path' => $path, 'auth' => $auth, 'ua' => $h['user-agent'] ?? '', 'body' => $body];
    $send = function (int $st, array $b, array $extra = []) use ($c) {
        $payload = json_encode($b);
        $out = "HTTP/1.1 $st X\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($payload) . "\r\n";
        foreach ($extra as $k => $v) $out .= "$k: $v\r\n";
        fwrite($c, $out . "\r\n" . $payload); fclose($c);
    };
    $count = function (string $k) use (&$hits) { return $hits[$k] = ($hits[$k] ?? 0) + 1; };

    if ($path === '/__state') { $send(200, ['hits' => (object)$hits, 'seen' => $seen, 'lastConvert' => $lastConvert]); continue; }
    if ($path === '/v1/meta') { $send(200, ['baseCurrency' => 'BASE', 'currencies' => 27, 'measured' => null]); continue; }
    if ($path === '/v1/rates' && $method === 'GET') {
        if ($count('rates') === 1) { $send(503, ['error' => 'Service Unavailable', 'message' => 'Exchange rate service temporarily unavailable'], ['Retry-After' => '0']); continue; }
        $send(200, ['base' => 'USD', 'rates' => ['USD' => 1, 'EUR' => 0.9], 'timestamp' => 1, 'confidence' => 'high']); continue;
    }
    if ($path === '/v1/rates' && $method === 'POST') {
        $j = json_decode($body, true); $lastConvert = $j;
        if (empty($j['to'])) { $send(400, ['error' => 'Bad Request', 'message' => 'Provide a positive amount and valid 3-letter currency codes.']); continue; }
        $send(200, ['original' => ['amount' => $j['amount'], 'currency' => $j['from'] ?? 'BASE'], 'converted' => ['amount' => $j['amount'] * 0.9, 'currency' => $j['to']], 'rate' => 0.9]); continue;
    }
    if (!str_starts_with($auth, 'Bearer ')) { $send(401, ['error' => 'Unauthorized', 'message' => 'Missing API key. Format: Bearer ink_xxx']); continue; }
    $key = substr($auth, 7);
    if ($key === 'ink_dev_revoked') { $send(401, ['error' => 'Unauthorized', 'message' => 'API key revoked']); continue; }
    if ($key === 'ink_dev_quota') { $send(429, ['error' => 'Too Many Requests', 'message' => 'Quota exceeded', 'resetAt' => '2026-11-25T00:00:00.000Z'], ['Retry-After' => '3600']); continue; }
    if ($key === 'ink_dev_burst' && $count('burst') === 1) { $send(429, ['error' => 'Too Many Requests', 'message' => 'Quota exceeded'], ['Retry-After' => '0']); continue; }
    if ($path === '/v1/books') {
        if (($q['q'] ?? '') === 'bad') { $send(400, ['error' => 'Bad Request', 'message' => 'One or more query parameters are invalid.']); continue; }
        $p = (int)($q['page'] ?? 1);
        $send(200, ['data' => [$book($p * 2 - 1), $book($p * 2)], 'meta' => ['page' => $p, 'limit' => 2, 'hasMore' => $p < 3]], $rl); continue;
    }
    if ($path === "/v1/books/$ID") { $send(200, ['data' => $book(1)], $rl); continue; }
    if (str_starts_with($path, '/v1/books/')) { $send(404, ['error' => 'Not Found', 'message' => 'Resource not found.'], $rl); continue; }
    if ($path === '/v1/keys/me') { $send(200, ['data' => ['id' => 'k', 'tier' => 'basic']], $rl); continue; }
    if ($path === '/v1/webhooks') {
        $count('webhook');
        if ((json_decode($body, true)['event'] ?? '') === 'boom') { $send(503, ['error' => 'Service Unavailable']); continue; }
        $send(200, ['success' => true, 'message' => 'Webhook triggered'], $rl); continue;
    }
    $send(404, ['error' => 'Not Found', 'message' => 'Resource not found.']);
}
