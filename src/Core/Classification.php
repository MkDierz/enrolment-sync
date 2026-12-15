<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

/**
 * The classifier's decision for one row. $row is the normalized row
 * the applier needs to write; it is null for skip, conflict and
 * unchanged decisions, which write nothing.
 */
final class Classification
{
    /** @param array<string, mixed>|null $row */
    public function __construct(
        public readonly Action $action,
        public readonly Reason $reason,
        public readonly ?array $row = null,
    ) {
    }
}
