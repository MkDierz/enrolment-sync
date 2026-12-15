<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Dierz\EnrolmentSync\Bootstrap\ServiceFactory;
use Dierz\EnrolmentSync\Http\AppFactory;
use Dierz\EnrolmentSync\Http\Storage\ImportStore;
use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

/**
 * Base for HTTP tests: builds the app in-process against the real
 * test database with a fresh temporary import store per test.
 */
abstract class ApiTestCase extends TestCase
{
    protected ImportStore $store;
    protected string $storageDir;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        TestDatabase::truncate();
        $this->storageDir = sys_get_temp_dir() . '/http-imports-' . uniqid();
        $this->store = new ImportStore($this->storageDir);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        $this->deleteDir($this->storageDir);
    }

    protected function makeApp(int $maxUploadBytes = 1048576): App
    {
        $service = (new ServiceFactory(TestDatabase::pdo()))->importService();

        return (new AppFactory())->createWith($service, $this->store, $maxUploadBytes);
    }

    protected function request(
        string $method,
        string $path,
        ?App $app = null,
        int $maxUploadBytes = 1048576,
    ): ResponseInterface {
        return $this->handle($app ?? $this->makeApp($maxUploadBytes), $method, $path);
    }

    protected function handle(App $app, string $method, string $path): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);

        return $app->handle($request);
    }

    /** Build a POST request carrying one uploaded file field. */
    protected function uploadRequest(
        App $app,
        string $path,
        UploadedFile $file,
        string $field = 'file',
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path)
            ->withUploadedFiles([$field => $file]);

        return $app->handle($request);
    }

    protected function makeUpload(
        string $clientName,
        string $content,
        int $error = UPLOAD_ERR_OK,
        ?int $size = null,
    ): UploadedFile {
        $path = sys_get_temp_dir() . '/http-upload-' . uniqid() . '.tmp';
        $this->tempFiles[] = $path;
        file_put_contents($path, $content);

        return new UploadedFile(
            $path,
            $clientName,
            'text/csv',
            $size ?? strlen($content),
            $error,
        );
    }

    /** @return array<string, mixed> */
    protected function bodyJson(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode($response->getBody()->getContents(), true);

        self::assertIsArray($decoded);

        return $decoded;
    }

    protected function requestWithQuery(
        App $app,
        string $method,
        string $path,
        array $query = [],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withQueryParams($query);

        return $app->handle($request);
    }

    protected function deleteDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $entry) {
            is_dir($entry) ? $this->deleteDir($entry) : unlink($entry);
        }
        rmdir($dir);
    }
}
