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
    private $pdo;

    public function __construct()
    {
        $this->pdo = (new Database())->connect();
    }

    public function run(string $filename, string $format, bool $dryRun): void
    {
        $outputPath = __DIR__ . '/../output.json';

        // Debug output is rewritten on every run - remove the previous one first.
        if (is_file($outputPath)) {
            unlink($outputPath);
        }

        $result = [
            "rows" => []
        ];

        if (($handle = fopen($filename, 'r')) !== false) {
            $headers = fgetcsv($handle);

            if ($headers === false) {
                fclose($handle);
                // echo json_encode($result);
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
            'first_name' => $this->normalizeDisplayName((string) ($row['first_name'] ?? '')),
            'last_name' => $this->normalizeDisplayName((string) ($row['last_name'] ?? '')),
            'course_code' => trim((string) ($row['course_code'] ?? '')),
            'role' => strtolower(trim((string) ($row['role'] ?? ''))),
            'status' => strtolower(trim((string) ($row['status'] ?? ''))),
            'starts_at' => $this->toUtcString((string) ($row['starts_at'] ?? ''), $this->sourceTimezone),
            'ends_at' => $this->toUtcString((string) ($row['ends_at'] ?? ''), $this->sourceTimezone),
            'source_updated_at' => $this->toUtcString((string) ($row['source_updated_at'] ?? ''), $this->sourceTimezone),
        ];
    }

    private function normalizeDisplayName(string $raw): string
    {
        $name = preg_replace('/[\s\p{Z}]+/u', ' ', $this->trimUnicode($raw)) ?? '';
        if ($name === '') {
            return '';
        }

        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }

        $words = explode(' ', $name);
        foreach ($words as $i => $word) {
            if ($word === mb_strtolower($word) || $word === mb_strtoupper($word)) {
                $words[$i] = preg_replace_callback(
                    '/(^|[-\'’])(\p{L})/u',
                    static fn(array $m) => $m[1] . mb_strtoupper($m[2]),
                    mb_strtolower($word)
                ) ?? $word;
            }
        }

        return implode(' ', $words);
    }


    /** trim() that also removes non-breaking and other Unicode spaces. */
    private function trimUnicode(string $value): string
    {
        return preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value) ?? '';
    }

    /**
     * Check one row before saving. Returns the skip reason code if the
     * row is invalid, or null if it is valid and may be saved.
     * Checks run in this order: missing_field, invalid_email, bad_date,
     * ends_before_start.
     */
    private function validateRow(array $rawRow, array $normalized): ?string
    {
        $requiredFields = [
            'email', 'first_name', 'last_name', 'course_code', 'role',
            'starts_at', 'ends_at', 'status', 'source_updated_at',
        ];

        foreach ($requiredFields as $field) {
            if (trim((string) ($rawRow[$field] ?? '')) === '') {
                return 'missing_field';
            }
        }

        if ($normalized['email'] === null) {
            return 'invalid_email';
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