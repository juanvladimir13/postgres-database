<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Config\DatabaseConfig;
use PGDatabase\Contracts\ConnectionConfigProvider;
use PGDatabase\PostgresClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class PostgresClientTest extends TestCase
{
    private function createFakeConfigProvider(
        string $password = 'super-secret-pass',
        int $port = 1
    ): ConnectionConfigProvider {
        return new class ($password, $port) implements ConnectionConfigProvider {
            public function __construct(
                private readonly string $password,
                private readonly int $port
            ) {
            }

            #[\Override]
            public function loadConfig(): DatabaseConfig
            {
                return new DatabaseConfig(
                    database: 'app_test',
                    password: $this->password,
                    host: '127.0.0.1',
                    port: (string) $this->port,
                    username: 'app_user',
                    sslMode: 'disable',
                    connectTimeout: '1'
                );
            }

            #[\Override]
            public function getConnectionString(): string
            {
                return \sprintf(
                    'host=127.0.0.1 port=%d dbname=app_test user=app_user '
                    . 'password=%s sslmode=disable connect_timeout=1',
                    $this->port,
                    $this->password
                );
            }

            #[\Override]
            public function getRedactedConnectionString(): string
            {
                return \sprintf(
                    'host=127.0.0.1 port=%d dbname=app_test user=app_user '
                    . 'password=*** sslmode=disable connect_timeout=1',
                    $this->port
                );
            }

            #[\Override]
            public function getStatementTimeoutMs(): ?int
            {
                return null;
            }
        };
    }

    public function testIsConnectedLogsRedactedDsnOnFailure(): void
    {
        /** @var list<array{level: string, message: string, context: array<string, mixed>}> $records */
        $records = [];
        $logger = new class ($records) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string, context: array<string, mixed>}> $records
             */
            public function __construct(private array &$records)
            {
            }

            /**
             * @param mixed $level
             * @param string|\Stringable $message
             * @param array<string, mixed> $context
             */
            #[\Override]
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => \is_scalar($level) || $level instanceof \Stringable ? (string) $level : '',
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };

        $client = new PostgresClient($this->createFakeConfigProvider('top-secret-pass'), $logger);

        $this->assertFalse($client->isConnected());
        $this->assertCount(1, $records);
        $this->assertSame('error', $records[0]['level']);
        $this->assertStringContainsString('password=***', (string) ($records[0]['context']['dsn'] ?? ''));
        $this->assertStringNotContainsString('top-secret-pass', (string) ($records[0]['context']['dsn'] ?? ''));
    }

    public function testGetPublicErrorRespectsDebugFlag(): void
    {
        $client = new PostgresClient($this->createFakeConfigProvider(), debugErrors: false);
        $this->assertSame('', $client->getError());
        $this->assertFalse($client->isConnected());
        $this->assertNotSame('', $client->getError());
        $this->assertSame('Database operation failed', $client->getPublicError());

        $client->setDebugErrors(true);
        $this->assertSame($client->getError(), $client->getPublicError());
    }

    public function testQuoteIdentifierAndNormalizeParamsWorkOffline(): void
    {
        $client = new PostgresClient($this->createFakeConfigProvider());

        $this->assertSame('"public"."orders"', $client->quoteIdentifier('public.orders'));
        $this->assertSame(['true', 'false', 42, null], $client->normalizeParams([true, false, 42, null]));
    }

    public function testTransactionThrowsPublicErrorWhenDisconnected(): void
    {
        $client = new PostgresClient($this->createFakeConfigProvider(), debugErrors: false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database operation failed');

        $client->transaction(static fn (): int => 1);
    }

    public function testOperationsReturnSafeDefaultsWhenDisconnected(): void
    {
        $client = new PostgresClient($this->createFakeConfigProvider());

        $this->assertSame([], $client->fetchAll('SELECT 1'));
        $this->assertSame([], $client->fetchAllParams('SELECT $1', [1]));
        $this->assertSame(0, $client->insert('users', ['name' => 'Ana']));
        $this->assertFalse($client->update('users', ['name' => 'Ana'], ['id' => 1]));
        $this->assertFalse($client->delete('users', ['id' => 1]));
    }
}
