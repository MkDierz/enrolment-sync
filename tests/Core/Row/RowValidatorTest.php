<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Row;

use Dierz\EnrolmentSync\Core\Reason;
use Dierz\EnrolmentSync\Core\Row\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private RowValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new RowValidator();
    }

    public function testValidRowReturnsNull(): void
    {
        self::assertNull($this->validator->validate($this->raw(), $this->normalized()));
    }

    public function testEmptyRequiredFieldIsMissingField(): void
    {
        $raw = $this->raw(['last_name' => '']);

        self::assertSame(
            Reason::MissingField,
            $this->validator->validate($raw, $this->normalized()),
        );
    }

    public function testInvalidEmailIsReported(): void
    {
        self::assertSame(
            Reason::InvalidEmail,
            $this->validator->validate($this->raw(), $this->normalized(['email' => null])),
        );
    }

    public function testUnknownRoleMapsToMissingField(): void
    {
        self::assertSame(
            Reason::MissingField,
            $this->validator->validate($this->raw(), $this->normalized(['role' => 'principal'])),
        );
    }

    public function testUnknownStatusMapsToMissingField(): void
    {
        self::assertSame(
            Reason::MissingField,
            $this->validator->validate($this->raw(), $this->normalized(['status' => 'deleted'])),
        );
    }

    public function testUnparsableDateIsBadDate(): void
    {
        self::assertSame(
            Reason::BadDate,
            $this->validator->validate($this->raw(), $this->normalized(['starts_at' => ''])),
        );
    }

    public function testEndsBeforeStartIsReported(): void
    {
        $normalized = $this->normalized([
            'starts_at' => '2026-03-10T20:00:00Z',
            'ends_at' => '2026-03-10T19:00:00Z',
        ]);

        self::assertSame(
            Reason::EndsBeforeStart,
            $this->validator->validate($this->raw(), $normalized),
        );
    }

    public function testMissingFieldRunsBeforeInvalidEmail(): void
    {
        $raw = $this->raw(['last_name' => '']);

        self::assertSame(
            Reason::MissingField,
            $this->validator->validate($raw, $this->normalized(['email' => null])),
        );
    }

    public function testInvalidEmailRunsBeforeBadDate(): void
    {
        $normalized = $this->normalized(['email' => null, 'starts_at' => '']);

        self::assertSame(
            Reason::InvalidEmail,
            $this->validator->validate($this->raw(), $normalized),
        );
    }

    /** @param array<string, string> $overrides */
    private function raw(array $overrides = []): array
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

    /** @param array<string, mixed> $overrides */
    private function normalized(array $overrides = []): array
    {
        return array_merge([
            'email' => 'user@example.com',
            'first_name' => 'First',
            'last_name' => 'Last',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-10T20:00:00Z',
            'ends_at' => '2026-11-10T04:00:00Z',
            'status' => 'active',
            'source_updated_at' => '2026-02-10T19:00:00Z',
        ], $overrides);
    }
}
