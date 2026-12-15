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
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];
    private PDO $pdo;
    public function __construct()
    {
        $this->pdo = (new Database())->connect();
    }

    public function run(string $filename, string $format, bool $dryRun): void
    {
        $outputPath = __DIR__ . '/../output.json';

        if (is_file($outputPath)) {
            unlink($outputPath);
        }

        $result = [
            "rows" => []
        ];

        $fileError = $this->checkFile($filename);

        if ($fileError !== null) {
            fwrite(STDERR, "Error: {$fileError}\n");
            file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
            return;
        }

        $rolesPerCourse = [];

        if (($handle = fopen($filename, 'r')) !== false) {
            $headers = fgetcsv($handle);

            if ($headers === false) {
                fclose($handle);
                fwrite(STDERR, "Error: Could not read header row (empty file?): {$filename}\n");
                // echo json_encode($result);
                file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
                return;
            }

            $headers = $this->normalizeHeaders($headers);

            $missingColumns = array_values(array_diff(self::REQUIRED_COLUMNS, $headers));

            if ($missingColumns !== []) {
                fclose($handle);
                fwrite(STDERR, 'Error: Missing required columns: ' . implode(', ', $missingColumns) . "\n");
                file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
                return;
            }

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
                $normalized = $this->normalizeRow($rawRow);
                $invalidReason = $this->validateRow($rawRow, $normalized);

                if ($invalidReason == null) {
                    $personCourse = $normalized['email'] . '|' . $normalized['course_code'];
                    $rolesPerCourse[$personCourse][$normalized['role']] = true;
                }
            }
        } else {
            fwrite(STDERR, "Error: Could not open file: {$filename}\n");
            file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
            return;
        }



        if (($handle = fopen($filename, 'r')) !== false) {
            $headers = fgetcsv($handle);

            if ($headers === false) {
                fclose($handle);
                fwrite(STDERR, "Error: Could not read header row (empty file?): {$filename}\n");
                // echo json_encode($result);
                file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
                return;
            }

            $headers = $this->normalizeHeaders($headers);

            $missingColumns = array_values(array_diff(self::REQUIRED_COLUMNS, $headers));

            if ($missingColumns !== []) {
                fclose($handle);
                fwrite(STDERR, 'Error: Missing required columns: ' . implode(', ', $missingColumns) . "\n");
                file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
                return;
            }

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
                $normalized = $this->normalizeRow($rawRow);

                $invalidReason = $this->validateRow($rawRow, $normalized);

                if ($invalidReason !== null) {
                    $result['rows'][] = [
                        'line' => $lineNumber,
                        'action' => 'skip',
                        'reason' => $invalidReason
                    ];
                    continue;
                }

                $personCourse = $normalized['email'] . '|' . $normalized['course_code'];

                if (count($rolesPerCourse[$personCourse]) > 1) {
                    $result['rows'][] = [
                        'line' => $lineNumber,
                        'action' => 'conflict',
                        'reason' => 'role_conflict_in_file'
                    ];
                    continue;
                }


                $saved = $this->processSaveRow($normalized);

                $result['rows'][] = [
                    'line' => $lineNumber,
                    'action' => $saved['action'],
                    'reason' => $saved['reason']
                ];
            }

            fclose($handle);
        }

        // echo json_encode($result);
        file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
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
            static fn ($header): string => strtolower(trim((string) $header)),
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
     * invalid_role, invalid_status, bad_date, ends_before_start.
     */
    private function validateRow(array $rawRow, array $normalized): ?string
    {
        $requiredFields = [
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

        foreach ($requiredFields as $field) {
            if (trim((string) ($rawRow[$field] ?? '')) === '') {
                return 'missing_field';
            }
        }

        if ($normalized['email'] === null) {
            return 'invalid_email';
        }

        if (!in_array($normalized['role'], ['student', 'teacher', 'assistant'], true)) {
            return 'invalid_role';
        }

        if (!in_array($normalized['status'], ['active', 'suspended'], true)) {
            return 'invalid_status';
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
     */
    private function processSaveRow(array $data): array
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