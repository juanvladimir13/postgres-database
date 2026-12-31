<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Models;

use PGDatabase\Contracts\DatabaseClient;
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

    protected int $id = 0;

    public function setDatabaseClient(DatabaseClient $databaseClient): void
    {
        $this->databaseClient = $databaseClient;
    }

    protected function db(): DatabaseClient
    {
        return $this->databaseClient ?? Postgres::client();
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
            $sw = $db->update($this->TABLE_NAME, $rowsValues, $this->buildConditions(['id' => $this->id]));
            return $sw ? $this->find($this->id) : ['error' => $db->getPublicError()];
        }

        $idProcess = $db->insert($this->TABLE_NAME, $rowsValues);
        if ($idProcess === 0) {
            return ['error' => $db->getPublicError()];
        }

        $this->id = $idProcess;
        return $this->find($idProcess);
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
            $sw = $db->update($this->TABLE_NAME, $rowsValues, $this->buildConditions([$columnName => $id]));
            return $sw ? $this->find($id, $columnName) : ['error' => $db->getPublicError()];
        }

        $idProcess = $db->insert($this->TABLE_NAME, $rowsValues, $columnName);
        return $idProcess !== 0 ? $this->find($idProcess, $columnName) : ['error' => $db->getPublicError()];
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
        $sw = $db->update($this->TABLE_NAME, $filteredSet, $this->buildConditions($whereValues));
        return $sw ? $this->find($findValueId, $findColumnName) : ['error' => $db->getPublicError()];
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

        return $this->db()->update($this->TABLE_NAME, $filteredSet, $this->buildConditions($whereValues));
    }

    public function restore(int $id): bool
    {
        if (!$this->SOFT_DELETE) {
            return false;
        }

        return $this->db()->update($this->TABLE_NAME, ['soft_delete' => false], ['id' => $id, 'soft_delete' => true]);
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

        return $this->db()->update($this->TABLE_NAME, ['editable' => true], $conditions);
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

        return $this->db()->update($this->TABLE_NAME, ['editable' => false], $conditions);
    }

    public function delete(int $id): bool
    {
        $conditions = $this->buildConditions(['id' => $id]);

        return $this->SOFT_DELETE
            ? $this->db()->update($this->TABLE_NAME, ['soft_delete' => true], $conditions)
            : $this->db()->delete($this->TABLE_NAME, $conditions);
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
            $rows = $db->fetchAll($query);
            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1%s;', $quotedTable, $quotedColumn, $softDeleteClause);
        $rows = $db->fetchAllParams($query, [$value]);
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
            $rows = $db->fetchAll($query);
            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1;', $quotedTable, $quotedColumn);
        $rows = $db->fetchAllParams($query, [$value]);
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

        $rows = $db->fetchAll($query);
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
        $rows = $db->fetchAll($query);
        return $this->HIDDEN_COLUMNS === []
            ? $rows
            : \array_map(fn (array $row): array => $this->stripHiddenColumns($row), $rows);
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
