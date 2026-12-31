<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Contracts\LogWriter;
use PGDatabase\Logging\DefaultDataRedactor;
use PGDatabase\Logging\LogLevel;
use PGDatabase\Logging\TransactionContextRegistry;
use PGDatabase\Logging\TransactionLoggerService;
use PGDatabase\Logging\TransactionStatus;
use PHPUnit\Framework\TestCase;

final class TransactionLoggerServiceTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $entries = [];
    private TransactionLoggerService $service;

    protected function setUp(): void
    {
        $this->entries = [];
        $writer = new class ($this->entries) implements LogWriter {
            /**
             * @param list<array<string, mixed>> $entries
             */
            public function __construct(private array &$entries)
            {
            }

            #[\Override]
            public function write(array $entry): void
            {
                $this->entries[] = $entry;
            }
        };

        $this->service = new TransactionLoggerService(
            $writer,
            new DefaultDataRedactor(['merchant_secret']),
            new TransactionContextRegistry(),
            maxTraceFrames: 5
        );
    }

    public function testStartAndCommitEmitRedactedEntriesWithoutDiskIo(): void
    {
        $context = $this->service->start('orders.create', [
            'password' => 'my-pass',
            'merchant_secret' => 'whsec_123',
            'source' => 'checkout',
        ]);
        $this->service->commit($context->getTransactionId(), ['order_id' => 10]);

        $this->assertCount(2, $this->entries);
        $this->assertSame('transaction.started', $this->entries[0]['event']);
        $this->assertSame('[REDACTED]', $this->entries[0]['metadata']['password']);
        $this->assertSame('[REDACTED]', $this->entries[0]['metadata']['merchant_secret']);
        $this->assertSame('checkout', $this->entries[0]['metadata']['source']);

        $this->assertSame('transaction.committed', $this->entries[1]['event']);
        $this->assertSame(TransactionStatus::COMMITTED->value, $this->entries[1]['status']);
        $this->assertSame(10, $this->entries[1]['metadata']['order_id']);
        $this->assertArrayHasKey('metrics', $this->entries[1]);
    }

    public function testBindEmailBeforeTransactionIsPropagatedToNextContext(): void
    {
        $this->assertTrue($this->service->bindEmail('ANA.GOMEZ@EMPRESA.COM'));
        $first = $this->service->start('orders.first');
        $this->assertSame('ana.gomez@empresa.com', $first->getEmail());
        $this->service->commit($first->getTransactionId());

        $second = $this->service->start('orders.second');
        $this->assertNull($second->getEmail());
    }

    public function testBindEmailRejectsInvalidFormatAndEmitsWarning(): void
    {
        $this->assertFalse($this->service->bindEmail("bad-email\r\n"));
        $this->assertCount(1, $this->entries);
        $this->assertSame(LogLevel::WARNING->value, $this->entries[0]['level']);
        $this->assertSame('transaction.email_invalid', $this->entries[0]['event']);
    }

    public function testRecordQueryRedactsParamsAndDetectsQueryType(): void
    {
        $ctx = $this->service->start('users.sync');
        $this->service->recordQuery(
            'INSERT INTO users (email, api_token) VALUES ($1, $2);',
            ['email' => 'u@test.com', 'api_token' => 'sk_live_secret'],
            durationMs: 2.3456,
            affectedRows: 1,
            success: true,
            transactionId: $ctx->getTransactionId()
        );

        $entry = $this->entries[1];
        $this->assertSame('transaction.query', $entry['event']);
        $this->assertSame('INSERT', $entry['operation']['type']);
        $this->assertSame('[REDACTED]', $entry['operation']['params']['api_token']);
        $this->assertSame(2.346, $entry['operation']['duration_ms']);
    }

    public function testRollbackAndFailRecordStatusErrorAndMetrics(): void
    {
        $rbCtx = $this->service->start('orders.rollback');
        $this->service->rollback('Failed with password=secret', $rbCtx->getTransactionId());

        $this->assertSame('transaction.rolled_back', $this->entries[1]['event']);
        $this->assertSame('Failed with password=[REDACTED]', $this->entries[1]['reason']);
        $this->assertSame(TransactionStatus::ROLLED_BACK->value, $this->entries[1]['status']);

        $failCtx = $this->service->start('orders.fail');
        $exception = new \RuntimeException('Auth failed Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abc');
        $this->service->fail($exception, $failCtx->getTransactionId(), rolledBack: true, dbErrorCode: '23505');

        $failEntry = $this->entries[3];
        $this->assertSame('transaction.failed', $failEntry['event']);
        $this->assertTrue($failEntry['rolled_back']);
        $this->assertSame('23505', $failEntry['error']['db_error_code']);
        $this->assertStringContainsString('Bearer [REDACTED_TOKEN]', (string) $failEntry['error']['message']);
    }

    public function testCommitAndRollbackEmitNotFoundWarningForUnknownId(): void
    {
        $this->service->commit('missing-id');
        $this->service->rollback('reason', 'missing-id');

        $this->assertCount(2, $this->entries);
        $this->assertSame('transaction.not_found', $this->entries[0]['event']);
        $this->assertSame('transaction.not_found', $this->entries[1]['event']);
    }

    public function testDetectQueryTypeIgnoresLeadingSqlComments(): void
    {
        $this->service->recordQuery("-- fetch active users\n/* hint */ SELECT * FROM users;");
        $this->assertSame('SELECT', $this->entries[0]['operation']['type']);
    }

    public function testRedactorMasksUrlPasswordsContainingAtSign(): void
    {
        $redactor = new DefaultDataRedactor();
        $output = $redactor->redactString('postgres://app_user:p@ss@word@db.internal:5432/mydb');
        $this->assertSame('postgres://app_user:[REDACTED]@db.internal:5432/mydb', $output);
    }

    public function testNestedContextInheritsActiveParentEmail(): void
    {
        $registry = new TransactionContextRegistry();
        $root = $registry->start('root');
        $mid = $registry->start('mid');
        $mid->setEmail('mid@empresa.com');
        $leaf = $registry->start('leaf');

        $this->assertNull($root->getEmail());
        $this->assertSame('mid@empresa.com', $leaf->getEmail());
    }
}
