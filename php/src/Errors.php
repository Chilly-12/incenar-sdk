<?php
declare(strict_types=1);

namespace InceNar;

class InceNarException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $errorCode = 'error',
        public readonly ?float $retryAfter = null,
        public readonly ?string $resetAt = null,
        public readonly ?array $rateLimit = null,
    ) {
        parent::__construct($message, $status);
    }

    /** @internal */
    public static function forResponse(int $status, mixed $body, array $headers, ?array $rateLimit): self
    {
        $b = is_array($body) ? $body : [];
        $message = isset($b['message']) && is_string($b['message']) && $b['message'] !== ''
            ? $b['message']
            : (isset($b['error']) && is_string($b['error']) ? $b['error'] : "Request failed ($status)");
        $ra = $headers['retry-after'] ?? null;
        $retryAfter = is_numeric($ra) && (float)$ra >= 0 ? (float)$ra : null;
        $code = isset($b['error']) && is_string($b['error']) ? $b['error'] : 'error';
        $resetAt = isset($b['resetAt']) && is_string($b['resetAt']) ? $b['resetAt'] : null;
        $cls = match (true) {
            $status === 401 => AuthenticationException::class,
            $status === 403 => PermissionException::class,
            $status === 404 => NotFoundException::class,
            $status === 400, $status === 422 => ValidationException::class,
            $status === 429 => RateLimitException::class,
            default => self::class,
        };
        return new $cls($message, $status, $code, $retryAfter, $resetAt, $rateLimit);
    }
}

final class AuthenticationException extends InceNarException {}
final class PermissionException extends InceNarException {}
final class NotFoundException extends InceNarException {}
final class ValidationException extends InceNarException {}
final class RateLimitException extends InceNarException {}
final class NetworkException extends InceNarException {}
