<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

use PGDatabase\Contracts\DataRedactor;

class SensitiveDataRedactor
{
    public const REDACTED = DefaultDataRedactor::REDACTED;
    public const REDACTED_CARD = DefaultDataRedactor::REDACTED_CARD;
    public const REDACTED_TOKEN = DefaultDataRedactor::REDACTED_TOKEN;
    public const REDACTED_KEY = DefaultDataRedactor::REDACTED_KEY;

    private const DEFAULT_MAX_STRING_LENGTH = 2000;
    private const DEFAULT_MAX_TRACE_FRAMES = 15;

    private static ?DefaultDataRedactor $defaultInstance = null;

    public static function instance(): DataRedactor
    {
        return self::defaultRedactor();
    }

    private static function defaultRedactor(): DefaultDataRedactor
    {
        if (!self::$defaultInstance instanceof DefaultDataRedactor) {
            self::$defaultInstance = new DefaultDataRedactor();
        }

        return self::$defaultInstance;
    }

    /**
     * @param list<string> $keys
     */
    public static function addSensitiveKeys(array $keys): void
    {
        self::defaultRedactor()->registerSensitiveKeys($keys);
    }

    public static function reset(): void
    {
        self::$defaultInstance = null;
    }

    public static function isSensitiveKey(string $key): bool
    {
        return self::defaultRedactor()->isSensitiveKey($key);
    }

    public static function sanitizeText(string $text, int $maxLength = self::DEFAULT_MAX_STRING_LENGTH): string
    {
        return self::defaultRedactor()->sanitizeText($text, $maxLength);
    }

    public static function redactString(
        #[\SensitiveParameter] string $value,
        int $maxLength = self::DEFAULT_MAX_STRING_LENGTH
    ): string {
        return self::defaultRedactor()->redactString($value, $maxLength);
    }

    /**
     * @param array<mixed> $data
     * @return array<int|string, mixed>
     */
    public static function redactArray(array $data, int $depth = 0): array
    {
        return self::defaultRedactor()->redactArray($data, $depth);
    }

    public static function redactValue(mixed $value, int $depth = 0): mixed
    {
        return self::defaultRedactor()->redactValue($value, $depth);
    }

    public static function redactUri(string $uri): string
    {
        return self::defaultRedactor()->redactUri($uri);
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
    public static function formatThrowable(
        \Throwable $exception,
        ?string $dbErrorCode = null,
        int $maxFrames = self::DEFAULT_MAX_TRACE_FRAMES
    ): array {
        return self::defaultRedactor()->formatThrowable($exception, $dbErrorCode, $maxFrames);
    }
}
