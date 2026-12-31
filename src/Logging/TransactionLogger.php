<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

class TransactionLogger
{
    private static ?FileLogWriter $writer = null;
    private static ?TransactionLoggerService $service = null;

    private static function writer(): FileLogWriter
    {
        if (!self::$writer instanceof FileLogWriter) {
            self::$writer = new FileLogWriter(SensitiveDataRedactor::instance());
        }

        return self::$writer;
    }

    public static function service(): TransactionLoggerService
    {
        if (!self::$service instanceof TransactionLoggerService) {
            self::$service = new TransactionLoggerService(
                self::writer(),
                SensitiveDataRedactor::instance(),
                TransactionContext::defaultRegistry()
            );
        }

        return self::$service;
    }

    public static function configure(
        ?string $logDir = null,
        ?int $retentionDays = null,
        ?string $filePrefix = null,
        ?int $fileMode = null,
        ?int $dirMode = null,
        ?int $maxTraceFrames = null,
        ?bool $enabled = null
    ): void {
        self::writer()->configure(
            logDir: $logDir,
            retentionDays: $retentionDays,
            filePrefix: $filePrefix,
            fileMode: $fileMode,
            dirMode: $dirMode,
            enabled: $enabled
        );

        if ($maxTraceFrames !== null) {
            self::service()->setMaxTraceFrames($maxTraceFrames);
        }
    }

    public static function setEnabled(bool $enabled): void
    {
        self::writer()->setEnabled($enabled);
    }

    public static function isEnabled(): bool
    {
        return self::writer()->isEnabled();
    }

    /**
     * @param (callable(string): void)|null $handler
     */
    public static function setFallbackHandler(?callable $handler): void
    {
        self::writer()->setFallbackHandler($handler);
    }

    public static function reset(): void
    {
        self::$writer = null;
        self::$service = null;
        TransactionContext::reset();
        SensitiveDataRedactor::reset();
    }

    public static function getLogDirectory(): string
    {
        return self::writer()->getLogDirectory();
    }

    public static function getEffectiveRetentionDays(): int
    {
        return self::writer()->getEffectiveRetentionDays();
    }

    public static function getLogFilePath(?\DateTimeInterface $date = null): string
    {
        return self::writer()->getLogFilePath($date);
    }

    /**
     * @param array<string, mixed>|null $serverOverride
     * @return array<string, string>
     */
    public static function detectOrigin(?array $serverOverride = null, ?string $sapiOverride = null): array
    {
        return self::service()->detectOrigin($serverOverride, $sapiOverride);
    }

    public static function validateEmail(string $email): ?string
    {
        return self::service()->validateEmail($email);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function start(string $processName, array $metadata = []): TransactionContext
    {
        return self::service()->start($processName, $metadata);
    }

    public static function bindEmail(string $email, ?string $transactionId = null): bool
    {
        return self::service()->bindEmail($email, $transactionId);
    }

    /**
     * @param array<mixed> $params
     */
    public static function recordQuery(
        string $sql,
        array $params = [],
        float $durationMs = 0.0,
        int $affectedRows = 0,
        bool $success = true,
        ?string $dbErrorCode = null,
        ?string $transactionId = null
    ): void {
        self::service()->recordQuery(
            $sql,
            $params,
            $durationMs,
            $affectedRows,
            $success,
            $dbErrorCode,
            $transactionId
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function commit(?string $transactionId = null, array $metadata = []): void
    {
        self::service()->commit($transactionId, $metadata);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function rollback(string $reason = '', ?string $transactionId = null, array $metadata = []): void
    {
        self::service()->rollback($reason, $transactionId, $metadata);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function fail(
        \Throwable $exception,
        ?string $transactionId = null,
        bool $rolledBack = false,
        ?string $dbErrorCode = null,
        LogLevel $level = LogLevel::ERROR,
        array $metadata = []
    ): void {
        self::service()->fail($exception, $transactionId, $rolledBack, $dbErrorCode, $level, $metadata);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function log(
        LogLevel $level,
        string $event,
        array $payload = [],
        ?string $transactionId = null
    ): void {
        self::service()->log($level, $event, $payload, $transactionId);
    }
}
