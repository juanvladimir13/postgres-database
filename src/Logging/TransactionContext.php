<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

class TransactionContext
{
    private readonly string $transactionId;
    private readonly string $processName;
    private readonly string $startedAt;
    private readonly int $startHrTimeNs;
    /** @var array<string, mixed> */
    private readonly array $origin;
    private TransactionStatus $status;
    private ?string $email;
    /** @var list<array<string, mixed>> */
    private array $operations = [];
    /** @var array<string, mixed> */
    private array $metadata;

    /** @var list<self> */
    private static array $stack = [];
    /** @var array<string, self> */
    private static array $byId = [];
    private static ?string $processEmail = null;

    /**
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $metadata
     */
    private function __construct(
        string $processName,
        array $origin,
        array $metadata,
        ?string $email
    ) {
        $this->transactionId = self::generateUuidV4();
        $this->processName = $processName;
        $this->startedAt = (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.uP');
        $this->startHrTimeNs = \hrtime(true);
        $this->origin = $origin;
        $this->status = TransactionStatus::STARTED;
        $this->email = $email;
        $this->metadata = $metadata;
    }

    public static function generateUuidV4(): string
    {
        $bytes = \random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return \sprintf(
            '%s-%s-%s-%s-%s',
            \bin2hex(\substr($bytes, 0, 4)),
            \bin2hex(\substr($bytes, 4, 2)),
            \bin2hex(\substr($bytes, 6, 2)),
            \bin2hex(\substr($bytes, 8, 2)),
            \bin2hex(\substr($bytes, 10, 6))
        );
    }

    /**
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $metadata
     */
    public static function start(string $processName, array $origin = [], array $metadata = []): self
    {
        $email = self::$stack === [] ? self::$processEmail : self::$stack[0]->email;
        if (self::$stack === []) {
            self::$processEmail = null;
        }

        $context = new self($processName, $origin, $metadata, $email);
        self::$stack[] = $context;
        self::$byId[$context->transactionId] = $context;

        return $context;
    }

    public static function getActive(): ?self
    {
        if (self::$stack === []) {
            return null;
        }

        return self::$stack[\count(self::$stack) - 1];
    }

    public static function getById(string $transactionId): ?self
    {
        return self::$byId[$transactionId] ?? null;
    }

    public static function resolve(?string $transactionId = null): ?self
    {
        if ($transactionId !== null) {
            return self::getById($transactionId);
        }

        return self::getActive();
    }

    public static function bindProcessEmail(string $email): void
    {
        self::$processEmail = $email;
    }

    public static function getProcessEmail(): ?string
    {
        return self::$processEmail;
    }

    public static function clearProcessEmail(): void
    {
        self::$processEmail = null;
    }

    public static function close(self $context, TransactionStatus $finalStatus): void
    {
        $context->status = $finalStatus;
        unset(self::$byId[$context->transactionId]);

        $filtered = [];
        foreach (self::$stack as $item) {
            if ($item->transactionId !== $context->transactionId) {
                $filtered[] = $item;
            }
        }

        self::$stack = $filtered;
    }

    public static function reset(): void
    {
        self::$stack = [];
        self::$byId = [];
        self::$processEmail = null;
    }

    public function getTransactionId(): string
    {
        return $this->transactionId;
    }

    public function getProcessName(): string
    {
        return $this->processName;
    }

    public function getStartedAt(): string
    {
        return $this->startedAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrigin(): array
    {
        return $this->origin;
    }

    public function getStatus(): TransactionStatus
    {
        return $this->status;
    }

    public function setStatus(TransactionStatus $status): void
    {
        $this->status = $status;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function mergeMetadata(array $metadata): void
    {
        if ($metadata === []) {
            return;
        }

        $this->metadata = \array_merge($this->metadata, $metadata);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getOperations(): array
    {
        return $this->operations;
    }

    /**
     * @param array<string, mixed> $operation
     */
    public function addOperation(array $operation): void
    {
        $this->operations[] = $operation;
        if ($this->status === TransactionStatus::STARTED) {
            $this->status = TransactionStatus::IN_PROGRESS;
        }
    }

    public function getDurationMs(): float
    {
        return \round((\hrtime(true) - $this->startHrTimeNs) / 1_000_000, 3);
    }

    /**
     * @return array{
     *     duration_ms: float,
     *     memory_peak_bytes: int,
     *     memory_peak_mb: float,
     *     operations_count: int
     * }
     */
    public function getMetrics(): array
    {
        $peakBytes = \memory_get_peak_usage(true);

        return [
            'duration_ms' => $this->getDurationMs(),
            'memory_peak_bytes' => $peakBytes,
            'memory_peak_mb' => \round($peakBytes / 1_048_576, 3),
            'operations_count' => \count($this->operations),
        ];
    }
}
