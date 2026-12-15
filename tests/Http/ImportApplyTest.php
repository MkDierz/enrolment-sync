<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Dierz\EnrolmentSync\Core\Persistence\ImportLock;
use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use PDO;

final class ImportApplyTest extends ApiTestCase
{
    private const CSV = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
        . "alice@example.com,Alice,Smith,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        . "alice@example.com,Alice,Smith,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-12T08:00:00\n"
        . "not-an-email,First,Last,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        . "carol@example.com,Carol,Jones,CS103,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        . "CAROL@EXAMPLE.COM,Carol,Jones,CS103,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

    public function testApplyWithoutPreviewIs409AndWritesNothing(): void
    {
        $id = $this->upload(self::CSV);

        $response = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/apply");

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            'preview_required',
            $this->bodyJson($response)['error']['code'],
        );
        self::assertSame(0, $this->enrolmentCount());
    }

    public function testApplyWritesTheTableAndResultIsPaged(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $response = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/apply");

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'id' => $id,
            'totals' => [
                'create' => 1,
                'update' => 0,
                'unchanged' => 0,
                'skip' => 2,
                'conflict' => 2,
            ],
        ], $this->bodyJson($response));

        self::assertSame(1, $this->enrolmentCount());
        $stored = TestDatabase::pdo()->query(
            "SELECT last_name FROM enrolments WHERE email = 'alice@example.com'",
        )->fetchColumn();
        self::assertSame('Smith', $stored);

        $result = $this->bodyJson(
            $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/result"),
        );
        self::assertSame(5, $result['total_matching']);
        self::assertSame(
            ['line' => 1, 'action' => 'create', 'reason' => 'ok'],
            $result['rows'][0],
        );
    }

    public function testApplyingSameFileTwiceSecondRunIsUnchanged(): void
    {
        $id = $this->uploadAndPreview(self::CSV);
        $app = $this->makeApp();

        $this->handle($app, 'POST', "/api/imports/{$id}/apply");
        $second = $this->handle($app, 'POST', "/api/imports/{$id}/apply");

        self::assertSame(200, $second->getStatusCode());
        self::assertSame([
            'create' => 0,
            'update' => 0,
            'unchanged' => 1,
            'skip' => 2,
            'conflict' => 2,
        ], $this->bodyJson($second)['totals']);
        self::assertSame(1, $this->enrolmentCount());
    }

    public function testHeldImportLockGives409AndWritesNothing(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $settings = TestDatabase::settings();
        $otherPdo = new PDO(
            'pgsql:host=' . $settings['host'] . ';port=' . $settings['port']
                . ';dbname=' . $settings['database'],
            $settings['user'],
            $settings['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $otherLock = new ImportLock($otherPdo);
        $otherLock->acquire();

        try {
            $response = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/apply");

            self::assertSame(409, $response->getStatusCode());
            self::assertSame('conflict', $this->bodyJson($response)['error']['code']);
            self::assertSame(0, $this->enrolmentCount());
        } finally {
            $otherLock->release();
        }

        $after = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/apply");
        self::assertSame(200, $after->getStatusCode());
        self::assertSame(1, $this->enrolmentCount());
    }

    public function testGetResultBeforeApplyIs404(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $response = $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/result");

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'result_not_found',
            $this->bodyJson($response)['error']['code'],
        );
    }

    private function upload(string $content): string
    {
        $response = $this->uploadRequest(
            $this->makeApp(),
            '/api/imports',
            $this->makeUpload('enrolments.csv', $content),
        );

        self::assertSame(201, $response->getStatusCode());

        return $this->bodyJson($response)['id'];
    }

    private function uploadAndPreview(string $content): string
    {
        $id = $this->upload($content);
        $response = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/preview");

        self::assertSame(200, $response->getStatusCode());

        return $id;
    }

    private function enrolmentCount(): int
    {
        return (int) TestDatabase::pdo()
            ->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }
}
