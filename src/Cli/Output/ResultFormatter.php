<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Cli\Output;

use Dierz\EnrolmentSync\Core\RowOutcome;

/**
 * Streaming formatter for import outcomes: begin() once, row()
 * per outcome, end() once. Implementations write as they go and
 * never accumulate rows.
 */
interface ResultFormatter
{
    public function begin(): void;

    public function row(RowOutcome $outcome): void;

    public function end(): void;
}
