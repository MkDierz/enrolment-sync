<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core;

/**
 * CSV column definitions shared by the import core.
 */
final class Columns
{
    /** @var array<string, int> role name => bit position in the FileIndex mask */
    public const ROLES = ['student' => 0, 'teacher' => 1, 'assistant' => 2];

    /** @var list<string> */
    public const REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];
}
