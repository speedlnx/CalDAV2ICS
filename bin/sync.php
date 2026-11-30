#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Caldav\CaldavClient;
use App\Connection\ConnectionRepository;
use App\Connection\ConnectionService;
use App\Ics\IcsGenerator;
use App\Ics\IcsStorage;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\RateLimiter;
use App\Support\UrlValidator;
use App\Sync\SyncLogRepository;
use App\Sync\SyncService;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$rootDir = dirname(__DIR__);
require $rootDir . '/vendor/autoload.php';

$config = new Config($rootDir);
$logDir = $config->storagePath('logs');
if (!is_dir($logDir) && !mkdir($logDir, 0750, true) && !is_dir($logDir)) {
    fwrite(STDERR, "[ERROR] Impossibile creare la directory di log.\n");
    exit(1);
}

$lockFile = $logDir . '/sync.lock';
$lockHandle = fopen($lockFile, 'c+');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "[WARN] Un altro processo di sincronizzazione è già in esecuzione.\n");
    exit(0);
}

$options = getopt('', ['connection-id::']);
$targetConnId = isset($options['connection-id']) && is_string($options['connection-id']) && ctype_digit($options['connection-id'])
    ? (int) $options['connection-id']
    : null;

$exitCode = 0;

try {
    $pdo = (new Database($config))->pdo();
    $crypto = new Crypto($config->get('APP_ENCRYPTION_KEY'));
    $urlValidator = new UrlValidator(
        $config->getBool('ALLOW_HTTP_CALDAV', false),
        $config->getBool('ALLOW_PRIVATE_CALDAV_HOSTS', false)
    );

    $connRepo = new ConnectionRepository($pdo);
    $syncLogRepo = new SyncLogRepository($pdo);
    $icsStorage = new IcsStorage($config->storagePath('ics'));
    $icsGenerator = new IcsGenerator();
    $caldavClient = new CaldavClient();

    $connService = new ConnectionService(
        $connRepo,
        $crypto,
        $urlValidator,
        $icsStorage,
        $config->getInt('SYNC_DEFAULT_REFRESH_MINUTES', 15)
    );

    $syncService = new SyncService(
        $connRepo,
        $connService,
        $caldavClient,
        $icsGenerator,
        $icsStorage,
        $syncLogRepo,
        $config->getInt('SYNC_LOG_RETENTION_PER_CONN', 100)
    );

    $connections = $connRepo->findAllActive();
    if ($targetConnId !== null) {
        $connections = array_values(array_filter(
            $connections,
            static fn (array $c): bool => (int) $c['id'] === $targetConnId
        ));
    }

    $okCount = 0;
    $errCount = 0;

    foreach ($connections as $conn) {
        $id = (int) $conn['id'];
        $name = (string) $conn['name'];
        $res = $syncService->syncConnection($conn, 'cron');
        if ($res->ok) {
            $okCount++;
            echo sprintf("[%s] OK conn#%d (%s): %s (%dms)\n", gmdate('c'), $id, $name, $res->message, $res->durationMs);
        } else {
            $errCount++;
            $exitCode = 1;
            fwrite(STDERR, sprintf("[%s] ERR conn#%d (%s): %s (%dms)\n", gmdate('c'), $id, $name, $res->message, $res->durationMs));
        }
    }

    (new RateLimiter($pdo))->pruneExpired(86400);

    echo sprintf("[%s] Completato: %d OK, %d errori.\n", gmdate('c'), $okCount, $errCount);
} catch (Throwable $e) {
    fwrite(STDERR, sprintf("[%s] FATAL: %s\n", gmdate('c'), $e->getMessage()));
    $exitCode = 1;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}

exit($exitCode);
