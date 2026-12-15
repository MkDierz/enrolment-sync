<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Row;

use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use PHPUnit\Framework\TestCase;

final class RowNormalizerTest extends TestCase
{
    private RowNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new RowNormalizer();
    }

    public function testEmailIsLowercasedAndTrimmed(): void
    {
        $normalized = $this->normalizer->normalize($this->row([
            'email' => '  USER15@EXAMPLE.COM ',
        ]));

        self::assertSame('user15@example.com', $normalized['email']);
    }

    public function testMalformedEmailsBecomeNull(): void
    {
        foreach (['not-an-email', 'john@example.com@example.com', '', 'a@localhost'] as $email) {
            $normalized = $this->normalizer->normalize($this->row(['email' => $email]));

            self::assertNull($normalized['email'], "Email '{$email}' should be null");
        }
    }

    public function testNameCapitalization(): void
    {
        $cases = [
            'mcdonald' => 'Mcdonald',
            "o'brien" => "O'Brien",
            'van der Berg' => 'Van der Berg',
            'JOSÉ' => 'José',
            'ngāti porou' => 'Ngāti Porou',
        ];

        foreach ($cases as $input => $expected) {
            $normalized = $this->normalizer->normalize($this->row(['last_name' => $input]));

            self::assertSame($expected, $normalized['last_name'], "Name '{$input}'");
        }
    }

    public function testNameWhitespaceIsCollapsedAndTrimmed(): void
    {
        $normalized = $this->normalizer->normalize($this->row([
            'first_name' => '  mary   jane ',
            'last_name' => ' smith-jones ',
        ]));

        self::assertSame('Mary Jane', $normalized['first_name']);
        self::assertSame('Smith-Jones', $normalized['last_name']);
    }

    public function testCourseRoleAndStatusAreTrimmedAndLowercased(): void
    {
        $normalized = $this->normalizer->normalize($this->row([
            'course_code' => ' CS101 ',
            'role' => ' STUDENT ',
            'status' => ' Active ',
        ]));

        self::assertSame('CS101', $normalized['course_code']);
        self::assertSame('student', $normalized['role']);
        self::assertSame('active', $normalized['status']);
    }

    public function testUtcConversionDuringDstSummer(): void
    {
        // Pacific/Auckland is UTC+13 (NZDT) in January.
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-01-15T09:00:00',
        ]));

        self::assertSame('2026-01-14T20:00:00Z', $normalized['starts_at']);
    }

    public function testUtcConversionDuringStandardTime(): void
    {
        // Pacific/Auckland is UTC+12 (NZST) in June.
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-06-15T09:00:00',
        ]));

        self::assertSame('2026-06-14T21:00:00Z', $normalized['starts_at']);
    }

    public function testImpossibleCalendarDateBecomesEmptyString(): void
    {
        // 2024-02-30 does not exist. A lenient parser rolls it over to
        // March 1, which would wrongly validate the row.
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2024-02-30T10:00:00',
        ]));

        self::assertSame('', $normalized['starts_at']);
    }

    public function testOffsetTimestampIsConvertedToUtc(): void
    {
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-03-11T09:00:00+13:00',
        ]));

        self::assertSame('2026-03-10T20:00:00Z', $normalized['starts_at']);
    }

    public function testZuluTimestampIsConvertedToUtc(): void
    {
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-03-11T09:00:00Z',
        ]));

        self::assertSame('2026-03-11T09:00:00Z', $normalized['starts_at']);
    }

    public function testDateOnlyValueIsMidnightInSourceTimezone(): void
    {
        // 2026-04-17 is after the DST change, so Pacific/Auckland is UTC+12.
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-04-17',
        ]));

        self::assertSame('2026-04-16T12:00:00Z', $normalized['starts_at']);
    }

    public function testNonexistentDstGapTimeIsRejected(): void
    {
        // Pacific/Auckland springs forward 02:00 -> 03:00 on 2026-09-27,
        // so 02:30 never occurs that day.
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-09-27T02:30:00',
        ]));

        self::assertSame('', $normalized['starts_at']);
    }

    public function testAmbiguousDstOverlapTimeUsesSecondOccurrence(): void
    {
        // 02:30 occurs twice on 2026-04-05 (NZDT UTC+13, then NZST UTC+12).
        // PHP resolves an ambiguous local time to the second (standard
        // time) occurrence: 02:30 - 12h = previous day 14:30Z.
        $normalized = $this->normalizer->normalize($this->row([
            'starts_at' => '2026-04-05T02:30:00',
        ]));

        self::assertSame('2026-04-04T14:30:00Z', $normalized['starts_at']);
    }

    public function testNonIsoTimestampIsRejected(): void
    {
        $normalized = $this->normalizer->normalize($this->row([
            'source_updated_at' => '04/01/2026 10:22',
        ]));

        self::assertSame('', $normalized['source_updated_at']);
    }

    /** @param array<string, string> $overrides */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'email' => 'user@example.com',
            'first_name' => 'First',
            'last_name' => 'Last',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides);
    }
}
