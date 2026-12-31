<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

use PGDatabase\Contracts\DataRedactor;

final class DefaultDataRedactor implements DataRedactor
{
    public const REDACTED = '[REDACTED]';
    public const REDACTED_CARD = '[REDACTED_CARD]';
    public const REDACTED_TOKEN = '[REDACTED_TOKEN]';
    public const REDACTED_KEY = '[REDACTED_KEY]';

    private const DEFAULT_MAX_STRING_LENGTH = 2000;
    private const DEFAULT_MAX_DEPTH = 10;
    private const DEFAULT_MAX_TRACE_FRAMES = 15;

    /** @var list<string> */
    private const DEFAULT_SENSITIVE_KEYS = [
        'password',
        'passwd',
        'pwd',
        'pass',
        'secret',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'api_key',
        'apikey',
        'authorization',
        'auth',
        'cookie',
        'set_cookie',
        'session',
        'credit_card',
        'card_number',
        'card',
        'cvv',
        'cvc',
        'pan',
        'ssn',
        'private_key',
        'sslkey',
        'pin',
        'otp',
        'mfa',
    ];

    /** @var list<string> */
    private array $extraSensitiveKeys = [];

    /**
     * @param list<string> $extraKeys
     */
    public function __construct(array $extraKeys = [])
    {
        if ($extraKeys !== []) {
            $this->registerSensitiveKeys($extraKeys);
        }
    }

    /**
     * @param list<string> $keys
     */
    public function registerSensitiveKeys(array $keys): void
    {
        foreach ($keys as $key) {
            $normalized = \strtolower(\str_replace('-', '_', \trim($key)));
            if ($normalized !== '' && !\in_array($normalized, $this->extraSensitiveKeys, true)) {
                $this->extraSensitiveKeys[] = $normalized;
            }
        }
    }

