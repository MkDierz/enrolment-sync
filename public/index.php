<?php

declare(strict_types=1);

use Dierz\EnrolmentSync\Http\AppFactory;

$autoload = dirname(__DIR__) . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "vendor/autoload.php not found. Run `composer install` first.\n");
    exit(1);
}

require $autoload;

(new AppFactory())->create()->run();
