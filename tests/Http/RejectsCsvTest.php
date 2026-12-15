<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Psr\Http\Message\ResponseInterface;

final class RejectsCsvTest extends ApiTestCase
{
    private const TRICKY_NOTE = "note, with \"comma\" and\nnewline";

    private function csv(): string
    {
        return "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes\n"
            . "alice@example.com,Alice,Smith,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,plain\n"
            . 'not-an-email,First,Last,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,"note, with ""comma"" and' . "\n"
            . "newline\"\n"
            . "carol@example.com,Carol,Jones,CS103,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,plain\n"
            . "CAROL@EXAMPLE.COM,Carol,Jones,CS103,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,plain\n"
            . "bob@example.com,Bob,New,CS104,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,plain\n";
    }

    public function testRejectsContainsOnlySkipAndConflictWithOriginalColumns(): void
    {
        $id = $this->import($this->csv(), apply: true);

        $response = $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/rejects.csv");

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/csv', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString(
            'rejects-' . $id . '.csv',
            $response->getHeaderLine('Content-Disposition'),
        );

        $rows = $this->parseCsv($response);

        self::assertSame([
            'email', 'first_name', 'last_name', 'course_code', 'role',
            'starts_at', 'ends_at', 'status', 'source_updated_at', 'notes',
            'line', 'action', 'reason',
        ], $rows[0]);

        self::assertCount(4, $rows, 'Header plus three reject rows');
        foreach ($rows as $row) {
            self::assertCount(13, $row);
        }

        // Line 2: invalid email, with the tricky notes field kept intact.
        self::assertSame('not-an-email', $rows[1][0]);
        self::assertSame(self::TRICKY_NOTE, $rows[1][9]);
        self::assertSame('2', $rows[1][10]);
        self::assertSame('skip', $rows[1][11]);
        self::assertSame('invalid_email', $rows[1][12]);

        // Lines 3 and 4: the role-conflict pair, original email case kept.
        self::assertSame('carol@example.com', $rows[2][0]);
        self::assertSame('3', $rows[2][10]);
        self::assertSame('conflict', $rows[2][11]);
        self::assertSame('CAROL@EXAMPLE.COM', $rows[3][0]);
        self::assertSame('teacher', $rows[3][4]);
        self::assertSame('4', $rows[3][10]);
    }

    public function testRejectsFallsBackToPreviewWhenNothingAppliedYet(): void
    {
        $id = $this->import($this->csv(), apply: false);

        $rows = $this->parseCsv(
            $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/rejects.csv"),
        );

        self::assertCount(4, $rows);
        self::assertSame(['2', '3', '4'], [$rows[1][10], $rows[2][10], $rows[3][10]]);
    }

    public function testRejectsUnknownIdIs404(): void
    {
        $response = $this->handle(
            $this->makeApp(),
            'GET',
            '/api/imports/0123456789abcdef0123456789abcdef/rejects.csv',
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->bodyJson($response)['error']['code']);
    }

    public function testRejectsWithoutPreviewOrResultIs404(): void
    {
        $id = $this->upload($this->csv());

        $response = $this->handle($this->makeApp(), 'GET', "/api/imports/{$id}/rejects.csv");

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'result_not_found',
            $this->bodyJson($response)['error']['code'],
        );
    }

    /** @return list<list<string>> */
    private function parseCsv(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $body = $response->getBody()->getContents();

        $handle = fopen('php://temp', 'r+');
        self::assertNotFalse($handle);
        fwrite($handle, $body);
        rewind($handle);

        $rows = [];

        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    private function import(string $content, bool $apply): string
    {
        $id = $this->upload($content);
        $app = $this->makeApp();

        self::assertSame(
            200,
            $this->handle($app, 'POST', "/api/imports/{$id}/preview")->getStatusCode(),
        );

        if ($apply) {
            self::assertSame(
                200,
                $this->handle($app, 'POST', "/api/imports/{$id}/apply")->getStatusCode(),
            );
        }

        return $id;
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
}
