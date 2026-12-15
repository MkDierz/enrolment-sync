<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http;

final class HealthTest extends ApiTestCase
{
    public function testHealthReturnsOk(): void
    {
        $response = $this->request('GET', '/api/health');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            'application/json',
            $response->getHeaderLine('Content-Type'),
        );
        self::assertSame(['status' => 'ok'], $this->bodyJson($response));
    }
}
