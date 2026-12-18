<?php
declare(strict_types=1);

namespace SmsApp;

use PDOException;
use SmsApp\Config\SettingsRepository;
use SmsApp\Config\SettingsValidator;
use SmsApp\Database\Connection;
use SmsApp\Database\Migrator;
use SmsApp\Database\SqliteRateLimiter;
use SmsApp\Database\SqliteTokenCache;
use SmsApp\Http\Controllers\AdminController;
use SmsApp\Http\Controllers\AuthController;
use SmsApp\Http\Controllers\ContactsController;
use SmsApp\Http\Controllers\ConversationExportController;
use SmsApp\Http\Controllers\HomeController;
use SmsApp\Http\Controllers\InstallerController;
use SmsApp\Http\Controllers\InboxController;
use SmsApp\Http\Controllers\MessagingController;
use SmsApp\Http\Controllers\NotificationController;
use SmsApp\Http\Controllers\OperationsController;
use SmsApp\Http\Controllers\OutboundController;
use SmsApp\Http\Controllers\WebhookController;
use SmsApp\Http\Controllers\UserAdminController;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\Router;
use SmsApp\Http\SecurityHeaders;
use SmsApp\Http\View;
use SmsApp\NetSapiens\NetSapiensClient;
use SmsApp\Messaging\ContactsService;
use SmsApp\Messaging\ConversationExportService;
use SmsApp\Messaging\InboxService;
use SmsApp\Messaging\MediaStorage;
use SmsApp\Messaging\MessageSyncService;
use SmsApp\Messaging\NotificationService;
use SmsApp\Messaging\OutboundService;
use SmsApp\Messaging\WebhookEventProcessor;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\NetSapiens\Transport\CurlHttpTransport;
use SmsApp\Reporting\OperationsReportService;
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
        (new Migrator())->migrate($pdo, Paths::path('database', 'migrations'));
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
        $eventProcessor = new WebhookEventProcessor($pdo, $crypto, $provider);
        $messageSync = new MessageSyncService($pdo, $provider, $eventProcessor);
        $outbound = new OutboundService($pdo, new MediaStorage($pdo));
        $router = new Router($csrf);
        $authController = new AuthController($pdo, $auth, new LoginThrottle($pdo), new PasswordHasher(), $this->view, $appName);
        $adminController = new AdminController($auth, $settings, new SettingsValidator(), $provider, $this->view, $pdo, $appName);
        $userAdminController = new UserAdminController($pdo, $auth, new PasswordHasher(), $this->view, $appName);
        $operationsReports = new OperationsReportService($pdo);
        $homeController = new HomeController($pdo, $auth, $operationsReports, $this->view, $appName);
        $inboxController = new InboxController(new InboxService($pdo), $outbound, $messageSync, $auth, $this->view, $appName);
        $notificationService = new NotificationService($pdo);
        $notificationController = new NotificationController($auth, $csrf, $notificationService, $settings, $this->view, $appName);
        $conversationExports = new ConversationExportService($pdo);
        $operationsController = new OperationsController($operationsReports, $auth, $this->view, $appName);
        $conversationExportController = new ConversationExportController($auth, $conversationExports, $settings);
        $contactsController = new ContactsController($pdo, new ContactsService($pdo, $provider), $auth, $this->view, $this->logger, $appName);
        $outboundController = new OutboundController($pdo, $auth, $this->view, $appName, $provider, $messageSync);
        $messagingController = new MessagingController($pdo, $auth, $provider, $crypto, $settings, $this->view, $this->logger, $appName);
        $webhookController = new WebhookController($pdo, new WebhookEventProcessor($pdo, $crypto, $provider));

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
        $router->postWebhook('/webhooks/{secret}', static fn (Request $request, array $params): Response => $webhookController->receive($request, $params));
        $router->get('/app', static fn (): Response => $homeController->show());
        $router->get('/app/reports', static fn (Request $request): Response => $operationsController->ownerReports($request));
        $router->get('/app/reports.csv', static fn (Request $request): Response => $operationsController->ownerExport($request));
        $router->get('/app/inbox', static fn (Request $request): Response => $inboxController->index($request));
        $router->get('/app/inbox/notification-state', static fn (Request $request): Response => $inboxController->notificationState($request));
        $router->post('/app/inbox/action', static fn (Request $request): Response => $inboxController->action($request));
        $router->post('/app/inbox/history', static fn (Request $request): Response => $inboxController->loadOlderMessages($request));
        $router->post('/app/inbox/media/retry', static fn (Request $request): Response => $inboxController->retryProviderMedia($request));
        $router->get('/app/notifications', static fn (Request $request): Response => $notificationController->settings($request));
        $router->post('/app/notifications', static fn (Request $request): Response => $notificationController->save($request));
        $router->post('/app/notifications/{id}/retry', static fn (Request $request, array $params): Response => $notificationController->retry($request, (string) ($params['id'] ?? '')));
        $router->get('/app/conversations/export', static fn (Request $request): Response => $conversationExportController->one($request));
        $router->post('/app/conversations/export/zip', static fn (Request $request): Response => $conversationExportController->bulk($request));
        $router->get('/app/contacts', static fn (Request $request): Response => $contactsController->index($request));
        $router->get('/app/contacts/export', static fn (Request $request): Response => $contactsController->export($request));
        $router->post('/app/contacts', static fn (Request $request): Response => $contactsController->create($request));
        $router->post('/app/contacts/sync', static fn (Request $request): Response => $contactsController->sync($request));
        $router->post('/app/contacts/import', static fn (Request $request): Response => $contactsController->import($request));
        $router->post('/app/contacts/merge', static fn (Request $request): Response => $contactsController->merge($request));
        $router->post('/app/contacts/groups', static fn (Request $request): Response => $contactsController->createGroup($request));
        $router->post('/app/contacts/groups/{id}/delete', static fn (Request $request, array $params): Response => $contactsController->deleteGroup($request, $params));
        $router->post('/app/contacts/groups/{id}/members', static fn (Request $request, array $params): Response => $contactsController->groupMember($request, $params));
        $router->post('/app/contacts/{id}/update', static fn (Request $request, array $params): Response => $contactsController->update($request, $params));
        $router->post('/app/contacts/{id}/delete', static fn (Request $request, array $params): Response => $contactsController->delete($request, $params));
        $router->post('/app/contacts/{id}/share', static fn (Request $request, array $params): Response => $contactsController->share($request, $params));
        $router->get('/app/outbound', static fn (Request $request): Response => $outboundController->index($request));
        $router->post('/app/outbound/message', static fn (Request $request): Response => $outboundController->queueMessage($request));
        $router->post('/app/outbound/campaign', static fn (Request $request): Response => $outboundController->createCampaign($request));
        $router->post('/app/outbound/consent', static fn (Request $request): Response => $outboundController->recordConsent($request));
        $router->post('/app/outbound/preferences', static fn (Request $request): Response => $outboundController->savePreferences($request));
        $router->post('/app/outbound/auto-replies', static fn (Request $request): Response => $outboundController->saveAutoReply($request));
        $router->post('/app/outbound/auto-replies/{id}/delete', static fn (Request $request, array $params): Response => $outboundController->deleteAutoReply($request, $params));
        $router->post('/app/outbound/scheduled/{id}', static fn (Request $request, array $params): Response => $outboundController->controlScheduled($request, $params));
        $router->post('/app/outbound/campaigns/{id}', static fn (Request $request, array $params): Response => $outboundController->controlCampaign($request, $params));
        $router->get('/app/media/{id}/preview', static fn (Request $request, array $params): Response => $outboundController->mediaPreview($params));
        $router->get('/app/media/{id}/download', static fn (Request $request, array $params): Response => $outboundController->mediaDownload($params));
        $router->get('/app/messages', static fn (): Response => $messagingController->index());
        $router->post('/app/messages/reconcile', static fn (Request $request): Response => $messagingController->reconcile($request));
        $router->post('/app/messages/subscriptions/{model}/create', static fn (Request $request, array $params): Response => $messagingController->createSubscription($request, $params));
        $router->post('/app/messages/subscriptions/{id}/verify', static fn (Request $request, array $params): Response => $messagingController->verifySubscription($request, $params));
        $router->post('/app/messages/subscriptions/{id}/update', static fn (Request $request, array $params): Response => $messagingController->updateSubscription($request, $params));
        $router->post('/app/messages/subscriptions/{id}/delete', static fn (Request $request, array $params): Response => $messagingController->deleteSubscription($request, $params));
        $router->get('/admin/operations', static fn (Request $request): Response => $operationsController->adminOperations($request));
        $router->get('/admin/reports.csv', static fn (Request $request): Response => $operationsController->adminExport($request));
        $router->get('/admin/config', static fn (): Response => $adminController->showConfig());
        $router->post('/admin/config', static fn (Request $request): Response => $adminController->saveConfig($request));
        $router->post('/admin/api/netsapiens/test-connection', static fn (): Response => $adminController->testConnection());
        $router->post('/admin/api/netsapiens/test-token', static fn (): Response => $adminController->testToken());
        $router->get('/admin/users', static fn (Request $request): Response => $userAdminController->index($request));
        $router->post('/admin/users', static fn (Request $request): Response => $userAdminController->create($request));
        $router->get('/admin/sms-numbers/export', static fn (Request $request): Response => $userAdminController->exportSmsNumbers($request));
        $router->post('/admin/sms-numbers/import', static fn (Request $request): Response => $userAdminController->importSmsNumbers($request));
        $router->post('/admin/sms-numbers', static fn (Request $request): Response => $userAdminController->addSmsNumber($request));
        $router->post('/admin/sms-numbers/{id}/deactivate', static fn (Request $request, array $params): Response => $userAdminController->deactivateSmsNumber($request, $params));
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
        SecurityHeaders::sendFromGlobals();
    }
}
