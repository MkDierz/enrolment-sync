<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Cli;

use Dierz\EnrolmentSync\Cli\Output\JsonFormatter;
use Dierz\EnrolmentSync\Cli\Output\TextFormatter;
use Dierz\EnrolmentSync\Core\Csv\CsvException;
use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentApplier;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Core\Persistence\ImportLock;
use Dierz\EnrolmentSync\Core\Plan\RowClassifier;
use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use Dierz\EnrolmentSync\Core\Row\RowValidator;
use Dierz\EnrolmentSync\Database;
use Dierz\EnrolmentSync\GenerateSchema;

use InvalidArgumentException;
use PDOException;
use RuntimeException;

/**
 * CLI entrypoint logic: command dispatch, usage and error exit codes.
 *
 * To add a command, add one entry to $this->commands in __construct():
 * its usage line, its option spec for Parser, any required options, and
 * a handler receiving the ParsedArgs and returning an exit code.
 * Exit codes: 0 ok/help, 2 usage error, 1 runtime/not-yet-implemented.
 */
final class Application
{
    /**
     * @var array<string, array{
     *     usage: string,
     *     options: array<string, array{takesValue?: bool, allowed?: list<string>, default?: string}>,
     *     required: list<string>,
     *     handler: callable(ParsedArgs): int
     * }>
     */
    private array $commands;

    public function __construct(
        private readonly Parser $parser = new Parser(),
    ) {
        $this->commands = [
            'import' => [
                'usage' => 'php bin/sync import --file <csv> [--dry-run] [--format=json|text]',
                'options' => [
                    'file' => ['takesValue' => true],
                    'dry-run' => ['takesValue' => false],
                    'format' => [
                        'takesValue' => true,
                        'allowed' => ['json', 'text'],
                        'default' => 'text',
                    ],
                ],
                'required' => ['file'],
                'handler' => fn(ParsedArgs $args): int => $this->runImport($args),
            ],
            'create-schema' => [
                'usage' => 'php bin/sync create-schema',
                'options' => [],
                'required' => [],
                'handler' => fn(ParsedArgs $args): int => $this->runCreateSchema($args),
            ],
        ];
    }

    /** @param list<string> $args arguments after the script name */
    public function run(array $args): int
    {
        if ($args === []) {
            return $this->fail('A command is required.');
        }

        $command = $args[0];
        $rest = array_slice($args, 1);

        if ($command === '--help' || $command === '-h') {
            $this->usage(STDOUT);

            return 0;
        }

        if (!isset($this->commands[$command])) {
            return $this->fail("Unknown command: {$command}");
        }

        if ($rest === ['--help'] || $rest === ['-h']) {
            $this->usage(STDOUT);

            return 0;
        }

        $spec = $this->commands[$command];

        try {
            if ($spec['options'] === [] && $rest !== []) {
                throw new InvalidArgumentException("{$command} takes no arguments.");
            }

            $parsed = $this->parser->parse($rest, $spec['options']);

            foreach ($spec['required'] as $name) {
                if (!$parsed->has($name)) {
                    throw new InvalidArgumentException("--{$name} is required.");
                }
            }
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return ($spec['handler'])($parsed);
    }

    /** @param resource $stream */
    private function usage($stream): void
    {
        fwrite($stream, "Usage:\n");

        foreach ($this->commands as $spec) {
            fwrite($stream, "  {$spec['usage']}\n");
        }

        fwrite($stream, "  php bin/sync --help\n\n");
    }

    /** @param resource $stream */
    private function fail(string $message): int
    {
        fwrite(STDERR, "Error: {$message}\n\n");
        $this->usage(STDERR);

        return 2;
    }

    private function runImport(ParsedArgs $args): int
    {
        $file = $args->get("file");
        $format = $args->get("format");
        $dryRun = $args->flag("dry-run");

        try {
            $pdo = (new Database())->connect();
            $repository = new EnrolmentRepository($pdo);
            $service = new ImportService(
                new CsvReader(),
                new RowNormalizer(),
                new RowValidator(),
                new RowClassifier(),
                $repository,
                new EnrolmentApplier($repository),
                $pdo,
                new ImportLock($pdo),
            );

            $formatter = $format === 'json'
                ? new JsonFormatter(STDOUT)
                : new TextFormatter(STDOUT);

            $outcomes = $dryRun
                ? $service->preview($file)
                : $service->apply($file);

            // Begin output only once the first outcome exists (or at
            // the end for an empty result), so a file-level error
            // raised while planning prints nothing to STDOUT.
            $started = false;

            foreach ($outcomes as $outcome) {
                if (!$started) {
                    $formatter->begin();
                    $started = true;
                }

                $formatter->row($outcome);
            }

            if (!$started) {
                $formatter->begin();
            }

            $formatter->end();
        } catch (CsvException $e) {
            fwrite(STDERR, "Error: {$e->getMessage()}\n");

            return 1;
        } catch (PDOException | RuntimeException $e) {
            $message = rtrim($e->getMessage(), '.');
            fwrite(STDERR, "Error: {$message}. Nothing was written.\n");

            return 1;
        }

        return 0;
    }

    private function runCreateSchema(ParsedArgs $args): int
    {
        try {
            (new GenerateSchema())->run();
        } catch (PDOException | RuntimeException $e) {
            fwrite(STDERR, "Error: {$e->getMessage()}\n");

            return 1;
        }

        fwrite(STDOUT, "Schema created.\n");

        return 0;
    }
}
