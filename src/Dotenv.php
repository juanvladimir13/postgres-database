<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase;

class Dotenv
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
    private const VALID_SSL_MODES = [
        'disable',
        'allow',
        'prefer',
        'require',
        'verify-ca',
        'verify-full',
    ];

    private static ?string $envFilePath = null;

    public static function setEnvFile(?string $path): void
    {
        self::$envFilePath = $path;
    }

    public static function reset(): void
    {
        self::$envFilePath = null;
    }

    private static function getEnvValue(string $key): ?string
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
    private static function isStrictMode(array $dataEnvironment = []): bool
    {
        $raw = self::getEnvValue('DB_STRICT_ENV') ?? ($dataEnvironment['DB_STRICT_ENV'] ?? '');
        return \strtolower(\trim($raw)) === 'true';
    }

    private static function validateSslMode(string $mode): string
    {
        $normalized = \strtolower(\trim($mode));
        if (!\in_array($normalized, self::VALID_SSL_MODES, true)) {
            throw new \InvalidArgumentException(
                \sprintf('Invalid DB_SSLMODE "%s".', $mode)
            );
        }

        return $normalized;
    }

    private static function validatePositiveInt(string $value, string $name): string
    {
        $trimmed = \trim($value);
        if (\preg_match('/^[1-9][0-9]*$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(
                \sprintf('Invalid %s "%s". Expected a positive integer.', $name, $value)
            );
        }

        return $trimmed;
    }

    /**
     * @param array<string, string> $source
     */
    private static function assertRequiredKeys(array $source, string $context): void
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

    /**
     * @return array{
     *     DB_DATABASE: string,
     *     DB_PASSWORD: string,
     *     DB_HOST: string,
     *     DB_PORT: string,
     *     DB_USERNAME: string,
     *     DB_SSLMODE: string,
     *     DB_CONNECT_TIMEOUT: string,
     *     DB_SSLROOTCERT: string,
     *     DB_SSLCERT: string,
     *     DB_SSLKEY: string,
     *     DB_STATEMENT_TIMEOUT: string
     * }
     */
    private static function load(): array
    {
        $defaults = [
            'DB_DATABASE' => self::DEFAULT_DATABASE,
            'DB_PASSWORD' => self::DEFAULT_PASSWORD,
            'DB_HOST' => self::DEFAULT_HOST,
            'DB_PORT' => self::DEFAULT_PORT,
            'DB_USERNAME' => self::DEFAULT_USERNAME,
            'DB_SSLMODE' => self::DEFAULT_SSLMODE_LOCAL,
            'DB_CONNECT_TIMEOUT' => self::DEFAULT_CONNECT_TIMEOUT,
            'DB_SSLROOTCERT' => '',
            'DB_SSLCERT' => '',
            'DB_SSLKEY' => '',
            'DB_STATEMENT_TIMEOUT' => '',
        ];

        if (\strtolower(self::getEnvValue('DB_SECURITY_ENVIRONMENT') ?? '') === 'true') {
            $envValues = [];
            $keys = [
                'DB_DATABASE',
                'DB_PASSWORD',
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

            foreach ($keys as $key) {
                $val = self::getEnvValue($key);
                if ($val !== null) {
                    $envValues[$key] = $val;
                }
            }

            if (self::isStrictMode($envValues)) {
                self::assertRequiredKeys($envValues, 'environment');
            }

            $database = $envValues['DB_DATABASE'] ?? '';
            $host = $envValues['DB_HOST'] ?? '';
            $port = $envValues['DB_PORT'] ?? '';
            $username = $envValues['DB_USERNAME'] ?? '';
            $sslMode = $envValues['DB_SSLMODE'] ?? '';
            $connectTimeout = $envValues['DB_CONNECT_TIMEOUT'] ?? '';
            $statementTimeout = $envValues['DB_STATEMENT_TIMEOUT'] ?? '';

            return [
                'DB_DATABASE' => $database !== '' ? $database : self::DEFAULT_DATABASE,
                'DB_PASSWORD' => $envValues['DB_PASSWORD'] ?? self::DEFAULT_PASSWORD,
                'DB_HOST' => $host !== '' ? $host : self::DEFAULT_HOST,
                'DB_PORT' => $port !== '' ? $port : self::DEFAULT_PORT,
                'DB_USERNAME' => $username !== '' ? $username : self::DEFAULT_USERNAME,
                'DB_SSLMODE' => self::validateSslMode(
                    $sslMode !== '' ? $sslMode : self::DEFAULT_SSLMODE_SECURE
                ),
                'DB_CONNECT_TIMEOUT' => self::validatePositiveInt(
                    $connectTimeout !== '' ? $connectTimeout : self::DEFAULT_CONNECT_TIMEOUT,
                    'DB_CONNECT_TIMEOUT'
                ),
                'DB_SSLROOTCERT' => $envValues['DB_SSLROOTCERT'] ?? '',
                'DB_SSLCERT' => $envValues['DB_SSLCERT'] ?? '',
                'DB_SSLKEY' => $envValues['DB_SSLKEY'] ?? '',
                'DB_STATEMENT_TIMEOUT' => $statementTimeout !== ''
                    ? self::validatePositiveInt($statementTimeout, 'DB_STATEMENT_TIMEOUT')
                    : '',
            ];
        }

        $envFile = self::resolveEnvFile();
        if ($envFile === null) {
            if (self::isStrictMode()) {
                throw new \RuntimeException('No readable .env file found in strict mode.');
            }

            return $defaults;
        }

        try {
            $dataEnvironment = self::parseDotenv($envFile);
        } catch (\Throwable $e) {
            if (self::isStrictMode()) {
                throw new \RuntimeException('Failed to parse .env file in strict mode.', 0, $e);
            }

            return $defaults;
        }

        if (self::isStrictMode($dataEnvironment)) {
            self::assertRequiredKeys($dataEnvironment, '.env');
        }

        $config = $defaults;

        foreach (
            [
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
            ] as $key
        ) {
            if (isset($dataEnvironment[$key]) && $dataEnvironment[$key] !== '') {
                $config[$key] = $dataEnvironment[$key];
            }
        }

        if (\array_key_exists('DB_PASSWORD', $dataEnvironment)) {
            $config['DB_PASSWORD'] = $dataEnvironment['DB_PASSWORD'];
        }

        $config['DB_SSLMODE'] = self::validateSslMode($config['DB_SSLMODE']);
        $config['DB_CONNECT_TIMEOUT'] = self::validatePositiveInt(
            $config['DB_CONNECT_TIMEOUT'],
            'DB_CONNECT_TIMEOUT'
        );
        if ($config['DB_STATEMENT_TIMEOUT'] !== '') {
            $config['DB_STATEMENT_TIMEOUT'] = self::validatePositiveInt(
                $config['DB_STATEMENT_TIMEOUT'],
                'DB_STATEMENT_TIMEOUT'
            );
        }

        return $config;
    }

    private static function resolveEnvFile(): ?string
    {
        if (self::$envFilePath !== null) {
            if (!\is_file(self::$envFilePath) || !\is_readable(self::$envFilePath)) {
                throw new \RuntimeException(
                    \sprintf('Configured .env file is not readable: "%s".', self::$envFilePath)
                );
            }

            return self::$envFilePath;
        }

        foreach (['./.env', '../.env'] as $path) {
            if (\is_file($path) && \is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private static function parseDotenv(string $file): array
    {
        $lines = \file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $vars = [];

        foreach ($lines as $line) {
            $line = \trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (\str_starts_with($line, 'export ')) {
                $line = \ltrim(\substr($line, 7));
            }

            if (\strpos($line, '=') === false) {
                continue;
            }

            [$key, $value] = \explode('=', $line, 2);
            $key = \trim($key);
            if ($key === '') {
                continue;
            }

            $value = \ltrim($value);

            if (\preg_match("/^'([^']*)'(?:\s*(?:#.*)?)?$/", $value, $matches) === 1) {
                $vars[$key] = $matches[1];
                continue;
            }

            if (\preg_match('/^"((?:[^"\\\\]|\\\\.)*)"(?:\s*(?:#.*)?)?$/', $value, $matches) === 1) {
                $vars[$key] = \strtr($matches[1], [
                    '\\"' => '"',
                    '\\\\' => '\\',
                ]);
                continue;
            }

            $withoutComment = \preg_replace('/\s+#.*$/', '', $value);
            $vars[$key] = \rtrim($withoutComment ?? $value);
        }

        return $vars;
    }

    private static function escapeLibpqValue(#[\SensitiveParameter] string $value): string
    {
        if (\preg_match('/[\x00\r\n]/', $value) === 1) {
            throw new \InvalidArgumentException('Connection string values cannot contain NUL or newline characters.');
        }

        if ($value === '' || \preg_match('/[\s\'\\\\=]/', $value) === 1) {
            $escaped = \str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
            return "'{$escaped}'";
        }

        return $value;
    }

    /**
     * @param array{
     *     DB_DATABASE: string,
     *     DB_PASSWORD: string,
     *     DB_HOST: string,
     *     DB_PORT: string,
     *     DB_USERNAME: string,
     *     DB_SSLMODE: string,
     *     DB_CONNECT_TIMEOUT: string,
     *     DB_SSLROOTCERT: string,
     *     DB_SSLCERT: string,
     *     DB_SSLKEY: string,
     *     DB_STATEMENT_TIMEOUT: string
     * } $config
     */
    private static function buildConnectionString(array $config, bool $redactPassword): string
    {
        $password = $redactPassword ? '***' : $config['DB_PASSWORD'];
        $dsn = \sprintf(
            'host=%s port=%s dbname=%s user=%s password=%s sslmode=%s connect_timeout=%s',
            self::escapeLibpqValue($config['DB_HOST']),
            self::escapeLibpqValue($config['DB_PORT']),
            self::escapeLibpqValue($config['DB_DATABASE']),
            self::escapeLibpqValue($config['DB_USERNAME']),
            self::escapeLibpqValue($password),
            self::escapeLibpqValue($config['DB_SSLMODE']),
            self::escapeLibpqValue($config['DB_CONNECT_TIMEOUT'])
        );

        foreach (
            [
                'sslrootcert' => $config['DB_SSLROOTCERT'],
                'sslcert' => $config['DB_SSLCERT'],
                'sslkey' => $config['DB_SSLKEY'],
            ] as $option => $value
        ) {
            if ($value !== '') {
                $dsn .= \sprintf(' %s=%s', $option, self::escapeLibpqValue($value));
            }
        }

        return $dsn;
    }

    public static function connectionStringPg(): string
    {
        return self::buildConnectionString(self::load(), false);
    }

    public static function redactedConnectionString(): string
    {
        return self::buildConnectionString(self::load(), true);
    }

    public static function statementTimeoutMs(): ?int
    {
        $config = self::load();
        if ($config['DB_STATEMENT_TIMEOUT'] === '') {
            return null;
        }

        return (int) $config['DB_STATEMENT_TIMEOUT'];
    }
}
