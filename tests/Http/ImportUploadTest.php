<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

final class ImportUploadTest extends ApiTestCase
{
    private const CSV = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
        . "user@example.com,First,Last,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

    public function testSuccessfulUploadReturns201WithStoredMetadata(): void
    {
        $response = $this->uploadRequest(
            $this->makeApp(),
            '/api/imports',
            $this->makeUpload('enrolments.csv', self::CSV),
        );

        self::assertSame(201, $response->getStatusCode());

        $body = $this->bodyJson($response);

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $body['id']);
        self::assertSame('enrolments.csv', $body['filename']);
        self::assertSame(strlen(self::CSV), $body['size']);
        self::assertSame(self::CSV, file_get_contents($this->store->uploadPath($body['id'])));
    }

    public function testMissingFileFieldIs400(): void
    {
        $response = $this->request('POST', '/api/imports');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('missing_file', $this->bodyJson($response)['error']['code']);
    }

    public function testNoFileUploadedIs400(): void
    {
        $response = $this->uploadRequest(
            $this->makeApp(),
            '/api/imports',
            $this->makeUpload('x.csv', '', UPLOAD_ERR_NO_FILE, 0),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('missing_file', $this->bodyJson($response)['error']['code']);
    }

    public function testEmptyFileIs400(): void
    {
        $response = $this->uploadRequest(
            $this->makeApp(),
            '/api/imports',
            $this->makeUpload('x.csv', ''),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_upload', $this->bodyJson($response)['error']['code']);
    }

    public function testFileOverMaxSizeIs413(): void
    {
        $response = $this->uploadRequest(
            $this->makeApp(maxUploadBytes: 10),
            '/api/imports',
            $this->makeUpload('x.csv', self::CSV),
        );

        self::assertSame(413, $response->getStatusCode());
        self::assertSame('file_too_large', $this->bodyJson($response)['error']['code']);
    }

    public function testIniSizeUploadErrorIs413(): void
    {
        $response = $this->uploadRequest(
            $this->makeApp(),
            '/api/imports',
            $this->makeUpload('x.csv', 'data', UPLOAD_ERR_INI_SIZE),
        );

        self::assertSame(413, $response->getStatusCode());
        self::assertSame('file_too_large', $this->bodyJson($response)['error']['code']);
    }

    public function testPartialUploadErrorIs400(): void
    {
        $response = $this->uploadRequest(
            $this->makeApp(),
            '/api/imports',
            $this->makeUpload('x.csv', 'data', UPLOAD_ERR_PARTIAL),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_upload', $this->bodyJson($response)['error']['code']);
    }
}
