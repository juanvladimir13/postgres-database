<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

use PGDatabase\Contracts\DataRedactor;
use PGDatabase\Contracts\LogWriter;

final class FileLogWriter implements LogWriter
{
    public const DEFAULT_FILE_PREFIX = 'transactions';
    public const DEFAULT_RETENTION_DAYS = 30;
    public const DEFAULT_FILE_MODE = 0640;
    public const DEFAULT_DIR_MODE = 0750;

    private ?string $logDir = null;
    private string $filePrefix = self::DEFAULT_FILE_PREFIX;
    private ?int $retentionDays = null;
    private int $fileMode = self::DEFAULT_FILE_MODE;
    private int $dirMode = self::DEFAULT_DIR_MODE;
    private ?bool $enabled = null;
    private ?string $lastCleanupDate = null;
    /** @var (callable(string): void)|null */
    private $fallbackHandler = null;

    public function __construct(
        private readonly DataRedactor $redactor
    ) {
    }

    public function configure(
        ?string $logDir = null,
        ?int $retentionDays = null,
        ?string $filePrefix = null,
        ?int $fileMode = null,
        ?int $dirMode = null,
        ?bool $enabled = null
    ): void {
        if ($logDir !== null) {
            $trimmedDir = \trim($logDir);
            if ($trimmedDir === '' || !$this->isValidLogDir($trimmedDir)) {
                throw new \InvalidArgumentException(
                    \sprintf('Invalid log directory "%s". Path traversal and NUL bytes are not allowed.', $logDir)
                );
            }
            $this->logDir = \rtrim($trimmedDir, "/\\");
            $this->lastCleanupDate = null;
        }

        if ($retentionDays !== null) {
            $this->retentionDays = \max(0, $retentionDays);
        }

        if ($filePrefix !== null) {
            $cleanPrefix = \preg_replace('/[^a-zA-Z0-9_-]/', '', $filePrefix);
            $this->filePrefix = ($cleanPrefix !== null && $cleanPrefix !== '')
                ? $cleanPrefix
                : self::DEFAULT_FILE_PREFIX;
            $this->lastCleanupDate = null;
        }

        if ($fileMode !== null) {
            if ($fileMode < 0 || $fileMode > 0777) {
                throw new \InvalidArgumentException(
                    \sprintf('Invalid fileMode %d. Expected an octal permission between 0000 and 0777.', $fileMode)
                );
            }
            $this->fileMode = $fileMode;
        }

        if ($dirMode !== null) {
            if ($dirMode < 0 || $dirMode > 0777) {
                throw new \InvalidArgumentException(
                    \sprintf('Invalid dirMode %d. Expected an octal permission between 0000 and 0777.', $dirMode)
                );
            }
            $this->dirMode = $dirMode;
        }

        if ($enabled !== null) {
            $this->enabled = $enabled;
        }
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isEnabled(): bool
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        $env = \getenv('LOG_TRANSACTIONS_ENABLED');
        if (\is_string($env) && $env !== '') {
            return \strtolower(\trim($env)) === 'true';
        }

        return true;
    }

    /**
     * @param (callable(string): void)|null $handler
     */
    public function setFallbackHandler(?callable $handler): void
    {
        $this->fallbackHandler = $handler;
    }

    public function getLogDirectory(): string
    {
        if ($this->logDir !== null && $this->logDir !== '') {
            return $this->logDir;
        }

        $envDir = \getenv('LOG_DIR');
        if (\is_string($envDir)) {
            $trimmed = \trim($envDir);
            if ($trimmed !== '' && $this->isValidLogDir($trimmed)) {
                return \rtrim($trimmed, "/\\");
            }
        }

        return \dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs';
    }

    private function isValidLogDir(string $dir): bool
    {
        return !\str_contains($dir, "\0")
            && \preg_match('#(?:^|[\\\\/])\.\.(?:[\\\\/]|$)#', $dir) !== 1;
    }

    public function getLogFilePath(?\DateTimeInterface $date = null): string
    {
        $current = $date ?? new \DateTimeImmutable('now');
        $filename = \sprintf('%s-%s.log', $this->filePrefix, $current->format('Y-m-d'));

        return $this->getLogDirectory() . DIRECTORY_SEPARATOR . $filename;
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[\Override]
    public function write(array $entry): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $encoded = \json_encode(
            $entry,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (!\is_string($encoded)) {
            $this->dispatchFallback('Failed to encode transaction log entry as JSON');
            return;
        }

        $line = $encoded . "\n";
        $now = new \DateTimeImmutable('now');
        $dir = $this->getLogDirectory();
        $filePath = $this->getLogFilePath($now);

        $writeError = '';
        \set_error_handler(static function (int $severity, string $message) use (&$writeError): bool {
            $writeError = $message;
            return true;
        });

        /**
         * @psalm-suppress TaintedFile Log directory is configured via configure() or validated LOG_DIR (no NUL/..).
         */
        try {
            if (!\is_dir($dir)) {
                if (!\mkdir($dir, $this->dirMode, true) && !\is_dir($dir)) {
                    throw new \RuntimeException(
                        $writeError !== '' ? $writeError : 'Unable to create log directory'
                    );
                }
                \chmod($dir, $this->dirMode);
            }

            $today = $now->format('Y-m-d');
            if ($this->lastCleanupDate !== $today) {
                $this->cleanupOldLogs($dir, $now);
                $this->lastCleanupDate = $today;
            }

            $bytes = \file_put_contents($filePath, $line, FILE_APPEND | LOCK_EX);
            if ($bytes === false) {
                throw new \RuntimeException(
                    $writeError !== '' ? $writeError : 'Unable to write transaction log entry'
                );
            }

            \chmod($filePath, $this->fileMode);
        } catch (\Throwable $e) {
            $this->dispatchFallback($e->getMessage() . ' | ' . $encoded);
        } finally {
            \restore_error_handler();
        }
    }

    public function getEffectiveRetentionDays(): int
    {
        if ($this->retentionDays !== null) {
            return $this->retentionDays;
        }

        $envDays = \getenv('LOG_RETENTION_DAYS');
        if (\is_string($envDays) && \preg_match('/^[0-9]+$/', \trim($envDays)) === 1) {
            return (int) \trim($envDays);
        }

        return self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * @psalm-suppress TaintedFile Log directory is validated against NUL bytes and parent traversal.
     */
    private function cleanupOldLogs(string $dir, \DateTimeImmutable $now): void
    {
        $retentionDays = $this->getEffectiveRetentionDays();
        if ($retentionDays <= 0) {
            return;
        }

        $cutoff = $now->modify('-' . $retentionDays . ' days')->format('Y-m-d');
        $pattern = '/^' . \preg_quote($this->filePrefix, '/') . '-(\d{4}-\d{2}-\d{2})\.log$/';
        $entries = \scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if (\preg_match($pattern, $entry, $matches) !== 1) {
                continue;
            }

            if ($matches[1] < $cutoff) {
                $path = $dir . DIRECTORY_SEPARATOR . $entry;
                if (\is_file($path)) {
                    \unlink($path);
                }
            }
        }
    }

    private function dispatchFallback(string $message): void
    {
        $safeMessage = $this->redactor->sanitizeText($message, 4096);
        if ($this->fallbackHandler !== null) {
            ($this->fallbackHandler)($safeMessage);
            return;
        }

        \error_log('[TransactionLogger fallback] ' . $safeMessage);
    }
}
