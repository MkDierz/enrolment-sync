<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentApplier;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Core\Plan\FileIndex;
use Dierz\EnrolmentSync\Core\Plan\RowClassifier;
use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use Dierz\EnrolmentSync\Core\Row\RowValidator;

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
     *
     * @return iterable<RowOutcome>
     */
    public function apply(string $filename): iterable
    {
        foreach ($this->plan($filename) as $planned) {
            $this->applier->apply($planned->classification);

            yield new RowOutcome(
                $planned->line,
                $planned->classification->action,
                $planned->classification->reason,
            );
        }
    }

    /**
     * Two passes over the file, streaming one planned row at a time.
     * Pass 1 registers valid rows in the FileIndex; pass 2 applies
     * the decision order: validation, in-file checks, then the
     * stored-row comparison.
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

        foreach ($this->csvReader->rows($filename) as $row) {
            $normalized = $this->normalizer->normalize($row['rawRow']);
            $line = $row['line'];

            $invalidReason = $this->validator->validate($row['rawRow'], $normalized);

            if ($invalidReason !== null) {
                yield new PlannedRow($line, new Classification(Action::Skip, $invalidReason));
                continue;
            }

            $inFile = $fileIndex->check(
                $normalized['email'],
                $normalized['course_code'],
                $normalized['source_updated_at'],
            );

            if ($inFile !== null) {
                yield new PlannedRow($line, $inFile);
                continue;
            }

            $stored = $this->repository->find(
                $normalized['email'],
                $normalized['course_code'],
                $normalized['role'],
            );

            yield new PlannedRow($line, $this->classifier->classify($normalized, $stored));
        }
    }
}
