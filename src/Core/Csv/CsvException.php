<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Csv;

use RuntimeException;

/**
 * A file-level CSV problem (missing file, unreadable, empty, or
 * missing required columns). Messages match the errors previously
 * reported directly by the importer.
 */
final class CsvException extends RuntimeException
{
}
