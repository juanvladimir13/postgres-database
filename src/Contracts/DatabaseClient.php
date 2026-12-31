<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Contracts;

interface DatabaseClient
{
    public function isConnected(): bool;

    public function quoteIdentifier(string $identifier): string;

    /**
     * @param array<int, mixed> $params
     * @return array<int, mixed>
     */
    public function normalizeParams(array $params): array;

    /**
     * @param string $query
     * @param int $resultType
     * @return array<int, array<int|string, mixed>>
     */
    public function fetchAll(string $query, int $resultType = PGSQL_ASSOC): array;

    /**
     * @param string $query
     * @param array<int, mixed> $params
     * @param int $resultType
     * @return array<int, array<int|string, mixed>>
     */
    public function fetchAllParams(string $query, array $params = [], int $resultType = PGSQL_ASSOC): array;

    /**
     * @param array<string, mixed> $dataAssocArray
     */
    public function insert(string $tableName, array $dataAssocArray, string $pk = 'id'): int;

    /**
     * @param array<string, mixed> $dataAssocArray
     * @param array<string, mixed> $conditionAssocArray
     */
    public function update(string $tableName, array $dataAssocArray, array $conditionAssocArray): bool;

    /**
     * @param array<string, mixed> $dataAssocArray
     */
    public function delete(string $tableName, array $dataAssocArray): bool;

    public function beginTransaction(): bool;

    public function commit(): bool;

    public function rollback(): bool;

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed;

    public function close(): void;

    public function getError(): string;

    public function getPublicError(): string;
}
