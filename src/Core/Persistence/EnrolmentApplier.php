<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Persistence;

use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Classification;
use RuntimeException;

/**
 * Writes classified rows. Makes no decisions of its own: create
 * inserts, update updates, every other action does nothing.
 */
final class EnrolmentApplier
{
    public function __construct(
        private readonly EnrolmentRepository $repository,
    ) {
    }

    public function apply(Classification $classification): void
    {
        if ($classification->action === Action::Create) {
            $this->repository->insert($this->row($classification));
        } elseif ($classification->action === Action::Update) {
            $row = $this->row($classification);

            // The repository update is guarded by source_updated_at;
            // zero affected rows means the stored row changed (or
            // vanished) since classification. Refuse to overwrite.
            if ($this->repository->update($row) === 0) {
                throw new RuntimeException(
                    "Refusing to overwrite enrolment for {$row['email']}"
                    . " course {$row['course_code']} role {$row['role']}:"
                    . ' the stored row changed since it was classified',
                );
            }
        }
    }

    /**
     * Batch version of apply(): create and update rows are written
     * with one guarded upsert statement; other actions are ignored.
     *
     * @param list<Classification> $classifications
     */
    public function applyMany(array $classifications): void
    {
        $rows = [];

        foreach ($classifications as $classification) {
            if (
                $classification->action === Action::Create
                || $classification->action === Action::Update
            ) {
                $rows[] = $this->row($classification);
            }
        }

        $this->repository->upsertMany($rows);
    }

    /** @return array<string, mixed> */
    private function row(Classification $classification): array
    {
        if ($classification->row === null) {
            throw new RuntimeException(
                "Cannot apply {$classification->action->value} without a row to write",
            );
        }

        return $classification->row;
    }
}
