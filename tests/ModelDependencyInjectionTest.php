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
                return 'raw error';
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
}
