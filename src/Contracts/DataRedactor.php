<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Contracts;

interface DataRedactor
{
    public function isSensitiveKey(string $key): bool;

    public function sanitizeText(string $text, int $maxLength = 2000): string;

    public function redactString(#[\SensitiveParameter] string $value, int $maxLength = 2000): string;

    /**
     * @param array<mixed> $data
     * @return array<int|string, mixed>
     */
    public function redactArray(array $data, int $depth = 0): array;

    public function redactValue(mixed $value, int $depth = 0): mixed;

    public function redactUri(string $uri): string;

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
    public function formatThrowable(
        \Throwable $exception,
        ?string $dbErrorCode = null,
        int $maxFrames = 15
    ): array;
}
