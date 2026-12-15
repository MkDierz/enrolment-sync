<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

/**
 * One row's plan: its line plus the classification apply() writes.
 */
final class PlannedRow
{
    public function __construct(
        public readonly int $line,
        public readonly Classification $classification,
    ) {
    }
}
