<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase;

use PGDatabase\Config\DatabaseConfig;
use PGDatabase\Config\DotenvParser;
use PGDatabase\Config\LibpqDsnBuilder;
use PGDatabase\Contracts\ConnectionConfigProvider;

class Dotenv implements ConnectionConfigProvider
{
    private const DEFAULT_DATABASE = 'postgres';
    private const DEFAULT_PASSWORD = '';
    private const DEFAULT_HOST = 'localhost';
    private const DEFAULT_PORT = '5432';
    private const DEFAULT_USERNAME = 'postgres';
    private const DEFAULT_SSLMODE_LOCAL = 'prefer';
    private const DEFAULT_SSLMODE_SECURE = 'require';
    private const DEFAULT_CONNECT_TIMEOUT = '5';

    /** @var list<string> */
    private const CONFIG_KEYS = [
        'DB_DATABASE',
        'DB_HOST',
        'DB_PORT',
        'DB_USERNAME',
        'DB_SSLMODE',
        'DB_CONNECT_TIMEOUT',
        'DB_SSLROOTCERT',
        'DB_SSLCERT',
        'DB_SSLKEY',
        'DB_STATEMENT_TIMEOUT',
    ];

    private static ?string $envFilePath = null;
    private static ?self $defaultInstance = null;

    public function __construct(
        private readonly ?string $instanceEnvFilePath = null
    ) {
    }

    public static function setEnvFile(?string $path): void
    {
        self::$envFilePath = $path;
        self::$defaultInstance = null;
    }

    public static function reset(): void
    {
        self::$envFilePath = null;
        self::$defaultInstance = null;
    }

    public static function provider(): ConnectionConfigProvider
    {
        if (!self::$defaultInstance instanceof self) {
            self::$defaultInstance = new self(self::$envFilePath);
        }

        return self::$defaultInstance;
    }

    #[\Override]
    public function loadConfig(): DatabaseConfig
    {
        if (\strtolower($this->getEnvValue('DB_SECURITY_ENVIRONMENT') ?? '') === 'true') {
            return $this->loadFromEnvironment();
        }

        return $this->loadFromDotenvFile();
    }

    #[\Override]
    public function getConnectionString(): string
    {
        return LibpqDsnBuilder::build($this->loadConfig(), false);
    }

    #[\Override]
    public function getRedactedConnectionString(): string
    {
        return LibpqDsnBuilder::build($this->loadConfig(), true);
    }

    #[\Override]
    public function getStatementTimeoutMs(): ?int
    {
        return $this->loadConfig()->statementTimeoutMs();
    }

    public static function connectionStringPg(): string
    {
        return self::provider()->getConnectionString();
    }

    public static function redactedConnectionString(): string
    {
        return self::provider()->getRedactedConnectionString();
    }

    public static function statementTimeoutMs(): ?int
    {
        return self::provider()->getStatementTimeoutMs();
    }

    private function loadFromEnvironment(): DatabaseConfig
    {
        $envValues = [];
        foreach ([...self::CONFIG_KEYS, 'DB_PASSWORD'] as $key) {
            $val = $this->getEnvValue($key);
            if ($val !== null) {
                $envValues[$key] = $val;
            }
        }

        if ($this->isStrictMode($envValues)) {
            $this->assertRequiredKeys($envValues, 'environment');
        }

        return $this->buildConfig($envValues, self::DEFAULT_SSLMODE_SECURE);
    }

    private function loadFromDotenvFile(): DatabaseConfig
    {
        $envFile = $this->resolveEnvFile();
        if ($envFile === null) {
            if ($this->isStrictMode()) {
                throw new \RuntimeException('No readable .env file found in strict mode.');
            }

            return $this->buildConfig([], self::DEFAULT_SSLMODE_LOCAL);
        }

        try {
            $dataEnvironment = DotenvParser::parseFile($envFile);
        } catch (\Throwable $e) {
            if ($this->isStrictMode()) {
                throw new \RuntimeException('Failed to parse .env file in strict mode.', 0, $e);
            }

            return $this->buildConfig([], self::DEFAULT_SSLMODE_LOCAL);
        }

        if ($this->isStrictMode($dataEnvironment)) {
            $this->assertRequiredKeys($dataEnvironment, '.env');
        }

        return $this->buildConfig($dataEnvironment, self::DEFAULT_SSLMODE_LOCAL);
    }

