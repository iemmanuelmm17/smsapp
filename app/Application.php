<?php
declare(strict_types=1);

namespace SmsApp;

use PDOException;
use SmsApp\Config\SettingsRepository;
use SmsApp\Config\SettingsValidator;
use SmsApp\Database\Connection;
use SmsApp\Database\SqliteRateLimiter;
use SmsApp\Database\SqliteTokenCache;
use SmsApp\Http\Controllers\AdminController;
use SmsApp\Http\Controllers\AuthController;
use SmsApp\Http\Controllers\HomeController;
use SmsApp\Http\Controllers\InstallerController;
use SmsApp\Http\Controllers\UserAdminController;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\Router;
use SmsApp\Http\View;
use SmsApp\NetSapiens\NetSapiensClient;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\NetSapiens\Transport\CurlHttpTransport;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Security\InstallerService;
use SmsApp\Security\LoginThrottle;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Crypto;
use SmsApp\Support\HttpException;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;
use SmsApp\Support\RequestContext;
use Throwable;

final class Application
{
    private readonly Logger $logger;
    private readonly View $view;

    public function __construct()
    {
        $this->logger = new Logger(Paths::path('logs', 'app.log'));
        $this->view = new View(Paths::path('app', 'views'));
    }

    public function run(): void
    {
        $request = Request::fromGlobals();
        RequestContext::initialize();
        $this->applySecurityHeaders();

        try {
            $router = Paths::installed() ? $this->installedRouter() : $this->installerRouter();
            $response = $router->dispatch($request);
        } catch (Throwable $exception) {
            $response = $this->exceptionResponse($exception, $request);
        }
        $response->send();
    }

    private function installerRouter(): Router
    {
        $csrf = new Csrf();
        $router = new Router($csrf);
        $installer = new InstallerController(new InstallerService(new PasswordHasher()), $this->view, $this->logger);
        $router->get('/', static fn (): Response => Response::redirect('/install'));
        $router->get('/install', static fn (): Response => $installer->show());
        $router->post('/install', static fn (Request $request): Response => $installer->install($request));
        return $router;
    }

    private function installedRouter(): Router
    {
        $crypto = Crypto::load(Paths::path('config', 'master.key'));
        $settings = new SettingsRepository(Paths::path('config', 'settings.enc'), $crypto);
        $settingsArray = $settings->all();
        $pdo = Connection::open(Paths::path('data', 'app.sqlite'));
        $csrf = new Csrf();
        $idleTimeout = (int) ($settingsArray['app']['idle_timeout_minutes'] ?? 30);
        $auth = new Auth($pdo, $csrf, max(5, min(240, $idleTimeout)));
        $appName = (string) ($settingsArray['app']['name'] ?? 'SMSApp');
        $tokenCache = new SqliteTokenCache($pdo, $crypto);
        $provider = new NetSapiensClient(
            $settings,
            new CurlHttpTransport(),
            $tokenCache,
            new SqliteRateLimiter($pdo),
            $this->logger
        );
        $router = new Router($csrf);
        $authController = new AuthController($pdo, $auth, new LoginThrottle($pdo), new PasswordHasher(), $this->view, $appName);
        $adminController = new AdminController($auth, $settings, new SettingsValidator(), $provider, $this->view, $pdo, $appName);
        $userAdminController = new UserAdminController($pdo, $auth, new PasswordHasher(), $this->view, $appName);
        $homeController = new HomeController($pdo, $auth, $this->view, $appName);

        $router->get('/', static function () use ($auth): Response {
            $user = $auth->user();
            if ($user === null) {
                return Response::redirect('/login');
            }
            return Response::redirect($user['role'] === 'super_admin' ? '/admin/config' : '/app');
        });
        $router->get('/install', static fn (): Response => Response::redirect('/login'));
        $router->get('/login', static fn (): Response => $authController->showLogin());
        $router->post('/login', static fn (Request $request): Response => $authController->login($request));
        $router->post('/logout', static fn (Request $request): Response => $authController->logout($request));
        $router->get('/app', static fn (): Response => $homeController->show());
        $router->get('/admin/config', static fn (): Response => $adminController->showConfig());
        $router->post('/admin/config', static fn (Request $request): Response => $adminController->saveConfig($request));
        $router->post('/admin/api/netsapiens/test-connection', static fn (): Response => $adminController->testConnection());
        $router->post('/admin/api/netsapiens/test-token', static fn (): Response => $adminController->testToken());
        $router->get('/admin/users', static fn (): Response => $userAdminController->index());
        $router->post('/admin/users', static fn (Request $request): Response => $userAdminController->create($request));
        $router->post('/admin/users/{id}/role', static fn (Request $request, array $params): Response => $userAdminController->setRole($request, $params));
        $router->post('/admin/users/{id}/status', static fn (Request $request, array $params): Response => $userAdminController->setStatus($request, $params));
        $router->post('/admin/users/{id}/password', static fn (Request $request, array $params): Response => $userAdminController->resetPassword($request, $params));
        $router->post('/admin/users/{id}/netsapiens', static fn (Request $request, array $params): Response => $userAdminController->saveNsLink($request, $params));
        return $router;
    }

