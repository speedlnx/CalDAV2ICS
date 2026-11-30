#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Support\Crypto;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

echo 'APP_ENCRYPTION_KEY=' . Crypto::generateKey() . PHP_EOL;
