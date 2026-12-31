<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

class TransactionLogger
{
    private const DEFAULT_FILE_PREFIX = 'transactions';
    private const DEFAULT_RETENTION_DAYS = 30;
    private const DEFAULT_FILE_MODE = 0640;
    private const DEFAULT_DIR_MODE = 0750;
    private const DEFAULT_MAX_TRACE_FRAMES = 15;
    private const MAX_EMAIL_LENGTH = 254;

    private static ?string $logDir = null;
    private static string $filePrefix = self::DEFAULT_FILE_PREFIX;
    private static ?int $retentionDays = null;
    private static int $fileMode = self::DEFAULT_FILE_MODE;
    private static int $dirMode = self::DEFAULT_DIR_MODE;
    private static int $maxTraceFrames = self::DEFAULT_MAX_TRACE_FRAMES;
    private static ?bool $enabled = null;
    private static ?string $lastCleanupDate = null;
    /** @var (callable(string): void)|null */
    private static $fallbackHandler = null;

    public static function configure(
        ?string $logDir = null,
        ?int $retentionDays = null,
        ?string $filePrefix = null,
        ?int $fileMode = null,
        ?int $dirMode = null,
        ?int $maxTraceFrames = null,
        ?bool $enabled = null
    ): void {
        if ($logDir !== null) {
            self::$logDir = \rtrim($logDir, "/\\");
        }

        if ($retentionDays !== null) {
            self::$retentionDays = \max(0, $retentionDays);
        }

        if ($filePrefix !== null) {
            $cleanPrefix = \preg_replace('/[^a-zA-Z0-9_-]/', '', $filePrefix);
            self::$filePrefix = ($cleanPrefix !== null && $cleanPrefix !== '')
                ? $cleanPrefix
                : self::DEFAULT_FILE_PREFIX;
        }

        if ($fileMode !== null) {
            if ($fileMode < 0 || $fileMode > 0777) {
                throw new \InvalidArgumentException(
                    \sprintf('Invalid fileMode %d. Expected an octal permission between 0000 and 0777.', $fileMode)
                );
            }
            self::$fileMode = $fileMode;
        }

        if ($dirMode !== null) {
            if ($dirMode < 0 || $dirMode > 0777) {
                throw new \InvalidArgumentException(
                    \sprintf('Invalid dirMode %d. Expected an octal permission between 0000 and 0777.', $dirMode)
                );
            }
            self::$dirMode = $dirMode;
        }

        if ($maxTraceFrames !== null) {
            self::$maxTraceFrames = \max(0, $maxTraceFrames);
        }

        if ($enabled !== null) {
            self::$enabled = $enabled;
        }
    }

    public static function setEnabled(bool $enabled): void
    {
        self::$enabled = $enabled;
    }

    public static function isEnabled(): bool
    {
        if (self::$enabled !== null) {
            return self::$enabled;
        }

        $env = \getenv('LOG_TRANSACTIONS_ENABLED');
        if (\is_string($env) && $env !== '') {
            return \strtolower(\trim($env)) === 'true';
        }

        return true;
    }

    /**
     * @param (callable(string): void)|null $handler
     */
    public static function setFallbackHandler(?callable $handler): void
    {
        self::$fallbackHandler = $handler;
    }

    public static function reset(): void
    {
        self::$logDir = null;
        self::$filePrefix = self::DEFAULT_FILE_PREFIX;
        self::$retentionDays = null;
        self::$fileMode = self::DEFAULT_FILE_MODE;
        self::$dirMode = self::DEFAULT_DIR_MODE;
        self::$maxTraceFrames = self::DEFAULT_MAX_TRACE_FRAMES;
        self::$enabled = null;
        self::$lastCleanupDate = null;
        self::$fallbackHandler = null;
        TransactionContext::reset();
        SensitiveDataRedactor::reset();
    }

    public static function getLogDirectory(): string
    {
        if (self::$logDir !== null && self::$logDir !== '') {
            return self::$logDir;
        }

        $envDir = \getenv('LOG_DIR');
        if (\is_string($envDir)) {
            $trimmed = \trim($envDir);
            if (
                $trimmed !== ''
                && !\str_contains($trimmed, "\0")
                && \preg_match('#(?:^|[\\\\/])\.\.(?:[\\\\/]|$)#', $trimmed) !== 1
            ) {
                return \rtrim($trimmed, "/\\");
            }
        }

        return \dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs';
    }

