<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Contracts\DatabaseClient;
use PGDatabase\Models\DataType;
use PGDatabase\Models\Model;
use PGDatabase\Sql\PostgresIdentifier;
use PHPUnit\Framework\TestCase;

final class ModelDependencyInjectionTest extends TestCase
{
    private string $logDir = '';

    protected function setUp(): void
    {
        $this->logDir = \sys_get_temp_dir() . '/pg_model_di_test_' . \uniqid('', true);
        \putenv('LOG_DIR=' . $this->logDir);
        \putenv('LOG_TRANSACTIONS_ENABLED=true');
    }

    protected function tearDown(): void
    {
        \putenv('LOG_DIR');
        \putenv('LOG_TRANSACTIONS_ENABLED');
        $this->removeDirectory($this->logDir);
    }

    private function removeDirectory(string $path): void
    {
        if (\is_file($path)) {
            \unlink($path);
            return;
        }

        if (!\is_dir($path)) {
            return;
        }

        $items = \scandir($path);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->removeDirectory($path . DIRECTORY_SEPARATOR . $item);
            }
        }

        \rmdir($path);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readLoggedEntries(): array
    {
        $files = \glob($this->logDir . '/*.log');
        if ($files === false || $files === []) {
            return [];
        }

        $lines = \file($files[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $entries = [];
        foreach ($lines as $line) {
            $decoded = \json_decode($line, true);
            if (\is_array($decoded)) {
                $entries[] = $decoded;
            }
        }

        return $entries;
    }

    private function createModel(DatabaseClient $db): Model
    {
        $model = new class extends Model {
            protected string $TABLE_NAME = 'orders';
            protected string $ORDER_BY_COLUMNS = 'id DESC';
            protected bool $EDITABLE = true;
            protected bool $SOFT_DELETE = true;
            /** @var list<string> */
            protected array $GUARDED_COLUMNS = ['id', 'soft_delete', 'editable'];
            /** @var list<string> */
            protected array $HIDDEN_COLUMNS = ['api_token_hash'];
            /** @var list<string> */
            protected array $ALLOWED_COLUMNS = ['customer_email', 'total'];

            /**
             * @param array<string, mixed> $request
             */
            #[\Override]
            public function setRequest(array $request): void
            {
                $this->id = (int) ($request['id'] ?? 0);
                $this->setValues(self::extractDataValues([
                    'customer_email' => ['datatype' => DataType::STRING],
                    'total' => ['datatype' => DataType::FLOAT],
                ], $request));
            }

            /**
             * @return array<string, mixed>
             */
            #[\Override]
            public function getData(): array
            {
                return $this->getValues();
            }
        };

        $model->setDatabaseClient($db);
        return $model;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function createFakeDb(array &$state): DatabaseClient
    {
        return new class ($state) implements DatabaseClient {
            /**
             * @param array<string, mixed> $state
             */
            public function __construct(private array &$state)
            {
            }

            #[\Override]
            public function isConnected(): bool
            {
                return true;
            }

            #[\Override]
            public function quoteIdentifier(string $identifier): string
            {
                return PostgresIdentifier::quote($identifier);
            }

            /**
             * @param array<int, mixed> $params
             * @return array<int, mixed>
             */
            #[\Override]
            public function normalizeParams(array $params): array
            {
                return PostgresIdentifier::normalizeParams($params);
            }

            /**
             * @return array<int, array<int|string, mixed>>
             */
            #[\Override]
            public function fetchAll(string $query, int $resultType = PGSQL_ASSOC): array
            {
                return $this->state['rows'] ?? [];
            }

            /**
             * @param array<int, mixed> $params
             * @return array<int, array<int|string, mixed>>
             */
            #[\Override]
            public function fetchAllParams(string $query, array $params = [], int $resultType = PGSQL_ASSOC): array
            {
                return $this->state['rows'] ?? [];
            }

            /**
             * @param array<string, mixed> $dataAssocArray
             */
            #[\Override]
            public function insert(string $tableName, array $dataAssocArray, string $pk = 'id'): int
            {
                $this->state['calls'][] = ['method' => 'insert', 'table' => $tableName, 'data' => $dataAssocArray];
                return (int) ($this->state['insert_id'] ?? 1);
            }

            /**
             * @param array<string, mixed> $dataAssocArray
             * @param array<string, mixed> $conditionAssocArray
             */
            #[\Override]
            public function update(string $tableName, array $dataAssocArray, array $conditionAssocArray): bool
            {
                $this->state['calls'][] = [
                    'method' => 'update',
                    'table' => $tableName,
                    'data' => $dataAssocArray,
                    'where' => $conditionAssocArray,
                ];
                return (bool) ($this->state['update_result'] ?? true);
            }

            /**
             * @param array<string, mixed> $dataAssocArray
             */
            #[\Override]
            public function delete(string $tableName, array $dataAssocArray): bool
            {
                $this->state['calls'][] = ['method' => 'delete', 'table' => $tableName, 'where' => $dataAssocArray];
                return true;
            }

            #[\Override]
            public function beginTransaction(): bool
            {
                return true;
            }

            #[\Override]
            public function commit(): bool
            {
                return true;
            }

            #[\Override]
            public function rollback(): bool
            {
                return true;
            }

            /**
             * @template T
             * @param callable(): T $callback
             * @return T
             */
            #[\Override]
            public function transaction(callable $callback): mixed
            {
                return $callback();
            }

            #[\Override]
            public function close(): void
            {
            }

            #[\Override]
            public function getError(): string
            {
                return (string) ($this->state['error'] ?? '');
            }

            #[\Override]
            public function getPublicError(): string
            {
                return (string) ($this->state['public_error'] ?? 'Database operation failed');
            }
        };
    }

    public function testSaveInsertsThenUpdatesAndFiltersGuardedColumns(): void
    {
        $state = [
            'insert_id' => 7,
            'rows' => [['id' => 7, 'customer_email' => 'a@b.com', 'total' => 50.0, 'api_token_hash' => 'secret']],
            'calls' => [],
        ];
        $model = $this->createModel($this->createFakeDb($state));

        $model->setValues([
            'id' => 999,
            'soft_delete' => true,
            'editable' => false,
            'customer_email' => 'a@b.com',
            'total' => 50.0,
        ]);

        $inserted = $model->save();
        $this->assertSame(7, $inserted['id']);
        $this->assertArrayNotHasKey('api_token_hash', $inserted);
        $this->assertSame('insert', $state['calls'][0]['method']);
        $this->assertSame(['customer_email' => 'a@b.com', 'total' => 50.0], $state['calls'][0]['data']);

        $model->save();
        $this->assertSame('update', $state['calls'][1]['method']);
        $this->assertSame(
            ['id' => 7, 'soft_delete' => false, 'editable' => true],
            $state['calls'][1]['where']
        );
    }

    public function testFindStripsHiddenColumnsAndRejectsDisallowedColumn(): void
    {
        $state = [
            'rows' => [['id' => 1, 'customer_email' => 'a@b.com', 'api_token_hash' => 'hidden']],
        ];
        $model = $this->createModel($this->createFakeDb($state));

        $found = $model->find('a@b.com', 'customer_email');
        $this->assertSame(['id' => 1, 'customer_email' => 'a@b.com'], $found);

        $this->expectException(\InvalidArgumentException::class);
        $model->find('x', 'api_token_hash');
    }

    public function testDeleteUsesSoftDeleteUpdateAndRestoreReversesIt(): void
    {
        $state = ['calls' => []];
        $model = $this->createModel($this->createFakeDb($state));

        $this->assertTrue($model->delete(5));
        $this->assertSame('update', $state['calls'][0]['method']);
        $this->assertSame(['soft_delete' => true], $state['calls'][0]['data']);
        $this->assertSame(
            ['id' => 5, 'soft_delete' => false, 'editable' => true],
            $state['calls'][0]['where']
        );

        $this->assertTrue($model->restore(5));
        $this->assertSame(['soft_delete' => false], $state['calls'][1]['data']);
        $this->assertSame(['id' => 5, 'soft_delete' => true], $state['calls'][1]['where']);
    }

    public function testSaveReturnsInjectedClientPublicErrorOnFailure(): void
    {
        $state = ['insert_id' => 0, 'public_error' => 'Custom safe error', 'calls' => []];
        $model = $this->createModel($this->createFakeDb($state));
        $model->setValues(['customer_email' => 'a@b.com', 'total' => 10.0]);

        $this->assertSame(['error' => 'Custom safe error'], $model->save());
    }

    public function testCrudAndQueryOperationsWriteRedactedNdjsonLogs(): void
    {
        $state = [
            'insert_id' => 3,
            'rows' => [['id' => 3, 'customer_email' => 'a@b.com', 'total' => 25.0]],
            'calls' => [],
        ];
        $model = $this->createModel($this->createFakeDb($state));
        $model->setValues([
            'customer_email' => 'a@b.com',
            'total' => 25.0,
            'api_token' => 'sk_live_secret_value',
        ]);

        $model->save();
        $model->find(3);
        $model->delete(3);
        $model->restore(3);

        $entries = $this->readLoggedEntries();
        $queryEntries = \array_values(\array_filter(
            $entries,
            static fn (array $entry): bool => ($entry['event'] ?? '') === 'transaction.query'
        ));

        $this->assertCount(5, $queryEntries);
        $this->assertSame('model.save.insert', $queryEntries[0]['process']);
        $this->assertSame('INSERT', $queryEntries[0]['operation']['type']);
        $this->assertSame('[REDACTED]', $queryEntries[0]['operation']['params']['api_token']);
        $this->assertSame('model.save.insert', $queryEntries[1]['process']);
        $this->assertSame('SELECT', $queryEntries[1]['operation']['type']);
        $this->assertSame('model.find', $queryEntries[2]['process']);
        $this->assertSame('model.delete', $queryEntries[3]['process']);
        $this->assertSame('model.restore', $queryEntries[4]['process']);
    }

    public function testFailedWriteLogsRollbackAndZeroAffectedRowsReturnsAccurateError(): void
    {
        $state = ['update_result' => false, 'error' => '', 'calls' => []];
        $model = $this->createModel($this->createFakeDb($state));
        $model->setRequest(['id' => 99, 'customer_email' => 'a@b.com', 'total' => 10.0]);

        $result = $model->save();
        $this->assertSame(['error' => 'Record not found or not editable'], $result);

        $entries = $this->readLoggedEntries();
        $last = $entries[\count($entries) - 1];
        $this->assertSame('transaction.rolled_back', $last['event']);
        $this->assertSame('ROLLED_BACK', $last['status']);
    }

    public function testFailedSelectLogsSuccessFalse(): void
    {
        $state = ['rows' => [], 'error' => 'connection reset', 'calls' => []];
        $model = $this->createModel($this->createFakeDb($state));

        $this->assertSame([], $model->find(1));

        $entries = $this->readLoggedEntries();
        $queryEntries = \array_values(\array_filter(
            $entries,
            static fn (array $entry): bool => ($entry['event'] ?? '') === 'transaction.query'
        ));
        $this->assertFalse($queryEntries[0]['operation']['success']);
        $last = $entries[\count($entries) - 1];
        $this->assertSame('transaction.rolled_back', $last['event']);
    }

    public function testLoggerIsStrictlyPrivateAndInaccessibleExternally(): void
    {
        $reflection = new \ReflectionClass(Model::class);

        $this->assertTrue($reflection->getProperty('transactionLogger')->isPrivate());
        $this->assertTrue($reflection->getMethod('logger')->isPrivate());
        $this->assertTrue($reflection->getMethod('executeLogged')->isPrivate());
        $this->assertTrue($reflection->getMethod('fetchSingle')->isPrivate());

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_PROTECTED) as $method) {
            $this->assertStringNotContainsStringIgnoringCase('logger', $method->getName());
        }
    }
}
