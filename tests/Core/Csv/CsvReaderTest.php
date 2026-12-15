<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Csv;

use Dierz\EnrolmentSync\Core\Csv\CsvException;
use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private CsvReader $reader;
    private string $dir;

    protected function setUp(): void
    {
        $this->reader = new CsvReader();
        $this->dir = sys_get_temp_dir() . '/csv-reader-test-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->dir);
    }

    public function testYieldsLineAndRawRowOnly(): void
    {
        $path = $this->writeFile('basic.csv', $this->header() . "\n"
            . "user@example.com,First,Last,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,note\n");

        $rows = iterator_to_array($this->reader->rows($path), false);

        self::assertCount(1, $rows);
        self::assertSame(['line', 'rawRow'], array_keys($rows[0]));
        self::assertSame(1, $rows[0]['line']);
        self::assertSame('user@example.com', $rows[0]['rawRow']['email']);
        self::assertSame('note', $rows[0]['rawRow']['notes']);
    }

    public function testEachCallReopensTheFile(): void
    {
        $path = $this->writeFile('twice.csv', $this->header() . "\n"
            . "user@example.com,First,Last,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");

        $first = iterator_to_array($this->reader->rows($path), false);
        $second = iterator_to_array($this->reader->rows($path), false);

        self::assertSame($first, $second);
    }

    public function testBlankLinesConsumeALineNumber(): void
    {
        $path = $this->writeFile('blank.csv', $this->header() . "\n"
            . "a@example.com,First,Last,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            . "\n"
            . "b@example.com,First,Last,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");

        $rows = iterator_to_array($this->reader->rows($path), false);

        self::assertSame([1, 3], array_column($rows, 'line'));
    }

    public function testUtf8BomOnFirstHeaderIsStripped(): void
    {
        $path = $this->writeFile('bom.csv', "\xEF\xBB\xBF" . $this->header() . "\n"
            . "user@example.com,First,Last,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");

        $rows = iterator_to_array($this->reader->rows($path), false);

        self::assertSame('user@example.com', $rows[0]['rawRow']['email']);
    }

    public function testRowWithFewerColumnsIsPaddedWithNulls(): void
    {
        $path = $this->writeFile('short.csv', $this->header() . "\nuser@example.com,First\n");

        $rows = iterator_to_array($this->reader->rows($path), false);

        self::assertNull($rows[0]['rawRow']['last_name']);
        self::assertNull($rows[0]['rawRow']['source_updated_at']);
    }

    public function testRowWithMoreColumnsHasExtrasSlicedAway(): void
    {
        $path = $this->writeFile('long.csv', $this->header() . "\n"
            . "user@example.com,First,Last,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,extra1,extra2\n");

        $rows = iterator_to_array($this->reader->rows($path), false);

        self::assertCount(10, $rows[0]['rawRow']);
        self::assertSame('extra1', $rows[0]['rawRow']['notes']);
    }

    public function testDuplicateHeaderNamesAfterNormalizationThrow(): void
    {
        $path = $this->writeFile('dup.csv',
            "EMAIL,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,email\nuser@example.com,First\n");

        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('Duplicate column names after normalization: email');

        iterator_to_array($this->reader->rows($path), false);
    }

    public function testMissingRequiredColumnsThrow(): void
    {
        $path = $this->writeFile('missing.csv', "email,first_name\nuser@example.com,First\n");

        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('Missing required columns: last_name, course_code, role, starts_at, ends_at, status, source_updated_at');

        iterator_to_array($this->reader->rows($path), false);
    }

    public function testEmptyFileThrows(): void
    {
        $path = $this->writeFile('empty.csv', '');

        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('Could not read header row (empty file?)');

        iterator_to_array($this->reader->rows($path), false);
    }

    public function testDirectoryThrows(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('Path is a directory, not a file:');

        iterator_to_array($this->reader->rows($this->dir), false);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('File not found:');

        iterator_to_array($this->reader->rows($this->dir . '/nope.csv'), false);
    }

    public function testUnreadableFileThrows(): void
    {
        $path = $this->writeFile('unreadable.csv', $this->header() . "\n");
        chmod($path, 0000);

        try {
            if (is_readable($path)) {
                $this->markTestSkipped('chmod 0000 file is still readable on this system');
            }

            $this->expectException(CsvException::class);
            $this->expectExceptionMessage('File is not readable:');

            iterator_to_array($this->reader->rows($path), false);
        } finally {
            chmod($path, 0644);
        }
    }

    private function header(): string
    {
        return 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';
    }

    private function writeFile(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }
}
