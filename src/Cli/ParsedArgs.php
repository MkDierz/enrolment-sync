<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Cli;

/**
 * Result of parsing one command's arguments.
 * String options hold their value, flags hold true.
 */
final readonly class ParsedArgs
{
    /** @param array<string, string|bool> $options */
    public function __construct(
        private array $options = [],
    ) {
    }

    public function get(string $name): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    public function flag(string $name): bool
    {
        return ($this->options[$name] ?? false) === true;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }
}
