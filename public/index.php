<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Sync\Http\Application;

(new Application())->run();
