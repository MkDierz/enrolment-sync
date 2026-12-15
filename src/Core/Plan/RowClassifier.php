<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Plan;

use DateTimeImmutable;
use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Classification;
use Dierz\EnrolmentSync\Core\Reason;

/**
 * Pure classification of one valid row against its stored row.
 * No I/O: the caller supplies the stored row (or null) and acts
 * on the returned decision.
 */
final class RowClassifier
{
    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed>|null $stored
     */
    public function classify(array $normalized, ?array $stored): Classification
    {
        if ($stored === null) {
            return new Classification(Action::Create, Reason::Ok, $normalized);
        }

        $storedUpdatedAt = new DateTimeImmutable((string) $stored['source_updated_at']);
        $incomingUpdatedAt = new DateTimeImmutable((string) $normalized['source_updated_at']);

        if ($incomingUpdatedAt < $storedUpdatedAt) {
            return new Classification(Action::Skip, Reason::StaleSource);
        }

        if ($this->isUnchanged($normalized, $stored)) {
            return new Classification(Action::Unchanged, Reason::Ok);
        }

        return new Classification(Action::Update, Reason::Ok, $normalized);
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $stored
     */
    private function isUnchanged(array $normalized, array $stored): bool
    {
        return $stored['first_name'] === $normalized['first_name']
            && $stored['last_name'] === $normalized['last_name']
            && $stored['status'] === $normalized['status']
            && (new DateTimeImmutable((string) $stored['starts_at']))->getTimestamp()
                === (new DateTimeImmutable((string) $normalized['starts_at']))->getTimestamp()
            && (new DateTimeImmutable((string) $stored['ends_at']))->getTimestamp()
                === (new DateTimeImmutable((string) $normalized['ends_at']))->getTimestamp();
    }
}
