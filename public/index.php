<?php

declare(strict_types=1);

use App\Auth\AuthService;
use App\Auth\SessionManager;
use App\Auth\UserRepository;
use App\Caldav\CaldavClient;
use App\Connection\ConnectionRepository;
use App\Connection\ConnectionService;
use App\Ics\IcsController;
use App\Ics\IcsGenerator;
use App\Ics\IcsStorage;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Csrf;
use App\Support\Database;
use App\Support\HttpRequest;
use App\Support\HttpResponse;
use App\Support\RateLimiter;
use App\Support\UrlValidator;
use App\Support\View;
use App\Sync\SyncLogRepository;
use App\Sync\SyncService;
use App\Web\AppController;

$rootDir = dirname(__DIR__);
require $rootDir . '/vendor/autoload.php';

$config = new Config($rootDir);
$request = HttpRequest::fromGlobals($config->getBool('TRUST_PROXY_HEADERS', true));

$db = new Database($config);
$pdo = $db->pdo();

$crypto = new Crypto($config->get('APP_ENCRYPTION_KEY'));
$urlValidator = new UrlValidator(
    $config->getBool('ALLOW_HTTP_CALDAV', false),
    $config->getBool('ALLOW_PRIVATE_CALDAV_HOSTS', false)
);

$userRepo = new UserRepository($pdo);
$connRepo = new ConnectionRepository($pdo);
$syncLogRepo = new SyncLogRepository($pdo);
$rateLimiter = new RateLimiter($pdo);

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

// Public read-only ICS endpoint: /ics/<64-hex-token>.ics
if (preg_match('#^/ics/([a-zA-Z0-9_-]+)\.ics$#', $request->path, $matches) === 1) {
    if ($config->getBool('APP_FORCE_HTTPS', true) && !$request->isHttps) {
        if ($request->method === 'GET' || $request->method === 'HEAD') {
            HttpResponse::redirect($config->appUrl() . $request->path, 301)->send();
            exit;
        }
        (new HttpResponse(403, ['Content-Type' => 'text/plain; charset=utf-8'], "HTTPS required\n"))->send();
        exit;
    }

    $icsController = new IcsController(
        $connRepo,
        $icsStorage,
        $icsGenerator,
        $rateLimiter,
        $config->getInt('RATE_LIMIT_ICS_IP_MAX', 60),
        $config->getInt('RATE_LIMIT_ICS_IP_WINDOW', 600),
        $config->getInt('RATE_LIMIT_ICS_TOKEN_MAX', 120),
        $config->getInt('RATE_LIMIT_ICS_TOKEN_WINDOW', 600)
    );

    $icsController->handle($request, $matches[1])->send();
    exit;
}

$session = new SessionManager($request->isHttps || $config->getBool('APP_FORCE_HTTPS', true));
$csrf = new Csrf();
$view = new View($config->basePath('templates'));
$authService = new AuthService($userRepo);

$appController = new AppController(
    $config,
    $session,
    $csrf,
    $view,
    $authService,
    $connService,
    $caldavClient,
    $syncService,
    $syncLogRepo,
    $rateLimiter
);

$appController->handle($request)->send();
