<?php

/**
 * @author juanvladimir13
 * @see https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Contracts;

use PGDatabase\Config\DatabaseConfig;

interface ConnectionConfigProvider
{
    public function loadConfig(): DatabaseConfig;

    public function getConnectionString(): string;

    public function getRedactedConnectionString(): string;

    public function getStatementTimeoutMs(): ?int;
}
