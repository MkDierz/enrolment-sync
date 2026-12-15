<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Csv;

use Dierz\EnrolmentSync\Core\Columns;

/**
 * Streams raw CSV rows from a file. The file is opened and its
 * header validated eagerly when rows() is called; the returned
 * generator closes the handle when exhausted or destroyed.
 * Each call to rows() re-opens the file.
 */
final class CsvReader
{
    /**
     * Yield each data row as ['line' => int, 'rawRow' => array].
     * Blank lines are skipped, but still consume a line number.
     *
     * @return iterable<array{line: int, rawRow: array}>
     * @throws CsvException on any file-level problem
     */
    public function rows(string $filename): iterable
    {
        $fileError = $this->checkFile($filename);

        if ($fileError !== null) {
            throw new CsvException($fileError);
        }

        $handle = fopen($filename, 'r');

        if ($handle === false) {
            throw new CsvException("Could not open file: {$filename}");
        }

        // The escape argument is passed explicitly (the current
        // default) because relying on the default is deprecated.
        $headers = fgetcsv($handle, null, ',', '"', '\\');

        if ($headers === false) {
            fclose($handle);
            throw new CsvException("Could not read header row (empty file?): {$filename}");
        }

        $headers = $this->normalizeHeaders($headers);

        $duplicates = [];

        foreach (array_count_values($headers) as $header => $count) {
            if ($count > 1) {
                $duplicates[] = $header;
            }
        }

        if ($duplicates !== []) {
            fclose($handle);
            throw new CsvException(
                'Duplicate column names after normalization: ' . implode(', ', $duplicates),
            );
        }

        $missingColumns = array_values(array_diff(Columns::REQUIRED_COLUMNS, $headers));

        if ($missingColumns !== []) {
            fclose($handle);
            throw new CsvException('Missing required columns: ' . implode(', ', $missingColumns));
        }

        return $this->iterateRows($handle, $headers);
    }

    /**
     * @param resource $handle
     * @param list<string> $headers
     * @return iterable<array{line: int, rawRow: array}>
     */
    private function iterateRows($handle, array $headers): iterable
    {
        try {
            $headerCount = count($headers);
            $lineNumber = 0;

            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                $lineNumber++;

                if ($row === [null] || $row === []) {
                    continue;
                }

                // Rows with fewer columns than the header are padded
                // with nulls; extra columns beyond the header are
                // sliced away. Validation reports padded fields.
                $paddedRow = array_pad(array_slice($row, 0, $headerCount), $headerCount, null);

                yield [
                    'line' => $lineNumber,
                    'rawRow' => array_combine($headers, $paddedRow),
                ];
            }
        } finally {
            fclose($handle);
        }
    }

    /** Returns an error message if $filename cannot be used as input, or null if it can. */
    private function checkFile(string $filename): ?string
    {
        if (is_dir($filename)) {
            return "Path is a directory, not a file: {$filename}";
        }

        if (!is_file($filename)) {
            return "File not found: {$filename}";
        }

        if (!is_readable($filename)) {
            return "File is not readable: {$filename}";
        }

        return null;
    }

    /** Trim, lowercase and strip a leading BOM from header names. Extra columns are kept. */
    private function normalizeHeaders(array $headers): array
    {
        $headers[0] = ltrim((string) ($headers[0] ?? ''), "\xEF\xBB\xBF");

        return array_map(
            static fn($header): string => strtolower(trim((string) $header)),
            $headers,
        );
    }
}
