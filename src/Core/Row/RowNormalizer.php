<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Row;

use DateTimeImmutable;
use DateTimeZone;
use Normalizer;

/**
 * Normalizes one raw CSV row: email, display names, trimmed codes,
 * lowercased role/status, and timestamps converted to UTC.
 * Timestamps that cannot be parsed become '' (validation reports
 * them as bad_date).
 */
final class RowNormalizer
{
    public function __construct(
        private readonly string $sourceTimezone = 'Pacific/Auckland',
    ) {
    }

    private function toUtcString(string $isoDatetime): string
    {
        try {
            $sourceTz = new DateTimeZone($this->sourceTimezone);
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


    /**
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    public function normalize(array $row): array
    {
        return [
            'email' => $this->normalizeEmail((string) ($row['email'] ?? '')),
            'first_name' => $this->normalizeNamePart((string) ($row['first_name'] ?? '')),
            'last_name' => $this->normalizeNamePart((string) ($row['last_name'] ?? '')),
            'course_code' => trim((string) ($row['course_code'] ?? '')),
            'role' => strtolower(trim((string) ($row['role'] ?? ''))),
            'status' => strtolower(trim((string) ($row['status'] ?? ''))),
            'starts_at' => $this->toUtcString((string) ($row['starts_at'] ?? '')),
            'ends_at' => $this->toUtcString((string) ($row['ends_at'] ?? '')),
            'source_updated_at' => $this->toUtcString((string) ($row['source_updated_at'] ?? '')),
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
}
