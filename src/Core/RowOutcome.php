<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

/**
 * One row's result as reported to callers: its 1-based data line,
 * action and reason.
 */
final class RowOutcome
{
    public function __construct(
        public readonly int $line,
        public readonly Action $action,
        public readonly Reason $reason,
    ) {
    }
}
