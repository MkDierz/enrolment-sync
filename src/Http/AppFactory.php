<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http;

use Dierz\EnrolmentSync\Bootstrap\ServiceFactory;
use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Http\Controller\ImportController;
use Dierz\EnrolmentSync\Http\Middleware\ErrorMiddleware;
use Dierz\EnrolmentSync\Http\Storage\ImportStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * Builds the Slim application: routes and middleware. Import
 * routes are added by later steps; dependency wiring for tests
 * goes through createWith().
 */
final class AppFactory
{
    private const int DEFAULT_MAX_UPLOAD_BYTES = 67108864;

    public function create(): App
    {
        return $this->createWith(
            (new ServiceFactory())->importService(),
            ImportStore::fromEnv(),
            self::maxUploadBytesFromEnv(),
        );
    }

    public function createWith(
        ImportService $service,
        ImportStore $store,
        int $maxUploadBytes,
    ): App {
        $app = SlimAppFactory::create();

        $app->addRoutingMiddleware();

        $app->get('/api/health', static function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ): ResponseInterface {
            $response->getBody()->write(json_encode(['status' => 'ok']));

            return $response->withHeader('Content-Type', 'application/json');
        });

        $controller = new ImportController($service, $store, $maxUploadBytes);
        $app->post('/api/imports', [$controller, 'createImport']);
        $app->post('/api/imports/{id}/preview', [$controller, 'createPreview']);
        $app->get('/api/imports/{id}/preview', [$controller, 'getPreview']);
        $app->post('/api/imports/{id}/apply', [$controller, 'createApply']);
        $app->get('/api/imports/{id}/result', [$controller, 'getResult']);
        $app->get('/api/imports/{id}/rejects.csv', [$controller, 'getRejects']);

        $app->add(new ErrorMiddleware(new ResponseFactory()));

        return $app;
    }

    /** IMPORT_MAX_UPLOAD_BYTES env var, falling back to 64 MiB. */
    private static function maxUploadBytesFromEnv(): int
    {
        $value = getenv('IMPORT_MAX_UPLOAD_BYTES');

        if ($value === false || $value === '' || !ctype_digit($value) || (int) $value <= 0) {
            return self::DEFAULT_MAX_UPLOAD_BYTES;
        }

        return (int) $value;
    }
}
