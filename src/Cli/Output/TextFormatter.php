<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Cli\Output;

use Dierz\EnrolmentSync\Core\RowOutcome;

/**
 * Prints one "Line N: action (reason)" line per outcome, plus a
 * final Summary counts line.
 */
final class TextFormatter implements ResultFormatter
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @param resource $stream */
    public function __construct(
        private $stream = STDOUT,
    ) {
    }

    public function begin(): void
    {
        $this->counts = [
            'create' => 0,
            'update' => 0,
            'unchanged' => 0,
            'skip' => 0,
            'conflict' => 0,
        ];
    }

    public function row(RowOutcome $outcome): void
    {
        fwrite(
            $this->stream,
            "Line {$outcome->line}: {$outcome->action->value} ({$outcome->reason->value})\n",
        );

        if (isset($this->counts[$outcome->action->value])) {
            $this->counts[$outcome->action->value]++;
        }
    }

    public function end(): void
    {
        fwrite(
            $this->stream,
            'Summary: create: ' . $this->counts['create']
                . ', update: ' . $this->counts['update']
                . ', unchanged: ' . $this->counts['unchanged']
                . ', skip: ' . $this->counts['skip']
                . ', conflict: ' . $this->counts['conflict'] . "\n",
        );
    }
}
