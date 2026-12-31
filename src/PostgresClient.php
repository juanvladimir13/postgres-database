<?php

/**
 * @author juanvladimir13 <juanvladimir13@gmail.com>
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase;

use PGDatabase\Contracts\ConnectionConfigProvider;
use PGDatabase\Contracts\DatabaseClient;
use PGDatabase\Sql\PostgresIdentifier;
use Psr\Log\LoggerInterface;

class PostgresClient implements DatabaseClient
{
    private const PUBLIC_ERROR_MESSAGE = 'Database operation failed';

    private \PgSql\Connection|false $connection = false;
    private string $lastConnectionError = '';
    private bool $initialized = false;

    public function __construct(
        private readonly ConnectionConfigProvider $configProvider,
        private ?LoggerInterface $logger = null,
        private bool $debugErrors = false
    ) {
    }

    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function setDebugErrors(bool $enabled): void
    {
        $this->debugErrors = $enabled;
    }

    private function connect(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;
        $dsn = $this->configProvider->getConnectionString();

        $capturedError = '';
        \set_error_handler(static function (int $severity, string $message) use (&$capturedError): bool {
            $capturedError = $message;
            return true;
        });

        try {
            $resource = \pg_connect($dsn);
        } finally {
            \restore_error_handler();
        }

        if ($resource instanceof \PgSql\Connection) {
            $this->connection = $resource;
            $timeoutMs = $this->configProvider->getStatementTimeoutMs();
            if ($timeoutMs !== null) {
                $timeoutResult = @\pg_query_params(
                    $resource,
                    \sprintf('SET statement_timeout = %d', $timeoutMs),
                    []
                );
                if ($timeoutResult instanceof \PgSql\Result) {
                    \pg_free_result($timeoutResult);
                } else {
                    $this->logQueryError($resource, 'set_statement_timeout');
                }
            }
            return;
        }

        $this->connection = false;
        $this->lastConnectionError = $capturedError !== '' ? $capturedError : 'Unable to connect to PostgreSQL server';
        $this->logger?->error('PostgreSQL connection failed', [
            'dsn' => $this->configProvider->getRedactedConnectionString(),
            'error' => $this->lastConnectionError,
        ]);
    }

    private function logQueryError(\PgSql\Connection $conn, string $operation): void
    {
        $this->logger?->error('PostgreSQL query failed', [
            'operation' => $operation,
            'error' => \pg_last_error($conn),
        ]);
    }

    private function getActiveConnection(): ?\PgSql\Connection
    {
        $this->connect();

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
        $this->initialized = false;
        $this->lastConnectionError = 'PostgreSQL connection was lost';
        $this->logger?->error('PostgreSQL connection lost', [
            'dsn' => $this->configProvider->getRedactedConnectionString(),
            'error' => $this->lastConnectionError,
        ]);
        return null;
    }

    #[\Override]
    public function isConnected(): bool
    {
        return $this->getActiveConnection() !== null;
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
     * @param string $query
     * @param int $resultType
     * @return array<int, array<int|string, mixed>>
     */
    #[\Override]
    public function fetchAll(string $query, int $resultType = PGSQL_ASSOC): array
    {
        $conn = $this->getActiveConnection();
        if ($conn === null) {
            return [];
        }

        $resource = @\pg_query_params($conn, $query, []);
        if (!$resource instanceof \PgSql\Result) {
            $this->logQueryError($conn, 'fetchAll');
            return [];
        }

        try {
            $rows = \pg_fetch_all($resource, $resultType);
        } finally {
            \pg_free_result($resource);
        }

        return $rows;
    }

    /**
     * @param string $query
     * @param array<int, mixed> $params
     * @param int $resultType
     * @return array<int, array<int|string, mixed>>
     */
    #[\Override]
    public function fetchAllParams(string $query, array $params = [], int $resultType = PGSQL_ASSOC): array
    {
        $conn = $this->getActiveConnection();
        if ($conn === null) {
            return [];
        }

        $resource = @\pg_query_params($conn, $query, $this->normalizeParams($params));
        if (!$resource instanceof \PgSql\Result) {
            $this->logQueryError($conn, 'fetchAllParams');
            return [];
        }

        try {
            $rows = \pg_fetch_all($resource, $resultType);
        } finally {
            \pg_free_result($resource);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $dataAssocArray
     */
    #[\Override]
    public function insert(string $tableName, array $dataAssocArray, string $pk = 'id'): int
    {
        if ($dataAssocArray === []) {
            return 0;
        }

        $conn = $this->getActiveConnection();
        if ($conn === null) {
            return 0;
        }

        $quotedTable = $this->quoteIdentifier($tableName);
        $quotedPk = $this->quoteIdentifier($pk);
        $quotedColumns = \array_map(
            fn (string $column): string => $this->quoteIdentifier($column),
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

        $result = @\pg_query_params($conn, $sql, $this->normalizeParams(\array_values($dataAssocArray)));
        if (!$result instanceof \PgSql\Result) {
            $this->logQueryError($conn, 'insert');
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

        $rawId = $insertRow[0];
        if (\preg_match('/^-?[0-9]+$/', $rawId) !== 1) {
            throw new \UnexpectedValueException(
                \sprintf('Inserted primary key "%s" is not an integer.', $pk)
            );
        }

        return (int) $rawId;
    }

    /**
     * @param array<string, mixed> $dataAssocArray
     * @param array<string, mixed> $conditionAssocArray
     */
    #[\Override]
    public function update(string $tableName, array $dataAssocArray, array $conditionAssocArray): bool
    {
        if ($dataAssocArray === [] || $conditionAssocArray === []) {
            return false;
        }

        $conn = $this->getActiveConnection();
        if ($conn === null) {
            return false;
        }

        $quotedTable = $this->quoteIdentifier($tableName);
        $params = [];
        $paramIndex = 1;

        $setClauses = [];
        foreach ($dataAssocArray as $column => $value) {
            $setClauses[] = \sprintf('%s = $%d', $this->quoteIdentifier($column), $paramIndex);
            $params[] = $value;
            $paramIndex++;
        }

        $whereClauses = PostgresIdentifier::buildWhereClauses($conditionAssocArray, $params, $paramIndex);

        $sql = \sprintf(
            'UPDATE %s SET %s WHERE %s;',
            $quotedTable,
            \implode(', ', $setClauses),
            \implode(' AND ', $whereClauses)
        );

        $result = @\pg_query_params($conn, $sql, $this->normalizeParams($params));
        if (!$result instanceof \PgSql\Result) {
            $this->logQueryError($conn, 'update');
            return false;
        }

        try {
            return \pg_affected_rows($result) > 0;
        } finally {
            \pg_free_result($result);
        }
    }

    /**
     * @param array<string, mixed> $dataAssocArray
     */
    #[\Override]
    public function delete(string $tableName, array $dataAssocArray): bool
    {
        if ($dataAssocArray === []) {
            return false;
        }

        $conn = $this->getActiveConnection();
        if ($conn === null) {
            return false;
        }

        $quotedTable = $this->quoteIdentifier($tableName);
        $params = [];
        $paramIndex = 1;
        $whereClauses = PostgresIdentifier::buildWhereClauses($dataAssocArray, $params, $paramIndex);

        $sql = \sprintf(
            'DELETE FROM %s WHERE %s;',
            $quotedTable,
            \implode(' AND ', $whereClauses)
        );

        $result = @\pg_query_params($conn, $sql, $this->normalizeParams($params));
        if (!$result instanceof \PgSql\Result) {
            $this->logQueryError($conn, 'delete');
            return false;
        }

        try {
            return \pg_affected_rows($result) > 0;
        } finally {
            \pg_free_result($result);
        }
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        return $this->executeTransactionCommand('BEGIN', 'beginTransaction');
    }

    #[\Override]
    public function commit(): bool
    {
        return $this->executeTransactionCommand('COMMIT', 'commit');
    }

    #[\Override]
    public function rollback(): bool
    {
        return $this->executeTransactionCommand('ROLLBACK', 'rollback');
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    #[\Override]
    public function transaction(callable $callback): mixed
    {
        if (!$this->beginTransaction()) {
            throw new \RuntimeException($this->getPublicError());
        }

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }

        if (!$this->commit()) {
            $this->rollback();
            throw new \RuntimeException($this->getPublicError());
        }

        return $result;
    }

    private function executeTransactionCommand(string $sql, string $operation): bool
    {
        $conn = $this->getActiveConnection();
        if ($conn === null) {
            return false;
        }

        $result = @\pg_query_params($conn, $sql, []);
        if (!$result instanceof \PgSql\Result) {
            $this->logQueryError($conn, $operation);
            return false;
        }

        \pg_free_result($result);
        return true;
    }

    #[\Override]
    public function close(): void
    {
        if ($this->connection instanceof \PgSql\Connection) {
            try {
                if (\pg_connection_status($this->connection) === PGSQL_CONNECTION_OK) {
                    \pg_close($this->connection);
                }
            } catch (\ValueError) {
                // Connection was already closed.
            }
        }

        $this->connection = false;
        $this->initialized = false;
    }

    #[\Override]
    public function getError(): string
    {
        if (!$this->initialized) {
            return '';
        }

        if (!$this->connection instanceof \PgSql\Connection) {
            return $this->lastConnectionError;
        }

        try {
            if (\pg_connection_status($this->connection) === PGSQL_CONNECTION_OK) {
                return \pg_last_error($this->connection);
            }
        } catch (\ValueError) {
            // Connection was already closed.
        }

        return $this->lastConnectionError;
    }

    #[\Override]
    public function getPublicError(): string
    {
        return $this->debugErrors ? $this->getError() : self::PUBLIC_ERROR_MESSAGE;
    }
}
