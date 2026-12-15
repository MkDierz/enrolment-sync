<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http;

use Dierz\EnrolmentSync\Bootstrap\ServiceFactory;
use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Http\Middleware\ErrorMiddleware;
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
    public function create(): App
    {
        return $this->createWith((new ServiceFactory())->importService());
    }

    public function createWith(ImportService $service): App
    {
        $app = SlimAppFactory::create();

        $app->addRoutingMiddleware();

        $app->get('/api/health', static function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ): ResponseInterface {
            $response->getBody()->write(json_encode(['status' => 'ok']));

            return $response->withHeader('Content-Type', 'application/json');
        });

        $app->add(new ErrorMiddleware(new ResponseFactory()));

        return $app;
    }
}
