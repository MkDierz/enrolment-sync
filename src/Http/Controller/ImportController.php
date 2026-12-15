<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http\Controller;

use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Http\ApiException;
use Dierz\EnrolmentSync\Http\Storage\ImportStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * HTTP adapter over ImportService. No validation, classification
 * or SQL lives here: the core exposes preview()/apply() outcome
 * streams, and this controller only stores files and outcomes.
 */
final class ImportController
{
    public function __construct(
        private readonly ImportService $service,
        private readonly ImportStore $store,
        private readonly int $maxUploadBytes,
    ) {
    }

    /** POST /api/imports - store the multipart "file" upload. */
    public function createImport(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $file = $request->getUploadedFiles()['file'] ?? null;

        if (!$file instanceof UploadedFileInterface) {
            throw new ApiException(400, 'missing_file', "Multipart field 'file' is required.");
        }

        $error = $file->getError();

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException(413, 'file_too_large', 'Uploaded file exceeds the maximum size.');
        }

        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new ApiException(400, 'missing_file', "Multipart field 'file' is required.");
        }

        if ($error !== UPLOAD_ERR_OK) {
            throw new ApiException(400, 'invalid_upload', 'Uploaded file could not be received.');
        }

        $size = $file->getSize();

        if ($size === null || $size <= 0) {
            throw new ApiException(400, 'invalid_upload', 'Uploaded file is empty.');
        }

        if ($size > $this->maxUploadBytes) {
            throw new ApiException(413, 'file_too_large', 'Uploaded file exceeds the maximum size.');
        }

        $metadata = $this->store->saveUpload($this->store->createId(), $file);

        return $this->json($response, 201, $metadata);
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, int $status, array $data): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data));

        return $response->withStatus($status)
            ->withHeader('Content-Type', 'application/json');
    }
}