    /**
     * @param array<string, string> $source
     */
    private function buildConfig(array $source, string $defaultSslMode): DatabaseConfig
    {
        $database = isset($source['DB_DATABASE']) && $source['DB_DATABASE'] !== ''
            ? $source['DB_DATABASE']
            : self::DEFAULT_DATABASE;
        $host = isset($source['DB_HOST']) && $source['DB_HOST'] !== ''
            ? $source['DB_HOST']
            : self::DEFAULT_HOST;
        $port = isset($source['DB_PORT']) && $source['DB_PORT'] !== ''
            ? $source['DB_PORT']
            : self::DEFAULT_PORT;
        $username = isset($source['DB_USERNAME']) && $source['DB_USERNAME'] !== ''
            ? $source['DB_USERNAME']
            : self::DEFAULT_USERNAME;
        $rawSslMode = isset($source['DB_SSLMODE']) && $source['DB_SSLMODE'] !== ''
            ? $source['DB_SSLMODE']
            : $defaultSslMode;
        $rawConnectTimeout = isset($source['DB_CONNECT_TIMEOUT']) && $source['DB_CONNECT_TIMEOUT'] !== ''
            ? $source['DB_CONNECT_TIMEOUT']
            : self::DEFAULT_CONNECT_TIMEOUT;
        $rawStatementTimeout = isset($source['DB_STATEMENT_TIMEOUT']) && $source['DB_STATEMENT_TIMEOUT'] !== ''
            ? $source['DB_STATEMENT_TIMEOUT']
            : '';

        return new DatabaseConfig(
            database: $database,
            password: \array_key_exists('DB_PASSWORD', $source) ? $source['DB_PASSWORD'] : self::DEFAULT_PASSWORD,
            host: $host,
            port: DatabaseConfig::normalizePort($port),
            username: $username,
            sslMode: DatabaseConfig::normalizeSslMode($rawSslMode),
            connectTimeout: DatabaseConfig::normalizePositiveInt($rawConnectTimeout, 'DB_CONNECT_TIMEOUT'),
            sslRootCert: $source['DB_SSLROOTCERT'] ?? '',
            sslCert: $source['DB_SSLCERT'] ?? '',
            sslKey: $source['DB_SSLKEY'] ?? '',
            statementTimeout: $rawStatementTimeout !== ''
                ? DatabaseConfig::normalizePositiveInt($rawStatementTimeout, 'DB_STATEMENT_TIMEOUT')
                : ''
        );
    }

    private function getEnvValue(string $key): ?string
    {
        $value = \getenv($key);
        if (\is_string($value)) {
            return $value;
        }

        if (\array_key_exists($key, $_ENV) && \is_string($_ENV[$key])) {
            return $_ENV[$key];
        }

        return null;
    }

    /**
     * @param array<string, string> $dataEnvironment
     */
    private function isStrictMode(array $dataEnvironment = []): bool
    {
        $raw = $this->getEnvValue('DB_STRICT_ENV') ?? ($dataEnvironment['DB_STRICT_ENV'] ?? '');
        return \strtolower(\trim($raw)) === 'true';
    }

    /**
     * @param array<string, string> $source
     */
    private function assertRequiredKeys(array $source, string $context): void
    {
        $missing = [];
        foreach (['DB_HOST', 'DB_DATABASE', 'DB_USERNAME'] as $key) {
            if (!isset($source[$key]) || \trim($source[$key]) === '') {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            throw new \RuntimeException(
                \sprintf('Missing required database configuration (%s): %s', $context, \implode(', ', $missing))
            );
        }
    }

    private function resolveEnvFile(): ?string
    {
        $configuredPath = $this->instanceEnvFilePath;
        if ($configuredPath !== null) {
            if (!\is_file($configuredPath) || !\is_readable($configuredPath)) {
                throw new \RuntimeException(
                    \sprintf('Configured .env file is not readable: "%s".', $configuredPath)
                );
            }

            return $configuredPath;
        }

        foreach (['./.env', '../.env'] as $path) {
            if (\is_file($path) && \is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}
