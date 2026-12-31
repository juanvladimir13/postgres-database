<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Models;

final class ValueExtractor
{
    private const DEFAULT_JSON_MAX_DEPTH = 32;

    /**
     * @param array<string, array{
     *     datatype?: string,
     *     default?: mixed,
     *     nullable?: bool,
     *     max_length?: int,
     *     max_depth?: int
     * }> $attributes
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function extract(array $attributes, array $request): array
    {
        $newValues = [];

        foreach ($attributes as $key => $options) {
            $dataType = $options['datatype'] ?? DataType::STRING;
            $defaultValue = $options['default'] ?? null;
            $nullable = (bool) ($options['nullable'] ?? false);
            $maxLength = isset($options['max_length']) ? (int) $options['max_length'] : null;
            $maxDepth = \max(1, \min((int) ($options['max_depth'] ?? self::DEFAULT_JSON_MAX_DEPTH), 512));

            $rawValue = $request[$key] ?? $defaultValue;

            if ($rawValue === null && $nullable) {
                $newValues[$key] = null;
                continue;
            }

            $newValues[$key] = match ($dataType) {
                DataType::INT => \is_numeric($rawValue)
                    ? (int) $rawValue
                    : (\is_numeric($defaultValue) ? (int) $defaultValue : 0),
                DataType::FLOAT => \is_numeric($rawValue)
                    ? (float) $rawValue
                    : (\is_numeric($defaultValue) ? (float) $defaultValue : 0.0),
                DataType::BOOL => ($rawValue === '' && $defaultValue !== null)
                    ? (bool) $defaultValue
                    : (\filter_var($rawValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $defaultValue),
                DataType::STRING => self::applyMaxLength(
                    self::stripNulBytes(\trim(\is_string($rawValue) ? $rawValue : self::toScalarString($defaultValue))),
                    $maxLength
                ),
                DataType::STRING_UPPER => self::applyMaxLength(
                    self::stripNulBytes(
                        \strtoupper(\trim(\is_string($rawValue) ? $rawValue : self::toScalarString($defaultValue)))
                    ),
                    $maxLength
                ),
                DataType::UTF8 => self::applyMaxLength(self::toUtf8String($rawValue, $defaultValue), $maxLength),
                DataType::UTF8_UPPER => self::applyMaxLength(
                    \mb_strtoupper(self::toUtf8String($rawValue, $defaultValue), 'UTF-8'),
                    $maxLength
                ),
                DataType::DATE => self::extractDate($rawValue, $defaultValue, 'Y-m-d', $nullable),
                DataType::DATETIME => self::extractDate($rawValue, $defaultValue, 'Y-m-d H:i:s', $nullable),
                DataType::ARRAY => self::extractArray($rawValue, $defaultValue, $maxDepth),
                DataType::JSON => self::extractJson($rawValue, $defaultValue, $maxDepth),
                DataType::OBJECT => self::extractObject($rawValue, $defaultValue, $maxDepth),
                default => self::applyMaxLength(self::stripNulBytes(self::toScalarString($rawValue)), $maxLength),
            };
        }

        return $newValues;
    }

    private static function stripNulBytes(string $value): string
    {
        return \str_replace("\0", '', $value);
    }

    private static function applyMaxLength(string $value, ?int $maxLength): string
    {
        if ($maxLength === null || $maxLength <= 0) {
            return $value;
        }

        return \mb_substr($value, 0, $maxLength, 'UTF-8');
    }

    private static function toScalarString(mixed $value): string
    {
        return (\is_scalar($value) || $value instanceof \Stringable) ? (string) $value : '';
    }

    private static function toUtf8String(mixed $value, mixed $defaultValue): string
    {
        $source = \is_string($value) ? $value : self::toScalarString($defaultValue);
        $trimmed = \trim(self::stripNulBytes($source));
        $encoding = \mb_detect_encoding($trimmed, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);

        $converted = \mb_convert_encoding($trimmed, 'UTF-8', $encoding !== false ? $encoding : 'UTF-8');
        return $converted !== false ? $converted : $trimmed;
    }

    private static function parseStrictDate(string $value, string $targetFormat): ?string
    {
        $formats = $targetFormat === 'Y-m-d'
            ? ['!Y-m-d']
            : ['!Y-m-d H:i:s', '!Y-m-d\TH:i:s', '!Y-m-d\TH:i:sP', '!Y-m-d\TH:i:s.uP'];

        foreach ($formats as $format) {
            $dt = \DateTimeImmutable::createFromFormat($format, $value);
            if ($dt === false) {
                continue;
            }

            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                return $dt->format($targetFormat);
            }
        }

        return null;
    }

    private static function extractDate(
        mixed $rawValue,
        mixed $defaultValue,
        string $format,
        bool $nullable
    ): ?string {
        if ($rawValue instanceof \DateTimeInterface) {
            return $rawValue->format($format);
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $parsed = self::parseStrictDate(\trim($rawValue), $format);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        if ($defaultValue instanceof \DateTimeInterface) {
            return $defaultValue->format($format);
        }

        if (\is_string($defaultValue) && \trim($defaultValue) !== '') {
            $parsedDefault = self::parseStrictDate(\trim($defaultValue), $format);
            if ($parsedDefault !== null) {
                return $parsedDefault;
            }
        }

        return $nullable ? null : '';
    }

    /**
     * @param int<1, 512> $maxDepth
     * @return array<int|string, mixed>
     */
    private static function extractArray(mixed $rawValue, mixed $defaultValue, int $maxDepth): array
    {
        if (\is_array($rawValue)) {
            return $rawValue;
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $decoded = \json_decode($rawValue, true, $maxDepth);
            if (\json_last_error() === JSON_ERROR_NONE && \is_array($decoded)) {
                return $decoded;
            }
        }

        return \is_array($defaultValue) ? $defaultValue : [];
    }

    /**
     * @param int<1, 512> $maxDepth
     */
    private static function extractJson(mixed $rawValue, mixed $defaultValue, int $maxDepth): string
    {
        if (\is_array($rawValue) || \is_object($rawValue)) {
            try {
                return \json_encode($rawValue, JSON_THROW_ON_ERROR, $maxDepth);
            } catch (\JsonException) {
                // Fall back to default value.
            }
        } elseif (\is_string($rawValue) && \json_validate($rawValue, $maxDepth)) {
            return \trim($rawValue);
        }

        if (\is_array($defaultValue) || \is_object($defaultValue)) {
            try {
                return \json_encode($defaultValue, JSON_THROW_ON_ERROR, $maxDepth);
            } catch (\JsonException) {
                return '{}';
            }
        }

        if (\is_string($defaultValue) && \json_validate($defaultValue, $maxDepth)) {
            return \trim($defaultValue);
        }

        return '{}';
    }

    /**
     * @param int<1, 512> $maxDepth
     */
    private static function extractObject(mixed $rawValue, mixed $defaultValue, int $maxDepth): object
    {
        if (\is_object($rawValue)) {
            return $rawValue;
        }

        if (\is_array($rawValue)) {
            return (object) $rawValue;
        }

        if (\is_string($rawValue) && \trim($rawValue) !== '') {
            $decoded = \json_decode($rawValue, false, $maxDepth);
            if (\json_last_error() === JSON_ERROR_NONE && \is_object($decoded)) {
                return $decoded;
            }
        }

        if (\is_object($defaultValue)) {
            return $defaultValue;
        }

        if (\is_array($defaultValue)) {
            return (object) $defaultValue;
        }

        return new \stdClass();
    }
}
