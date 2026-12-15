<?php

namespace Dierz\EnrolmentSync;

final class Import
{
    private array $results = [];

    public function run(string $filename, string $format, bool $dry_run): void
    {
        echo ("running import");
        // TODO: export here
    }
}