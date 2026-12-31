<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Models;

use PGDatabase\Contracts\DatabaseClient;
use PGDatabase\Logging\DefaultDataRedactor;
use PGDatabase\Logging\FileLogWriter;
use PGDatabase\Logging\TransactionContextRegistry;
use PGDatabase\Logging\TransactionLoggerService;
use PGDatabase\Postgres;

abstract class Model
{
    protected string $TABLE_NAME = '';
    protected string $ORDER_BY_COLUMNS = 'id';
    protected bool $EDITABLE = false;
    protected bool $SOFT_DELETE = false;
    /** @var list<string> */
    protected array $GUARDED_COLUMNS = ['id', 'soft_delete', 'editable'];
    /** @var list<string> */
    protected array $HIDDEN_COLUMNS = [];
    /** @var list<string> */
    protected array $ALLOWED_COLUMNS = [];
    /** @var array<string, mixed> */
    private array $values = [];
    private ?DatabaseClient $databaseClient = null;
    private ?TransactionLoggerService $transactionLogger = null;

    protected int $id = 0;

    public function setDatabaseClient(DatabaseClient $databaseClient): void
    {
        $this->databaseClient = $databaseClient;
    }

    protected function db(): DatabaseClient
    {
        return $this->databaseClient ?? Postgres::client();
    }

    private function logger(): TransactionLoggerService
    {
        if (!$this->transactionLogger instanceof TransactionLoggerService) {
            $redactor = new DefaultDataRedactor();
            $this->transactionLogger = new TransactionLoggerService(
                new FileLogWriter($redactor),
                $redactor,
                new TransactionContextRegistry()
            );
        }

        return $this->transactionLogger;
    }

    /**
     * @template T
     * @param array<mixed> $params
     * @param callable(): T $operation
     * @param callable(T): array{success: bool, affected_rows: int} $outcomeResolver
     * @return T
     */
    private function executeLogged(
        string $process,
        string $sql,
        array $params,
        callable $operation,
        callable $outcomeResolver
    ): mixed {
        $logger = $this->logger();
        $context = $logger->start($process, ['table' => $this->TABLE_NAME]);
        $txId = $context->getTransactionId();
        $start = \hrtime(true);

        try {
            $result = $operation();
        } catch (\Throwable $e) {
            $logger->fail($e, $txId, rolledBack: false);
            throw $e;
        }

        $durationMs = (\hrtime(true) - $start) / 1_000_000;
        $outcome = $outcomeResolver($result);

        $logger->recordQuery(
            sql: $sql,
            params: $params,
            durationMs: $durationMs,
            affectedRows: $outcome['affected_rows'],
            success: $outcome['success'],
            transactionId: $txId
        );
        $logger->commit($txId);

        return $result;
    }

    /**
     * @param array<string, mixed> $request
     */
    abstract public function setRequest(array $request): void;

    /**
     * @return array<string, mixed>
     */
    abstract public function getData(): array;

    /**
     * @return array<string, mixed>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function setValues(array $values): void
    {
        $this->values = $values;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function filterGuardedColumns(array $values): array
    {
        if ($this->GUARDED_COLUMNS === []) {
            return $values;
        }

        return \array_diff_key($values, \array_flip($this->GUARDED_COLUMNS));
    }

    /**
     * @param array<int|string, mixed> $row
     * @return array<int|string, mixed>
     */
    private function stripHiddenColumns(array $row): array
    {
        if ($this->HIDDEN_COLUMNS === [] || $row === []) {
            return $row;
        }

        return \array_diff_key($row, \array_flip($this->HIDDEN_COLUMNS));
    }

    private function assertAllowedColumn(string $column): void
    {
        if ($this->ALLOWED_COLUMNS === [] || $column === 'id') {
            return;
        }

        if (!\in_array($column, $this->ALLOWED_COLUMNS, true)) {
            throw new \InvalidArgumentException(\sprintf('Column "%s" is not allowed.', $column));
        }
    }

