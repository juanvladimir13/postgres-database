<?php

/**
 * @author juanvladimir13 <juanvladimir13@gmail.com>
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase;

use PGDatabase\Contracts\DatabaseClient;
use PGDatabase\Sql\PostgresIdentifier;
use Psr\Log\LoggerInterface;

class Postgres
{
    private static ?PostgresClient $client = null;
    private static ?LoggerInterface $logger = null;
    private static bool $debugErrors = false;

    public static function client(): DatabaseClient
    {
        if (!self::$client instanceof PostgresClient) {
            self::$client = new PostgresClient(
                Dotenv::provider(),
                self::$logger,
                self::$debugErrors
            );
        }

        return self::$client;
    }

    public static function setLogger(?LoggerInterface $logger): void
    {
        self::$logger = $logger;
        self::$client?->setLogger($logger);
    }

    public static function setDebugErrors(bool $enabled): void
    {
        self::$debugErrors = $enabled;
        self::$client?->setDebugErrors($enabled);
    }

    public static function isConnected(): bool
    {
        return self::client()->isConnected();
    }

    public static function quoteIdentifier(string $identifier): string
    {
        return PostgresIdentifier::quote($identifier);
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, mixed>
     */
    public static function normalizeParams(array $params): array
    {
        return PostgresIdentifier::normalizeParams($params);
    }

    /**
     * @param string $query
     * @param int $result_type
     * @return array<int, array<int|string, mixed>>
     */
    public static function fetchAll(string $query, int $result_type = PGSQL_ASSOC): array
    {
        return self::client()->fetchAll($query, $result_type);
    }

    /**
     * @param string $query
     * @param array<int, mixed> $params
     * @param int $result_type
     * @return array<int, array<int|string, mixed>>
     */
    public static function fetchAllParams(string $query, array $params = [], int $result_type = PGSQL_ASSOC): array
    {
        return self::client()->fetchAllParams($query, $params, $result_type);
    }

    /**
     * @param string $table_name
     * @param array<string, mixed> $dataAssocArray
     * @param string $pk
     */
    public static function insert(string $table_name, array $dataAssocArray, string $pk = 'id'): int
    {
        return self::client()->insert($table_name, $dataAssocArray, $pk);
    }

    /**
     * @param string $table_name
     * @param array<string, mixed> $dataAssocArray
     * @param array<string, mixed> $conditionAssocArray
     */
    public static function update(string $table_name, array $dataAssocArray, array $conditionAssocArray): bool
    {
        return self::client()->update($table_name, $dataAssocArray, $conditionAssocArray);
    }

    /**
     * @param string $table_name
     * @param array<string, mixed> $dataAssocArray
     */
    public static function delete(string $table_name, array $dataAssocArray): bool
    {
        return self::client()->delete($table_name, $dataAssocArray);
    }

    public static function beginTransaction(): bool
    {
        return self::client()->beginTransaction();
    }

    public static function commit(): bool
    {
        return self::client()->commit();
    }

    public static function rollback(): bool
    {
        return self::client()->rollback();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        return self::client()->transaction($callback);
    }

    public static function close(): void
    {
        if (!self::$client instanceof PostgresClient) {
            return;
        }

        self::$client->close();
        self::$client = null;
    }

    public static function reset(): void
    {
        self::close();
        self::$logger = null;
        self::$debugErrors = false;
    }

    public static function getError(): string
    {
        if (!self::$client instanceof PostgresClient) {
            return '';
        }

        return self::$client->getError();
    }

    public static function getPublicError(): string
    {
        if (!self::$client instanceof PostgresClient) {
            return self::$debugErrors ? '' : 'Database operation failed';
        }

        return self::$client->getPublicError();
    }
}
