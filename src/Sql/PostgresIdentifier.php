<?php

/**
 * @author juanvladimir13 <juanvladimir13@gmail.com>
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Sql;

final class PostgresIdentifier
{
    private const MAX_IDENTIFIER_LENGTH = 63;

    public static function quote(string $identifier): string
    {
        if ($identifier === '' || \preg_match('/[\x00-\x1F\x7F]/', $identifier) === 1) {
            throw new \InvalidArgumentException('Identifier cannot be empty or contain control characters.');
        }

        $parts = \explode('.', $identifier);
        $quoted = [];

        foreach ($parts as $part) {
            if ($part === '') {
                throw new \InvalidArgumentException('Identifier contains an empty segment.');
            }

            if (\strlen($part) > self::MAX_IDENTIFIER_LENGTH) {
                throw new \InvalidArgumentException('Identifier segment exceeds PostgreSQL 63-byte limit.');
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
     * @param array<string, mixed> $conditions
     * @param array<int, mixed> $params
     * @return list<string>
     */
    public static function buildWhereClauses(array $conditions, array &$params, int &$paramIndex): array
    {
        $whereClauses = [];

        foreach ($conditions as $column => $value) {
            $quotedColumn = self::quote($column);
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
}
