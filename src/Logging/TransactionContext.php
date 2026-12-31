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

    private static ?TransactionContextRegistry $defaultRegistry = null;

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

    /**
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $metadata
     */
    public static function create(
        string $processName,
        array $origin = [],
        array $metadata = [],
        ?string $email = null
    ): self {
        return new self($processName, $origin, $metadata, $email);
    }

    public static function defaultRegistry(): TransactionContextRegistry
    {
        if (!self::$defaultRegistry instanceof TransactionContextRegistry) {
            self::$defaultRegistry = new TransactionContextRegistry();
        }

        return self::$defaultRegistry;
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
        return self::defaultRegistry()->start($processName, $origin, $metadata);
    }

    public static function getActive(): ?self
    {
        return self::defaultRegistry()->getActive();
    }

    public static function getById(string $transactionId): ?self
    {
        return self::defaultRegistry()->getById($transactionId);
    }

    public static function resolve(?string $transactionId = null): ?self
    {
        return self::defaultRegistry()->resolve($transactionId);
    }

    public static function bindProcessEmail(string $email): void
    {
        self::defaultRegistry()->bindProcessEmail($email);
    }

    public static function getProcessEmail(): ?string
    {
        return self::defaultRegistry()->getProcessEmail();
    }

    public static function clearProcessEmail(): void
    {
        self::defaultRegistry()->clearProcessEmail();
    }

    public static function close(self $context, TransactionStatus $finalStatus): void
    {
        self::defaultRegistry()->close($context, $finalStatus);
    }

    public static function reset(): void
    {
        self::defaultRegistry()->reset();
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