    private function exceptionResponse(Throwable $exception, Request $request): Response
    {
        $referenceId = RequestContext::referenceId();
        if ($exception instanceof HttpException) {
            if ($exception->status >= 500) {
                $this->logger->error('http_exception', [
                    'reference_id' => $referenceId,
                    'exception' => get_class($exception),
                    'status' => $exception->status,
                ]);
            } elseif ($exception->status >= 400) {
                $this->logger->info('http_request_rejected', [
                    'reference_id' => $referenceId,
                    'status' => $exception->status,
                    'error_code' => $exception->publicCode,
                ]);
            }
            return $this->errorResponse($exception->status, $exception->publicCode, $exception->getMessage(), $referenceId, $request->expectsJson());
        }

        if ($exception instanceof NetSapiensException) {
            $this->logger->warning('netsapiens_request_exception', [
                'reference_id' => $referenceId,
                'error_code' => $exception->errorCode,
                'http_status' => $exception->httpStatus,
            ]);
            return $this->errorResponse(502, 'netsapiens_error', 'The configured messaging service could not be reached or rejected the request.', $referenceId, $request->expectsJson());
        }

        $this->logger->error('unhandled_request_exception', [
            'reference_id' => $referenceId,
            'exception' => get_class($exception),
            'database_error' => $exception instanceof PDOException,
        ]);
        return $this->errorResponse(500, 'internal_error', 'Something went wrong. Please try again later.', $referenceId, $request->expectsJson());
    }

    private function errorResponse(int $status, string $code, string $message, string $referenceId, bool $json): Response
    {
        if ($json) {
            return Response::json([
                'ok' => false,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                ],
                'reference_id' => $referenceId,
            ], $status);
        }
        try {
            $page = $this->view->page('error', [
                'title' => $status . ' error',
                'appName' => 'SMSApp',
                'currentUser' => null,
                'csrfToken' => (new Csrf())->token(),
                'flash' => null,
                'errorStatus' => $status,
                'errorMessage' => $message,
                'referenceId' => $referenceId,
            ]);
            return new Response($status, $page->body, $page->headers);
        } catch (Throwable) {
            return Response::html(
                '<!doctype html><html lang="en"><meta charset="utf-8"><title>Request error</title><h1>Request error</h1><p>'
                . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</p><p>Reference: ' . htmlspecialchars($referenceId, ENT_QUOTES, 'UTF-8') . '</p></html>',
                $status
            );
        }
    }

    private function applySecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
        header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self'; script-src 'self'; connect-src 'self'");
        header('Cache-Control: no-store, private');
    }
}
