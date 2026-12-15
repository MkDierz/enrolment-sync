<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class ErrorMiddlewareTest extends ApiTestCase
{
    public function testUnknownRouteIs404WithErrorShape(): void
    {
        $response = $this->request('GET', '/no-such-route');

        self::assertSame(404, $response->getStatusCode());
        $this->assertErrorShape($response, 'not_found');
    }

    public function testWrongMethodIs405WithErrorShape(): void
    {
        $response = $this->request('DELETE', '/api/health');

        self::assertSame(405, $response->getStatusCode());
        $this->assertErrorShape($response, 'method_not_allowed');
    }

    public function testBoomIs500WithGenericMessageAndNoDetailLeak(): void
    {
        $app = $this->makeApp();
        $app->get('/api/boom', static function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ): ResponseInterface {
            throw new RuntimeException('secret-db-detail-12345');
        });

        $response = $this->handle($app, 'GET', '/api/boom');
        $response->getBody()->rewind();
        $body = $response->getBody()->getContents();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('secret-db-detail-12345', $body);
        $this->assertErrorShape($response, 'internal_error');
    }

    private function assertErrorShape(ResponseInterface $response, string $code): void
    {
        $decoded = $this->bodyJson($response);

        self::assertSame(['error'], array_keys($decoded));
        self::assertSame(['code', 'message'], array_keys($decoded['error']));
        self::assertSame($code, $decoded['error']['code']);
        self::assertNotSame('', $decoded['error']['message']);
        self::assertStringContainsString(
            'application/json',
            $response->getHeaderLine('Content-Type'),
        );
    }
}
