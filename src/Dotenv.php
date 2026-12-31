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

    private static function getEnvValue(string $key): ?string
    {
        $value = \getenv($key);
        if (\is_string($value)) {
            return $value;
        }

        if (\array_key_exists($key, $_ENV) && \is_string($_ENV[$key])) {
            return $_ENV[$key];
        }

        if (\array_key_exists($key, $_SERVER) && \is_string($_SERVER[$key])) {
            return $_SERVER[$key];
        }

        return null;
    }

    /**
     * @return array{
     *     DB_DATABASE: string,
     *     DB_PASSWORD: string,
     *     DB_HOST: string,
     *     DB_PORT: string,
     *     DB_USERNAME: string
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
        ];

        if (\strtolower(self::getEnvValue('DB_SECURITY_ENVIRONMENT') ?? '') === 'true') {
            $database = self::getEnvValue('DB_DATABASE');
            $host = self::getEnvValue('DB_HOST');
            $port = self::getEnvValue('DB_PORT');
            $username = self::getEnvValue('DB_USERNAME');

            return [
                'DB_DATABASE' => ($database !== null && $database !== '') ? $database : self::DEFAULT_DATABASE,
                'DB_PASSWORD' => self::getEnvValue('DB_PASSWORD') ?? self::DEFAULT_PASSWORD,
                'DB_HOST' => ($host !== null && $host !== '') ? $host : self::DEFAULT_HOST,
                'DB_PORT' => ($port !== null && $port !== '') ? $port : self::DEFAULT_PORT,
                'DB_USERNAME' => ($username !== null && $username !== '') ? $username : self::DEFAULT_USERNAME,
            ];
        }

        try {
            $paths = ['./.env', '../.env'];

            $envFile = null;
            foreach ($paths as $path) {
                if (\is_file($path) && \is_readable($path)) {
                    $envFile = $path;
                    break;
                }
            }

            if ($envFile === null) {
                return $defaults;
            }

            $dataEnvironment = self::parseDotenv($envFile);
            $config = $defaults;

            foreach (['DB_DATABASE', 'DB_HOST', 'DB_PORT', 'DB_USERNAME'] as $key) {
                if (isset($dataEnvironment[$key]) && $dataEnvironment[$key] !== '') {
                    $config[$key] = $dataEnvironment[$key];
                }
            }

            if (\array_key_exists('DB_PASSWORD', $dataEnvironment)) {
                $config['DB_PASSWORD'] = $dataEnvironment['DB_PASSWORD'];
            }

            return $config;
        } catch (\Throwable) {
            return $defaults;
        }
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

    private static function escapeLibpqValue(string $value): string
    {
        if ($value === '' || \preg_match('/[\s\'\\\\=]/', $value) === 1) {
            $escaped = \str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
            return "'{$escaped}'";
        }

        return $value;
    }

    public static function connectionStringPg(): string
    {
        $config = self::load();

        return \sprintf(
            'host=%s port=%s dbname=%s user=%s password=%s',
            self::escapeLibpqValue($config['DB_HOST']),
            self::escapeLibpqValue($config['DB_PORT']),
            self::escapeLibpqValue($config['DB_DATABASE']),
            self::escapeLibpqValue($config['DB_USERNAME']),
            self::escapeLibpqValue($config['DB_PASSWORD'])
        );
    }
}
