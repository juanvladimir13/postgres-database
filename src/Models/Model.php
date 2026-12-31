<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Models;

use PGDatabase\Postgres;

abstract class Model
{
    protected string $TABLE_NAME = '';
    protected string $ORDER_BY_COLUMNS = 'id';
    protected bool $EDITABLE = false;
    protected bool $SOFT_DELETE = false;
    /** @var array<string, mixed> */
    private array $values = [];

    protected int $id = 0;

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
        $rowsValues = $this->getValues() ?: $this->getData();
        if ($rowsValues === []) {
            return ['error' => 'No values provided'];
        }

        if ($this->id > 0) {
            $sw = Postgres::update($this->TABLE_NAME, $rowsValues, $this->buildConditions(['id' => $this->id]));
            return $sw ? $this->find($this->id) : ['error' => Postgres::getError()];
        }

        $idProcess = Postgres::insert($this->TABLE_NAME, $rowsValues);
        if ($idProcess === 0) {
            return ['error' => Postgres::getError()];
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
        $rowsValues = $values ?: $this->getData();
        if ($rowsValues === []) {
            return ['error' => 'No values provided'];
        }

        if ($id > 0) {
            $sw = Postgres::update($this->TABLE_NAME, $rowsValues, $this->buildConditions([$columnName => $id]));
            return $sw ? $this->find($id, $columnName) : ['error' => Postgres::getError()];
        }

        $idProcess = Postgres::insert($this->TABLE_NAME, $rowsValues, $columnName);
        return $idProcess !== 0 ? $this->find($idProcess, $columnName) : ['error' => Postgres::getError()];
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
        $sw = Postgres::update($this->TABLE_NAME, $setValues, $this->buildConditions($whereValues));
        return $sw ? $this->find($findValueId, $findColumnName) : ['error' => Postgres::getError()];
    }

    /**
     * @param array<string, mixed> $setValues
     * @param array<string, mixed> $whereValues
     */
    public function update(array $setValues, array $whereValues): bool
    {
        return Postgres::update($this->TABLE_NAME, $setValues, $this->buildConditions($whereValues));
    }

    public function restore(int $id): bool
    {
        if (!$this->SOFT_DELETE) {
            return false;
        }

        return Postgres::update($this->TABLE_NAME, ['soft_delete' => false], ['id' => $id, 'soft_delete' => true]);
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

        return Postgres::update($this->TABLE_NAME, ['editable' => true], $conditions);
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

        return Postgres::update($this->TABLE_NAME, ['editable' => false], $conditions);
    }

