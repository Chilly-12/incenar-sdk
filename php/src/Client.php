<?php
declare(strict_types=1);

namespace InceNar;

final class Client
{
    public const VERSION = '0.2.0';
    private const DEFAULT_BASE_URL = 'https://api.incenar.com';
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

    private string $base;
    private ?string $key;
    private float $timeout;
    private int $retries;
    private float $maxRetryAfter;
    /** @var callable|null */
    private $sleeper;
    /** Rate-limit headers from the most recent response that had them: ['limit','remaining','resetAt']. */
    public ?array $rateLimit = null;

    /**
     * @param array{apiKey?:?string,baseUrl?:string,timeout?:float,maxRetries?:int,maxRetryAfter?:float,sleeper?:callable} $options
     * apiKey is optional: meta(), rates and webhook verification need none.
     */
    public function __construct(array $options = [])
    {
        $key = $options['apiKey'] ?? null;
        if ($key !== null && !(is_string($key) && preg_match('/^ink_[A-Za-z0-9_\-]+$/', $key))) {
            throw new \InvalidArgumentException('apiKey must look like ink_...');
        }
        $url = parse_url($options['baseUrl'] ?? self::DEFAULT_BASE_URL);
        $scheme = $url['scheme'] ?? '';
        $host = $url['host'] ?? '';
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && in_array($host, self::LOCAL_HOSTS, true)))) {
            throw new \InvalidArgumentException('baseUrl must use https');
        }
        $path = preg_replace('#/v1$#', '', rtrim($url['path'] ?? '', '/'));
        $this->base = $scheme . '://' . $host . (isset($url['port']) ? ':' . $url['port'] : '') . $path;
        $this->key = $key;
        $this->timeout = (float)($options['timeout'] ?? 15.0);
        $this->retries = max(0, min(6, (int)($options['maxRetries'] ?? 3)));
        $this->maxRetryAfter = (float)($options['maxRetryAfter'] ?? 30.0);
        $this->sleeper = $options['sleeper'] ?? null;
    }

    // ---- endpoints -------------------------------------------------------

    public function listBooks(array $params = []): array
    {
        return $this->request('GET', '/v1/books' . self::query($params), auth: true);
    }

    public function getBook(string $id): array
    {
        return $this->request('GET', '/v1/books/' . self::id('id', $id), auth: true);
    }

    /** Walks every page; stops when the API says there is no more. */
    public function iterateBooks(array $params = []): \Generator
    {
        $page = max(1, (int)($params['page'] ?? 1));
        unset($params['page']);
        while (true) {
            $res = $this->listBooks($params + ['page' => $page]);
            foreach ($res['data'] ?? [] as $book) yield $book;
            if (empty($res['meta']['hasMore'])) return;
            $page++;
        }
    }

    public function getAuthor(string $id): array
    {
        return $this->request('GET', '/v1/authors/' . self::id('id', $id), auth: true);
    }

    public function embed(string $bookId, ?string $domain = null): array
    {
        return $this->request('GET', '/v1/reader/embed' . self::query(['bookId' => self::id('bookId', $bookId), 'domain' => $domain]), auth: true);
    }

    public function getRates(): array
    {
        return $this->request('GET', '/v1/rates');
    }

    /** $from defaults to the platform base currency (see meta()['baseCurrency']). */
    public function convert(float|int $amount, string $to, ?string $from = null): array
    {
        if (!is_finite((float)$amount) || $amount <= 0) throw new \InvalidArgumentException('amount must be a positive number');
        if ($to === '') throw new \InvalidArgumentException('to is required');
        $body = ['amount' => $amount, 'to' => $to] + ($from !== null && $from !== '' ? ['from' => $from] : []);
        return $this->request('POST', '/v1/rates', body: $body, idempotent: true);
    }

    public function meta(): array
    {
        return $this->request('GET', '/v1/meta');
    }

    public function keyInfo(): array
    {
        return $this->request('GET', '/v1/keys/me', auth: true);
    }

    /** Sends a test event to your registered endpoints. Never retried: it would deliver twice. */
    public function triggerWebhook(string $event, mixed $data = null): array
    {
        if ($event === '') throw new \InvalidArgumentException('event is required');
        return $this->request('POST', '/v1/webhooks', auth: true, body: ['event' => $event, 'data' => $data]);
    }

    // ---- transport -------------------------------------------------------

    private function request(string $method, string $path, bool $auth = false, mixed $body = null, ?bool $idempotent = null): array
    {
        if ($auth && !$this->key) throw new \InvalidArgumentException('This call needs an apiKey');
        $idem = $idempotent ?? ($method === 'GET');
        $headers = ['Accept: application/json', 'User-Agent: incenar-php/' . self::VERSION];
        if ($auth) $headers[] = 'Authorization: Bearer ' . $this->key;
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $attempt = 0;
        while (true) {
            [$status, $respHeaders, $raw, $failure] = $this->send($method, $this->base . $path, $headers, $payload);

            if ($failure !== null) {
                if ($idem && $attempt < $this->retries) { $this->pause($this->backoff($attempt++)); continue; }
                throw new NetworkException($failure);
            }

            $rl = self::readRateLimit($respHeaders);
            if ($rl) $this->rateLimit = $rl;
            $decoded = json_decode($raw, true);

            if ($status >= 200 && $status < 300) {
                if (!is_array($decoded)) throw new InceNarException('Invalid response from the API', $status);
                return $decoded;
            }

            $err = InceNarException::forResponse($status, $decoded, $respHeaders, $rl);
            $retryable = in_array($status, [502, 503, 504], true)
                || ($status === 429 && $err->retryAfter !== null && $err->retryAfter <= $this->maxRetryAfter);
            if ($retryable && $idem && $attempt < $this->retries) {
                $wait = $err->retryAfter ?? $this->backoff($attempt);
                $attempt++;
                $this->pause($wait);
                continue;
            }
            throw $err;
        }
    }

    /** @return array{0:int,1:array<string,string>,2:string,3:?string} status, lowercase headers, body, failure message */
    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,            // never forward the key to another host
            CURLOPT_TIMEOUT_MS => (int)($this->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int)(min($this->timeout, 10) * 1000),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                $p = strpos($line, ':');
                if ($p !== false) $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                return strlen($line);
            },
        ]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false || $errno !== 0) {
            return [0, [], '', $errno === CURLE_OPERATION_TIMEDOUT ? 'Request timed out' : 'Could not reach the API'];
        }
        return [$status, $respHeaders, (string)$raw, null];
    }

    private static function readRateLimit(array $h): ?array
    {
        if (!isset($h['x-ratelimit-limit']) || !isset($h['x-ratelimit-remaining'])) return null;
        if (!is_numeric($h['x-ratelimit-limit']) || !is_numeric($h['x-ratelimit-remaining'])) return null;
        return ['limit' => (int)$h['x-ratelimit-limit'], 'remaining' => (int)$h['x-ratelimit-remaining'], 'resetAt' => $h['x-ratelimit-reset'] ?? null];
    }

    private function backoff(int $attempt): float
    {
        $base = min(8.0, 0.25 * (2 ** $attempt));
        return $base / 2 + (mt_rand() / mt_getrandmax()) * $base / 2;
    }

    private function pause(float $seconds): void
    {
        if ($this->sleeper) { ($this->sleeper)($seconds); return; }
        usleep((int)($seconds * 1_000_000));
    }

    private static function id(string $name, mixed $v): string
    {
        if (!is_string($v) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v)) {
            throw new \InvalidArgumentException("$name must be a valid id");
        }
        return $v;
    }

    private static function query(array $params): string
    {
        $clean = array_filter($params, static fn($v) => $v !== null && $v !== '');
        $clean = array_map(static fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string)$v, $clean);
        return $clean ? '?' . http_build_query($clean, '', '&', PHP_QUERY_RFC3986) : '';
    }
}
