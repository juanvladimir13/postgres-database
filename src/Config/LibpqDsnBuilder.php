<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Config;

final class LibpqDsnBuilder
{
    public static function escapeValue(#[\SensitiveParameter] string $value): string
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

    public static function build(DatabaseConfig $config, bool $redactPassword = false): string
    {
        $password = $redactPassword ? '***' : $config->password;
        $dsn = \sprintf(
            'host=%s port=%s dbname=%s user=%s password=%s sslmode=%s connect_timeout=%s',
            self::escapeValue($config->host),
            self::escapeValue($config->port),
            self::escapeValue($config->database),
            self::escapeValue($config->username),
            self::escapeValue($password),
            self::escapeValue($config->sslMode),
            self::escapeValue($config->connectTimeout)
        );

        foreach (
            [
                'sslrootcert' => $config->sslRootCert,
                'sslcert' => $config->sslCert,
                'sslkey' => $config->sslKey,
            ] as $option => $value
        ) {
            if ($value !== '') {
                $dsn .= \sprintf(' %s=%s', $option, self::escapeValue($value));
            }
        }

        return $dsn;
    }
}