    private static function getEffectiveRetentionDays(): int
    {
        if (self::$retentionDays !== null) {
            return self::$retentionDays;
        }

        $envDays = \getenv('LOG_RETENTION_DAYS');
        if (\is_string($envDays) && \preg_match('/^[0-9]+$/', \trim($envDays)) === 1) {
            return (int) \trim($envDays);
        }

        return self::DEFAULT_RETENTION_DAYS;
    }

    public static function getLogFilePath(?\DateTimeInterface $date = null): string
    {
        $current = $date ?? new \DateTimeImmutable('now');
        $filename = \sprintf('%s-%s.log', self::$filePrefix, $current->format('Y-m-d'));

        return self::getLogDirectory() . DIRECTORY_SEPARATOR . $filename;
    }

    /**
     * @param array<string, mixed>|null $serverOverride
     * @return array<string, string>
     */
    public static function detectOrigin(?array $serverOverride = null, ?string $sapiOverride = null): array
    {
        $sapi = $sapiOverride ?? PHP_SAPI;
        $server = $serverOverride ?? $_SERVER;

        if ($sapi === 'cli' || $sapi === 'phpdbg') {
            $script = isset($server['SCRIPT_NAME']) && \is_string($server['SCRIPT_NAME'])
                ? SensitiveDataRedactor::sanitizeText($server['SCRIPT_NAME'], 256)
                : '';

            return [
                'channel' => 'cli',
                'script' => $script,
            ];
        }

        $method = isset($server['REQUEST_METHOD']) && \is_string($server['REQUEST_METHOD'])
            ? SensitiveDataRedactor::sanitizeText(\strtoupper($server['REQUEST_METHOD']), 16)
            : 'UNKNOWN';

        $rawUri = isset($server['REQUEST_URI']) && \is_string($server['REQUEST_URI'])
            ? $server['REQUEST_URI']
            : '';

        $rawIp = isset($server['REMOTE_ADDR']) && \is_string($server['REMOTE_ADDR'])
            ? \trim($server['REMOTE_ADDR'])
            : '';
        $validIp = \filter_var($rawIp, FILTER_VALIDATE_IP) !== false ? $rawIp : '';

        return [
            'channel' => 'http',
            'method' => $method,
            'uri' => SensitiveDataRedactor::redactUri($rawUri),
            'ip' => $validIp,
        ];
    }

