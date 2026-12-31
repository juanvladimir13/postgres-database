<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

final class TransactionContextRegistry
{
    /** @var list<TransactionContext> */
    private array $stack = [];
    /** @var array<string, TransactionContext> */
    private array $byId = [];
    private ?string $processEmail = null;

    /**
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $metadata
     */
    public function start(string $processName, array $origin = [], array $metadata = []): TransactionContext
    {
        $email = $this->stack === []
            ? $this->processEmail
            : $this->stack[\count($this->stack) - 1]->getEmail();
        if ($this->stack === []) {
            $this->processEmail = null;
        }

        $context = TransactionContext::create($processName, $origin, $metadata, $email);
        $this->stack[] = $context;
        $this->byId[$context->getTransactionId()] = $context;

        return $context;
    }

    public function getActive(): ?TransactionContext
    {
        if ($this->stack === []) {
            return null;
        }

        return $this->stack[\count($this->stack) - 1];
    }

    public function getById(string $transactionId): ?TransactionContext
    {
        return $this->byId[$transactionId] ?? null;
    }

    public function resolve(?string $transactionId = null): ?TransactionContext
    {
        if ($transactionId !== null) {
            return $this->getById($transactionId);
        }

        return $this->getActive();
    }

    public function bindProcessEmail(string $email): void
    {
        $this->processEmail = $email;
    }

    public function getProcessEmail(): ?string
    {
        return $this->processEmail;
    }

    public function clearProcessEmail(): void
    {
        $this->processEmail = null;
    }

    public function close(TransactionContext $context, TransactionStatus $finalStatus): void
    {
        $context->setStatus($finalStatus);
        unset($this->byId[$context->getTransactionId()]);

        $filtered = [];
        foreach ($this->stack as $item) {
            if ($item->getTransactionId() !== $context->getTransactionId()) {
                $filtered[] = $item;
            }
        }

        $this->stack = $filtered;
    }

    public function reset(): void
    {
        $this->stack = [];
        $this->byId = [];
        $this->processEmail = null;
    }
}
