<?php

/**
 * @author Juan Vladimir <juanvladimir13@gmail.com>
 * @link https://github.com/juanvladimir13
 */

declare(strict_types=1);

namespace PGDatabase\Logging;

enum TransactionStatus: string
{
    case STARTED = 'STARTED';
    case IN_PROGRESS = 'IN_PROGRESS';
    case COMMITTED = 'COMMITTED';
    case ROLLED_BACK = 'ROLLED_BACK';
    case FAILED = 'FAILED';
}
