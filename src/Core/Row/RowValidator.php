<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Row;

use Dierz\EnrolmentSync\Core\Columns;
use Dierz\EnrolmentSync\Core\Reason;
use DateTimeImmutable;

/**
 * Validates one normalized row against the raw CSV values.
 */
final class RowValidator
{
    /**
     * Check one row before saving. Returns the skip reason code if the
     * row is invalid, or null if it is valid and may be saved.
     * Checks run in this order: missing_field, invalid_email,
     * invalid role/status (mapped to missing_field - see DECISIONS.md),
     * bad_date, ends_before_start.
     */
    public function validate(array $rawRow, array $normalized): ?Reason
    {
        foreach (Columns::REQUIRED_COLUMNS as $field) {
            if (trim((string) ($rawRow[$field] ?? '')) === '') {
                return Reason::MissingField;
            }
        }

        if ($normalized['email'] === null) {
            return Reason::InvalidEmail;
        }

        // The brief's reason list has no code for an unknown role/status,
        // so both map to missing_field (see DECISIONS.md).
        if (!array_key_exists($normalized['role'], Columns::ROLES)) {
            return Reason::MissingField;
        }

        if (!in_array($normalized['status'], ['active', 'suspended'], true)) {
            return Reason::MissingField;
        }

        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            if ($normalized[$field] === '') {
                return Reason::BadDate;
            }
        }

        if (new DateTimeImmutable($normalized['ends_at']) < new DateTimeImmutable($normalized['starts_at'])) {
            return Reason::EndsBeforeStart;
        }

        return null;
    }

}