    #[\Override]
    public function isSensitiveKey(string $key): bool
    {
        $normalized = \strtolower(\str_replace('-', '_', \trim($key)));
        if ($normalized === '') {
            return false;
        }

        $allKeys = \array_merge(self::DEFAULT_SENSITIVE_KEYS, $this->extraSensitiveKeys);
        foreach ($allKeys as $sensitive) {
            if ($normalized === $sensitive) {
                return true;
            }

            $pattern = '/(?:^|_)' . \preg_quote($sensitive, '/') . '(?:$|_)/';
            if (\preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public function sanitizeText(string $text, int $maxLength = self::DEFAULT_MAX_STRING_LENGTH): string
    {
        $replaced = \str_replace(["\r", "\n", "\t"], ' ', $text);
        $clean = \preg_replace('/[\x00-\x1F\x7F]/', '', $replaced);
        $result = $clean ?? '';

        if ($maxLength > 0 && \mb_strlen($result, 'UTF-8') > $maxLength) {
            return \mb_substr($result, 0, $maxLength, 'UTF-8') . '...[TRUNCATED]';
        }

        return $result;
    }

    #[\Override]
    public function redactString(
        #[\SensitiveParameter] string $value,
        int $maxLength = self::DEFAULT_MAX_STRING_LENGTH
    ): string {
        $redacted = \preg_replace(
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/s',
            self::REDACTED_KEY,
            $value
        );
        $result = $redacted ?? $value;

        $redacted = \preg_replace('/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer ' . self::REDACTED_TOKEN, $result);
        $result = $redacted ?? $result;

        $redacted = \preg_replace(
            '/\beyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/',
            self::REDACTED_TOKEN,
            $result
        );
        $result = $redacted ?? $result;

        $dsnPattern = '/\b(password|passwd|pwd|secret|token|api_key)\s*=\s*'
            . '(?:\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"|[^\s;&]+)/i';
        $redacted = \preg_replace(
            $dsnPattern,
            '$1=' . self::REDACTED,
            $result
        );
        $result = $redacted ?? $result;

        $redacted = \preg_replace(
            '#([a-zA-Z][a-zA-Z0-9+.-]*://[^:/\s@]+):[^\s/]+@(?=[^\s/@:]+(?::\d+)?(?:/|\?|$|\s))#',
            '$1:' . self::REDACTED . '@',
            $result
        );
        $result = $redacted ?? $result;

        $redacted = \preg_replace_callback(
            '/(?<!\d)(?:\d[ -]*?){13,19}(?!\d)/',
            static function (array $matches): string {
                $digits = \preg_replace('/\D/', '', $matches[0]);
                if ($digits === null || \strlen($digits) < 13 || \strlen($digits) > 19) {
                    return $matches[0];
                }

                return self::passesLuhn($digits) ? self::REDACTED_CARD : $matches[0];
            },
            $result
        );
        $result = $redacted ?? $result;

        return $this->sanitizeText($result, $maxLength);
    }

    /**
     * @param array<mixed> $data
     * @return array<int|string, mixed>
     */
    #[\Override]
    public function redactArray(array $data, int $depth = 0): array
    {
        if ($depth >= self::DEFAULT_MAX_DEPTH) {
            return ['__truncated' => '[MAX_DEPTH]'];
        }

        $sanitized = [];
        foreach ($data as $key => $value) {
            $safeKey = \is_string($key) ? $this->sanitizeText($key, 128) : $key;

            if (\is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$safeKey] = self::REDACTED;
                continue;
            }

            $sanitized[$safeKey] = $this->redactValue($value, $depth + 1);
        }

        return $sanitized;
    }

    #[\Override]
    public function redactValue(mixed $value, int $depth = 0): mixed
    {
        if ($value === null || \is_bool($value) || \is_int($value)) {
            return $value;
        }

        if (\is_float($value)) {
            return \is_finite($value) ? $value : null;
        }

        if (\is_string($value)) {
            return $this->redactString($value);
        }

        if (\is_array($value)) {
            return $this->redactArray($value, $depth);
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \Stringable) {
            return $this->redactString((string) $value);
        }

        if (\is_object($value)) {
            return ['__class' => $value::class];
        }

        return '[' . \get_debug_type($value) . ']';
    }

    #[\Override]
    public function redactUri(string $uri): string
    {
        $sanitized = $this->sanitizeText($uri);
        $questionPos = \strpos($sanitized, '?');
        if ($questionPos === false) {
            return $sanitized;
        }

        $path = \substr($sanitized, 0, $questionPos);
        $queryString = \substr($sanitized, $questionPos + 1);
        if ($queryString === '') {
            return $path;
        }

        $pairs = \explode('&', $queryString);
        $redactedPairs = [];

        foreach ($pairs as $pair) {
            if ($pair === '') {
                continue;
            }

            if (\strpos($pair, '=') === false) {
                $redactedPairs[] = $this->isSensitiveKey(\urldecode($pair))
                    ? $pair . '=' . self::REDACTED
                    : $pair;
                continue;
            }

            [$rawKey, $rawVal] = \explode('=', $pair, 2);
            $decodedKey = \urldecode($rawKey);
            if ($this->isSensitiveKey($decodedKey)) {
                $redactedPairs[] = $rawKey . '=' . self::REDACTED;
                continue;
            }

            $redactedPairs[] = $rawKey . '=' . $this->redactString(\urldecode($rawVal), 256);
        }

        return $path . '?' . \implode('&', $redactedPairs);
    }

    /**
     * @return array{
     *     class: string,
     *     message: string,
     *     file: string,
     *     line: int,
     *     code: int|string,
     *     db_error_code: string|null,
     *     trace: list<array{file: string|null, line: int|null, class: string|null, function: string}>
     * }
     */
    #[\Override]
    public function formatThrowable(
        \Throwable $exception,
        ?string $dbErrorCode = null,
        int $maxFrames = self::DEFAULT_MAX_TRACE_FRAMES
    ): array {
        $frames = [];
        $rawTrace = $exception->getTrace();
        $limit = \max(0, $maxFrames);

        foreach ($rawTrace as $index => $frame) {
            if ($index >= $limit) {
                break;
            }

            $frames[] = [
                'file' => isset($frame['file']) ? $this->sanitizeText($frame['file'], 512) : null,
                'line' => $frame['line'] ?? null,
                'class' => isset($frame['class']) ? $this->sanitizeText($frame['class'], 256) : null,
                'function' => $this->sanitizeText($frame['function'], 256),
            ];
        }

        return [
            'class' => $exception::class,
            'message' => $this->redactString($exception->getMessage()),
            'file' => $this->sanitizeText($exception->getFile(), 512),
            'line' => $exception->getLine(),
            'code' => $exception->getCode(),
            'db_error_code' => $dbErrorCode !== null ? $this->sanitizeText($dbErrorCode, 32) : null,
            'trace' => $frames,
        ];
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        $length = \strlen($digits);

        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = !$double;
        }

        return $sum > 0 && ($sum % 10) === 0;
    }
}
