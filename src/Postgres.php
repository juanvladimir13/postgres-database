<?php

/**
 * @author juanvladimir13 <juanvladimir13@gmail.com>
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase;

class Postgres
{
    private \PgSql\Connection|false $connection = false;
    private string $lastConnectionError = '';
    private static ?self $database = null;

    private function __construct()
    {
        $capturedError = '';
        \set_error_handler(static function (int $severity, string $message) use (&$capturedError): bool {
            $capturedError = $message;
            return true;
        });

        try {
            $resource = \pg_connect(Dotenv::connectionStringPg());
        } finally {
            \restore_error_handler();
        }

        if ($resource instanceof \PgSql\Connection) {
            $this->connection = $resource;
            return;
        }

        $this->connection = false;
        $this->lastConnectionError = $capturedError !== '' ? $capturedError : 'Unable to connect to PostgreSQL server';
    }

    private static function getInstance(): self
    {
        if (!self::$database instanceof self) {
            self::$database = new self();
        }

        return self::$database;
    }

    private function getActiveConnection(): ?\PgSql\Connection
    {
        if (!$this->connection instanceof \PgSql\Connection) {
            return null;
        }

        try {
            if (\pg_connection_status($this->connection) === PGSQL_CONNECTION_OK) {
                return $this->connection;
            }
        } catch (\ValueError) {
            // Connection was already closed.
        }

        $this->connection = false;
        return null;
    }

    public static function isConnected(): bool
    {
        return self::getInstance()->getActiveConnection() !== null;
    }

    public static function quoteIdentifier(string $identifier): string
    {
        if ($identifier === '' || \str_contains($identifier, "\0")) {
            throw new \InvalidArgumentException('Identifier cannot be empty or contain NUL bytes.');
        }

        $parts = \explode('.', $identifier);
        $quoted = [];

        foreach ($parts as $part) {
            if ($part === '') {
                throw new \InvalidArgumentException('Identifier contains an empty segment.');
            }

            $quoted[] = '"' . \str_replace('"', '""', $part) . '"';
        }

        return \implode('.', $quoted);
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, mixed>
     */
    public static function normalizeParams(array $params): array
    {
        $normalized = [];

        foreach (\array_values($params) as $value) {
            if (\is_bool($value)) {
                $normalized[] = $value ? 'true' : 'false';
                continue;
            }

            $normalized[] = $value;
        }

        return $normalized;
    }

    /**
     * @param string $query
     * @param int $result_type
     * @return array<int, array<int|string, mixed>>
     */
    public static function fetchAll(string $query, int $result_type = PGSQL_ASSOC): array
    {
        $conn = self::getInstance()->getActiveConnection();
        if ($conn === null) {
            return [];
        }

        $resource = @\pg_query($conn, $query);
        if (!$resource instanceof \PgSql\Result) {
            return [];
        }

        try {
            $rows = \pg_fetch_all($resource, $result_type);
        } finally {
            \pg_free_result($resource);
        }

        return $rows;
    }

    /**
     * @param string $query
     * @param array<int, mixed> $params
     * @param int $result_type
     * @return array<int, array<int|string, mixed>>
     */
    public static function fetchAllParams(string $query, array $params = [], int $result_type = PGSQL_ASSOC): array
    {
        $conn = self::getInstance()->getActiveConnection();
        if ($conn === null) {
            return [];
        }

        $resource = @\pg_query_params($conn, $query, self::normalizeParams($params));
        if (!$resource instanceof \PgSql\Result) {
            return [];
        }

        try {
            $rows = \pg_fetch_all($resource, $result_type);
        } finally {
            \pg_free_result($resource);
        }

        return $rows;
    }

    /**
     * @param string $table_name
     * @param array<string, mixed> $dataAssocArray
     * @param string $pk
     */
    public static function insert(string $table_name, array $dataAssocArray, string $pk = 'id'): int
    {
        if ($dataAssocArray === []) {
            return 0;
        }

        $conn = self::getInstance()->getActiveConnection();
        if ($conn === null) {
            return 0;
        }

        $quotedTable = self::quoteIdentifier($table_name);
        $quotedPk = self::quoteIdentifier($pk);
        $quotedColumns = \array_map(
            static fn (string $column): string => self::quoteIdentifier($column),
            \array_keys($dataAssocArray)
        );
        $placeholders = \array_map(
            static fn (int $index): string => '$' . $index,
            \range(1, \count($dataAssocArray))
        );

        $sql = \sprintf(
            'INSERT INTO %s (%s) VALUES (%s) RETURNING %s;',
            $quotedTable,
            \implode(', ', $quotedColumns),
            \implode(', ', $placeholders),
            $quotedPk
        );

        $result = @\pg_query_params($conn, $sql, self::normalizeParams(\array_values($dataAssocArray)));
        if (!$result instanceof \PgSql\Result) {
            return 0;
        }

        try {
            $insertRow = \pg_fetch_row($result);
        } finally {
            \pg_free_result($result);
        }

        if ($insertRow === false || !isset($insertRow[0])) {
            return 0;
        }

        return (int) $insertRow[0];
    }

    /**
     * @param string $table_name
     * @param array<string, mixed> $dataAssocArray
     * @param array<string, mixed> $conditionAssocArray
     */
    public static function update(string $table_name, array $dataAssocArray, array $conditionAssocArray): bool
    {
        if ($dataAssocArray === [] || $conditionAssocArray === []) {
            return false;
        }

        $conn = self::getInstance()->getActiveConnection();
        if ($conn === null) {
            return false;
        }

        $quotedTable = self::quoteIdentifier($table_name);
        $params = [];
        $paramIndex = 1;

        $setClauses = [];
        foreach ($dataAssocArray as $column => $value) {
            $setClauses[] = \sprintf('%s = $%d', self::quoteIdentifier($column), $paramIndex);
            $params[] = $value;
            $paramIndex++;
        }

        $whereClauses = self::buildWhereClauses($conditionAssocArray, $params, $paramIndex);

        $sql = \sprintf(
            'UPDATE %s SET %s WHERE %s;',
            $quotedTable,
            \implode(', ', $setClauses),
            \implode(' AND ', $whereClauses)
        );

        $result = @\pg_query_params($conn, $sql, self::normalizeParams($params));
        if (!$result instanceof \PgSql\Result) {
            return false;
        }

        try {
            return \pg_affected_rows($result) > 0;
        } finally {
            \pg_free_result($result);
        }
    }

    /**
     * @param string $table_name
     * @param array<string, mixed> $dataAssocArray
     */
    public static function delete(string $table_name, array $dataAssocArray): bool
    {
        if ($dataAssocArray === []) {
            return false;
        }

        $conn = self::getInstance()->getActiveConnection();
        if ($conn === null) {
            return false;
        }

        $quotedTable = self::quoteIdentifier($table_name);
        $params = [];
        $paramIndex = 1;
        $whereClauses = self::buildWhereClauses($dataAssocArray, $params, $paramIndex);

        $sql = \sprintf(
            'DELETE FROM %s WHERE %s;',
            $quotedTable,
            \implode(' AND ', $whereClauses)
        );

        $result = @\pg_query_params($conn, $sql, self::normalizeParams($params));
        if (!$result instanceof \PgSql\Result) {
            return false;
        }

        try {
            return \pg_affected_rows($result) > 0;
        } finally {
            \pg_free_result($result);
        }
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array<int, mixed> $params
     * @return list<string>
     */
    private static function buildWhereClauses(array $conditions, array &$params, int &$paramIndex): array
    {
        $whereClauses = [];

        foreach ($conditions as $column => $value) {
            $quotedColumn = self::quoteIdentifier($column);
            if ($value === null) {
                $whereClauses[] = \sprintf('%s IS NULL', $quotedColumn);
                continue;
            }

            $whereClauses[] = \sprintf('%s = $%d', $quotedColumn, $paramIndex);
            $params[] = $value;
            $paramIndex++;
        }

        return $whereClauses;
    }

    public static function close(): void
    {
        if (!self::$database instanceof self) {
            return;
        }

        $conn = self::$database->getActiveConnection();
        if ($conn !== null) {
            \pg_close($conn);
        }

        self::$database->connection = false;
        self::$database = null;
    }

    public static function reset(): void
    {
        self::close();
    }

    public static function getError(): string
    {
        if (!self::$database instanceof self) {
            return '';
        }

        $conn = self::$database->getActiveConnection();
        if ($conn === null) {
            return self::$database->lastConnectionError;
        }

        return \pg_last_error($conn);
    }
}
