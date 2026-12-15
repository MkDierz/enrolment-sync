<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Http\Storage;

use Dierz\EnrolmentSync\Http\ApiException;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/**
 * On-disk storage for imports: {baseDir}/{id}/upload.csv plus
 * per-stage outcome/totals files. Ids are 128-bit random hex and
 * are strictly validated before any path is built; the client
 * filename is never used in a path.
 */
final class ImportStore
{
    public const STAGE_PREVIEW = 'preview';
    public const STAGE_RESULT = 'result';

    private const UPLOAD_NAME = 'upload.csv';

    public function __construct(
        private readonly string $baseDir,
    ) {
    }

    /** Storage directory from IMPORT_STORAGE_DIR (default: {root}/storage/imports). */
    public static function fromEnv(): self
    {
        $dir = getenv('IMPORT_STORAGE_DIR');

        if ($dir === false || $dir === '') {
            $dir = dirname(__DIR__, 3) . '/storage/imports';
        }

        return new self($dir);
    }

    /** 128 bits of randomness as 32 lowercase hex characters. */
    public function createId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function isValidId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
    }

    public function exists(string $id): bool
    {
        return $this->isValidId($id) && is_file($this->uploadPath($id));
    }

    /** @throws ApiException 404 when the id is malformed or unknown */
    public function assertExists(string $id): void
    {
        if (!$this->exists($id)) {
            throw new ApiException(404, 'not_found', 'Import not found.');
        }
    }

    /**
     * Store an uploaded file under a fresh directory for $id.
     *
     * @return array{id: string, filename: string, size: int}
     */
    public function saveUpload(string $id, UploadedFileInterface $file): array
    {
        $this->assertValidId($id);

        $dir = $this->idDir($id);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create import directory for {$id}");
        }

        $dest = $this->uploadPath($id);
        $file->moveTo($dest);

        $size = filesize($dest);

        return [
            'id' => $id,
            'filename' => $file->getClientFilename() ?? self::UPLOAD_NAME,
            'size' => $size === false ? (int) ($file->getSize() ?? 0) : $size,
        ];
    }

    public function uploadPath(string $id): string
    {
        return $this->idDir($id) . '/' . self::UPLOAD_NAME;
    }

    public function outcomesPath(string $id, string $stage): string
    {
        $this->assertStage($stage);

        return $this->idDir($id) . '/' . $stage . '.jsonl';
    }

    public function totalsPath(string $id, string $stage): string
    {
        $this->assertStage($stage);

        return $this->idDir($id) . '/' . $stage . '.totals.json';
    }

    public function stageExists(string $id, string $stage): bool
    {
        return $this->isValidId($id) && is_file($this->outcomesPath($id, $stage));
    }

    private function idDir(string $id): string
    {
        return rtrim($this->baseDir, '/') . '/' . $id;
    }

    /** @throws ApiException 404 for a malformed id, before touching the filesystem */
    private function assertValidId(string $id): void
    {
        if (!$this->isValidId($id)) {
            throw new ApiException(404, 'not_found', 'Import not found.');
        }
    }

    private function assertStage(string $stage): void
    {
        if ($stage !== self::STAGE_PREVIEW && $stage !== self::STAGE_RESULT) {
            throw new InvalidArgumentException("Unknown import stage: {$stage}");
        }
    }
}
