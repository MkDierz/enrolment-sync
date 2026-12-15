<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Cli\Output;

use Dierz\EnrolmentSync\Core\RowOutcome;

/**
 * Prints exactly {"rows":[{...},{...}]} streamed row by row.
 */
final class JsonFormatter implements ResultFormatter
{
    private int $rowCount = 0;

    /** @param resource $stream */
    public function __construct(
        private $stream = STDOUT,
    ) {
    }

    public function begin(): void
    {
        $this->rowCount = 0;
        fwrite($this->stream, '{"rows":[');
    }

    public function row(RowOutcome $outcome): void
    {
        fwrite(
            $this->stream,
            ($this->rowCount > 0 ? ',' : '') . json_encode([
                'line' => $outcome->line,
                'action' => $outcome->action->value,
                'reason' => $outcome->reason->value,
            ]),
        );

        $this->rowCount++;
    }

    public function end(): void
    {
        fwrite($this->stream, ']}');
    }
}
