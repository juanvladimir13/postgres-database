<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Logging\TransactionContext;
use PGDatabase\Logging\TransactionStatus;
use PHPUnit\Framework\TestCase;

class TransactionContextTest extends TestCase
{
    protected function setUp(): void
    {
        TransactionContext::reset();
    }

    protected function tearDown(): void
    {
        TransactionContext::reset();
    }

    public function testGenerateUuidV4FormatAndUniqueness(): void
    {
        $uuid1 = TransactionContext::generateUuidV4();
        $uuid2 = TransactionContext::generateUuidV4();
        $pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

        $this->assertMatchesRegularExpression($pattern, $uuid1);
        $this->assertMatchesRegularExpression($pattern, $uuid2);
        $this->assertNotSame($uuid1, $uuid2);
    }

    public function testLifecycleStatusOperationsAndMetrics(): void
    {
        $ctx = TransactionContext::start('orders.create', ['channel' => 'cli'], ['tenant' => 't1']);

        $this->assertSame(TransactionStatus::STARTED, $ctx->getStatus());
        $this->assertSame($ctx, TransactionContext::getActive());
        $this->assertSame($ctx, TransactionContext::getById($ctx->getTransactionId()));

        $ctx->addOperation(['type' => 'INSERT', 'duration_ms' => 1.5]);
        $this->assertSame(TransactionStatus::IN_PROGRESS, $ctx->getStatus());

        $metrics = $ctx->getMetrics();
        $this->assertGreaterThanOrEqual(0.0, $metrics['duration_ms']);
        $this->assertGreaterThan(0, $metrics['memory_peak_bytes']);
        $this->assertSame(1, $metrics['operations_count']);

        TransactionContext::close($ctx, TransactionStatus::COMMITTED);
        $this->assertSame(TransactionStatus::COMMITTED, $ctx->getStatus());
        $this->assertNull(TransactionContext::getActive());
        $this->assertNull(TransactionContext::getById($ctx->getTransactionId()));
    }

    public function testProcessEmailPropagatesToNewTransactionsAndNestedStackWorks(): void
    {
        TransactionContext::bindProcessEmail('pre@example.com');

        $outer = TransactionContext::start('outer.tx');
        $inner = TransactionContext::start('inner.tx');

        $this->assertSame('pre@example.com', $outer->getEmail());
        $this->assertSame('pre@example.com', $inner->getEmail());
        $this->assertSame($inner, TransactionContext::getActive());
        $this->assertSame($outer, TransactionContext::resolve($outer->getTransactionId()));

        $outer->setEmail('outer@example.com');
        $this->assertSame('outer@example.com', $outer->getEmail());
        $this->assertSame('pre@example.com', $inner->getEmail());

        TransactionContext::close($inner, TransactionStatus::COMMITTED);
        TransactionContext::close($outer, TransactionStatus::COMMITTED);

        $second = TransactionContext::start('second.tx');
        $this->assertNull($second->getEmail());
    }
}
