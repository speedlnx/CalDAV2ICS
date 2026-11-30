#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Support\Config;
use App\Support\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$rootDir = dirname(__DIR__);
require $rootDir . '/vendor/autoload.php';

$config = new Config($rootDir);
$schemaFile = $config->basePath('config/schema.sql');
if (!is_file($schemaFile)) {
    fwrite(STDERR, "Schema SQL non trovato: $schemaFile\n");
    exit(1);
}

$sql = (string) file_get_contents($schemaFile);
$pdo = (new Database($config))->pdo();

// Split statements cleanly on ';' at end of line.
$statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
$executed = 0;

foreach ($statements as $stmt) {
    $trimmed = trim($stmt);
    if ($trimmed === '' || str_starts_with($trimmed, '--')) {
        continue;
    }
    $pdo->exec($trimmed);
    $executed++;
}

echo sprintf("Migrazione completata (%d istruzioni eseguite).\n", $executed);
