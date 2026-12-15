<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http\Controller;

use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Core\Reason;
use Dierz\EnrolmentSync\Core\RowOutcome;
use Dierz\EnrolmentSync\Http\ApiException;
use Dierz\EnrolmentSync\Http\Storage\ImportStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Slim\Psr7\Factory\StreamFactory;
use Throwable;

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

    /** POST /api/imports/{id}/preview - classify once and save outcomes. */
    public function createPreview(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = (string) ($args['id'] ?? '');
        $this->store->assertExists($id);

        $totals = $this->runAndStore(
            $this->service->preview($this->store->uploadPath($id)),
            $id,
            ImportStore::STAGE_PREVIEW,
        );

        return $this->json($response, 200, ['id' => $id, 'totals' => $totals]);
    }

    /** GET /api/imports/{id}/preview - paginated, filtered outcomes. */
    public function getPreview(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = (string) ($args['id'] ?? '');
        $this->store->assertExists($id);

        if (!$this->store->stageExists($id, ImportStore::STAGE_PREVIEW)) {
            throw new ApiException(404, 'preview_not_found', 'No preview exists for this import.');
        }

        return $this->json(
            $response,
            200,
            $this->pagedOutcomes($request, $id, ImportStore::STAGE_PREVIEW),
        );
    }

    /**
     * POST /api/imports/{id}/apply - re-classify and write.
     * Refused with 409 until a preview exists for this import.
     */
    public function createApply(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = (string) ($args['id'] ?? '');
        $this->store->assertExists($id);

        if (!$this->store->stageExists($id, ImportStore::STAGE_PREVIEW)) {
            throw new ApiException(409, 'preview_required', 'Run preview before apply.');
        }

        $totals = $this->runAndStore(
            $this->service->apply($this->store->uploadPath($id)),
            $id,
            ImportStore::STAGE_RESULT,
        );

        return $this->json($response, 200, ['id' => $id, 'totals' => $totals]);
    }

    /** GET /api/imports/{id}/result - paginated, filtered apply outcomes. */
    public function getResult(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = (string) ($args['id'] ?? '');
        $this->store->assertExists($id);

        if (!$this->store->stageExists($id, ImportStore::STAGE_RESULT)) {
            throw new ApiException(404, 'result_not_found', 'No result exists for this import.');
        }

        return $this->json(
            $response,
            200,
            $this->pagedOutcomes($request, $id, ImportStore::STAGE_RESULT),
        );
    }

    /**
     * GET /api/imports/{id}/rejects.csv - original upload rows whose
     * outcome is skip or conflict, plus line/action/reason. Uses the
     * apply result when present, otherwise the preview. Streamed:
     * upload rows and saved outcomes advance together by line.
     */
    public function getRejects(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $id = (string) ($args['id'] ?? '');
        $this->store->assertExists($id);

        if ($this->store->stageExists($id, ImportStore::STAGE_RESULT)) {
            $stage = ImportStore::STAGE_RESULT;
        } elseif ($this->store->stageExists($id, ImportStore::STAGE_PREVIEW)) {
            $stage = ImportStore::STAGE_PREVIEW;
        } else {
            throw new ApiException(
                404,
                'result_not_found',
                'No preview or result exists for this import.',
            );
        }

        $outcomesHandle = fopen($this->store->outcomesPath($id, $stage), 'r');

        if ($outcomesHandle === false) {
            throw new RuntimeException("Could not read outcomes for import {$id}");
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'rejects-');
        $out = $tmpPath === false ? false : fopen($tmpPath, 'w');

        if ($out === false) {
            fclose($outcomesHandle);
            throw new RuntimeException('Could not create rejects.csv');
        }

        try {
            $nextOutcome = $this->readOutcome($outcomesHandle);
            $headers = null;

            foreach ((new CsvReader())->rows($this->store->uploadPath($id)) as $row) {
                if ($headers === null) {
                    $headers = array_keys($row['rawRow']);
                    fputcsv($out, [...$headers, 'line', 'action', 'reason'], ',', '"', '\\', "\n");
                }

                while (
                    $nextOutcome !== null && $nextOutcome['line'] < $row['line']
                ) {
                    $nextOutcome = $this->readOutcome($outcomesHandle);
                }

                if (
                    $nextOutcome !== null
                    && $nextOutcome['line'] === $row['line']
                    && in_array($nextOutcome['action'], ['skip', 'conflict'], true)
                ) {
                    $values = array_map(
                        static fn($value): string => (string) ($value ?? ''),
                        array_values($row['rawRow']),
                    );
                    fputcsv($out, [
                        ...$values,
                        $nextOutcome['line'],
                        $nextOutcome['action'],
                        $nextOutcome['reason'],
                    ], ',', '"', '\\', "\n");
                }

                if (
                    $nextOutcome !== null && $nextOutcome['line'] === $row['line']
                ) {
                    $nextOutcome = $this->readOutcome($outcomesHandle);
                }
            }

            if ($headers === null) {
                fputcsv($out, [...$this->readHeader($this->store->uploadPath($id)), 'line', 'action', 'reason'], ',', '"', '\\', "\n");
            }
        } finally {
            fclose($outcomesHandle);
            fclose($out);
        }

        $readHandle = fopen($tmpPath, 'r');

        if ($readHandle === false) {
            unlink($tmpPath);
            throw new RuntimeException('Could not read rejects.csv');
        }

        $body = (new StreamFactory())->createStreamFromResource($readHandle);
        unlink($tmpPath);

        return $response->withBody($body)
            ->withHeader('Content-Type', 'text/csv')
            ->withHeader('Content-Disposition', 'attachment; filename="rejects-' . $id . '.csv"');
    }

    /**
     * Read the next saved outcome, or null at end of file.
     *
     * @param resource $handle
     * @return array{line: int, action: string, reason: string}|null
     */
    private function readOutcome($handle): ?array
    {
        while (($line = fgets($handle)) !== false) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $row = json_decode($line, true);

            if (!is_array($row) || !isset($row['line'], $row['action'], $row['reason'])) {
                continue;
            }

            return [
                'line' => (int) $row['line'],
                'action' => (string) $row['action'],
                'reason' => (string) $row['reason'],
            ];
        }

        return null;
    }

    /**
     * Header names of the stored upload, normalized the same way
     * CsvReader normalizes them. Only needed when the upload has
     * no data rows.
     *
     * @return list<string>
     */
    private function readHeader(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return [];
        }

        $headers = fgetcsv($handle, null, ',', '"', '\\');
        fclose($handle);

        if ($headers === false) {
            return [];
        }

        $headers[0] = ltrim((string) ($headers[0] ?? ''), "\xEF\xBB\xBF");

        return array_map(
            static fn($header): string => strtolower(trim((string) $header)),
            $headers,
        );
    }

    /**
     * Stream outcomes to the stage file (one JSON object per line),
     * counting totals while writing. Writes to a temp path and
     * renames on success, so a failed run leaves no partial stage
     * and never clobbers a previously saved one.
     *
     * @param iterable<RowOutcome> $outcomes
     * @return array<string, int> totals per action, all five actions present
     */
    private function runAndStore(iterable $outcomes, string $id, string $stage): array
    {
        $totals = $this->emptyTotals();
        $dest = $this->store->outcomesPath($id, $stage);
        $tmp = $dest . '.tmp';

        $handle = fopen($tmp, 'w');

        if ($handle === false) {
            throw new RuntimeException("Could not write outcomes for import {$id}");
        }

        try {
            foreach ($outcomes as $outcome) {
                $totals[$outcome->action->value]++;

                fwrite($handle, json_encode([
                    'line' => $outcome->line,
                    'action' => $outcome->action->value,
                    'reason' => $outcome->reason->value,
                ]) . "\n");
            }
        } catch (Throwable $e) {
            fclose($handle);
            unlink($tmp);
            throw $e;
        }

        fclose($handle);

        if (!rename($tmp, $dest)) {
            unlink($tmp);
            throw new RuntimeException("Could not store outcomes for import {$id}");
        }

        file_put_contents(
            $this->store->totalsPath($id, $stage),
            (string) json_encode($totals),
        );

        return $totals;
    }

    /**
     * Scan the stage outcomes file once: apply filters, count the
     * matching rows, and collect only the requested page.
     *
     * @return array{totals: array<string, int>, page: int, per_page: int, total_matching: int, rows: list<array{line: int, action: string, reason: string}>}
     */
    private function pagedOutcomes(
        ServerRequestInterface $request,
        string $id,
        string $stage,
    ): array {
        [$actionFilter, $reasonFilter, $page, $perPage] = $this->parsePaging($request);

        $totals = $this->loadTotals($id, $stage);
        $countTotals = $totals === null;
        $totals ??= $this->emptyTotals();
        $path = $this->store->outcomesPath($id, $stage);
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Could not read outcomes for import {$id}");
        }

        $rows = [];
        $totalMatching = 0;
        $offset = ($page - 1) * $perPage;

        try {
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                $row = json_decode($line, true);

                if (!is_array($row)) {
                    continue;
                }

                if ($countTotals && isset($row['action']) && is_string($row['action'])) {
                    $totals[$row['action']] = ($totals[$row['action']] ?? 0) + 1;
                }

                $matches = ($actionFilter === null || ($row['action'] ?? null) === $actionFilter->value)
                    && ($reasonFilter === null || ($row['reason'] ?? null) === $reasonFilter->value);

                if (!$matches) {
                    continue;
                }

                $totalMatching++;

                if ($totalMatching > $offset && $totalMatching <= $offset + $perPage) {
                    $rows[] = [
                        'line' => (int) ($row['line'] ?? 0),
                        'action' => (string) ($row['action'] ?? ''),
                        'reason' => (string) ($row['reason'] ?? ''),
                    ];
                }
            }
        } finally {
            fclose($handle);
        }

        return [
            'totals' => $totals,
            'page' => $page,
            'per_page' => $perPage,
            'total_matching' => $totalMatching,
            'rows' => $rows,
        ];
    }

    /**
     * @return array{0: ?Action, 1: ?Reason, 2: int, 3: int}
     * @throws ApiException 400 on any invalid paging/filter parameter
     */
    private function parsePaging(ServerRequestInterface $request): array
    {
        $query = $request->getQueryParams();

        $action = null;

        if (isset($query['action']) && $query['action'] !== '') {
            $value = $query['action'];
            $action = is_string($value) ? Action::tryFrom($value) : null;

            if ($action === null) {
                throw new ApiException(400, 'invalid_query', "Invalid 'action' filter.");
            }
        }

        $reason = null;

        if (isset($query['reason']) && $query['reason'] !== '') {
            $value = $query['reason'];
            $reason = is_string($value) ? Reason::tryFrom($value) : null;

            if ($reason === null) {
                throw new ApiException(400, 'invalid_query', "Invalid 'reason' filter.");
            }
        }

        $page = $this->parsePositiveInt($query['page'] ?? null, 1, 'page');
        $perPage = $this->parsePositiveInt($query['per_page'] ?? null, 100, 'per_page');

        if ($perPage > 500) {
            throw new ApiException(400, 'invalid_query', "'per_page' must be at most 500.");
        }

        return [$action, $reason, $page, $perPage];
    }

    private function parsePositiveInt(mixed $value, int $default, string $name): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_int($value)) {
            $value = (string) $value;
        }

        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new ApiException(400, 'invalid_query', "Invalid '{$name}' parameter.");
        }

        return (int) $value;
    }

    /**
     * Persisted totals for a stage, or null when missing/corrupt so
     * the scan counts them itself.
     *
     * @return array<string, int>|null
     */
    private function loadTotals(string $id, string $stage): ?array
    {
        $path = $this->store->totalsPath($id, $stage);

        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (!is_array($decoded)) {
            return null;
        }

        $totals = $this->emptyTotals();

        foreach ($totals as $action => $unused) {
            if (!isset($decoded[$action]) || !is_int($decoded[$action])) {
                return null;
            }
            $totals[$action] = $decoded[$action];
        }

        return $totals;
    }

    /** @return array<string, int> */
    private function emptyTotals(): array
    {
        $totals = [];

        foreach (Action::cases() as $action) {
            $totals[$action->value] = 0;
        }

        return $totals;
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, int $status, array $data): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data));

        return $response->withStatus($status)
            ->withHeader('Content-Type', 'application/json');
    }
}
