<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Contracts;

interface LogWriter
{
    /**
     * @param array<string, mixed> $entry
     */
    public function write(array $entry): void;
}
