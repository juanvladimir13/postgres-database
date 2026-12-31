<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Postgres;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class PostgresTest extends TestCase
{
    protected function setUp(): void
    {
        Postgres::reset();
        // Force 127.0.0.1 instead of localhost for an immediate "Connection refused"
        // instead of an OS DNS/timeout delay.
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_HOST=127.0.0.1');
        \putenv('DB_PORT=5432');
        \putenv('DB_PASSWORD=top-secret-pass');
    }

    protected function tearDown(): void
    {
        Postgres::reset();
        \putenv('DB_SECURITY_ENVIRONMENT');
        \putenv('DB_HOST');
        \putenv('DB_PORT');
        \putenv('DB_PASSWORD');
    }

    public function testIsConnectedReturnsFalseWhenNoDbAvailable(): void
    {
        $this->assertFalse(Postgres::isConnected());
    }

    public function testGetErrorReturnsEmptyStringBeforeConnectAndMessageAfterFailure(): void
    {
        $this->assertSame('', Postgres::getError());
        $this->assertFalse(Postgres::isConnected());
        $this->assertNotSame('', Postgres::getError());
    }

    public function testGetPublicErrorMasksDetailsUnlessDebugEnabled(): void
    {
        $this->assertFalse(Postgres::isConnected());
        $this->assertSame('Database operation failed', Postgres::getPublicError());

        Postgres::setDebugErrors(true);
        $this->assertSame(Postgres::getError(), Postgres::getPublicError());
        $this->assertNotSame('Database operation failed', Postgres::getPublicError());
    }

    public function testLoggerCapturesConnectionFailureWithRedactedDsn(): void
    {
        $records = [];
        $logger = new class ($records) extends AbstractLogger {
            /** @var array<int, array{level: mixed, message: string, context: array<mixed>}> */
            private array $records;

            /** @param array<int, array{level: mixed, message: string, context: array<mixed>}> $records */
            public function __construct(array &$records)
            {
                $this->records = &$records;
            }

            /**
             * @param array<mixed> $context
             */
            public function log(mixed $level, mixed $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => \is_scalar($message) || $message instanceof \Stringable ? (string) $message : '',
                    'context' => $context,
                ];
            }
        };

        Postgres::setLogger($logger);
        $this->assertFalse(Postgres::isConnected());
        $this->assertCount(1, $records);
        $this->assertSame('error', $records[0]['level']);
        $this->assertSame('PostgreSQL connection failed', $records[0]['message']);
        $dsn = (string) ($records[0]['context']['dsn'] ?? '');
        $this->assertStringContainsString('password=***', $dsn);
        $this->assertStringNotContainsString('top-secret-pass', $dsn);
    }

    public function testCloseIsSafeBeforeAndAfterFailedConnection(): void
    {
        Postgres::close();
        $this->assertFalse(Postgres::isConnected());
        Postgres::close();
        $this->assertSame('', Postgres::getError());
    }

    public function testFetchAllReturnsEmptyArrayWhenNotConnected(): void
    {
        $this->assertSame([], Postgres::fetchAll('SELECT * FROM users'));
    }

    public function testFetchAllParamsReturnsEmptyArrayWhenNotConnected(): void
    {
        $this->assertSame([], Postgres::fetchAllParams('SELECT * FROM users WHERE id = $1', [1]));
    }

    public function testInsertReturnsZeroWhenEmptyOrNotConnected(): void
    {
        $this->assertSame(0, Postgres::insert('users', []));
        $this->assertSame(0, Postgres::insert('users', ['name' => 'John']));
    }

    public function testUpdateReturnsFalseWhenEmptyOrNotConnected(): void
    {
        $this->assertFalse(Postgres::update('users', [], ['id' => 1]));
        $this->assertFalse(Postgres::update('users', ['name' => 'John'], []));
        $this->assertFalse(Postgres::update('users', ['name' => 'John'], ['id' => 1]));
    }

    public function testDeleteReturnsFalseWhenEmptyOrNotConnected(): void
    {
        $this->assertFalse(Postgres::delete('users', []));
        $this->assertFalse(Postgres::delete('users', ['id' => 1]));
    }

    public function testTransactionMethodsFailSafelyWhenNotConnected(): void
    {
        $this->assertFalse(Postgres::beginTransaction());
        $this->assertFalse(Postgres::commit());
        $this->assertFalse(Postgres::rollback());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database operation failed');
        Postgres::transaction(static fn (): bool => true);
    }

    public function testQuoteIdentifierHandlesSimpleSchemaAndQuotes(): void
    {
        $maxLen = \str_repeat('a', 63);
        $this->assertSame('"users"', Postgres::quoteIdentifier('users'));
        $this->assertSame('"public"."users"', Postgres::quoteIdentifier('public.users'));
        $this->assertSame('"user""name"', Postgres::quoteIdentifier('user"name'));
        $this->assertSame('"' . $maxLen . '"', Postgres::quoteIdentifier($maxLen));
    }

    public function testQuoteIdentifierRejectsEmptyAndNul(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Postgres::quoteIdentifier('');
    }

    public function testQuoteIdentifierRejectsControlCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Postgres::quoteIdentifier("users\nDROP TABLE users");
    }

    public function testQuoteIdentifierRejectsIdentifierLongerThan63Bytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Postgres::quoteIdentifier(\str_repeat('a', 64));
    }

    public function testNormalizeParamsConvertsBooleans(): void
    {
        $this->assertSame(
            ['true', 'false', null, 42, 3.14, 'text'],
            Postgres::normalizeParams([true, false, null, 42, 3.14, 'text'])
        );
    }
}
