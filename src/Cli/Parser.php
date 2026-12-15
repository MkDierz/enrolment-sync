<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Cli;

use InvalidArgumentException;

/**
 * Parses the tokens after a command name against that command's option spec.
 *
 * Spec format, per option name (without the leading --):
 *   'file'    => ['takesValue' => true]
 *   'format'  => ['takesValue' => true, 'allowed' => ['json', 'text'], 'default' => 'text']
 *   'dry-run' => ['takesValue' => false]
 *
 * Supports both `--name value` and `--name=value`. Throws
 * InvalidArgumentException with a user-facing message on any problem.
 */
final class Parser
{
    /**
     * @param list<string> $tokens
     * @param array<string, array{takesValue?: bool, allowed?: list<string>, default?: string}> $specs
     * @throws InvalidArgumentException
     */
    public function parse(array $tokens, array $specs): ParsedArgs
    {
        $options = [];
        $seen = [];

        foreach ($specs as $name => $spec) {
            if (isset($spec['default'])) {
                $options[$name] = $spec['default'];
            }
        }

        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];

            if (!str_starts_with($token, '--')) {
                throw new InvalidArgumentException("Unknown argument: {$token}");
            }

            $body = substr($token, 2);
            $value = null;
            $eq = strpos($body, '=');
            if ($eq !== false) {
                $value = substr($body, $eq + 1);
                $body = substr($body, 0, $eq);
            }

            if (!isset($specs[$body])) {
                throw new InvalidArgumentException("Unknown argument: --{$body}");
            }

            if (isset($seen[$body])) {
                throw new InvalidArgumentException("--{$body} given more than once.");
            }
            $seen[$body] = true;

            $spec = $specs[$body];

            if (!($spec['takesValue'] ?? false)) {
                if ($value !== null) {
                    throw new InvalidArgumentException("--{$body} takes no value.");
                }
                $options[$body] = true;
                continue;
            }

            if ($value === null) {
                $next = $tokens[$i + 1] ?? null;
                if ($next === null || str_starts_with($next, '--')) {
                    throw new InvalidArgumentException("--{$body} requires a value.");
                }
                $value = $next;
                $i++;
            }

            if ($value === '') {
                throw new InvalidArgumentException("--{$body} requires a value.");
            }

            if (isset($spec['allowed']) && !in_array($value, $spec['allowed'], true)) {
                throw new InvalidArgumentException(
                    "--{$body} must be " . self::joinAllowed($spec['allowed']) . '.'
                );
            }

            $options[$body] = $value;
        }

        return new ParsedArgs($options);
    }

    /** @param list<string> $values */
    private static function joinAllowed(array $values): string
    {
        if (count($values) === 2) {
            return "{$values[0]} or {$values[1]}";
        }

        return implode(', ', $values);
    }
}
