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
    private const DEFAULT_JSON_MAX_DEPTH = 32;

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

        if ($this->id > 0) {
            $sw = Postgres::update($this->TABLE_NAME, $rowsValues, $this->buildConditions(['id' => $this->id]));
            return $sw ? $this->find($this->id) : ['error' => Postgres::getPublicError()];
        }

        $idProcess = Postgres::insert($this->TABLE_NAME, $rowsValues);
        if ($idProcess === 0) {
            return ['error' => Postgres::getPublicError()];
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

        if ($id > 0) {
            $sw = Postgres::update($this->TABLE_NAME, $rowsValues, $this->buildConditions([$columnName => $id]));
            return $sw ? $this->find($id, $columnName) : ['error' => Postgres::getPublicError()];
        }

        $idProcess = Postgres::insert($this->TABLE_NAME, $rowsValues, $columnName);
        return $idProcess !== 0 ? $this->find($idProcess, $columnName) : ['error' => Postgres::getPublicError()];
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

        $sw = Postgres::update($this->TABLE_NAME, $filteredSet, $this->buildConditions($whereValues));
        return $sw ? $this->find($findValueId, $findColumnName) : ['error' => Postgres::getPublicError()];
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

        return Postgres::update($this->TABLE_NAME, $filteredSet, $this->buildConditions($whereValues));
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
        $this->assertAllowedColumn($column);
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = Postgres::quoteIdentifier($column);
        $softDeleteClause = $this->SOFT_DELETE ? ' AND "soft_delete" IS FALSE' : '';

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL%s;', $quotedTable, $quotedColumn, $softDeleteClause);
            $rows = Postgres::fetchAll($query);
            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1%s;', $quotedTable, $quotedColumn, $softDeleteClause);
        $rows = Postgres::fetchAllParams($query, [$value]);
        return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function findAndDeleted(mixed $value, string $column = 'id'): array
    {
        $this->assertAllowedColumn($column);
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $quotedColumn = Postgres::quoteIdentifier($column);

        if ($value === null) {
            $query = \sprintf('SELECT * FROM %s WHERE %s IS NULL;', $quotedTable, $quotedColumn);
            $rows = Postgres::fetchAll($query);
            return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
        }

        $query = \sprintf('SELECT * FROM %s WHERE %s = $1;', $quotedTable, $quotedColumn);
        $rows = Postgres::fetchAllParams($query, [$value]);
        return isset($rows[0]) ? $this->stripHiddenColumns($rows[0]) : [];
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

        $rows = Postgres::fetchAll($query);
        return $this->HIDDEN_COLUMNS === []
            ? $rows
            : \array_map(fn (array $row): array => $this->stripHiddenColumns($row), $rows);
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    public function findAllAndDeleted(): array
    {
        $quotedTable = Postgres::quoteIdentifier($this->TABLE_NAME);
        $orderBy = $this->buildOrderByClause($this->ORDER_BY_COLUMNS);
        $query = \sprintf('SELECT * FROM %s ORDER BY %s;', $quotedTable, $orderBy);
        $rows = Postgres::fetchAll($query);
        return $this->HIDDEN_COLUMNS === []
            ? $rows
            : \array_map(fn (array $row): array => $this->stripHiddenColumns($row), $rows);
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

            $this->assertAllowedColumn($matches[1]);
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
        $newValues = [];

        foreach ($attributes as $key => $options) {
            $dataType = $options['datatype'] ?? DataType::STRING;
            $defaultValue = $options['default'] ?? null;
            $nullable = (bool) ($options['nullable'] ?? false);
            $maxLength = isset($options['max_length']) ? (int) $options['max_length'] : null;
            $maxDepth = \max(1, \min((int) ($options['max_depth'] ?? self::DEFAULT_JSON_MAX_DEPTH), 512));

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
                DataType::STRING => self::applyMaxLength(
                    self::stripNulBytes(\trim(\is_string($rawValue) ? $rawValue : self::toScalarString($defaultValue))),
                    $maxLength
                ),
                DataType::STRING_UPPER => self::applyMaxLength(
                    self::stripNulBytes(
                        \strtoupper(\trim(\is_string($rawValue) ? $rawValue : self::toScalarString($defaultValue)))
                    ),
                    $maxLength
                ),
                DataType::UTF8 => self::applyMaxLength(self::toUtf8String($rawValue, $defaultValue), $maxLength),
                DataType::UTF8_UPPER => self::applyMaxLength(
                    \mb_strtoupper(self::toUtf8String($rawValue, $defaultValue), 'UTF-8'),
                    $maxLength
                ),
                DataType::DATE => self::extractDate($rawValue, $defaultValue, 'Y-m-d', $nullable),
                DataType::DATETIME => self::extractDate($rawValue, $defaultValue, 'Y-m-d H:i:s', $nullable),
                DataType::ARRAY => self::extractArray($rawValue, $defaultValue, $maxDepth),
                DataType::JSON => self::extractJson($rawValue, $defaultValue, $maxDepth),
                DataType::OBJECT => self::extractObject($rawValue, $defaultValue, $maxDepth),
                default => self::applyMaxLength(self::stripNulBytes(self::toScalarString($rawValue)), $maxLength),
            };
        }

        return $newValues;
    }

    private static function stripNulBytes(string $value): string
    {
        return \str_replace("\0", '', $value);
    }

    private static function applyMaxLength(string $value, ?int $maxLength): string
    {
        if ($maxLength === null || $maxLength <= 0) {
            return $value;
        }

        return \mb_substr($value, 0, $maxLength, 'UTF-8');
    }

    private static function toScalarString(mixed $value): string
    {
        return (\is_scalar($value) || $value instanceof \Stringable) ? (string) $value : '';
    }

    private static function toUtf8String(mixed $value, mixed $defaultValue): string
    {
        $source = \is_string($value) ? $value : self::toScalarString($defaultValue);
        $trimmed = \trim(self::stripNulBytes($source));
        $encoding = \mb_detect_encoding($trimmed, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);

        $converted = \mb_convert_encoding($trimmed, 'UTF-8', $encoding !== false ? $encoding : 'UTF-8');
        return $converted !== false ? $converted : $trimmed;
    }

    private static function parseStrictDate(string $value, string $targetFormat): ?string
    {
        $formats = $targetFormat === 'Y-m-d'
            ? ['!Y-m-d']
            : ['!Y-m-d H:i:s', '!Y-m-d\TH:i:s', '!Y-m-d\TH:i:sP', '!Y-m-d\TH:i:s.uP'];

        foreach ($formats as $format) {
            $dt = \DateTimeImmutable::createFromFormat($format, $value);
            if ($dt === false) {
                continue;
            }

            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                return $dt->format($targetFormat);
            }
        }

        return null;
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
            $parsed = self::parseStrictDate(\trim($rawValue), $format);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        if ($defaultValue instanceof \DateTimeInterface) {
            return $defaultValue->format($format);
        }

        if (\is_string($defaultValue) && \trim($defaultValue) !== '') {
            $parsedDefault = self::parseStrictDate(\trim($defaultValue), $format);
            if ($parsedDefault !== null) {
                return $parsedDefault;
            }
        }

        return $nullable ? null : '';
    }

    /**
     * @param int<1, 512> $maxDepth
     * @return array<int|string, mixed>
     */
    private static function extractArray(mixed $rawValue, mixed $defaultValue, int $maxDepth): array
    {
        if (\is_array($rawValue)) {
            return $rawValue;
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $decoded = \json_decode($rawValue, true, $maxDepth);
            if (\json_last_error() === JSON_ERROR_NONE && \is_array($decoded)) {
                return $decoded;
            }
        }

        return \is_array($defaultValue) ? $defaultValue : [];
    }

    /**
     * @param int<1, 512> $maxDepth
     */
    private static function extractJson(mixed $rawValue, mixed $defaultValue, int $maxDepth): string
    {
        if (\is_array($rawValue) || \is_object($rawValue)) {
            try {
                return \json_encode($rawValue, JSON_THROW_ON_ERROR, $maxDepth);
            } catch (\JsonException) {
                // Fall back to default value.
            }
        } elseif (\is_string($rawValue) && \json_validate($rawValue, $maxDepth)) {
            return \trim($rawValue);
        }

        if (\is_array($defaultValue) || \is_object($defaultValue)) {
            try {
                return \json_encode($defaultValue, JSON_THROW_ON_ERROR, $maxDepth);
            } catch (\JsonException) {
                return '{}';
            }
        }

        if (\is_string($defaultValue) && \json_validate($defaultValue, $maxDepth)) {
            return \trim($defaultValue);
        }

        return '{}';
    }

    /**
     * @param int<1, 512> $maxDepth
     */
    private static function extractObject(mixed $rawValue, mixed $defaultValue, int $maxDepth): object
    {
        if (\is_object($rawValue)) {
            return $rawValue;
        }

        if (\is_array($rawValue)) {
            return (object) $rawValue;
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $decoded = \json_decode($rawValue, false, $maxDepth);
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
