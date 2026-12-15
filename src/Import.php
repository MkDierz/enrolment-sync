<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync;

use DateTimeImmutable;
use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\Plan\FileIndex;
use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use Dierz\EnrolmentSync\Core\Row\RowValidator;
use Dierz\EnrolmentSync\Core\Reason;
use PDO;

final class Import
{
    private RowNormalizer $normalizer;
    private RowValidator $validator;
    private CsvReader $csvReader;
    private PDO $pdo;

    // Streaming output state for the current run() - see beginOutput().
    // Rows are emitted as they are classified so a whole run's results
    // are never accumulated in memory.
    private string $outputFormat = 'text';
    private int $outputRowCount = 0;

    /** @var array<string, int> */
    private array $outputCounts = [];

    public function __construct()
    {
        $this->pdo = (new Database())->connect();
        $this->normalizer = new RowNormalizer();
        $this->validator = new RowValidator();
        $this->csvReader = new CsvReader();
    }

    public function run(string $filename, string $format, bool $dryRun): void
    {
        // FileIndex holds the per email+course state in one flat map
        // (see that class). CsvReader throws CsvException on
        // file-level errors before anything is printed.
        $fileIndex = new FileIndex();

        foreach ($this->csvReader->rows($filename) as $csvRow) {
            $normalized = $this->normalizer->normalize($csvRow['rawRow']);

            if ($this->validator->validate($csvRow['rawRow'], $normalized) === null) {
                $fileIndex->register(
                    $normalized['email'],
                    $normalized['course_code'],
                    $normalized['role'],
                );
            }
        }

        // Pass 2: validate, check role conflicts and in-file duplicates,
        // then save (or preview in dry-run). rows() re-opens the file
        // and validates its header before beginOutput(), so file-level
        // errors still print nothing.
        $rows = $this->csvReader->rows($filename);

        $this->beginOutput($format);

        foreach ($rows as $csvRow) {
            $normalized = $this->normalizer->normalize($csvRow['rawRow']);

            $invalidReason = $this->validator->validate($csvRow['rawRow'], $normalized);

            if ($invalidReason !== null) {
                $this->emitRow($csvRow['line'], Action::Skip, $invalidReason);
                continue;
            }

            $inFile = $fileIndex->check(
                $normalized['email'],
                $normalized['course_code'],
                $normalized['source_updated_at'],
            );

            if ($inFile !== null) {
                $this->emitRow($csvRow['line'], $inFile->action, $inFile->reason);
                continue;
            }

            $saved = $this->processSaveRow($normalized, $dryRun);

            $this->emitRow($csvRow['line'], $saved['action'], $saved['reason']);
        }

        $this->finishOutput();
    }

    /**
     * Start streaming results to STDOUT. Called once pass 2 has the
     * file open, so file-level errors still print nothing.
     */
    private function beginOutput(string $format): void
    {
        $this->outputFormat = $format;
        $this->outputRowCount = 0;
        $this->outputCounts = [
            'create' => 0,
            'update' => 0,
            'unchanged' => 0,
            'skip' => 0,
            'conflict' => 0,
        ];

        if ($format === 'json') {
            echo '{"rows":[';
        }
    }

    /** Emit one classified row immediately instead of accumulating results. */
    private function emitRow(int $line, Action $action, Reason $reason): void
    {
        if ($this->outputFormat === 'json') {
            echo ($this->outputRowCount > 0 ? ',' : '')
                . json_encode(['line' => $line, 'action' => $action->value, 'reason' => $reason->value]);
        } else {
            echo "Line {$line}: {$action->value} ({$reason->value})\n";
        }

        $this->outputRowCount++;

        if (isset($this->outputCounts[$action->value])) {
            $this->outputCounts[$action->value]++;
        }
    }

    /** Close the streamed JSON object, or print the text summary line. */
    private function finishOutput(): void
    {
        if ($this->outputFormat === 'json') {
            echo ']}';
            return;
        }

        echo 'Summary: create: ' . $this->outputCounts['create']
            . ', update: ' . $this->outputCounts['update']
            . ', unchanged: ' . $this->outputCounts['unchanged']
            . ', skip: ' . $this->outputCounts['skip']
            . ', conflict: ' . $this->outputCounts['conflict'] . "\n";
    }

