<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

use PGDatabase\Logging\TransactionContext;
use PGDatabase\Logging\TransactionLogger;

if (!\function_exists('log_bind_email')) {
    function log_bind_email(string $email, ?string $transactionId = null): void
    {
        TransactionLogger::bindEmail($email, $transactionId);
    }
}

if (!\function_exists('log_tx_start')) {
    /**
     * @param array<string, mixed> $metadata
     */
    function log_tx_start(string $processName, array $metadata = []): string
    {
        return TransactionLogger::start($processName, $metadata)->getTransactionId();
    }
}

if (!\function_exists('log_tx_query')) {
    /**
     * @param array<mixed> $params
     */
    function log_tx_query(
        string $sql,
        array $params = [],
        float $durationMs = 0.0,
        int $affectedRows = 0,
        bool $success = true,
        ?string $dbErrorCode = null,
        ?string $transactionId = null
    ): void {
        TransactionLogger::recordQuery(
            $sql,
            $params,
            $durationMs,
            $affectedRows,
            $success,
            $dbErrorCode,
            $transactionId
        );
    }
}

if (!\function_exists('log_tx_commit')) {
    /**
     * @param array<string, mixed> $metadata
     */
    function log_tx_commit(?string $transactionId = null, array $metadata = []): void
    {
        TransactionLogger::commit($transactionId, $metadata);
    }
}

if (!\function_exists('log_tx_rollback')) {
    /**
     * @param array<string, mixed> $metadata
     */
    function log_tx_rollback(string $reason = '', ?string $transactionId = null, array $metadata = []): void
    {
        TransactionLogger::rollback($reason, $transactionId, $metadata);
    }
}

if (!\function_exists('log_tx_fail')) {
    /**
     * @param array<string, mixed> $metadata
     */
    function log_tx_fail(
        \Throwable $exception,
        ?string $transactionId = null,
        bool $rolledBack = false,
        ?string $dbErrorCode = null,
        array $metadata = []
    ): void {
        TransactionLogger::fail($exception, $transactionId, $rolledBack, $dbErrorCode, metadata: $metadata);
    }
}

if (!\function_exists('log_tx_current_id')) {
    function log_tx_current_id(): ?string
    {
        return TransactionContext::getActive()?->getTransactionId();
    }
}
