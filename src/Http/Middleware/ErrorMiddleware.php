<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http\Middleware;

use Dierz\EnrolmentSync\Core\Csv\CsvException;
use Dierz\EnrolmentSync\Http\ApiException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Throwable;

/**
 * Renders every failure as {"error":{"code":...,"message":...}}.
 * CsvException (bad CSV structure) is 422 and keeps its message;
 * import-lock and overwrite-guard refusals are 409; anything else
 * is a generic 500 with the detail logged, never returned.
 */
final class ErrorMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (ApiException $e) {
            return $this->error($e->statusCode(), $e->errorCode(), $e->getMessage());
        } catch (HttpNotFoundException) {
            return $this->error(404, 'not_found', 'The requested route was not found.');
        } catch (HttpMethodNotAllowedException) {
            return $this->error(405, 'method_not_allowed', 'Method not allowed for this route.');
        } catch (CsvException $e) {
            return $this->error(422, 'invalid_csv', $e->getMessage());
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'Another import is already running') {
                return $this->error(409, 'conflict', $e->getMessage());
            }

            if (str_starts_with($e->getMessage(), 'Refusing to overwrite')) {
                return $this->error(
                    409,
                    'conflict',
                    'The stored row changed since it was classified.',
                );
            }

            return $this->internalError($e);
        } catch (Throwable $e) {
            return $this->internalError($e);
        }
    }

    private function internalError(Throwable $e): ResponseInterface
    {
        error_log(sprintf('[http] %s: %s', $e::class, $e->getMessage()));

        return $this->error(500, 'internal_error', 'Internal server error.');
    }

    private function error(int $status, string $code, string $message): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write((string) json_encode([
            'error' => ['code' => $code, 'message' => $message],
        ]));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
