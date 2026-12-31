<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Logging\LogLevel;
use PGDatabase\Logging\TransactionLogger;
use PHPUnit\Framework\TestCase;

class TransactionLoggerTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        TransactionLogger::reset();
        $this->tmpDir = \sys_get_temp_dir() . '/pg_tx_log_test_' . \uniqid('', true);
        TransactionLogger::configure(logDir: $this->tmpDir, retentionDays: 7);
    }

    protected function tearDown(): void
    {
        TransactionLogger::reset();
        $this->removeDirectory($this->tmpDir);
    }

    private function removeDirectory(string $path): void
    {
        if (\is_file($path)) {
            \unlink($path);
            return;
        }

        if (!\is_dir($path)) {
            return;
        }

        $items = \scandir($path);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->removeDirectory($path . DIRECTORY_SEPARATOR . $item);
            }
        }

        \rmdir($path);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readEntries(): array
    {
        $file = TransactionLogger::getLogFilePath();
        $this->assertFileExists($file);
        $lines = \file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);

        $entries = [];
        foreach ($lines as $line) {
            $decoded = \json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $entries[] = $decoded;
        }

        return $entries;
    }

    public function testWritesValidNdjsonWithSecurePermissions(): void
    {
        $ctx = TransactionLogger::start('users.create', ['password' => 'secret']);
        TransactionLogger::commit($ctx->getTransactionId());

        $logFile = TransactionLogger::getLogFilePath();
        $this->assertSame(0640, \fileperms($logFile) & 0777);
        $this->assertSame(0750, \fileperms($this->tmpDir) & 0777);

        $entries = $this->readEntries();
        $this->assertCount(2, $entries);

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/',
            (string) $entries[0]['timestamp']
        );
        $this->assertSame('INFO', $entries[0]['level']);
        $this->assertSame('STARTED', $entries[0]['status']);
        $this->assertSame('[REDACTED]', $entries[0]['metadata']['password']);
        $this->assertSame('COMMITTED', $entries[1]['status']);
        $this->assertArrayHasKey('metrics', $entries[1]);
    }

    public function testDetectOriginForCliAndHttp(): void
    {
        $cli = TransactionLogger::detectOrigin(['SCRIPT_NAME' => 'bin/job.php'], 'cli');
        $this->assertSame('cli', $cli['channel']);
        $this->assertSame('bin/job.php', $cli['script']);

        $http = TransactionLogger::detectOrigin([
            'REQUEST_METHOD' => 'post',
            'REQUEST_URI' => '/api/pay?token=abc&ok=1',
            'REMOTE_ADDR' => '192.0.2.10',
        ], 'fpm-fcgi');
        $this->assertSame('http', $http['channel']);
        $this->assertSame('POST', $http['method']);
        $this->assertSame('/api/pay?token=[REDACTED]&ok=1', $http['uri']);
        $this->assertSame('192.0.2.10', $http['ip']);
    }

    public function testDailyRotationCleansUpExpiredLogFiles(): void
    {
        \mkdir($this->tmpDir, 0750, true);
        $oldFile = $this->tmpDir . '/transactions-2020-01-01.log';
        $todayFile = TransactionLogger::getLogFilePath();
        $otherFile = $this->tmpDir . '/keep-me.txt';

        \file_put_contents($oldFile, "{}\n");
        \file_put_contents($otherFile, "keep\n");

        TransactionLogger::log(LogLevel::INFO, 'rotation.test');

        $this->assertFileDoesNotExist($oldFile);
        $this->assertFileExists($todayFile);
        $this->assertFileExists($otherFile);
    }

    public function testFailSafeUsesFallbackWhenWriteFails(): void
    {
        $blockedPath = \sys_get_temp_dir() . '/pg_tx_log_blocked_' . \uniqid('', true);
        \file_put_contents($blockedPath, 'not a directory');

        $fallbacks = [];
        TransactionLogger::configure(logDir: $blockedPath);
        TransactionLogger::setFallbackHandler(static function (string $message) use (&$fallbacks): void {
            $fallbacks[] = $message;
        });

        try {
            $ctx = TransactionLogger::start('orders.fail_safe');
            TransactionLogger::commit($ctx->getTransactionId());
        } finally {
            \unlink($blockedPath);
        }

        $this->assertCount(2, $fallbacks);
        $this->assertStringContainsString('orders.fail_safe', $fallbacks[0]);
    }

    public function testConfigureRetentionDaysTakesPrecedenceOverEnv(): void
    {
        \putenv('LOG_RETENTION_DAYS=5');
        TransactionLogger::configure(retentionDays: 0);

        try {
            $method = new \ReflectionMethod(TransactionLogger::class, 'getEffectiveRetentionDays');
            $this->assertSame(0, $method->invoke(null));
        } finally {
            \putenv('LOG_RETENTION_DAYS');
        }
    }

    public function testConfigureRejectsInvalidFileMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TransactionLogger::configure(fileMode: 640);
    }

    public function testConfigureRejectsInvalidDirMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TransactionLogger::configure(dirMode: -1);
    }
}