    public function delete(int $id): bool
    {
        $conditions = $this->buildConditions(['id' => $id]);

        return $this->SOFT_DELETE
            ? Postgres::update($this->TABLE_NAME, ['soft_delete' => true], $conditions)
            : Postgres::delete($this->TABLE_NAME, $conditions);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function find(mixed $value, string $column = 'id'): array
    {
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = Postgres::quoteIdentifier($column);
        $softDeleteClause = $this->SOFT_DELETE ? ' AND "soft_delete" IS FALSE' : '';

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL%s;', $quotedTable, $quotedColumn, $softDeleteClause);
            $rows = Postgres::fetchAll($query);
            return $rows[0] ?? [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1%s;', $quotedTable, $quotedColumn, $softDeleteClause);
        $rows = Postgres::fetchAllParams($query, [$value]);
        return $rows[0] ?? [];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function findAndDeleted(mixed $value, string $column = 'id'): array
    {
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = Postgres::quoteIdentifier($column);

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL;', $quotedTable, $quotedColumn);
            $rows = Postgres::fetchAll($query);
            return $rows[0] ?? [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1;', $quotedTable, $quotedColumn);
        $rows = Postgres::fetchAllParams($query, [$value]);
        return $rows[0] ?? [];
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    public function findAll(): array
    {
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $orderBy = $this->buildOrderByClause($this->ORDER_BY_COLUMNS);

        $query = $this->SOFT_DELETE
            ? \sprintf('SELECT * FROM %s WHERE "soft_delete" IS FALSE ORDER BY %s;', $quotedTable, $orderBy)
            : \sprintf('SELECT * FROM %s ORDER BY %s;', $quotedTable, $orderBy);

        return Postgres::fetchAll($query);
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    public function findAllAndDeleted(): array
    {
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $orderBy = $this->buildOrderByClause($this->ORDER_BY_COLUMNS);
        $query = \sprintf('SELECT * FROM %s ORDER BY %s;', $quotedTable, $orderBy);
        return Postgres::fetchAll($query);
    }

    private function buildOrderByClause(string $orderBy): string
    {
        $parts = \explode(',', $orderBy);
        $clauses = [];
        $pattern = '/^\s*([a-zA-Z_][a-zA-Z0-9_.]*)(?:\s+(ASC|DESC))?(?:\s+NULLS\s+(FIRST|LAST))?\s*$/i';

        foreach ($parts as $part) {
            if (\preg_match($pattern, $part, $matches) !== 1) {
                throw new \InvalidArgumentException(\sprintf('Invalid ORDER BY clause: "%s".', $part));
            }

            $clause = Postgres::quoteIdentifier($matches[1]);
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
     * @param array<string, array{datatype?: string, default?: mixed, nullable?: bool}> $attributes
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function extractDataValues(array $attributes, array $request): array
    {
        $newValues = [];

        foreach ($attributes as $key => $options) {
            $dataType = $options['datatype'] ?? DataType::STRING;
            $defaultValue = $options['default'] ?? null;
            $nullable = (bool) ($options['nullable'] ?? false);

            $rawValue = $request[$key] ?? $defaultValue;

            if ($rawValue === null && $nullable) {
                $newValues[$key] = null;
                continue;
            }

            $newValues[$key] = match ($dataType) {
                DataType::INT => \is_numeric($rawValue)
                    ? (int) $rawValue
                    : (\is_numeric($defaultValue) ? (int) $defaultValue : 0),
                DataType::FLOAT => \is_numeric($rawValue)
                    ? (float) $rawValue
                    : (\is_numeric($defaultValue) ? (float) $defaultValue : 0.0),
                DataType::BOOL => ($rawValue === '' && $defaultValue !== null)
                    ? (bool) $defaultValue
                    : (\filter_var($rawValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $defaultValue),
                DataType::STRING => \trim(\is_string($rawValue) ? $rawValue : self::toScalarString($defaultValue)),
                DataType::STRING_UPPER => \strtoupper(
                    \trim(\is_string($rawValue) ? $rawValue : self::toScalarString($defaultValue))
                ),
                DataType::UTF8 => self::toUtf8String($rawValue, $defaultValue),
                DataType::UTF8_UPPER => \mb_strtoupper(self::toUtf8String($rawValue, $defaultValue), 'UTF-8'),
                DataType::DATE => self::extractDate($rawValue, $defaultValue, 'Y-m-d', $nullable),
                DataType::DATETIME => self::extractDate($rawValue, $defaultValue, 'Y-m-d H:i:s', $nullable),
                DataType::ARRAY => self::extractArray($rawValue, $defaultValue),
                DataType::JSON => self::extractJson($rawValue, $defaultValue),
                DataType::OBJECT => self::extractObject($rawValue, $defaultValue),
                default => self::toScalarString($rawValue),
            };
        }

        return $newValues;
    }

    private static function toScalarString(mixed $value): string
    {
        return (\is_scalar($value) || $value instanceof \Stringable) ? (string) $value : '';
    }

    private static function toUtf8String(mixed $value, mixed $defaultValue): string
    {
        $source = \is_string($value) ? $value : self::toScalarString($defaultValue);
        $trimmed = \trim($source);
        $encoding = \mb_detect_encoding($trimmed, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);

        $converted = \mb_convert_encoding($trimmed, 'UTF-8', $encoding !== false ? $encoding : 'UTF-8');
        return $converted !== false ? $converted : $trimmed;
    }

    private static function extractDate(
        mixed $rawValue,
        mixed $defaultValue,
        string $format,
        bool $nullable
    ): ?string {
        if ($rawValue instanceof \DateTimeInterface) {
            return $rawValue->format($format);
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            try {
                return (new \DateTimeImmutable(\trim($rawValue)))->format($format);
            } catch (\Throwable) {
                // Fall back to default value.
            }
        }

        if ($defaultValue instanceof \DateTimeInterface) {
            return $defaultValue->format($format);
        }

        if (\is_string($defaultValue) && \trim($defaultValue) !== '') {
            $trimmedDefault = \trim($defaultValue);
            try {
                return (new \DateTimeImmutable($trimmedDefault))->format($format);
            } catch (\Throwable) {
                return $trimmedDefault;
            }
        }

        return $nullable ? null : '';
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function extractArray(mixed $rawValue, mixed $defaultValue): array
    {
        if (\is_array($rawValue)) {
            return $rawValue;
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $decoded = \json_decode($rawValue, true);
            if (\json_last_error() === JSON_ERROR_NONE && \is_array($decoded)) {
                return $decoded;
            }
        }

        return \is_array($defaultValue) ? $defaultValue : [];
    }

    private static function extractJson(mixed $rawValue, mixed $defaultValue): string
    {
        if (\is_array($rawValue) || \is_object($rawValue)) {
            return \json_encode($rawValue, JSON_THROW_ON_ERROR);
        }

        if (\is_string($rawValue) && \json_validate($rawValue)) {
            return \trim($rawValue);
        }

        if (\is_array($defaultValue) || \is_object($defaultValue)) {
            return \json_encode($defaultValue, JSON_THROW_ON_ERROR);
        }

        if (\is_string($defaultValue) && \json_validate($defaultValue)) {
            return \trim($defaultValue);
        }

        return '{}';
    }

    private static function extractObject(mixed $rawValue, mixed $defaultValue): object
    {
        if (\is_object($rawValue)) {
            return $rawValue;
        }

        if (\is_array($rawValue)) {
            return (object) $rawValue;
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $decoded = \json_decode($rawValue, false);
            if (\json_last_error() === JSON_ERROR_NONE && \is_object($decoded)) {
                return $decoded;
            }
        }

        if (\is_object($defaultValue)) {
            return $defaultValue;
        }

        if (\is_array($defaultValue)) {
            return (object) $defaultValue;
        }

        return new \stdClass();
    }
}
