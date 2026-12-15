<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\UploadedFile;

/**
 * A 200,000-row upload through the HTTP layer (upload, preview,
 * apply, paged reads). Run it under an explicit limit with:
 * php -d memory_limit=128M vendor/bin/phpunit --filter testTwoHundredThousandRows
 */
#[Group('http-performance')]
final class ImportMemoryHttpTest extends ApiTestCase
{
    private const ROWS = 200_000;

    private ?string $csvPath = null;

    protected function tearDown(): void
    {
        TestDatabase::truncate();

        if ($this->csvPath !== null && is_file($this->csvPath)) {
            unlink($this->csvPath);
        }
        $this->csvPath = null;

        parent::tearDown();
    }

    public function testTwoHundredThousandRowUploadPreviewAndApply(): void
    {
        $this->csvPath = sys_get_temp_dir() . '/http-memory-' . uniqid() . '.csv';
        $this->writeRows($this->csvPath);

        $app = $this->makeApp(maxUploadBytes: 268435456);
        $file = new UploadedFile(
            $this->csvPath,
            'big.csv',
            'text/csv',
            filesize($this->csvPath) ?: 0,
            UPLOAD_ERR_OK,
        );

        $upload = $this->uploadRequest($app, '/api/imports', $file);
        self::assertSame(201, $upload->getStatusCode(), $this->bodyText($upload));
        $id = $this->bodyJson($upload)['id'];

        $preview = $this->handle($app, 'POST', "/api/imports/{$id}/preview");
        self::assertSame(200, $preview->getStatusCode(), $this->bodyText($preview));
        self::assertSame(self::ROWS, $this->bodyJson($preview)['totals']['create']);
        self::assertSame(0, $this->enrolmentCount());

        $firstPage = $this->bodyJson($this->requestWithQuery(
            $app,
            'GET',
            "/api/imports/{$id}/preview",
            ['page' => '1', 'per_page' => '2'],
        ));
        self::assertSame(self::ROWS, $firstPage['total_matching']);
        self::assertCount(2, $firstPage['rows']);

        $apply = $this->handle($app, 'POST', "/api/imports/{$id}/apply");
        self::assertSame(200, $apply->getStatusCode(), $this->bodyText($apply));
        self::assertSame(self::ROWS, $this->bodyJson($apply)['totals']['create']);
        self::assertSame(self::ROWS, $this->enrolmentCount());

        $result = $this->bodyJson($this->requestWithQuery(
            $app,
            'GET',
            "/api/imports/{$id}/result",
            ['action' => 'create', 'per_page' => '1'],
        ));
        self::assertSame(self::ROWS, $result['total_matching']);
        self::assertCount(1, $result['rows']);

        self::assertLessThan(
            128 * 1024 * 1024,
            memory_get_peak_usage(true),
            'Peak memory usage must stay below 128M',
        );
    }

    private function writeRows(string $path): void
    {
        $roles = ['student', 'teacher', 'assistant'];
        $handle = fopen($path, 'w');
        self::assertNotFalse($handle);

        fwrite($handle, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");

        for ($i = 0; $i < self::ROWS; $i++) {
            fwrite($handle, sprintf(
                "user%06d@example.com,First%d,Last%d,COURSE-%03d,%s,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:%02d\n",
                $i,
                $i % 1000,
                $i % 1000,
                $i % 500,
                $roles[$i % 3],
                $i % 60,
            ));
        }

        fclose($handle);
    }

    private function enrolmentCount(): int
    {
        return (int) TestDatabase::pdo()
            ->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }

    private function bodyText(\Psr\Http\Message\ResponseInterface $response): string
    {
        $response->getBody()->rewind();

        return $response->getBody()->getContents();
    }
}