    public static function validateEmail(string $email): ?string
    {
        if (\preg_match('/[\x00-\x1F\x7F]/', $email) === 1) {
            return null;
        }

        $trimmed = \trim($email);
        if ($trimmed === '' || \strlen($trimmed) > self::MAX_EMAIL_LENGTH) {
            return null;
        }

        if (\filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return \strtolower($trimmed);
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private static function redactMetadata(array $metadata): array
    {
        $result = [];
        foreach (SensitiveDataRedactor::redactArray($metadata) as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function start(string $processName, array $metadata = []): TransactionContext
    {
        $safeProcess = SensitiveDataRedactor::sanitizeText($processName, 128);
        $safeMetadata = self::redactMetadata($metadata);
        $origin = self::detectOrigin();

        $context = TransactionContext::start($safeProcess, $origin, $safeMetadata);
        $entry = self::baseEntry(LogLevel::INFO, 'transaction.started', $context);
        if ($safeMetadata !== []) {
            $entry['metadata'] = $safeMetadata;
        }

        self::writeEntry($entry);

        return $context;
    }

    public static function bindEmail(string $email, ?string $transactionId = null): bool
    {
        $normalized = self::validateEmail($email);
        if ($normalized === null) {
            $context = TransactionContext::resolve($transactionId);
            $entry = self::baseEntry(LogLevel::WARNING, 'transaction.email_invalid', $context, $transactionId);
            $entry['metadata'] = [
                'reason' => 'Invalid email format',
                'provided' => SensitiveDataRedactor::sanitizeText($email, 128),
            ];
            self::writeEntry($entry);
            return false;
        }

        if ($transactionId !== null) {
            $context = TransactionContext::getById($transactionId);
            if ($context === null) {
                $entry = self::baseEntry(LogLevel::WARNING, 'transaction.not_found', null, $transactionId);
                $entry['metadata'] = [
                    'reason' => 'Transaction ID not found while binding email',
                    'email' => $normalized,
                ];
                self::writeEntry($entry);
                return false;
            }

            $context->setEmail($normalized);
            $entry = self::baseEntry(LogLevel::INFO, 'transaction.email_bound', $context);
            self::writeEntry($entry);
            return true;
        }

        $active = TransactionContext::getActive();
        if ($active !== null) {
            $active->setEmail($normalized);
            $entry = self::baseEntry(LogLevel::INFO, 'transaction.email_bound', $active);
            self::writeEntry($entry);
            return true;
        }

        TransactionContext::bindProcessEmail($normalized);
        $entry = self::baseEntry(LogLevel::INFO, 'transaction.email_bound_process', null);
        $entry['email'] = $normalized;
        self::writeEntry($entry);

        return true;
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
        $context = TransactionContext::resolve($transactionId);
        $operation = [
            'type' => self::detectQueryType($sql),
            'sql' => SensitiveDataRedactor::redactString($sql),
            'params' => SensitiveDataRedactor::redactArray($params),
            'duration_ms' => \round(\max(0.0, $durationMs), 3),
            'affected_rows' => $affectedRows,
            'success' => $success,
            'db_error_code' => $dbErrorCode !== null ? SensitiveDataRedactor::sanitizeText($dbErrorCode, 32) : null,
            'timestamp' => (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.uP'),
        ];

        if ($context !== null) {
            $context->addOperation($operation);
        }

        $level = $success ? LogLevel::INFO : LogLevel::ERROR;
        $entry = self::baseEntry($level, 'transaction.query', $context, $transactionId);
        $entry['operation'] = $operation;
        self::writeEntry($entry);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function commit(?string $transactionId = null, array $metadata = []): void
    {
        $context = TransactionContext::resolve($transactionId);
        if ($context === null) {
            $entry = self::baseEntry(LogLevel::WARNING, 'transaction.not_found', null, $transactionId);
            $entry['metadata'] = ['reason' => 'Transaction not found on commit'];
            self::writeEntry($entry);
            return;
        }

        if ($metadata !== []) {
            $context->mergeMetadata(self::redactMetadata($metadata));
        }

        TransactionContext::close($context, TransactionStatus::COMMITTED);

        $entry = self::baseEntry(LogLevel::INFO, 'transaction.committed', $context);
        $entry['metrics'] = $context->getMetrics();
        $entry['operations'] = $context->getOperations();
        if ($context->getMetadata() !== []) {
            $entry['metadata'] = $context->getMetadata();
        }

        self::writeEntry($entry);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function rollback(string $reason = '', ?string $transactionId = null, array $metadata = []): void
    {
        $context = TransactionContext::resolve($transactionId);
        if ($context === null) {
            $entry = self::baseEntry(LogLevel::WARNING, 'transaction.not_found', null, $transactionId);
            $entry['metadata'] = ['reason' => 'Transaction not found on rollback'];
            self::writeEntry($entry);
            return;
        }

        if ($metadata !== []) {
            $context->mergeMetadata(self::redactMetadata($metadata));
        }

        TransactionContext::close($context, TransactionStatus::ROLLED_BACK);

        $entry = self::baseEntry(LogLevel::WARNING, 'transaction.rolled_back', $context);
        if ($reason !== '') {
            $entry['reason'] = SensitiveDataRedactor::redactString($reason, 512);
        }
        $entry['metrics'] = $context->getMetrics();
        $entry['operations'] = $context->getOperations();
        if ($context->getMetadata() !== []) {
            $entry['metadata'] = $context->getMetadata();
        }

        self::writeEntry($entry);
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
        $context = TransactionContext::resolve($transactionId);
        if ($context !== null) {
            if ($metadata !== []) {
                $context->mergeMetadata(self::redactMetadata($metadata));
            }
            TransactionContext::close($context, TransactionStatus::FAILED);
        }

        $entry = self::baseEntry($level, 'transaction.failed', $context, $transactionId);
        $entry['status'] = TransactionStatus::FAILED->value;
        $entry['rolled_back'] = $rolledBack;
        if ($context !== null) {
            $entry['metrics'] = $context->getMetrics();
            $entry['operations'] = $context->getOperations();
            if ($context->getMetadata() !== []) {
                $entry['metadata'] = $context->getMetadata();
            }
        } elseif ($metadata !== []) {
            $entry['metadata'] = SensitiveDataRedactor::redactArray($metadata);
        }

        $entry['error'] = SensitiveDataRedactor::formatThrowable($exception, $dbErrorCode, self::$maxTraceFrames);
        self::writeEntry($entry);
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
        $context = TransactionContext::resolve($transactionId);
        $safeEvent = SensitiveDataRedactor::sanitizeText($event, 128);
        $entry = self::baseEntry($level, $safeEvent, $context, $transactionId);
        if ($payload !== []) {
            $entry['metadata'] = SensitiveDataRedactor::redactArray($payload);
        }

        self::writeEntry($entry);
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseEntry(
        LogLevel $level,
        string $event,
        ?TransactionContext $context,
        ?string $fallbackTransactionId = null
    ): array {
        return [
            'timestamp' => (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.uP'),
            'level' => $level->value,
            'event' => $event,
            'transaction_id' => $context?->getTransactionId()
                ?? ($fallbackTransactionId !== null
                    ? SensitiveDataRedactor::sanitizeText($fallbackTransactionId, 64)
                    : null),
            'process' => $context?->getProcessName(),
            'status' => $context?->getStatus()->value,
            'email' => $context?->getEmail() ?? TransactionContext::getProcessEmail(),
            'origin' => $context?->getOrigin() ?? self::detectOrigin(),
        ];
    }

    private static function detectQueryType(string $sql): string
    {
        $trimmed = \ltrim($sql);
        if (\preg_match('/^([a-zA-Z]+)/', $trimmed, $matches) !== 1) {
            return 'OTHER';
        }

        return match (\strtoupper($matches[1])) {
            'SELECT', 'WITH' => 'SELECT',
            'INSERT' => 'INSERT',
            'UPDATE' => 'UPDATE',
            'DELETE' => 'DELETE',
            'CREATE', 'ALTER', 'DROP', 'TRUNCATE' => 'DDL',
            default => 'OTHER',
        };
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function writeEntry(array $entry): void
    {
        if (!self::isEnabled()) {
            return;
        }

        $encoded = \json_encode(
            $entry,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (!\is_string($encoded)) {
            self::dispatchFallback('Failed to encode transaction log entry as JSON');
            return;
        }

        $line = $encoded . "\n";
        $now = new \DateTimeImmutable('now');
        $dir = self::getLogDirectory();
        $filePath = self::getLogFilePath($now);

        $writeError = '';
        \set_error_handler(static function (int $severity, string $message) use (&$writeError): bool {
            $writeError = $message;
            return true;
        });

        /**
         * @psalm-suppress TaintedFile Log directory is configured via configure() or validated LOG_DIR (no NUL/..).
         */
        try {
            if (!\is_dir($dir)) {
                if (!\mkdir($dir, self::$dirMode, true) && !\is_dir($dir)) {
                    throw new \RuntimeException(
                        $writeError !== '' ? $writeError : 'Unable to create log directory'
                    );
                }
                \chmod($dir, self::$dirMode);
            }

            $today = $now->format('Y-m-d');
            if (self::$lastCleanupDate !== $today) {
                self::cleanupOldLogs($dir, $now);
                self::$lastCleanupDate = $today;
            }

            $bytes = \file_put_contents($filePath, $line, FILE_APPEND | LOCK_EX);
            if ($bytes === false) {
                throw new \RuntimeException(
                    $writeError !== '' ? $writeError : 'Unable to write transaction log entry'
                );
            }

            \chmod($filePath, self::$fileMode);
        } catch (\Throwable $e) {
            self::dispatchFallback($e->getMessage() . ' | ' . $encoded);
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @psalm-suppress TaintedFile Log directory is validated against NUL bytes and parent traversal.
     */
    private static function cleanupOldLogs(string $dir, \DateTimeImmutable $now): void
    {
        $retentionDays = self::getEffectiveRetentionDays();
        if ($retentionDays <= 0) {
            return;
        }

        $cutoff = $now->modify('-' . $retentionDays . ' days')->format('Y-m-d');
        $pattern = '/^' . \preg_quote(self::$filePrefix, '/') . '-(\d{4}-\d{2}-\d{2})\.log$/';
        $entries = \scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if (\preg_match($pattern, $entry, $matches) !== 1) {
                continue;
            }

            if ($matches[1] < $cutoff) {
                $path = $dir . DIRECTORY_SEPARATOR . $entry;
                if (\is_file($path)) {
                    \unlink($path);
                }
            }
        }
    }

    private static function dispatchFallback(string $message): void
    {
        $safeMessage = SensitiveDataRedactor::sanitizeText($message, 4096);
        if (self::$fallbackHandler !== null) {
            (self::$fallbackHandler)($safeMessage);
            return;
        }

        \error_log('[TransactionLogger fallback] ' . $safeMessage);
    }
}
