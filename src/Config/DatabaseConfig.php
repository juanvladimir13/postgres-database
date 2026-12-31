<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Config;

final readonly class DatabaseConfig
{
    /** @var list<string> */
    public const VALID_SSL_MODES = [
        'disable',
        'allow',
        'prefer',
        'require',
        'verify-ca',
        'verify-full',
    ];

    public function __construct(
        public string $database = 'postgres',
        #[\SensitiveParameter]
        public string $password = '',
        public string $host = 'localhost',
        public string $port = '5432',
        public string $username = 'postgres',
        public string $sslMode = 'prefer',
        public string $connectTimeout = '5',
        public string $sslRootCert = '',
        public string $sslCert = '',
        public string $sslKey = '',
        public string $statementTimeout = ''
    ) {
        self::assertSslMode($this->sslMode);
        self::assertPort($this->port);
        self::assertPositiveInt($this->connectTimeout, 'DB_CONNECT_TIMEOUT');
        if ($this->statementTimeout !== '') {
            self::assertPositiveInt($this->statementTimeout, 'DB_STATEMENT_TIMEOUT');
        }
    }

    public static function normalizePort(string $port): string
    {
        $trimmed = \trim($port);
        self::assertPort($trimmed, $port);

        return $trimmed;
    }

    public static function normalizeSslMode(string $mode): string
    {
        $normalized = \strtolower(\trim($mode));
        self::assertSslMode($normalized, $mode);

        return $normalized;
    }

    public static function normalizePositiveInt(string $value, string $name): string
    {
        $trimmed = \trim($value);
        self::assertPositiveInt($trimmed, $name, $value);

        return $trimmed;
    }

    private static function assertPort(string $trimmed, ?string $raw = null): void
    {
        if (\preg_match('/^[1-9][0-9]*$/', $trimmed) !== 1 || (int) $trimmed > 65535) {
            throw new \InvalidArgumentException(
                \sprintf('Invalid DB_PORT "%s". Expected an integer between 1 and 65535.', $raw ?? $trimmed)
            );
        }
    }

    private static function assertSslMode(string $normalized, ?string $raw = null): void
    {
        if (!\in_array($normalized, self::VALID_SSL_MODES, true)) {
            throw new \InvalidArgumentException(
                \sprintf('Invalid DB_SSLMODE "%s".', $raw ?? $normalized)
            );
        }
    }

    private static function assertPositiveInt(string $trimmed, string $name, ?string $raw = null): void
    {
        if (\preg_match('/^[1-9][0-9]*$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(
                \sprintf('Invalid %s "%s". Expected a positive integer.', $name, $raw ?? $trimmed)
            );
        }
    }

    public function statementTimeoutMs(): ?int
    {
        return $this->statementTimeout === '' ? null : (int) $this->statementTimeout;
    }
}
