<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Dierz\EnrolmentSync\Tests\Support\TestDatabase;

final class ImportPreviewTest extends ApiTestCase
{
    private const CSV = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
        . "alice@example.com,Alice,Smith,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        . "alice@example.com,Alice,Smith,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-12T08:00:00\n"
        . "not-an-email,First,Last,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        . "carol@example.com,Carol,Jones,CS103,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        . "carol@example.com,Carol,Jones,CS103,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

    private const TOTALS = [
        'create' => 1,
        'update' => 0,
        'unchanged' => 0,
        'skip' => 2,
        'conflict' => 2,
    ];

    public function testPreviewReturnsTotalsAndNeverWritesTheTable(): void
    {
        $id = $this->upload(self::CSV);

        $response = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/preview");

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => $id, 'totals' => self::TOTALS], $this->bodyJson($response));
        self::assertSame(0, $this->enrolmentCount());
    }

    public function testGetPreviewReturnsAllRowsByDefault(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $body = $this->bodyJson($this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/preview"));

        self::assertSame(self::TOTALS, $body['totals']);
        self::assertSame(1, $body['page']);
        self::assertSame(100, $body['per_page']);
        self::assertSame(5, $body['total_matching']);
        self::assertSame([
            ['line' => 1, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 2, 'action' => 'skip', 'reason' => 'duplicate_in_file'],
            ['line' => 3, 'action' => 'skip', 'reason' => 'invalid_email'],
            ['line' => 4, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            ['line' => 5, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
        ], $body['rows']);
    }

    public function testFilterByAction(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $body = $this->bodyJson($this->requestWithQuery(
            $this->makeApp(),
            'GET',
            "/api/imports/{$id}/preview",
            ['action' => 'skip'],
        ));

        self::assertSame(2, $body['total_matching']);
        self::assertSame([2, 3], array_column($body['rows'], 'line'));
        self::assertSame(self::TOTALS, $body['totals']);
    }

    public function testFilterByReason(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $body = $this->bodyJson($this->requestWithQuery(
            $this->makeApp(),
            'GET',
            "/api/imports/{$id}/preview",
            ['reason' => 'duplicate_in_file'],
        ));

        self::assertSame(1, $body['total_matching']);
        self::assertSame(
            [['line' => 2, 'action' => 'skip', 'reason' => 'duplicate_in_file']],
            $body['rows'],
        );
    }

    public function testFilterByActionAndReasonCombined(): void
    {
        $id = $this->uploadAndPreview(self::CSV);

        $body = $this->bodyJson($this->requestWithQuery(
            $this->makeApp(),
            'GET',
            "/api/imports/{$id}/preview",
            ['action' => 'conflict', 'reason' => 'role_conflict_in_file'],
        ));

        self::assertSame(2, $body['total_matching']);
        self::assertSame([4, 5], array_column($body['rows'], 'line'));
    }

    public function testPagingAndPageBeyondTheEnd(): void
    {
        $id = $this->uploadAndPreview(self::CSV);
        $app = $this->makeApp();

        $page2 = $this->bodyJson($this->requestWithQuery(
            $app,
            'GET',
            "/api/imports/{$id}/preview",
            ['page' => '2', 'per_page' => '2'],
        ));
        self::assertSame([3, 4], array_column($page2['rows'], 'line'));
        self::assertSame(2, $page2['page']);
        self::assertSame(2, $page2['per_page']);
        self::assertSame(5, $page2['total_matching']);

        $page3 = $this->bodyJson($this->requestWithQuery(
            $app,
            'GET',
            "/api/imports/{$id}/preview",
            ['page' => '3', 'per_page' => '2'],
        ));
        self::assertSame([5], array_column($page3['rows'], 'line'));

        $page4 = $this->bodyJson($this->requestWithQuery(
            $app,
            'GET',
            "/api/imports/{$id}/preview",
            ['page' => '4', 'per_page' => '2'],
        ));
        self::assertSame([], $page4['rows']);
        self::assertSame(5, $page4['total_matching']);
    }

    public function testInvalidQueryParamsAre400(): void
    {
        $id = $this->uploadAndPreview(self::CSV);
        $app = $this->makeApp();

        $cases = [
            ['action' => 'bogus'],
            ['reason' => 'bogus'],
            ['page' => '0'],
            ['page' => 'abc'],
            ['page' => '1.5'],
            ['per_page' => '0'],
            ['per_page' => '501'],
            ['per_page' => 'many'],
        ];

        foreach ($cases as $query) {
            $response = $this->requestWithQuery($app, 'GET', "/api/imports/{$id}/preview", $query);

            self::assertSame(400, $response->getStatusCode(), json_encode($query));
            self::assertSame(
                'invalid_query',
                $this->bodyJson($response)['error']['code'],
                json_encode($query),
            );
        }
    }

    public function testGetPreviewBeforePreviewExistsIs404(): void
    {
        $id = $this->upload(self::CSV);

        $response = $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/preview");

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'preview_not_found',
            $this->bodyJson($response)['error']['code'],
        );
    }

    public function testUnknownAndMalformedIdsAre404(): void
    {
        $app = $this->makeApp();

        foreach (['0123456789abcdef0123456789abcdef', 'not-an-id'] as $id) {
            $response = $this->handle($app, 'POST', "/api/imports/{$id}/preview");

            self::assertSame(404, $response->getStatusCode(), $id);
            self::assertSame('not_found', $this->bodyJson($response)['error']['code'], $id);
        }
    }

    public function testBadCsvStructureIs422AndLeavesNoPreview(): void
    {
        $id = $this->upload("email,first_name\nuser@example.com,First\n");

        $response = $this->handle($this->makeApp(), 'POST', "/api/imports/{$id}/preview");

        self::assertSame(422, $response->getStatusCode());

        $body = $this->bodyJson($response);
        self::assertSame('invalid_csv', $body['error']['code']);
        self::assertStringContainsString('Missing required columns', $body['error']['message']);

        $get = $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/preview");
        self::assertSame(404, $get->getStatusCode());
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
