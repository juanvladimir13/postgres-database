<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Dotenv;
use PHPUnit\Framework\TestCase;

class DotenvTest extends TestCase
{
    private const ENV_KEYS = [
        'DB_SECURITY_ENVIRONMENT',
        'DB_STRICT_ENV',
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

    protected function setUp(): void
    {
        Dotenv::reset();
        $this->clearEnv();
    }

    protected function tearDown(): void
    {
        Dotenv::reset();
        $this->clearEnv();
    }

    private function clearEnv(): void
    {
        foreach (self::ENV_KEYS as $key) {
            \putenv($key);
            unset($_ENV[$key]);
        }
    }

    private function runInTempDir(callable $callback): void
    {
        $originalDir = \getcwd();
        if ($originalDir === false) {
            $this->fail('Could not determine current working directory.');
        }

        $tmpDir = \sys_get_temp_dir() . '/pg_test_dir_' . \uniqid('', true);
        \mkdir($tmpDir);

        try {
            \chdir($tmpDir);
            $callback($tmpDir);
        } finally {
            \chdir($originalDir);
            $this->removeDirectory($tmpDir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        $items = \scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (\is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                \unlink($path);
            }
        }

        \rmdir($dir);
    }

    public function testDefaultConnectionStringWhenNoEnvFile(): void
    {
        $this->runInTempDir(function (): void {
            $expected = "host=localhost port=5432 dbname=postgres user=postgres password='' sslmode=prefer connect_timeout=5";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testConnectionStringWithSecurityEnvironment(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_DATABASE=test_db');
        \putenv('DB_PASSWORD=secret');
        \putenv('DB_HOST=127.0.0.1');
        \putenv('DB_PORT=5433');
        \putenv('DB_USERNAME=admin');

        $expected = 'host=127.0.0.1 port=5433 dbname=test_db user=admin password=secret sslmode=require connect_timeout=5';
        $this->assertSame($expected, Dotenv::connectionStringPg());
    }

    public function testConnectionStringWithEnvFile(): void
    {
        $this->runInTempDir(function (): void {
            $envContent = <<<ENV
# Configuración de base de datos
DB_DATABASE=app_db
DB_PASSWORD=12345
DB_HOST=db.example.com
DB_PORT=5432
DB_USERNAME=app_user
ENV;

            \file_put_contents('./.env', $envContent);

            $expected = 'host=db.example.com port=5432 dbname=app_db user=app_user password=12345 sslmode=prefer connect_timeout=5';
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testCurrentDirEnvTakesPrecedenceOverParentDir(): void
    {
        $this->runInTempDir(function (string $tmpDir): void {
            \file_put_contents($tmpDir . '/.env', "DB_DATABASE=parent_db\nDB_HOST=parent.local\n");
            $subDir = $tmpDir . '/sub';
            \mkdir($subDir);
            \file_put_contents($subDir . '/.env', "DB_DATABASE=child_db\nDB_HOST=child.local\n");
            \chdir($subDir);

            $expected = "host=child.local port=5432 dbname=child_db user=postgres password='' sslmode=prefer connect_timeout=5";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testEscapesSpecialCharactersForLibpq(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv("DB_PASSWORD=my 'secret' \\pass=1");

        $expected = "host=localhost port=5432 dbname=postgres user=postgres password='my \\'secret\\' \\\\pass=1' sslmode=require connect_timeout=5";
        $this->assertSame($expected, Dotenv::connectionStringPg());
    }

    public function testParseDotenvHandlesQuotesCommentsAndExport(): void
    {
        $this->runInTempDir(function (): void {
            $envContent = <<<ENV
export DB_HOST=127.0.0.1 # inline comment
DB_DATABASE="  spaced#db  "
DB_USERNAME='user#1' # another comment
DB_PASSWORD=abc"
ENV;

            \file_put_contents('./.env', $envContent);

            $expected = "host=127.0.0.1 port=5432 dbname='  spaced#db  ' user=user#1 password=abc\" sslmode=prefer connect_timeout=5";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testEmptyValuesInEnvPreserveDefaults(): void
    {
        $this->runInTempDir(function (): void {
            \file_put_contents('./.env', "DB_HOST=\nDB_DATABASE=\nDB_PORT=\nDB_USERNAME=\nDB_PASSWORD=\n");

            $expected = "host=localhost port=5432 dbname=postgres user=postgres password='' sslmode=prefer connect_timeout=5";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testDirectoryNamedEnvDoesNotEmitWarning(): void
    {
        $this->runInTempDir(function (): void {
            \mkdir('./.env');

            $expected = "host=localhost port=5432 dbname=postgres user=postgres password='' sslmode=prefer connect_timeout=5";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testTlsOptionsAndTimeouts(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_SSLMODE=verify-full');
        \putenv('DB_CONNECT_TIMEOUT=10');
        \putenv('DB_STATEMENT_TIMEOUT=5000');
        \putenv('DB_SSLROOTCERT=/etc/ssl/certs/ca.pem');
        \putenv('DB_SSLCERT=/etc/ssl/certs/client.pem');
        \putenv('DB_SSLKEY=/etc/ssl/private/client.key');

        $expected = "host=localhost port=5432 dbname=postgres user=postgres password='' sslmode=verify-full connect_timeout=10"
            . ' sslrootcert=/etc/ssl/certs/ca.pem sslcert=/etc/ssl/certs/client.pem sslkey=/etc/ssl/private/client.key';

        $this->assertSame($expected, Dotenv::connectionStringPg());
        $this->assertSame(5000, Dotenv::statementTimeoutMs());
    }

    public function testInvalidSslModeThrowsException(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_SSLMODE=invalid');

        $this->expectException(\InvalidArgumentException::class);
        Dotenv::connectionStringPg();
    }

    public function testInvalidConnectTimeoutThrowsException(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_CONNECT_TIMEOUT=0');

        $this->expectException(\InvalidArgumentException::class);
        Dotenv::connectionStringPg();
    }

    public function testRedactedConnectionStringMasksPassword(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_PASSWORD=super-secret-password');

        $redacted = Dotenv::redactedConnectionString();
        $this->assertStringContainsString('password=***', $redacted);
        $this->assertStringNotContainsString('super-secret-password', $redacted);
    }

    public function testRejectsNulAndNewlineInValues(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv("DB_HOST=127.0.0.1\nhost=evil.example");

        $this->expectException(\InvalidArgumentException::class);
        Dotenv::connectionStringPg();
    }

    public function testSetEnvFileExplicitPathAndMissingFailure(): void
    {
        $this->runInTempDir(function (string $tmpDir): void {
            $custom = $tmpDir . '/custom.env';
            \file_put_contents($custom, "DB_HOST=custom.local\nDB_DATABASE=custom_db\nDB_USERNAME=app_user\n");
            Dotenv::setEnvFile($custom);

            $this->assertStringContainsString('host=custom.local', Dotenv::connectionStringPg());

            Dotenv::setEnvFile($tmpDir . '/missing.env');
            $this->expectException(\RuntimeException::class);
            Dotenv::connectionStringPg();
        });
    }

    public function testStrictModeFailsWhenRequiredEnvVarsMissing(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_STRICT_ENV=true');
        \putenv('DB_HOST=127.0.0.1');

        $this->expectException(\RuntimeException::class);
        Dotenv::connectionStringPg();
    }

    public function testStrictModeFailsWhenRequiredDotenvVarsMissing(): void
    {
        $this->runInTempDir(function (): void {
            \file_put_contents('./.env', "DB_STRICT_ENV=true\nDB_HOST=127.0.0.1\n");

            $this->expectException(\RuntimeException::class);
            Dotenv::connectionStringPg();
        });
    }
}