    /**
     * @param array<string, mixed> $conditions
     * @return array<string, mixed>
     */
    private function buildConditions(array $conditions = []): array
    {
        if ($this->SOFT_DELETE) {
            $conditions['soft_delete'] = false;
        }

        if ($this->EDITABLE) {
            $conditions['editable'] = true;
        }

        return $conditions;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function save(): array
    {
        $rowsValues = $this->filterGuardedColumns($this->getValues() ?: $this->getData());
        if ($rowsValues === []) {
            return ['error' => 'No values provided'];
        }

        $db = $this->db();

        if ($this->id > 0) {
            $conditions = $this->buildConditions(['id' => $this->id]);
            $sw = $this->executeLogged(
                process: 'model.save.update',
                sql: \sprintf('UPDATE %s SET (...) WHERE (...);', $this->TABLE_NAME),
                params: ['set' => $rowsValues, 'where' => $conditions],
                operation: fn (): bool => $db->update($this->TABLE_NAME, $rowsValues, $conditions),
                outcomeResolver: static fn (bool $ok): array => [
                    'success' => $ok,
                    'affected_rows' => $ok ? 1 : 0,
                ]
            );

            return $sw
                ? $this->fetchSingle($this->id, 'id', includeDeleted: false)
                : ['error' => $db->getPublicError()];
        }

        $idProcess = $this->executeLogged(
            process: 'model.save.insert',
            sql: \sprintf('INSERT INTO %s (...) VALUES (...) RETURNING id;', $this->TABLE_NAME),
            params: $rowsValues,
            operation: fn (): int => $db->insert($this->TABLE_NAME, $rowsValues),
            outcomeResolver: static fn (int $insertedId): array => [
                'success' => $insertedId > 0,
                'affected_rows' => $insertedId > 0 ? 1 : 0,
            ]
        );
        if ($idProcess === 0) {
            return ['error' => $db->getPublicError()];
        }

        $this->id = $idProcess;
        return $this->fetchSingle($idProcess, 'id', includeDeleted: false);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<int|string, mixed>
     */
    public function saveById(int $id, string $columnName, array $values = []): array
    {
        $this->assertAllowedColumn($columnName);
        $rowsValues = $this->filterGuardedColumns($values ?: $this->getData());
        if ($rowsValues === []) {
            return ['error' => 'No values provided'];
        }

        $db = $this->db();

        if ($id > 0) {
            $conditions = $this->buildConditions([$columnName => $id]);
            $sw = $this->executeLogged(
                process: 'model.saveById.update',
                sql: \sprintf('UPDATE %s SET (...) WHERE (...);', $this->TABLE_NAME),
                params: ['set' => $rowsValues, 'where' => $conditions],
                operation: fn (): bool => $db->update($this->TABLE_NAME, $rowsValues, $conditions),
                outcomeResolver: static fn (bool $ok): array => [
                    'success' => $ok,
                    'affected_rows' => $ok ? 1 : 0,
                ]
            );

            return $sw
                ? $this->fetchSingle($id, $columnName, includeDeleted: false)
                : ['error' => $db->getPublicError()];
        }

        $idProcess = $this->executeLogged(
            process: 'model.saveById.insert',
            sql: \sprintf('INSERT INTO %s (...) VALUES (...) RETURNING %s;', $this->TABLE_NAME, $columnName),
            params: $rowsValues,
            operation: fn (): int => $db->insert($this->TABLE_NAME, $rowsValues, $columnName),
            outcomeResolver: static fn (int $insertedId): array => [
                'success' => $insertedId !== 0,
                'affected_rows' => $insertedId !== 0 ? 1 : 0,
            ]
        );

        return $idProcess !== 0
            ? $this->fetchSingle($idProcess, $columnName, includeDeleted: false)
            : ['error' => $db->getPublicError()];
    }

    /**
     * @param array<string, mixed> $setValues
     * @param array<string, mixed> $whereValues
     * @return array<int|string, mixed>
     */
    public function updateAndFind(
        array $setValues,
        array $whereValues,
        mixed $findValueId,
        string $findColumnName = 'id'
    ): array {
        $this->assertAllowedColumn($findColumnName);
        $filteredSet = $this->filterGuardedColumns($setValues);
        if ($filteredSet === []) {
            return ['error' => 'No values provided'];
        }

        $db = $this->db();
        $conditions = $this->buildConditions($whereValues);
        $sw = $this->executeLogged(
            process: 'model.updateAndFind',
            sql: \sprintf('UPDATE %s SET (...) WHERE (...);', $this->TABLE_NAME),
            params: ['set' => $filteredSet, 'where' => $conditions],
            operation: fn (): bool => $db->update($this->TABLE_NAME, $filteredSet, $conditions),
            outcomeResolver: static fn (bool $ok): array => [
                'success' => $ok,
                'affected_rows' => $ok ? 1 : 0,
            ]
        );

        return $sw
            ? $this->fetchSingle($findValueId, $findColumnName, includeDeleted: false)
            : ['error' => $db->getPublicError()];
    }

    /**
     * @param array<string, mixed> $setValues
     * @param array<string, mixed> $whereValues
     */
    public function update(array $setValues, array $whereValues): bool
    {
        $filteredSet = $this->filterGuardedColumns($setValues);
        if ($filteredSet === []) {
            return false;
        }

        $db = $this->db();
        $conditions = $this->buildConditions($whereValues);

        return $this->executeLogged(
            process: 'model.update',
            sql: \sprintf('UPDATE %s SET (...) WHERE (...);', $this->TABLE_NAME),
            params: ['set' => $filteredSet, 'where' => $conditions],
            operation: fn (): bool => $db->update($this->TABLE_NAME, $filteredSet, $conditions),
            outcomeResolver: static fn (bool $ok): array => [
                'success' => $ok,
                'affected_rows' => $ok ? 1 : 0,
            ]
        );
    }

    public function restore(int $id): bool
    {
        if (!$this->SOFT_DELETE) {
            return false;
        }

        $db = $this->db();
        $set = ['soft_delete' => false];
        $where = ['id' => $id, 'soft_delete' => true];

        return $this->executeLogged(
            process: 'model.restore',
            sql: \sprintf('UPDATE %s SET "soft_delete" = false WHERE (...);', $this->TABLE_NAME),
            params: ['set' => $set, 'where' => $where],
            operation: fn (): bool => $db->update($this->TABLE_NAME, $set, $where),
            outcomeResolver: static fn (bool $ok): array => [
                'success' => $ok,
                'affected_rows' => $ok ? 1 : 0,
            ]
        );
    }

    public function onEditable(int $id): bool
    {
        if (!$this->EDITABLE) {
            return false;
        }

        $conditions = ['id' => $id, 'editable' => false];
        if ($this->SOFT_DELETE) {
            $conditions['soft_delete'] = false;
        }

        $db = $this->db();
        $set = ['editable' => true];

        return $this->executeLogged(
            process: 'model.onEditable',
            sql: \sprintf('UPDATE %s SET "editable" = true WHERE (...);', $this->TABLE_NAME),
            params: ['set' => $set, 'where' => $conditions],
            operation: fn (): bool => $db->update($this->TABLE_NAME, $set, $conditions),
            outcomeResolver: static fn (bool $ok): array => [
                'success' => $ok,
                'affected_rows' => $ok ? 1 : 0,
            ]
        );
    }

    public function offEditable(int $id): bool
    {
        if (!$this->EDITABLE) {
            return false;
        }

        $conditions = ['id' => $id, 'editable' => true];
        if ($this->SOFT_DELETE) {
            $conditions['soft_delete'] = false;
        }

        $db = $this->db();
        $set = ['editable' => false];

        return $this->executeLogged(
            process: 'model.offEditable',
            sql: \sprintf('UPDATE %s SET "editable" = false WHERE (...);', $this->TABLE_NAME),
            params: ['set' => $set, 'where' => $conditions],
            operation: fn (): bool => $db->update($this->TABLE_NAME, $set, $conditions),
            outcomeResolver: static fn (bool $ok): array => [
                'success' => $ok,
                'affected_rows' => $ok ? 1 : 0,
            ]
        );
    }

    public function delete(int $id): bool
    {
        $conditions = $this->buildConditions(['id' => $id]);
        $db = $this->db();

        if ($this->SOFT_DELETE) {
            $set = ['soft_delete' => true];

            return $this->executeLogged(
                process: 'model.delete',
                sql: \sprintf('UPDATE %s SET "soft_delete" = true WHERE (...);', $this->TABLE_NAME),
                params: ['set' => $set, 'where' => $conditions],
                operation: fn (): bool => $db->update($this->TABLE_NAME, $set, $conditions),
                outcomeResolver: static fn (bool $ok): array => [
                    'success' => $ok,
                    'affected_rows' => $ok ? 1 : 0,
                ]
            );
        }

        return $this->executeLogged(
            process: 'model.delete',
            sql: \sprintf('DELETE FROM %s WHERE (...);', $this->TABLE_NAME),
            params: $conditions,
            operation: fn (): bool => $db->delete($this->TABLE_NAME, $conditions),
            outcomeResolver: static fn (bool $ok): array => [
                'success' => $ok,
                'affected_rows' => $ok ? 1 : 0,
            ]
        );
    }

    /**
     * @return array<int|string, mixed>
     */
    public function find(mixed $value, string $column = 'id'): array
    {
        $this->assertAllowedColumn($column);
        $db = $this->db();
        $quotedTable = $db->quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = $db->quoteIdentifier($column);
        $softDeleteClause = $this->SOFT_DELETE ? ' AND "soft_delete" IS FALSE' : '';

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL%s;', $quotedTable, $quotedColumn, $softDeleteClause);
            $rows = $this->executeLogged(
                process: 'model.find',
                sql: $query,
                params: [],
                operation: static fn (): array => $db->fetchAll($query),
                outcomeResolver: static fn (array $result): array => [
                    'success' => true,
                    'affected_rows' => \count($result),
                ]
            );

            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1%s;', $quotedTable, $quotedColumn, $softDeleteClause);
        $rows = $this->executeLogged(
            process: 'model.find',
            sql: $query,
            params: [$column => $value],
            operation: static fn (): array => $db->fetchAllParams($query, [$value]),
            outcomeResolver: static fn (array $result): array => [
                'success' => true,
                'affected_rows' => \count($result),
            ]
        );

        return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function findAndDeleted(mixed $value, string $column = 'id'): array
    {
        $this->assertAllowedColumn($column);
        $db = $this->db();
        $quotedTable = $db->quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = $db->quoteIdentifier($column);

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL;', $quotedTable, $quotedColumn);
            $rows = $this->executeLogged(
                process: 'model.findAndDeleted',
                sql: $query,
                params: [],
                operation: static fn (): array => $db->fetchAll($query),
                outcomeResolver: static fn (array $result): array => [
                    'success' => true,
                    'affected_rows' => \count($result),
                ]
            );

            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1;', $quotedTable, $quotedColumn);
        $rows = $this->executeLogged(
            process: 'model.findAndDeleted',
            sql: $query,
            params: [$column => $value],
            operation: static fn (): array => $db->fetchAllParams($query, [$value]),
            outcomeResolver: static fn (array $result): array => [
                'success' => true,
                'affected_rows' => \count($result),
            ]
        );

        return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    public function findAll(): array
    {
        $db = $this->db();
        $quotedTable = $db->quoteIdentifier($this->TABLE_NAME);
        $orderBy = $this->buildOrderByClause($this->ORDER_BY_COLUMNS);

        $query = $this->SOFT_DELETE
            ? \sprintf('SELECT * FROM %s WHERE "soft_delete" IS FALSE ORDER BY %s;', $quotedTable, $orderBy)
            : \sprintf('SELECT * FROM %s ORDER BY %s;', $quotedTable, $orderBy);

        $rows = $this->executeLogged(
            process: 'model.findAll',
            sql: $query,
            params: [],
            operation: static fn (): array => $db->fetchAll($query),
            outcomeResolver: static fn (array $result): array => [
                'success' => true,
                'affected_rows' => \count($result),
            ]
        );

        return $this->HIDDEN_COLUMNS === []
            ? $rows
            : \array_map(fn (array $row): array => $this->stripHiddenColumns($row), $rows);
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    public function findAllAndDeleted(): array
    {
        $db = $this->db();
        $quotedTable = $db->quoteIdentifier($this->TABLE_NAME);
        $orderBy = $this->buildOrderByClause($this->ORDER_BY_COLUMNS);
        $query = \sprintf('SELECT * FROM %s ORDER BY %s;', $quotedTable, $orderBy);

        $rows = $this->executeLogged(
            process: 'model.findAllAndDeleted',
            sql: $query,
            params: [],
            operation: static fn (): array => $db->fetchAll($query),
            outcomeResolver: static fn (array $result): array => [
                'success' => true,
                'affected_rows' => \count($result),
            ]
        );

        return $this->HIDDEN_COLUMNS === []
            ? $rows
            : \array_map(fn (array $row): array => $this->stripHiddenColumns($row), $rows);
    }

    /**
     * Internal single-row fetch used after save()/saveById()/updateAndFind()
     * so each public write operation logs a single transaction entry.
     *
     * @return array<int|string, mixed>
     */
    private function fetchSingle(mixed $value, string $column, bool $includeDeleted): array
    {
        $this->assertAllowedColumn($column);
        $db = $this->db();
        $quotedTable = $db->quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = $db->quoteIdentifier($column);
        $softDeleteClause = (!$includeDeleted && $this->SOFT_DELETE) ? ' AND "soft_delete" IS FALSE' : '';

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL%s;', $quotedTable, $quotedColumn, $softDeleteClause);
            $rows = $db->fetchAll($query);
            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1%s;', $quotedTable, $quotedColumn, $softDeleteClause);
        $rows = $db->fetchAllParams($query, [$value]);
        return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
    }

    private function buildOrderByClause(string $orderBy): string
    {
        $parts = \explode(',', $orderBy);
        $clauses = [];
        $pattern = '/^\s*([a-zA-Z_][a-zA-Z0-9_.]*)(?:\s+(ASC|DESC))?(?:\s+NULLS\s+(FIRST|LAST))?\s*$/i';
        $db = $this->db();

        foreach ($parts as $part) {
            if (\preg_match($pattern, $part, $matches) !== 1) {
                throw new \InvalidArgumentException(\sprintf('Invalid ORDER BY clause: "%s".', $part));
            }

            $this->assertAllowedColumn($matches[1]);
            $clause = $db->quoteIdentifier($matches[1]);
            if (isset($matches[2]) && $matches[2] !== '') {
                $clause .= ' ' . \strtoupper($matches[2]);
            }
            if (isset($matches[3])) {
                $clause .= ' NULLS ' . \strtoupper($matches[3]);
            }

            $clauses[] = $clause;
        }

        return \implode(', ', $clauses);
    }

    /**
     * @param array<string, array{
     *     datatype?: string,
     *     default?: mixed,
     *     nullable?: bool,
     *     max_length?: int,
     *     max_depth?: int
     * }> $attributes
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function extractDataValues(array $attributes, array $request): array
    {
        return ValueExtractor::extract($attributes, $request);
    }
}
