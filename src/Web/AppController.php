<?php

declare(strict_types=1);

namespace App\Web;

use App\Auth\AuthService;
use App\Auth\SessionManager;
use App\Caldav\CaldavClientInterface;
use App\Connection\ConnectionService;
use App\Support\Config;
use App\Support\Csrf;
use App\Support\HttpRequest;
use App\Support\HttpResponse;
use App\Support\RateLimiter;
use App\Support\View;
use App\Sync\SyncLogRepository;
use App\Sync\SyncService;

/**
 * Web UI front-controller handling auth, dashboard, connection CRUD, CalDAV testing, and manual sync.
 */
final class AppController
{
    private Config $config;
    private SessionManager $session;
    private Csrf $csrf;
    private View $view;
    private AuthService $auth;
    private ConnectionService $connections;
    private CaldavClientInterface $caldav;
    private SyncService $syncService;
    private SyncLogRepository $syncLogs;
    private RateLimiter $rateLimiter;

    public function __construct(
        Config $config,
        SessionManager $session,
        Csrf $csrf,
        View $view,
        AuthService $auth,
        ConnectionService $connections,
        CaldavClientInterface $caldav,
        SyncService $syncService,
        SyncLogRepository $syncLogs,
        RateLimiter $rateLimiter
    ) {
        $this->config = $config;
        $this->session = $session;
        $this->csrf = $csrf;
        $this->view = $view;
        $this->auth = $auth;
        $this->connections = $connections;
        $this->caldav = $caldav;
        $this->syncService = $syncService;
        $this->syncLogs = $syncLogs;
        $this->rateLimiter = $rateLimiter;
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        if ($this->config->getBool('APP_FORCE_HTTPS', true) && !$request->isHttps) {
            if ($request->method === 'GET' || $request->method === 'HEAD') {
                return HttpResponse::redirect($this->config->appUrl() . $request->path, 301);
            }
            return $this->htmlResponse('HTTPS obbligatorio.', 403);
        }

        $this->session->start();

        if ($request->method === 'POST') {
            if (!$this->csrf->verify($request->post('_csrf'))) {
                $this->session->setFlash('error', 'Token di sicurezza (CSRF) non valido o scaduto. Riprova.');
                $fallback = $this->session->isAuthenticated() ? '/dashboard' : '/login';
                return HttpResponse::redirect($fallback);
            }
        }

        $path = $request->path;

        return match (true) {
            $path === '/' => HttpResponse::redirect($this->session->isAuthenticated() ? '/dashboard' : '/login'),

            $path === '/login' && $request->method === 'GET' => $this->showLogin(),
            $path === '/login' && $request->method === 'POST' => $this->handleLogin($request),

            $path === '/register' && $request->method === 'GET' => $this->showRegister(),
            $path === '/register' && $request->method === 'POST' => $this->handleRegister($request),

            $path === '/logout' && $request->method === 'POST' => $this->handleLogout(),

            $path === '/dashboard' && $request->method === 'GET' => $this->showDashboard(),

            $path === '/connections/new' && $request->method === 'GET' => $this->showNewConnection(),
            $path === '/connections' && $request->method === 'POST' => $this->handleCreateConnection($request),
            $path === '/connections/test' && $request->method === 'POST' => $this->handleTestConnection($request),

            preg_match('#^/connections/(\d+)/edit$#', $path, $m) === 1 && $request->method === 'GET'
                => $this->showEditConnection((int) $m[1]),

            preg_match('#^/connections/(\d+)$#', $path, $m) === 1 && $request->method === 'POST'
                => $this->handleUpdateConnection((int) $m[1], $request),

            preg_match('#^/connections/(\d+)/sync$#', $path, $m) === 1 && $request->method === 'POST'
                => $this->handleManualSync((int) $m[1]),

            preg_match('#^/connections/(\d+)/toggle$#', $path, $m) === 1 && $request->method === 'POST'
                => $this->handleToggleFeed((int) $m[1]),

            preg_match('#^/connections/(\d+)/regenerate-token$#', $path, $m) === 1 && $request->method === 'POST'
                => $this->handleRegenerateToken((int) $m[1]),

            preg_match('#^/connections/(\d+)/delete$#', $path, $m) === 1 && $request->method === 'POST'
                => $this->handleDeleteConnection((int) $m[1]),

            preg_match('#^/connections/(\d+)/logs$#', $path, $m) === 1 && $request->method === 'GET'
                => $this->showConnectionLogs((int) $m[1]),

            default => $this->renderErrorPage(404, 'Pagina non trovata'),
        };
    }

