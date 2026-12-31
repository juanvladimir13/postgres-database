<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Logging\TransactionLogger;
use PHPUnit\Framework\TestCase;

class LoggingHelpersTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        TransactionLogger::reset();
        $this->tmpDir = \sys_get_temp_dir() . '/pg_tx_helpers_test_' . \uniqid('', true);
        TransactionLogger::configure(logDir: $this->tmpDir, retentionDays: 7);
    }

    protected function tearDown(): void
    {
        TransactionLogger::reset();
        if (\is_dir($this->tmpDir)) {
            $items = \scandir($this->tmpDir);
            if ($items !== false) {
                foreach ($items as $item) {
                    if ($item !== '.' && $item !== '..') {
                        \unlink($this->tmpDir . DIRECTORY_SEPARATOR . $item);
                    }
                }
            }
            \rmdir($this->tmpDir);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readEntries(): array
    {
        $lines = \file(TransactionLogger::getLogFilePath(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);

        return \array_map(
            static fn (string $line): array => \json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines
        );
    }

    public function testBindEmailBeforeTransactionPropagatesAndInvalidLogsWarning(): void
    {
        log_bind_email('ANA.GOMEZ@EMPRESA.COM');
        log_bind_email("bad-email\r\ninjected");

        $txId = log_tx_start('orders.create');
        $this->assertSame($txId, log_tx_current_id());

        log_tx_query(
            'INSERT INTO orders (email, api_token) VALUES ($1, $2)',
            ['email' => 'ana.gomez@empresa.com', 'api_token' => 'secret-tok'],
            durationMs: 2.5,
            affectedRows: 1,
            success: true
        );
        log_tx_commit();

        $this->assertNull(log_tx_current_id());

        $entries = $this->readEntries();
        $this->assertSame('transaction.email_bound_process', $entries[0]['event']);
        $this->assertSame('ana.gomez@empresa.com', $entries[0]['email']);

        $this->assertSame('WARNING', $entries[1]['level']);
        $this->assertSame('transaction.email_invalid', $entries[1]['event']);

        $this->assertSame('transaction.started', $entries[2]['event']);
        $this->assertSame('ana.gomez@empresa.com', $entries[2]['email']);

        $this->assertSame('transaction.query', $entries[3]['event']);
        $this->assertSame('ana.gomez@empresa.com', $entries[3]['email']);
        $this->assertSame('[REDACTED]', $entries[3]['operation']['params']['api_token']);
        $this->assertSame('IN_PROGRESS', $entries[3]['status']);

        $this->assertSame('transaction.committed', $entries[4]['event']);
        $this->assertSame('ana.gomez@empresa.com', $entries[4]['email']);
        $this->assertSame('COMMITTED', $entries[4]['status']);
    }

    public function testBindEmailBySpecificTransactionIdAndRollbackAndFail(): void
    {
        $tx1 = log_tx_start('process.one');
        $tx2 = log_tx_start('process.two');

        log_bind_email('target@empresa.com', $tx1);
        log_bind_email('ghost@empresa.com', 'non-existent-id');

        log_tx_rollback('user cancelled', $tx2);
        log_tx_fail(new \RuntimeException('Constraint error'), $tx1, rolledBack: true, dbErrorCode: '23505');

        $entries = $this->readEntries();

        $warningNotFound = \array_values(\array_filter(
            $entries,
            static fn (array $e): bool => $e['event'] === 'transaction.not_found'
        ));
        $this->assertCount(1, $warningNotFound);
        $this->assertSame('WARNING', $warningNotFound[0]['level']);

        $rolledBack = \array_values(\array_filter(
            $entries,
            static fn (array $e): bool => $e['event'] === 'transaction.rolled_back'
        ));
        $this->assertCount(1, $rolledBack);
        $this->assertSame($tx2, $rolledBack[0]['transaction_id']);
        $this->assertNull($rolledBack[0]['email']);

        $failed = \array_values(\array_filter(
            $entries,
            static fn (array $e): bool => $e['event'] === 'transaction.failed'
        ));
        $this->assertCount(1, $failed);
        $this->assertSame($tx1, $failed[0]['transaction_id']);
        $this->assertSame('target@empresa.com', $failed[0]['email']);
        $this->assertSame('23505', $failed[0]['error']['db_error_code']);
        $this->assertTrue($failed[0]['rolled_back']);
    }
}
