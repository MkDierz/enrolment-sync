<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Plan;

use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Plan\RowClassifier;
use Dierz\EnrolmentSync\Core\Reason;
use PHPUnit\Framework\TestCase;

final class RowClassifierTest extends TestCase
{
    private RowClassifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new RowClassifier();
    }

    public function testCreateWhenNothingStored(): void
    {
        $normalized = $this->normalized();

        $classification = $this->classifier->classify($normalized, null);

        self::assertSame(Action::Create, $classification->action);
        self::assertSame(Reason::Ok, $classification->reason);
        self::assertSame($normalized, $classification->row);
    }

    public function testStaleWhenIncomingIsOlderThanStored(): void
    {
        $classification = $this->classifier->classify(
            $this->normalized(['first_name' => 'Changed', 'source_updated_at' => '2026-02-10T19:00:00Z']),
            $this->stored(['source_updated_at' => '2026-02-11T19:00:00Z']),
        );

        self::assertSame(Action::Skip, $classification->action);
        self::assertSame(Reason::StaleSource, $classification->reason);
        self::assertNull($classification->row);
    }

    public function testUnchangedWhenAllComparedFieldsAreEqual(): void
    {
        $classification = $this->classifier->classify($this->normalized(), $this->stored());

        self::assertSame(Action::Unchanged, $classification->action);
        self::assertSame(Reason::Ok, $classification->reason);
        self::assertNull($classification->row);
    }

    public function testUnchangedWhenInstantsAreWrittenInDifferentFormats(): void
    {
        // Stored rows come back from PostgreSQL in its own format;
        // the same instant in another format is still unchanged.
        $classification = $this->classifier->classify(
            $this->normalized(),
            $this->stored([
                'starts_at' => '2026-03-10 20:00:00+00',
                'ends_at' => '2026-11-10 04:00:00+00',
                'source_updated_at' => '2026-02-10 19:00:00+00',
            ]),
        );

        self::assertSame(Action::Unchanged, $classification->action);
    }

    public function testUpdateForEachChangedField(): void
    {
        $changes = [
            'first_name' => 'Changed',
            'last_name' => 'Changed',
            'status' => 'suspended',
            'starts_at' => '2026-03-11T20:00:00Z',
            'ends_at' => '2026-11-11T04:00:00Z',
        ];

        foreach ($changes as $field => $value) {
            $normalized = $this->normalized([$field => $value]);

            $classification = $this->classifier->classify($normalized, $this->stored());

            self::assertSame(Action::Update, $classification->action, "Field {$field}");
            self::assertSame(Reason::Ok, $classification->reason, "Field {$field}");
            self::assertSame($normalized, $classification->row, "Field {$field}");
        }
    }

    public function testEqualSourceUpdatedAtWithChangedDataIsUpdate(): void
    {
        // Equal timestamps are not stale; changed data still updates.
        $classification = $this->classifier->classify(
            $this->normalized(['first_name' => 'Changed']),
            $this->stored(),
        );

        self::assertSame(Action::Update, $classification->action);
        self::assertSame(Reason::Ok, $classification->reason);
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

    /** @param array<string, mixed> $overrides */
    private function stored(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'First',
            'last_name' => 'Last',
            'starts_at' => '2026-03-10T20:00:00Z',
            'ends_at' => '2026-11-10T04:00:00Z',
            'status' => 'active',
            'source_updated_at' => '2026-02-10T19:00:00Z',
        ], $overrides);
    }
}
