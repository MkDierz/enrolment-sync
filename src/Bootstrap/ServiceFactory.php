<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Bootstrap;

use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentApplier;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Core\Persistence\ImportLock;
use Dierz\EnrolmentSync\Core\Plan\RowClassifier;
use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use Dierz\EnrolmentSync\Core\Row\RowValidator;
use Dierz\EnrolmentSync\Database;
use PDO;

/**
 * Builds the shared ImportService graph. Used by both the CLI and
 * the HTTP entry points so wiring exists exactly once. A PDO may be
 * injected (tests); otherwise one is connected from DB_* env vars.
 */
final class ServiceFactory
{
    public function __construct(
        private readonly ?PDO $pdo = null,
    ) {
    }

    public function importService(): ImportService
    {
        $pdo = $this->pdo ?? (new Database())->connect();
        $repository = new EnrolmentRepository($pdo);

        return new ImportService(
            new CsvReader(),
            new RowNormalizer(),
            new RowValidator(),
            new RowClassifier(),
            $repository,
            new EnrolmentApplier($repository),
            $pdo,
            new ImportLock($pdo),
        );
    }
}
