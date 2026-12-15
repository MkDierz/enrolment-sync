<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Http\Storage;

use Dierz\EnrolmentSync\Http\ApiException;
use Dierz\EnrolmentSync\Http\Storage\ImportStore;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

final class ImportStoreTest extends TestCase
{
    private string $baseDir;
    private ImportStore $store;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/import-store-test-' . uniqid();
        $this->store = new ImportStore($this->baseDir);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        $this->deleteDir($this->baseDir);
    }

    public function testCreateIdIs128BitHexAndUnique(): void
    {
        $id = $this->store->createId();

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
        self::assertNotSame($id, $this->store->createId());
    }

    public function testIsValidIdRejectsMalformedIds(): void
    {
        self::assertTrue($this->store->isValidId($this->store->createId()));

        foreach (['../etc', '../../secret', '', str_repeat('a', 31), str_repeat('g', 32), str_repeat('A', 32), 'abc/def'] as $bad) {
            self::assertFalse($this->store->isValidId($bad), "Id '{$bad}' should be invalid");
        }
    }

    public function testSaveUploadStoresUnderFixedNameInsideIdDirectory(): void
    {
        $id = $this->store->createId();
        $content = "email,first_name\nuser@example.com,First\n";
        $file = $this->makeUpload('../../evil-name.csv', $content);

        $metadata = $this->store->saveUpload($id, $file);

        $expectedPath = $this->baseDir . '/' . $id . '/upload.csv';
        self::assertFileExists($expectedPath);
        self::assertSame($content, file_get_contents($expectedPath));
        self::assertStringNotContainsString('evil-name', $expectedPath);
        self::assertSame([
            'id' => $id,
            'filename' => '../../evil-name.csv',
            'size' => strlen($content),
        ], $metadata);
    }

    public function testExistsAndAssertExists(): void
    {
        $id = $this->store->createId();

        self::assertFalse($this->store->exists($id));

        $this->store->saveUpload($id, $this->makeUpload('a.csv', "x\n"));

        self::assertTrue($this->store->exists($id));
        $this->store->assertExists($id);
    }

    public function testAssertExistsThrows404ForUnknownAndMalformedIds(): void
    {
        foreach ([$this->store->createId(), '../secret', 'not-an-id'] as $bad) {
            try {
                $this->store->assertExists($bad);
                self::fail("Expected ApiException for '{$bad}'");
            } catch (ApiException $e) {
                self::assertSame(404, $e->statusCode());
                self::assertSame('not_found', $e->errorCode());
            }
        }
    }

    public function testStagePathsAreDistinctAndUnderIdDirectory(): void
    {
        $id = $this->store->createId();

        self::assertSame(
            $this->baseDir . '/' . $id . '/preview.jsonl',
            $this->store->outcomesPath($id, ImportStore::STAGE_PREVIEW),
        );
        self::assertSame(
            $this->baseDir . '/' . $id . '/result.totals.json',
            $this->store->totalsPath($id, ImportStore::STAGE_RESULT),
        );
        self::assertFalse($this->store->stageExists($id, ImportStore::STAGE_PREVIEW));
    }

    public function testUnknownStageThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store->outcomesPath($this->store->createId(), 'bogus');
    }

    public function testFromEnvUsesStorageDirVariable(): void
    {
        $dir = sys_get_temp_dir() . '/import-store-env-' . uniqid();
        putenv('IMPORT_STORAGE_DIR=' . $dir);

        try {
            $store = ImportStore::fromEnv();
            new ImportStore($dir);

            self::assertStringStartsWith(
                $dir . '/',
                $store->uploadPath($store->createId()),
            );
        } finally {
            putenv('IMPORT_STORAGE_DIR');
            $this->deleteDir($dir);
        }
    }

    private function makeUpload(string $clientName, string $content): UploadedFile
    {
        $path = sys_get_temp_dir() . '/import-store-upload-' . uniqid() . '.tmp';
        $this->tempFiles[] = $path;
        file_put_contents($path, $content);

        return new UploadedFile($path, $clientName, 'text/csv', strlen($content), UPLOAD_ERR_OK);
    }

    private function deleteDir(string $dir): void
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
