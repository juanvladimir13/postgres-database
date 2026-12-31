<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Dotenv;
use PHPUnit\Framework\TestCase;

class DotenvTest extends TestCase
{
    private const ENV_KEYS = [
        'DB_SECURITY_ENVIRONMENT',
        'DB_DATABASE',
        'DB_PASSWORD',
        'DB_HOST',
        'DB_PORT',
        'DB_USERNAME',
    ];

    protected function setUp(): void
    {
        $this->clearEnv();
    }

    protected function tearDown(): void
    {
        $this->clearEnv();
    }

    private function clearEnv(): void
    {
        foreach (self::ENV_KEYS as $key) {
            \putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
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
            $expected = "host=localhost port=5432 dbname=postgres user=postgres password=''";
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

        $expected = 'host=127.0.0.1 port=5433 dbname=test_db user=admin password=secret';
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

            $expected = 'host=db.example.com port=5432 dbname=app_db user=app_user password=12345';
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

            $expected = "host=child.local port=5432 dbname=child_db user=postgres password=''";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testEscapesSpecialCharactersForLibpq(): void
    {
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv("DB_PASSWORD=my 'secret' \\pass=1");

        $expected = "host=localhost port=5432 dbname=postgres user=postgres password='my \\'secret\\' \\\\pass=1'";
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

            $expected = "host=127.0.0.1 port=5432 dbname='  spaced#db  ' user=user#1 password=abc\"";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testEmptyValuesInEnvPreserveDefaults(): void
    {
        $this->runInTempDir(function (): void {
            \file_put_contents('./.env', "DB_HOST=\nDB_DATABASE=\nDB_PORT=\nDB_USERNAME=\nDB_PASSWORD=\n");

            $expected = "host=localhost port=5432 dbname=postgres user=postgres password=''";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }

    public function testDirectoryNamedEnvDoesNotEmitWarning(): void
    {
        $this->runInTempDir(function (): void {
            \mkdir('./.env');

            $expected = "host=localhost port=5432 dbname=postgres user=postgres password=''";
            $this->assertSame($expected, Dotenv::connectionStringPg());
        });
    }
}
