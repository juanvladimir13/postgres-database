<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

use PGDatabase\Contracts\DataRedactor;
use PGDatabase\Contracts\LogWriter;

final class TransactionLoggerService
{
    private const MAX_EMAIL_LENGTH = 254;
    private const DEFAULT_MAX_TRACE_FRAMES = 15;

    public function __construct(
        private readonly LogWriter $writer,
        private readonly DataRedactor $redactor,
        private readonly TransactionContextRegistry $registry,
        private int $maxTraceFrames = self::DEFAULT_MAX_TRACE_FRAMES
    ) {
    }

    public function setMaxTraceFrames(int $maxTraceFrames): void
    {
        $this->maxTraceFrames = \max(0, $maxTraceFrames);
    }

    /**
     * @param array<string, mixed>|null $serverOverride
     * @return array<string, string>
     */
    public function detectOrigin(?array $serverOverride = null, ?string $sapiOverride = null): array
    {
        $sapi = $sapiOverride ?? PHP_SAPI;
        $server = $serverOverride ?? $_SERVER;

        if ($sapi === 'cli' || $sapi === 'phpdbg') {
            $script = isset($server['SCRIPT_NAME']) && \is_string($server['SCRIPT_NAME'])
                ? $this->redactor->sanitizeText($server['SCRIPT_NAME'], 256)
                : '';

            return [
                'channel' => 'cli',
                'script' => $script,
            ];
        }

        $method = isset($server['REQUEST_METHOD']) && \is_string($server['REQUEST_METHOD'])
            ? $this->redactor->sanitizeText(\strtoupper($server['REQUEST_METHOD']), 16)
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
            'uri' => $this->redactor->redactUri($rawUri),
            'ip' => $validIp,
        ];
    }

    public function validateEmail(string $email): ?string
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
     */
    public function start(string $processName, array $metadata = []): TransactionContext
    {
        $safeProcess = $this->redactor->sanitizeText($processName, 128);
        $safeMetadata = $this->redactMetadata($metadata);
        $origin = $this->detectOrigin();

        $context = $this->registry->start($safeProcess, $origin, $safeMetadata);
        $entry = $this->baseEntry(LogLevel::INFO, 'transaction.started', $context);
        if ($safeMetadata !== []) {
            $entry['metadata'] = $safeMetadata;
        }

        $this->writer->write($entry);

        return $context;
    }

    public function bindEmail(string $email, ?string $transactionId = null): bool
    {
        $normalized = $this->validateEmail($email);
        if ($normalized === null) {
            $context = $this->registry->resolve($transactionId);
            $entry = $this->baseEntry(LogLevel::WARNING, 'transaction.email_invalid', $context, $transactionId);
            $entry['metadata'] = [
                'reason' => 'Invalid email format',
                'provided' => $this->redactor->sanitizeText($email, 128),
            ];
            $this->writer->write($entry);
            return false;
        }

        if ($transactionId !== null) {
            $context = $this->registry->getById($transactionId);
            if ($context === null) {
                $entry = $this->baseEntry(LogLevel::WARNING, 'transaction.not_found', null, $transactionId);
                $entry['metadata'] = [
                    'reason' => 'Transaction ID not found while binding email',
                    'email' => $normalized,
                ];
                $this->writer->write($entry);
                return false;
            }

            $context->setEmail($normalized);
            $entry = $this->baseEntry(LogLevel::INFO, 'transaction.email_bound', $context);
            $this->writer->write($entry);
            return true;
        }

        $active = $this->registry->getActive();
        if ($active !== null) {
            $active->setEmail($normalized);
            $entry = $this->baseEntry(LogLevel::INFO, 'transaction.email_bound', $active);
            $this->writer->write($entry);
            return true;
        }

        $this->registry->bindProcessEmail($normalized);
        $entry = $this->baseEntry(LogLevel::INFO, 'transaction.email_bound_process', null);
        $entry['email'] = $normalized;
        $this->writer->write($entry);

        return true;
    }

    /**
     * @param array<mixed> $params
     */
    public function recordQuery(
        string $sql,
        array $params = [],
        float $durationMs = 0.0,
        int $affectedRows = 0,
        bool $success = true,
        ?string $dbErrorCode = null,
        ?string $transactionId = null
    ): void {
        $context = $this->registry->resolve($transactionId);
        $operation = [
            'type' => $this->detectQueryType($sql),
            'sql' => $this->redactor->redactString($sql),
            'params' => $this->redactor->redactArray($params),
            'duration_ms' => \round(\max(0.0, $durationMs), 3),
            'affected_rows' => $affectedRows,
            'success' => $success,
            'db_error_code' => $dbErrorCode !== null ? $this->redactor->sanitizeText($dbErrorCode, 32) : null,
            'timestamp' => (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.uP'),
        ];

        if ($context !== null) {
            $context->addOperation($operation);
        }

        $level = $success ? LogLevel::INFO : LogLevel::ERROR;
        $entry = $this->baseEntry($level, 'transaction.query', $context, $transactionId);
        $entry['operation'] = $operation;
        $this->writer->write($entry);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function commit(?string $transactionId = null, array $metadata = []): void
    {
        $context = $this->registry->resolve($transactionId);
        if ($context === null) {
            $entry = $this->baseEntry(LogLevel::WARNING, 'transaction.not_found', null, $transactionId);
            $entry['metadata'] = ['reason' => 'Transaction not found on commit'];
            $this->writer->write($entry);
            return;
        }

        if ($metadata !== []) {
            $context->mergeMetadata($this->redactMetadata($metadata));
        }

        $this->registry->close($context, TransactionStatus::COMMITTED);

        $entry = $this->baseEntry(LogLevel::INFO, 'transaction.committed', $context);
        $entry['metrics'] = $context->getMetrics();
        $entry['operations'] = $context->getOperations();
        if ($context->getMetadata() !== []) {
            $entry['metadata'] = $context->getMetadata();
        }

        $this->writer->write($entry);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function rollback(string $reason = '', ?string $transactionId = null, array $metadata = []): void
    {
        $context = $this->registry->resolve($transactionId);
        if ($context === null) {
            $entry = $this->baseEntry(LogLevel::WARNING, 'transaction.not_found', null, $transactionId);
            $entry['metadata'] = ['reason' => 'Transaction not found on rollback'];
            $this->writer->write($entry);
            return;
        }

        if ($metadata !== []) {
            $context->mergeMetadata($this->redactMetadata($metadata));
        }

        $this->registry->close($context, TransactionStatus::ROLLED_BACK);

        $entry = $this->baseEntry(LogLevel::WARNING, 'transaction.rolled_back', $context);
        if ($reason !== '') {
            $entry['reason'] = $this->redactor->redactString($reason, 512);
        }
        $entry['metrics'] = $context->getMetrics();
        $entry['operations'] = $context->getOperations();
        if ($context->getMetadata() !== []) {
            $entry['metadata'] = $context->getMetadata();
        }

        $this->writer->write($entry);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function fail(
        \Throwable $exception,
        ?string $transactionId = null,
        bool $rolledBack = false,
        ?string $dbErrorCode = null,
        LogLevel $level = LogLevel::ERROR,
        array $metadata = []
    ): void {
        $context = $this->registry->resolve($transactionId);
        if ($context !== null) {
            if ($metadata !== []) {
                $context->mergeMetadata($this->redactMetadata($metadata));
            }
            $this->registry->close($context, TransactionStatus::FAILED);
        }

        $entry = $this->baseEntry($level, 'transaction.failed', $context, $transactionId);
        $entry['status'] = TransactionStatus::FAILED->value;
        $entry['rolled_back'] = $rolledBack;
        if ($context !== null) {
            $entry['metrics'] = $context->getMetrics();
            $entry['operations'] = $context->getOperations();
            if ($context->getMetadata() !== []) {
                $entry['metadata'] = $context->getMetadata();
            }
        } elseif ($metadata !== []) {
            $entry['metadata'] = $this->redactor->redactArray($metadata);
        }

        $entry['error'] = $this->redactor->formatThrowable($exception, $dbErrorCode, $this->maxTraceFrames);
        $this->writer->write($entry);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function log(
        LogLevel $level,
        string $event,
        array $payload = [],
        ?string $transactionId = null
    ): void {
        $context = $this->registry->resolve($transactionId);
        $safeEvent = $this->redactor->sanitizeText($event, 128);
        $entry = $this->baseEntry($level, $safeEvent, $context, $transactionId);
        if ($payload !== []) {
            $entry['metadata'] = $this->redactor->redactArray($payload);
        }

        $this->writer->write($entry);
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function redactMetadata(array $metadata): array
    {
        $result = [];
        foreach ($this->redactor->redactArray($metadata) as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseEntry(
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
                    ? $this->redactor->sanitizeText($fallbackTransactionId, 64)
                    : null),
            'process' => $context?->getProcessName(),
            'status' => $context?->getStatus()->value,
            'email' => $context?->getEmail() ?? $this->registry->getProcessEmail(),
            'origin' => $context?->getOrigin() ?? $this->detectOrigin(),
        ];
    }

    private function detectQueryType(string $sql): string
    {
        $trimmed = \ltrim($sql);
        while ($trimmed !== '') {
            if (\str_starts_with($trimmed, '--')) {
                $newlinePos = \strpos($trimmed, "\n");
                $trimmed = $newlinePos === false ? '' : \ltrim(\substr($trimmed, $newlinePos + 1));
                continue;
            }

            if (\str_starts_with($trimmed, '/*')) {
                $endCommentPos = \strpos($trimmed, '*/', 2);
                $trimmed = $endCommentPos === false ? '' : \ltrim(\substr($trimmed, $endCommentPos + 2));
                continue;
            }

            break;
        }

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
}
