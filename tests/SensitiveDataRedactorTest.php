<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Logging\SensitiveDataRedactor;
use PHPUnit\Framework\TestCase;

class SensitiveDataRedactorTest extends TestCase
{
    protected function setUp(): void
    {
        SensitiveDataRedactor::reset();
    }

    protected function tearDown(): void
    {
        SensitiveDataRedactor::reset();
    }

    public function testIsSensitiveKeyMatchesAndAvoidsFalsePositives(): void
    {
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('password'));
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('user_password'));
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('x-api-key'));
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('api_token'));
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('Authorization'));
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('credit_card'));
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('cvv'));

        $this->assertFalse(SensitiveDataRedactor::isSensitiveKey('company'));
        $this->assertFalse(SensitiveDataRedactor::isSensitiveKey('compass'));
        $this->assertFalse(SensitiveDataRedactor::isSensitiveKey('customer_email'));
    }

    public function testAddSensitiveKeysExtendsRedaction(): void
    {
        $this->assertFalse(SensitiveDataRedactor::isSensitiveKey('custom_internal_code'));
        SensitiveDataRedactor::addSensitiveKeys(['custom_internal_code']);
        $this->assertTrue(SensitiveDataRedactor::isSensitiveKey('custom_internal_code'));
    }

    public function testRedactArrayMasksNestedSensitiveKeys(): void
    {
        $input = [
            'email' => 'user@example.com',
            'password' => 's3cr3t',
            'nested' => [
                'api_token' => 'tok_123',
                'amount' => 42.5,
                'authorization' => 'Bearer abc.def.ghi',
            ],
        ];

        $redacted = SensitiveDataRedactor::redactArray($input);
        $this->assertSame('user@example.com', $redacted['email']);
        $this->assertSame('[REDACTED]', $redacted['password']);
        $this->assertSame('[REDACTED]', $redacted['nested']['api_token']);
        $this->assertSame(42.5, $redacted['nested']['amount']);
        $this->assertSame('[REDACTED]', $redacted['nested']['authorization']);
    }

    public function testRedactStringMasksCardsJwtBearerDsnAndPem(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U';
        $pem = "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----";

        $this->assertStringContainsString('[REDACTED_CARD]', SensitiveDataRedactor::redactString('card 4532 0151 1283 0366'));
        $this->assertSame('order 1234567890123', SensitiveDataRedactor::redactString('order 1234567890123'));
        $this->assertSame('[REDACTED_TOKEN]', SensitiveDataRedactor::redactString($jwt));
        $this->assertSame('Bearer [REDACTED_TOKEN]', SensitiveDataRedactor::redactString('Bearer my_secret_token_999'));
        $this->assertSame('password=[REDACTED]', SensitiveDataRedactor::redactString("password='my secret'"));
        $this->assertSame(
            'postgres://app:[REDACTED]@db.internal/app',
            SensitiveDataRedactor::redactString('postgres://app:superpass@db.internal/app')
        );
        $this->assertSame('[REDACTED_KEY]', SensitiveDataRedactor::redactString($pem));
    }

    public function testSanitizeTextPreventsLogInjectionAndTruncates(): void
    {
        $raw = "hello\r\nFAKE_LOG_ENTRY\x00\tWorld";
        $this->assertSame('hello  FAKE_LOG_ENTRY World', SensitiveDataRedactor::sanitizeText($raw));

        $long = \str_repeat('a', 30);
        $this->assertSame(\str_repeat('a', 10) . '...[TRUNCATED]', SensitiveDataRedactor::sanitizeText($long, 10));
    }

    public function testRedactUriMasksSensitiveQueryParameters(): void
    {
        $uri = "/api/orders?token=abc123&page=2&api_key=xyz\r\n";
        $this->assertSame(
            '/api/orders?token=[REDACTED]&page=2&api_key=[REDACTED]',
            SensitiveDataRedactor::redactUri($uri)
        );
    }

    public function testFormatThrowableExcludesArgsAndCapsFrames(): void
    {
        $secret = 'never-leak-this-password';
        $generator = static function (string $password): \RuntimeException {
            return new \RuntimeException('Failed with password=' . $password, 500);
        };

        $exception = $generator($secret);
        $formatted = SensitiveDataRedactor::formatThrowable($exception, '23505', 3);

        $this->assertSame(\RuntimeException::class, $formatted['class']);
        $this->assertSame('Failed with password=[REDACTED]', $formatted['message']);
        $this->assertSame('23505', $formatted['db_error_code']);
        $this->assertLessThanOrEqual(3, \count($formatted['trace']));
        $this->assertNotEmpty($formatted['trace']);
        $this->assertArrayNotHasKey('args', $formatted['trace'][0]);
    }
}
