<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Dierz\EnrolmentSync\Bootstrap\ServiceFactory;
use Dierz\EnrolmentSync\Http\AppFactory;
use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Base for HTTP tests: builds the app in-process against the real
 * test database and drives it with Slim requests.
 */
abstract class ApiTestCase extends TestCase
{
    protected function makeApp(): App
    {
        $service = (new ServiceFactory(TestDatabase::pdo()))->importService();

        return (new AppFactory())->createWith($service);
    }

    protected function request(string $method, string $path): ResponseInterface
    {
        return $this->handle($this->makeApp(), $method, $path);
    }

    protected function handle(App $app, string $method, string $path): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);

        return $app->handle($request);
    }

    /** @return array<string, mixed> */
    protected function bodyJson(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode($response->getBody()->getContents(), true);

        self::assertIsArray($decoded);

        return $decoded;
    }
}
