<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

/**
 * Reason codes allowed in import output. These eight are the only
 * codes the brief permits.
 */
enum Reason: string
{
    case Ok = 'ok';
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case RoleConflictInFile = 'role_conflict_in_file';
    case StaleSource = 'stale_source';
    case DuplicateInFile = 'duplicate_in_file';
}
