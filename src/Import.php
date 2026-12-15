<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync;

use DateTimeImmutable;
use DateTimeZone;
use Normalizer;
use PDO;

final class Import
{
    private string $sourceTimezone = "Pacific/Auckland";
    private const array ROLES = ['student' => 0, 'teacher' => 1, 'assistant' => 2];
    private const array REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];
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
    }

    public function run(string $filename, string $format, bool $dryRun): void
    {
        $fileError = $this->checkFile($filename);

        if ($fileError !== null) {
            $this->failRun($fileError);
            return;
        }

        // One flat map holds all per email+course state (one entry per
        // key, not a nested array per key and not a second map), to keep
        // memory down on 200k-row files. Pass 1 stores an int role
        // bitmask per key. Pass 2 rewrites a single-role group's entry
        // to a "mask|source_updated_at" string when its first row is
        // seen; a string value therefore means "already seen in pass 2"
        // and carries the first row's timestamp for the stale check.
        $personCourseInfo = [];
        $opened = $this->openCsv($filename);

        if ($opened === null) {
            return;
        }

        [$handle, $headers] = $opened;

        foreach ($this->iterateRows($handle, $headers) as $csvRow) {
            $normalized = $csvRow['normalized'];

            if ($this->validateRow($csvRow['rawRow'], $normalized) === null) {
                $personCourse = $normalized['email'] . '|' . $normalized['course_code'];
                $personCourseInfo[$personCourse] = ($personCourseInfo[$personCourse] ?? 0)
                    | (1 << self::ROLES[$normalized['role']]);
            }
        }

        fclose($handle);

        // Pass 2: validate, check role conflicts and in-file duplicates,
        // then save (or preview in dry-run).
        $opened = $this->openCsv($filename);

        if ($opened === null) {
            return;
        }

        [$handle, $headers] = $opened;

        $this->beginOutput($format);

        foreach ($this->iterateRows($handle, $headers) as $csvRow) {
            $normalized = $csvRow['normalized'];

            $invalidReason = $this->validateRow($csvRow['rawRow'], $normalized);

            if ($invalidReason !== null) {
                $this->emitRow($csvRow['line'], 'skip', $invalidReason);
                continue;
            }

            $personCourse = $normalized['email'] . '|' . $normalized['course_code'];

            $info = $personCourseInfo[$personCourse];

            if (is_string($info)) {
                [$roleMask, $firstSourceUpdatedAt] = explode('|', $info, 2);
                $roleMask = (int) $roleMask;
            } else {
                $roleMask = $info;
                $firstSourceUpdatedAt = null;
            }

            // More than one distinct role <=> more than one bit set.
            if (($roleMask & ($roleMask - 1)) !== 0) {
                $this->emitRow($csvRow['line'], 'conflict', 'role_conflict_in_file');
                continue;
            }

            if ($firstSourceUpdatedAt !== null) {
                $isStale = new DateTimeImmutable($normalized['source_updated_at'])
                    < new DateTimeImmutable($firstSourceUpdatedAt);

                $this->emitRow(
                    $csvRow['line'],
                    'skip',
                    $isStale ? 'stale_source' : 'duplicate_in_file'
                );
                continue;
            }

            $personCourseInfo[$personCourse] = $roleMask . '|' . $normalized['source_updated_at'];

            $saved = $this->processSaveRow($normalized, $dryRun);

            $this->emitRow($csvRow['line'], $saved['action'], $saved['reason']);
        }

        fclose($handle);

        $this->finishOutput();
    }

    /**
     * Report a file-level error on STDERR. No result is printed -
     * this only runs before any rows are read, so there are no
     * rows to report yet.
     */
    private function failRun(string $message): void
    {
        fwrite(STDERR, "Error: {$message}\n");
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
    private function emitRow(int $line, string $action, string $reason): void
    {
        if ($this->outputFormat === 'json') {
            echo ($this->outputRowCount > 0 ? ',' : '')
                . json_encode(['line' => $line, 'action' => $action, 'reason' => $reason]);
        } else {
            echo "Line {$line}: {$action} ({$reason})\n";
        }

        $this->outputRowCount++;

        if (isset($this->outputCounts[$action])) {
            $this->outputCounts[$action]++;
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
     * Open the CSV file and validate its header row.
     * Returns [handle, headers] on success; on failure the error has
     * already been reported via failRun() and null is returned.
     *
     * @return ?array{0: resource, 1: list<string>}
     */
    private function openCsv(string $filename): ?array
    {
        $handle = fopen($filename, 'r');

        if ($handle === false) {
            $this->failRun("Could not open file: {$filename}");
            return null;
        }

        $headers = fgetcsv($handle);

        if ($headers === false) {
            fclose($handle);
            $this->failRun("Could not read header row (empty file?): {$filename}");
            return null;
        }

        $headers = $this->normalizeHeaders($headers);

        $missingColumns = array_values(array_diff(self::REQUIRED_COLUMNS, $headers));

        if ($missingColumns !== []) {
            fclose($handle);
            $this->failRun('Missing required columns: ' . implode(', ', $missingColumns));
            return null;
        }

        return [$handle, $headers];
    }

    /**
     * Yield each data row of an open CSV handle. Blank lines are
     * skipped, but still consume a line number.
     *
     * @param resource $handle
     * @param list<string> $headers
     * @return iterable<array{line: int, rawRow: array, normalized: array}>
     */
    private function iterateRows($handle, array $headers): iterable
    {
        $headerCount = count($headers);
        $lineNumber = 0;

        while (($row = fgetcsv($handle)) !== false) {
            $lineNumber++;

            if ($row === [null] || $row === []) {
                continue;
            }

            // normalized extra columns
            $paddedRow = array_pad(array_slice($row, 0, $headerCount), $headerCount, null);

            $rawRow = array_combine($headers, $paddedRow);

            yield [
                'line' => $lineNumber,
                'rawRow' => $rawRow,
                'normalized' => $this->normalizeRow($rawRow),
            ];
        }
    }

    /** Returns an error message if $filename cannot be used as input, or null if it can. */
    private function checkFile(string $filename): ?string
    {
        if (is_dir($filename)) {
            return "Path is a directory, not a file: {$filename}";
        }

        if (!is_file($filename)) {
            return "File not found: {$filename}";
        }

        if (!is_readable($filename)) {
            return "File is not readable: {$filename}";
        }

        return null;
    }

    /** Trim, lowercase and strip a leading BOM from header names. Extra columns are kept. */
    private function normalizeHeaders(array $headers): array
    {
        $headers[0] = ltrim((string) ($headers[0] ?? ''), "\xEF\xBB\xBF");

        return array_map(
            static fn($header): string => strtolower(trim((string) $header)),
            $headers,
        );
    }

    public function toUtcString(string $isoDatetime, string $sourceTimezone): string
    {
        try {
            $sourceTz = new DateTimeZone($sourceTimezone);
            $utcTz = new DateTimeZone('UTC');

            $dt = new DateTimeImmutable($isoDatetime, $sourceTz);

            return $dt->setTimezone($utcTz)->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable $th) {
            return "";
        }
    }

    private function normalizeEmail(string $raw): ?string
    {
        $email = mb_strtolower(trim($raw));
        if ($email === '' || strlen($email) > 254)
            return null;
        if (substr_count($email, '@') !== 1)
            return null;   // catches your case
        [$local, $domain] = explode('@', $email);
        if ($local === '' || strlen($local) > 64)
            return null;
        if (!str_contains($domain, '.'))
            return null;
        if (preg_match('/\s/', $email))
            return null;
        return filter_var($email, FILTER_VALIDATE_EMAIL) ?: null;
    }


    private function normalizeRow(array $row): array
    {
        return [
            'email' => $this->normalizeEmail((string) ($row['email'] ?? '')),
            'first_name' => $this->normalizeNamePart((string) ($row['first_name'] ?? '')),
            'last_name' => $this->normalizeNamePart((string) ($row['last_name'] ?? '')),
            'course_code' => trim((string) ($row['course_code'] ?? '')),
            'role' => strtolower(trim((string) ($row['role'] ?? ''))),
            'status' => strtolower(trim((string) ($row['status'] ?? ''))),
            'starts_at' => $this->toUtcString((string) ($row['starts_at'] ?? ''), $this->sourceTimezone),
            'ends_at' => $this->toUtcString((string) ($row['ends_at'] ?? ''), $this->sourceTimezone),
            'source_updated_at' => $this->toUtcString((string) ($row['source_updated_at'] ?? ''), $this->sourceTimezone),
        ];
    }

    private function normalizeNamePart(?string $name): string
    {
        if ($name === null) {
            return '';
        }

        // 1. Clean up: fix Unicode form, collapse whitespace, trim
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            return '';
        }

        // 2. Lowercase everything, then capitalize each letter that doesn't follow another letter.
        //    This catches word starts, and letters after "-", "'" and "’".
        $name = mb_strtolower($name, 'UTF-8');
        $name = preg_replace_callback(
            '/(?<!\p{L})\p{L}/u',
            fn(array $m) => mb_strtoupper($m[0], 'UTF-8'),
            $name
        ) ?? $name;

        // 3. Keep small particles lowercase (van, de, la...), except as the first word
        $particles = [
            'da',
            'de',
            'del',
            'della',
            'den',
            'der',
            'di',
            'do',
            'dos',
            'du',
            'het',
            'la',
            'le',
            'of',
            'ten',
            'ter',
            'van',
            'von',
            'y',
        ];

        $words = explode(' ', $name);
        foreach ($words as $i => $word) {
            if ($i > 0 && in_array(mb_strtolower($word, 'UTF-8'), $particles, true)) {
                $words[$i] = mb_strtolower($word, 'UTF-8');
            }
        }

        return implode(' ', $words);
    }

    /**
     * Check one row before saving. Returns the skip reason code if the
     * row is invalid, or null if it is valid and may be saved.
     * Checks run in this order: missing_field, invalid_email,
     * invalid role/status (mapped to missing_field - see DECISIONS.md),
     * bad_date, ends_before_start.
     */
    private function validateRow(array $rawRow, array $normalized): ?string
    {
        foreach (self::REQUIRED_COLUMNS as $field) {
            if (trim((string) ($rawRow[$field] ?? '')) === '') {
                return 'missing_field';
            }
        }

        if ($normalized['email'] === null) {
            return 'invalid_email';
        }

        // The brief's reason list has no code for an unknown role/status,
        // so both map to missing_field (see DECISIONS.md).
        if (!array_key_exists($normalized['role'], self::ROLES)) {
            return 'missing_field';
        }

        if (!in_array($normalized['status'], ['active', 'suspended'], true)) {
            return 'missing_field';
        }

        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            if ($normalized[$field] === '') {
                return 'bad_date';
            }
        }

        if (new DateTimeImmutable($normalized['ends_at']) < new DateTimeImmutable($normalized['starts_at'])) {
            return 'ends_before_start';
        }

        return null;
    }

    /**
     * Save one normalized row. Assumes $data is valid - run() rejects
     * invalid rows via validateRow() before calling this.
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
                    'action' => 'create',
                    'reason' => 'ok'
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
                'action' => 'create',
                'reason' => 'ok'
            ];
        }

        $storedUpdatedAt = new DateTimeImmutable($enrolment['source_updated_at']);
        $incomingUpdatedAt = new DateTimeImmutable($sourceUpdatedAt);

        if ($incomingUpdatedAt < $storedUpdatedAt) {
            return [
                'action' => 'skip',
                'reason' => 'stale_source'
            ];
        }

        $unchanged = $enrolment['first_name'] === $firstName
            && $enrolment['last_name'] === $lastName
            && $enrolment['status'] === $status
            && (new DateTimeImmutable($enrolment['starts_at']))->getTimestamp() === (new DateTimeImmutable($startsAt))->getTimestamp()
            && (new DateTimeImmutable($enrolment['ends_at']))->getTimestamp() === (new DateTimeImmutable($endsAt))->getTimestamp();

        if ($unchanged) {
            return [
                'action' => 'unchanged',
                'reason' => 'ok'
            ];
        }

        if ($dryRun) {
            return [
                'action' => 'update',
                'reason' => 'ok'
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
            'action' => 'update',
            'reason' => 'ok'
        ];
    }
}