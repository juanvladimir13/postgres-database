<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Config;

final class DotenvParser
{
    /**
     * @return array<string, string>
     */
    public static function parseFile(string $file): array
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
}