    private function showLogin(): HttpResponse
    {
        if ($this->session->isAuthenticated()) {
            return HttpResponse::redirect('/dashboard');
        }

        return $this->renderView('auth/login', [
            'title' => 'Accedi',
            'allowRegistration' => $this->config->getBool('ALLOW_REGISTRATION', true),
        ]);
    }

    private function handleLogin(HttpRequest $request): HttpResponse
    {
        if ($this->session->isAuthenticated()) {
            return HttpResponse::redirect('/dashboard');
        }

        $ipMax = $this->config->getInt('RATE_LIMIT_LOGIN_MAX', 10);
        $ipWin = $this->config->getInt('RATE_LIMIT_LOGIN_WINDOW', 900);
        $limit = $this->rateLimiter->checkAndHit('login_ip:' . $request->clientIp, $ipMax, $ipWin);

        if (!$limit['allowed']) {
            return $this->renderView('auth/login', [
                'title' => 'Accedi',
                'allowRegistration' => $this->config->getBool('ALLOW_REGISTRATION', true),
                'error' => sprintf('Troppi tentativi di accesso. Riprova tra %d secondi.', $limit['retry_after']),
            ], 429);
        }

        $email = $request->post('email');
        $password = $request->post('password');

        $result = $this->auth->authenticate($email, $password);
        if (!$result['ok']) {
            return $this->renderView('auth/login', [
                'title' => 'Accedi',
                'allowRegistration' => $this->config->getBool('ALLOW_REGISTRATION', true),
                'error' => (string) $result['error'],
                'oldEmail' => $email,
            ], 401);
        }

        $this->rateLimiter->reset('login_ip:' . $request->clientIp);
        $this->session->loginUser($result['user']['id'], $result['user']['email']);
        $this->csrf->rotate();
        $this->session->setFlash('success', 'Accesso effettuato.');

        return HttpResponse::redirect('/dashboard');
    }

    private function showRegister(): HttpResponse
    {
        if ($this->session->isAuthenticated()) {
            return HttpResponse::redirect('/dashboard');
        }

        if (!$this->config->getBool('ALLOW_REGISTRATION', true)) {
            return $this->renderErrorPage(403, 'Registrazione disabilitata dall\'amministratore.');
        }

        return $this->renderView('auth/register', [
            'title' => 'Registrazione',
        ]);
    }

    private function handleRegister(HttpRequest $request): HttpResponse
    {
        if ($this->session->isAuthenticated()) {
            return HttpResponse::redirect('/dashboard');
        }

        if (!$this->config->getBool('ALLOW_REGISTRATION', true)) {
            return $this->renderErrorPage(403, 'Registrazione disabilitata dall\'amministratore.');
        }

        $regMax = $this->config->getInt('RATE_LIMIT_REGISTER_MAX', 5);
        $regWin = $this->config->getInt('RATE_LIMIT_REGISTER_WINDOW', 900);
        $limit = $this->rateLimiter->checkAndHit('register_ip:' . $request->clientIp, $regMax, $regWin);

        if (!$limit['allowed']) {
            return $this->renderView('auth/register', [
                'title' => 'Registrazione',
                'error' => sprintf('Troppi tentativi di registrazione. Riprova tra %d secondi.', $limit['retry_after']),
            ], 429);
        }

        $email = $request->post('email');
        $password = $request->post('password');
        $confirm = $request->post('password_confirm');

        $result = $this->auth->register($email, $password, $confirm);
        if (!$result['ok']) {
            return $this->renderView('auth/register', [
                'title' => 'Registrazione',
                'error' => (string) $result['error'],
                'oldEmail' => $email,
            ], 422);
        }

        $this->session->loginUser((int) $result['user_id'], $this->auth->normalizeEmail($email));
        $this->csrf->rotate();
        $this->session->setFlash('success', 'Account creato con successo! Aggiungi la tua prima connessione CalDAV.');

        return HttpResponse::redirect('/dashboard');
    }

    private function handleLogout(): HttpResponse
    {
        $this->session->logout();
        return HttpResponse::redirect('/login');
    }

    private function showDashboard(): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $rows = $this->connections->listForUser($userId);
        $appUrl = $this->config->appUrl();
        foreach ($rows as &$row) {
            $row['feed_url'] = $appUrl . '/ics/' . $row['feed_token'] . '.ics';
        }
        unset($row);

