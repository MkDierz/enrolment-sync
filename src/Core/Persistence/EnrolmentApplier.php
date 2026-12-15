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
            $this->repository->update($this->row($classification));
        }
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
