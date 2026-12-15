<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentApplier;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Core\Persistence\ImportLock;
use Dierz\EnrolmentSync\Core\Plan\FileIndex;
use Dierz\EnrolmentSync\Core\Plan\RowClassifier;
use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use Dierz\EnrolmentSync\Core\Row\RowValidator;
use PDO;
use Throwable;

/**
 * The shared import core. preview() and apply() run the same
 * planning pass; preview() only reads through the repository and
 * never touches the applier, so it cannot write to the database.
 */
final class ImportService
{
    public function __construct(
        private readonly CsvReader $csvReader,
        private readonly RowNormalizer $normalizer,
        private readonly RowValidator $validator,
        private readonly RowClassifier $classifier,
        private readonly EnrolmentRepository $repository,
        private readonly EnrolmentApplier $applier,
        private readonly PDO $pdo,
        private readonly ImportLock $lock,
    ) {
    }

    /**
     * Classify every row without writing anything.
     *
     * @return iterable<RowOutcome>
     */
    public function preview(string $filename): iterable
    {
        foreach ($this->plan($filename) as $planned) {
            yield new RowOutcome(
                $planned->line,
                $planned->classification->action,
                $planned->classification->reason,
            );
        }
    }

    /**
     * Classify every row and write the create/update decisions.
     * Runs under the import lock in a single transaction: on any
     * failure everything is rolled back, the lock is released and
     * the exception is rethrown. Outcomes are yielded as rows are
     * processed, before the commit at the end.
     *
     * @return iterable<RowOutcome>
     */
    public function apply(string $filename): iterable
    {
        $this->lock->acquire();

        try {
            $this->pdo->beginTransaction();

            try {
                /** @var list<Classification> $buffer */
                $buffer = [];

                foreach ($this->plan($filename) as $planned) {
                    $buffer[] = $planned->classification;

                    if (count($buffer) >= self::LOOKUP_CHUNK) {
                        $this->applier->applyMany($buffer);
                        $buffer = [];
                    }

                    yield new RowOutcome(
                        $planned->line,
                        $planned->classification->action,
                        $planned->classification->reason,
                    );
                }

                if ($buffer !== []) {
                    $this->applier->applyMany($buffer);
                }

                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                throw $e;
            }
        } finally {
            $this->lock->release();
        }
    }

    /** Rows per batched stored-row lookup in plan(). */
    private const int LOOKUP_CHUNK = 500;

    /**
     * Two passes over the file. Pass 1 registers valid rows in the
     * FileIndex. Pass 2 reads in chunks: validation and in-file
     * checks run per row, then one batched lookup serves the chunk
     * and its rows are yielded in file order. Never builds a list
     * of all rows.
     *
     * @return iterable<PlannedRow>
     */
    private function plan(string $filename): iterable
    {
        $fileIndex = new FileIndex();

        foreach ($this->csvReader->rows($filename) as $row) {
            $normalized = $this->normalizer->normalize($row['rawRow']);

            if ($this->validator->validate($row['rawRow'], $normalized) === null) {
                $fileIndex->register(
                    $normalized['email'],
                    $normalized['course_code'],
                    $normalized['role'],
                );
            }
        }

        /** @var list<array{line: int, classification: ?Classification, normalized: ?array}> $chunk */
        $chunk = [];

        foreach ($this->csvReader->rows($filename) as $row) {
            $normalized = $this->normalizer->normalize($row['rawRow']);
            $line = $row['line'];

            $invalidReason = $this->validator->validate($row['rawRow'], $normalized);

            if ($invalidReason !== null) {
                $chunk[] = [
                    'line' => $line,
                    'classification' => new Classification(Action::Skip, $invalidReason),
                    'normalized' => null,
                ];
            } else {
                $inFile = $fileIndex->check(
                    $normalized['email'],
                    $normalized['course_code'],
                    $normalized['source_updated_at'],
                );

                if ($inFile !== null) {
                    $chunk[] = [
                        'line' => $line,
                        'classification' => $inFile,
                        'normalized' => null,
                    ];
                } else {
                    $chunk[] = [
                        'line' => $line,
                        'classification' => null,
                        'normalized' => $normalized,
                    ];
                }
            }

            if (count($chunk) >= self::LOOKUP_CHUNK) {
                yield from $this->classifyChunk($chunk);
                $chunk = [];
            }
        }

        yield from $this->classifyChunk($chunk);
    }

    /**
     * Resolve one chunk: one batched lookup for its pending rows,
     * then classifications in chunk (file) order.
     *
     * @param list<array{line: int, classification: ?Classification, normalized: ?array}> $chunk
     * @return iterable<PlannedRow>
     */
    private function classifyChunk(array $chunk): iterable
    {
        $keys = [];

        foreach ($chunk as $item) {
            if ($item['normalized'] !== null) {
                $keys[] = [
                    'email' => $item['normalized']['email'],
                    'course_code' => $item['normalized']['course_code'],
                    'role' => $item['normalized']['role'],
                ];
            }
        }

        $storedByKey = $this->repository->findMany($keys);

        foreach ($chunk as $item) {
            if ($item['classification'] !== null) {
                yield new PlannedRow($item['line'], $item['classification']);
            } else {
                $normalized = $item['normalized'];
                $stored = $storedByKey[EnrolmentRepository::storedKey(
                    $normalized['email'],
                    $normalized['course_code'],
                    $normalized['role'],
                )] ?? null;

                yield new PlannedRow(
                    $item['line'],
                    $this->classifier->classify($normalized, $stored),
                );
            }
        }
    }
}
