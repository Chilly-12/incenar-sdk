<?php
declare(strict_types=1);

namespace InceNar;

final class Webhook
{
    /**
     * Verifies an InceNar webhook. Pass the RAW request body exactly as received
     * (file_get_contents('php://input')), the X-Webhook-Signature header and your endpoint secret.
     * Returns the decoded payload or throws \InvalidArgumentException.
     * $toleranceSeconds rejects old payloads using the payload's own timestamp (milliseconds); 0 skips the check.
     */
    public static function verify(string $rawBody, ?string $signatureHeader, string $secret, float $toleranceSeconds = 300, ?float $now = null): array
    {
        if ($secret === '') throw new \InvalidArgumentException('secret is required');
        if (!preg_match('/^sha256=([0-9a-f]{64})$/i', (string)$signatureHeader, $m)) {
            throw new \InvalidArgumentException('Invalid webhook signature');
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        if (!hash_equals($expected, strtolower($m[1]))) throw new \InvalidArgumentException('Invalid webhook signature');
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) throw new \InvalidArgumentException('Invalid webhook payload');
        if ($toleranceSeconds > 0) {
            $ts = $payload['timestamp'] ?? null;
            if (!is_int($ts) && !is_float($ts)) throw new \InvalidArgumentException('Webhook timestamp outside tolerance');
            if (abs(($now ?? microtime(true)) - $ts / 1000) > $toleranceSeconds) {
                throw new \InvalidArgumentException('Webhook timestamp outside tolerance');
            }
        }
        return $payload;
    }
}