        return $this->renderView('dashboard/index', [
            'title' => 'I tuoi calendari CalDAV',
            'connections' => $rows,
        ]);
    }

    private function showNewConnection(): HttpResponse
    {
        if ($this->requireAuth() === null) {
            return HttpResponse::redirect('/login');
        }

        return $this->renderView('dashboard/form', [
            'title' => 'Nuova connessione CalDAV',
            'mode' => 'create',
            'connectionId' => null,
            'form' => [
                'name' => '',
                'caldav_url' => '',
                'calendar_collection' => '',
                'username' => '',
                'refresh_interval_minutes' => (string) $this->config->getInt('SYNC_DEFAULT_REFRESH_MINUTES', 15),
            ],
            'errors' => [],
            'testResult' => null,
        ]);
    }

    private function handleCreateConnection(HttpRequest $request): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $input = $this->extractConnectionForm($request);
        $result = $this->connections->createForUser($userId, $input);

        if (!$result['ok']) {
            return $this->renderView('dashboard/form', [
                'title' => 'Nuova connessione CalDAV',
                'mode' => 'create',
                'connectionId' => null,
                'form' => $this->formViewData($input),
                'errors' => $result['errors'] ?? ['Errore di validazione.'],
                'testResult' => null,
            ], 422);
        }

        $newId = (int) $result['connection_id'];
        $syncRes = $this->syncService->syncConnectionForUser($newId, $userId);
        if ($syncRes !== null && $syncRes->ok) {
            $this->session->setFlash('success', 'Connessione creata e sincronizzata! ' . $syncRes->message);
        } elseif ($syncRes !== null) {
            $this->session->setFlash('warning', 'Connessione salvata, ma la prima sincronizzazione ha riportato un errore: ' . $syncRes->message);
        } else {
            $this->session->setFlash('success', 'Connessione creata.');
        }

        return HttpResponse::redirect('/dashboard');
    }

    private function handleTestConnection(HttpRequest $request): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $connectionIdRaw = trim($request->post('connection_id'));
        $connectionId = $connectionIdRaw !== '' && ctype_digit($connectionIdRaw) ? (int) $connectionIdRaw : null;
        $mode = $connectionId !== null ? 'edit' : 'create';

        $input = $this->extractConnectionForm($request);

        if ($connectionId !== null) {
            $existing = $this->connections->getForUser($connectionId, $userId);
            if ($existing === null) {
                return $this->renderErrorPage(404, 'Connessione non trovata.');
            }
            if ($input['password'] === '') {
                $creds = $this->connections->decryptCredentials($existing);
                $input['password'] = $creds['password'];
            }
        }

        $validation = $this->connections->validateInput($input, true);
        if (!$validation['ok']) {
            return $this->renderView('dashboard/form', [
                'title' => $mode === 'edit' ? 'Modifica connessione CalDAV' : 'Nuova connessione CalDAV',
                'mode' => $mode,
                'connectionId' => $connectionId,
                'form' => $this->formViewData($input),
                'errors' => $validation['errors'],
                'testResult' => null,
            ], 422);
        }

        $data = $validation['data'];
        $testResult = $this->caldav->testConnection(
            $data['caldav_url'],
            $data['username'],
            $data['password'],
            $data['calendar_collection']
        );

        return $this->renderView('dashboard/form', [
            'title' => $mode === 'edit' ? 'Modifica connessione CalDAV' : 'Nuova connessione CalDAV',
            'mode' => $mode,
            'connectionId' => $connectionId,
            'form' => $this->formViewData($input),
            'errors' => [],
            'testResult' => $testResult,
        ]);
    }

    private function showEditConnection(int $connectionId): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $conn = $this->connections->getForUser($connectionId, $userId);
        if ($conn === null) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        $creds = $this->connections->decryptCredentials($conn);

        return $this->renderView('dashboard/form', [
            'title' => 'Modifica connessione CalDAV',
            'mode' => 'edit',
            'connectionId' => $connectionId,
            'form' => [
                'name' => (string) $conn['name'],
                'caldav_url' => (string) $conn['caldav_url'],
                'calendar_collection' => (string) $conn['calendar_collection'],
                'username' => $creds['username'],
                'refresh_interval_minutes' => (string) $conn['refresh_interval_minutes'],
            ],
            'errors' => [],
            'testResult' => null,
        ]);
    }

    private function handleUpdateConnection(int $connectionId, HttpRequest $request): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        if ($this->connections->getForUser($connectionId, $userId) === null) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        $input = $this->extractConnectionForm($request);
        $result = $this->connections->updateForUser($connectionId, $userId, $input);

        if (!$result['ok']) {
            return $this->renderView('dashboard/form', [
                'title' => 'Modifica connessione CalDAV',
                'mode' => 'edit',
                'connectionId' => $connectionId,
                'form' => $this->formViewData($input),
                'errors' => $result['errors'] ?? ['Errore di validazione.'],
                'testResult' => null,
            ], 422);
        }

        $this->session->setFlash('success', 'Connessione aggiornata.');
        return HttpResponse::redirect('/dashboard');
    }

    private function handleManualSync(int $connectionId): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $result = $this->syncService->syncConnectionForUser($connectionId, $userId);
        if ($result === null) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        if ($result->ok) {
            $this->session->setFlash('success', 'Sincronizzazione completata: ' . $result->message);
        } else {
            $this->session->setFlash('error', 'Sincronizzazione fallita: ' . $result->message);
        }

        return HttpResponse::redirect('/dashboard');
    }

    private function handleToggleFeed(int $connectionId): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $conn = $this->connections->getForUser($connectionId, $userId);
        if ($conn === null) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        $nextState = ((int) $conn['feed_active']) !== 1;
        $this->connections->setActiveForUser($connectionId, $userId, $nextState);

        $this->session->setFlash(
            'success',
            $nextState ? 'Feed ICS attivato.' : 'Feed ICS disattivato (l\'URL pubblico ora risponde 404).'
        );

        return HttpResponse::redirect('/dashboard');
    }

    private function handleRegenerateToken(int $connectionId): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $newToken = $this->connections->regenerateTokenForUser($connectionId, $userId);
        if ($newToken === null) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        $this->session->setFlash('success', 'Token rigenerato. Il vecchio URL ICS è stato revocato e non è più valido.');
        return HttpResponse::redirect('/dashboard');
    }

    private function handleDeleteConnection(int $connectionId): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        if (!$this->connections->deleteForUser($connectionId, $userId)) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        $this->session->setFlash('success', 'Connessione eliminata definitivamente insieme al relativo feed ICS.');
        return HttpResponse::redirect('/dashboard');
    }

    private function showConnectionLogs(int $connectionId): HttpResponse
    {
        $userId = $this->requireAuth();
        if ($userId === null) {
            return HttpResponse::redirect('/login');
        }

        $conn = $this->connections->getForUser($connectionId, $userId);
        if ($conn === null) {
            return $this->renderErrorPage(404, 'Connessione non trovata.');
        }

        $logs = $this->syncLogs->findRecentByConnectionForUser($connectionId, $userId, 50);

        return $this->renderView('dashboard/logs', [
            'title' => 'Log sincronizzazioni: ' . (string) $conn['name'],
            'connection' => $conn,
            'logs' => $logs,
        ]);
    }

    private function requireAuth(): ?int
    {
        return $this->session->userId();
    }

    /**
     * @return array<string, string>
     */
    private function extractConnectionForm(HttpRequest $request): array
    {
        return [
            'name' => $request->post('name'),
            'caldav_url' => $request->post('caldav_url'),
            'calendar_collection' => $request->post('calendar_collection'),
            'username' => $request->post('username'),
            'password' => $request->post('password'),
            'refresh_interval_minutes' => $request->post('refresh_interval_minutes', '15'),
        ];
    }

    /**
     * @param array<string, string> $input
     * @return array<string, string>
     */
    private function formViewData(array $input): array
    {
        return [
            'name' => $input['name'],
            'caldav_url' => $input['caldav_url'],
            'calendar_collection' => $input['calendar_collection'],
            'username' => $input['username'],
            'refresh_interval_minutes' => $input['refresh_interval_minutes'],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderView(string $template, array $data = [], int $status = 200): HttpResponse
    {
        $shared = [
            'csrfToken' => $this->csrf->token(),
            'userEmail' => $this->session->userEmail(),
            'flashes' => $this->session->consumeFlashes(),
        ];

        $html = $this->view->render($template, array_merge($shared, $data));
        return $this->htmlResponse($html, $status);
    }

    private function renderErrorPage(int $status, string $message): HttpResponse
    {
        $html = $this->view->render('error', [
            'title' => 'Errore ' . $status,
            'status' => $status,
            'message' => $message,
            'csrfToken' => $this->csrf->token(),
            'userEmail' => $this->session->userEmail(),
            'flashes' => [],
        ]);
        return $this->htmlResponse($html, $status);
    }

    private function htmlResponse(string $html, int $status = 200): HttpResponse
    {
        return HttpResponse::html($html, $status, [
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'",
        ]);
    }
}