    /**
     * Save one normalized row. Assumes $data is valid - run() rejects
     * invalid rows via the validator before calling this.
     *
     * - No stored row for email+course+role: INSERT, returns create/ok.
     * - Stored row exists but incoming source_updated_at is older:
     *   keep the stored data, returns skip/stale_source.
     * - Stored row exists, incoming is newer or equal, but every field
     *   is identical: no write, returns unchanged/ok.
     * - Otherwise: UPDATE the stored row, returns update/ok.
     *
     * In dry-run mode the same classification is returned, but no
     * INSERT or UPDATE is executed, so the database is not modified.
     */
    private function processSaveRow(array $data, bool $dryRun = false): array
    {
        $email = $data['email'];
        $firstName = $data['first_name'];
        $lastName = $data['last_name'];
        $courseCode = $data['course_code'];
        $role = $data['role'];
        $status = $data['status'];
        $startsAt = $data['starts_at'];
        $endsAt = $data['ends_at'];
        $sourceUpdatedAt = $data['source_updated_at'];

        $stmt = $this->pdo->prepare(
            'SELECT first_name, last_name, starts_at, ends_at, status, source_updated_at
             FROM enrolments
             WHERE email = :email
               AND course_code = :course_code
               AND "role" = :role
             LIMIT 1'
        );

        $stmt->execute([
            ':email' => $email,
            ':course_code' => $courseCode,
            ':role' => $role,
        ]);

        $enrolment = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($enrolment === false) {
            if ($dryRun) {
                return [
                    'action' => Action::Create,
                    'reason' => Reason::Ok
                ];
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO enrolments (email, first_name, last_name, course_code, "role", starts_at, ends_at, status, source_updated_at)
                 VALUES (:email, :first_name, :last_name, :course_code, :role, :starts_at, :ends_at, :status, :source_updated_at)'
            );

            try {
                $insert->execute([
                    ':email' => $email,
                    ':first_name' => $firstName,
                    ':last_name' => $lastName,
                    ':course_code' => $courseCode,
                    ':role' => $role,
                    ':starts_at' => $startsAt,
                    ':ends_at' => $endsAt,
                    ':status' => $status,
                    ':source_updated_at' => $sourceUpdatedAt,
                ]);
            } catch (\Throwable $th) {
                var_dump([$enrolment, $email, $courseCode, $role]);
                throw $th;
            }

            return [
                'action' => Action::Create,
                'reason' => Reason::Ok
            ];
        }

        $storedUpdatedAt = new DateTimeImmutable($enrolment['source_updated_at']);
        $incomingUpdatedAt = new DateTimeImmutable($sourceUpdatedAt);

        if ($incomingUpdatedAt < $storedUpdatedAt) {
            return [
                'action' => Action::Skip,
                'reason' => Reason::StaleSource
            ];
        }

        $unchanged = $enrolment['first_name'] === $firstName
            && $enrolment['last_name'] === $lastName
            && $enrolment['status'] === $status
            && (new DateTimeImmutable($enrolment['starts_at']))->getTimestamp() === (new DateTimeImmutable($startsAt))->getTimestamp()
            && (new DateTimeImmutable($enrolment['ends_at']))->getTimestamp() === (new DateTimeImmutable($endsAt))->getTimestamp();

        if ($unchanged) {
            return [
                'action' => Action::Unchanged,
                'reason' => Reason::Ok
            ];
        }

        if ($dryRun) {
            return [
                'action' => Action::Update,
                'reason' => Reason::Ok
            ];
        }

        $update = $this->pdo->prepare(
            'UPDATE enrolments
             SET first_name = :first_name,
                 last_name = :last_name,
                 starts_at = :starts_at,
                 ends_at = :ends_at,
                 status = :status,
                 source_updated_at = :source_updated_at
             WHERE email = :email
               AND course_code = :course_code
               AND "role" = :role'
        );

        $update->execute([
            ':first_name' => $firstName,
            ':last_name' => $lastName,
            ':starts_at' => $startsAt,
            ':ends_at' => $endsAt,
            ':status' => $status,
            ':source_updated_at' => $sourceUpdatedAt,
            ':email' => $email,
            ':course_code' => $courseCode,
            ':role' => $role,
        ]);

        return [
            'action' => Action::Update,
            'reason' => Reason::Ok
        ];
    }
}