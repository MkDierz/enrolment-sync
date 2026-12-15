<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync;

use DateTimeImmutable;
use DateTimeZone;
use Normalizer;

final class Import
{
    private string $sourceTimezone = "Pacific/Auckland";

    public function run(string $filename, string $format, bool $dry_run): void
    {
        $result = [
            "rows" => []
        ];

        if (($handle = fopen($filename, 'r')) !== false) {
            $headers = fgetcsv($handle);

            if ($headers === false) {
                fclose($handle);
                echo json_encode($result);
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

                $normalized = $this->normalizeRow(array_combine($headers, $paddedRow));

                $result['rows'][] = [
                    'line' => $lineNumber,
                    'action' => 'create',
                    'reason' => 'ok'
                ];
            }

            fclose($handle);
        }

        echo json_encode($result);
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


}