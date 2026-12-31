<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Postgres;
use PHPUnit\Framework\TestCase;

class PostgresTest extends TestCase
{
    protected function setUp(): void
    {
        Postgres::reset();
        // Force 127.0.0.1 instead of localhost for an immediate "Connection refused"
        // instead of an OS DNS/timeout delay.
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_HOST=127.0.0.1');
        \putenv('DB_PORT=5432');
    }

    protected function tearDown(): void
    {
        Postgres::reset();
        \putenv('DB_SECURITY_ENVIRONMENT');
        \putenv('DB_HOST');
        \putenv('DB_PORT');
    }

    public function testIsConnectedReturnsFalseWhenNoDbAvailable(): void
    {
        $this->assertFalse(Postgres::isConnected());
    }

    public function testGetErrorReturnsEmptyStringBeforeConnectAndMessageAfterFailure(): void
    {
        $this->assertSame('', Postgres::getError());
        $this->assertFalse(Postgres::isConnected());
        $this->assertNotSame('', Postgres::getError());
    }

    public function testCloseIsSafeBeforeAndAfterFailedConnection(): void
    {
        Postgres::close();
        $this->assertFalse(Postgres::isConnected());
        Postgres::close();
        $this->assertSame('', Postgres::getError());
    }

    public function testFetchAllReturnsEmptyArrayWhenNotConnected(): void
    {
        $this->assertSame([], Postgres::fetchAll('SELECT * FROM users'));
    }

    public function testFetchAllParamsReturnsEmptyArrayWhenNotConnected(): void
    {
        $this->assertSame([], Postgres::fetchAllParams('SELECT * FROM users WHERE id = $1', [1]));
    }

    public function testInsertReturnsZeroWhenEmptyOrNotConnected(): void
    {
        $this->assertSame(0, Postgres::insert('users', []));
        $this->assertSame(0, Postgres::insert('users', ['name' => 'John']));
    }

    public function testUpdateReturnsFalseWhenEmptyOrNotConnected(): void
    {
        $this->assertFalse(Postgres::update('users', [], ['id' => 1]));
        $this->assertFalse(Postgres::update('users', ['name' => 'John'], []));
        $this->assertFalse(Postgres::update('users', ['name' => 'John'], ['id' => 1]));
    }

    public function testDeleteReturnsFalseWhenEmptyOrNotConnected(): void
    {
        $this->assertFalse(Postgres::delete('users', []));
        $this->assertFalse(Postgres::delete('users', ['id' => 1]));
    }

    public function testQuoteIdentifierHandlesSimpleSchemaAndQuotes(): void
    {
        $this->assertSame('"users"', Postgres::quoteIdentifier('users'));
        $this->assertSame('"public"."users"', Postgres::quoteIdentifier('public.users'));
        $this->assertSame('"user""name"', Postgres::quoteIdentifier('user"name'));
    }

    public function testQuoteIdentifierRejectsEmptyAndNul(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Postgres::quoteIdentifier('');
    }

    public function testQuoteIdentifierRejectsNulByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Postgres::quoteIdentifier("users\0extra");
    }

    public function testNormalizeParamsConvertsBooleans(): void
    {
        $this->assertSame(
            ['true', 'false', null, 42, 3.14, 'text'],
            Postgres::normalizeParams([true, false, null, 42, 3.14, 'text'])
        );
    }
}
