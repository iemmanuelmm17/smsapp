<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use PDO;
use SmsApp\Config\SettingsRepository;
use SmsApp\Database\AuditLog;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Messaging\MessageSyncService;
use SmsApp\Messaging\SubscriptionManager;
use SmsApp\Messaging\WebhookEventProcessor;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Crypto;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;
use SmsApp\Support\Logger;
use SmsApp\Support\RequestContext;
use Throwable;

final class MessagingController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Auth $auth,
        private readonly MessagingProviderInterface $provider,
        private readonly Crypto $crypto,
        private readonly SettingsRepository $settings,
        private readonly View $view,
        private readonly Logger $logger,
        private readonly string $appName
    ) {
    }

    public function index(): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $link = $this->linkFor($ownerId);
        $subscriptions = (new SubscriptionManager($this->pdo, $this->crypto, $this->settings, $this->provider))->listForOwner($ownerId);

        $settings = $this->settings->all();
        return $this->view->page('messages', [
            'title' => 'Messages and synchronization',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'nsLink' => $link,
            'subscriptions' => $subscriptions,
            'publicUrlConfigured' => trim((string) ($settings['app']['public_url'] ?? '')) !== '',
            'publicUrlInsecure' => strtolower((string) parse_url((string) ($settings['app']['public_url'] ?? ''), PHP_URL_SCHEME)) === 'http',
        ]);
    }

    public function reconcile(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $service = new MessageSyncService(
                $this->pdo,
                $this->provider,
                new WebhookEventProcessor($this->pdo, $this->crypto, $this->provider)
            );
            $requestedLimit = $request->postString('session_limit', '25', 3);
            $limit = in_array($requestedLimit, ['25', '50', '100'], true) ? (int) $requestedLimit : 25;
            $result = $service->reconcile((int) $user['id'], $limit);
            Flash::put('success', sprintf(
                'Reconciliation finished: %d sessions and %d messages refreshed; %d event(s) ignored and %d issue(s) recorded.',
                $result['sessions'],
                $result['messages'],
                $result['event_ignored'],
                $result['errors']
            ));
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('message_reconcile_failed', $exception);
            Flash::put('error', 'Provider synchronization could not be completed. Check the saved provider settings and retry.');
        } catch (Throwable $exception) {
            $this->logger->error('message_reconcile_failed', [
                'reference_id' => RequestContext::referenceId(),
                'exception' => get_class($exception),
            ]);
            Flash::put('error', 'Synchronization could not be completed. Please retry or contact the administrator.');
        }
        if ($request->postString('return_to', '', 16) === 'inbox') {
            $number = $request->postString('return_number', '', 15);
            return Response::redirect('/app/inbox' . (preg_match('/^[0-9]{7,15}$/D', $number) === 1 ? '?number=' . rawurlencode($number) : ''));
        }
        return Response::redirect('/app/messages');
    }

    public function createSubscription(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $model = (string) ($params['model'] ?? '');
        try {
            $link = $this->linkFor((int) $user['id']);
            if ($link === null) {
                throw new HttpException(409, 'netsapiens_link_required', 'A NetSapiens user and domain link is required before creating a subscription.');
            }
            $manager = new SubscriptionManager($this->pdo, $this->crypto, $this->settings, $this->provider);
            $subscription = $manager->create((int) $user['id'], $model, $link);
            $this->recordAudit($request, $user, 'subscription.created', (int) $subscription['id'], $model);
            Flash::put('success', 'The ' . $model . ' event subscription was created. Verify its provider status after creation.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('subscription_create_failed', $exception);
            Flash::put('error', 'The provider did not accept the event subscription. Check the provider scope and public callback URL.');
        }
        return Response::redirect('/app/messages');
    }

    public function verifySubscription(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $localId = $this->localId($params);
        if ($localId === null) {
            Flash::put('error', 'The event subscription could not be found.');
            return Response::redirect('/app/messages');
        }
        try {
            $manager = new SubscriptionManager($this->pdo, $this->crypto, $this->settings, $this->provider);
            $subscription = $manager->verify((int) $user['id'], $localId);
            $this->recordAudit($request, $user, 'subscription.verified', $localId, (string) $subscription['model']);
            Flash::put($subscription['status'] === 'active' ? 'success' : 'error',
                $subscription['status'] === 'active'
                    ? 'The provider subscription was verified.'
                    : 'The provider subscription needs attention; review its status before relying on webhook delivery.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('subscription_verify_failed', $exception);
            Flash::put('error', 'The provider subscription could not be verified. Retry after checking provider connectivity.');
        }
        return Response::redirect('/app/messages');
    }

    public function updateSubscription(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $localId = $this->localId($params);
        if ($localId === null) {
            Flash::put('error', 'The event subscription could not be found.');
            return Response::redirect('/app/messages');
        }
        try {
            $manager = new SubscriptionManager($this->pdo, $this->crypto, $this->settings, $this->provider);
            $subscription = $manager->update((int) $user['id'], $localId, $request->postString('preferred_server'));
            $this->recordAudit($request, $user, 'subscription.updated', $localId, (string) $subscription['model']);
            Flash::put('success', 'The provider event subscription was updated.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('subscription_update_failed', $exception);
            Flash::put('error', 'The provider event subscription could not be updated. Retry after checking provider connectivity.');
        }
        return Response::redirect('/app/messages');
    }

    public function deleteSubscription(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $localId = $this->localId($params);
        if ($localId === null) {
            Flash::put('error', 'The event subscription could not be found.');
            return Response::redirect('/app/messages');
        }
        try {
            $manager = new SubscriptionManager($this->pdo, $this->crypto, $this->settings, $this->provider);
            $manager->delete((int) $user['id'], $localId);
            $this->recordAudit($request, $user, 'subscription.deleted', $localId, 'event_models');
            Flash::put('success', 'The provider event subscription was deleted. Incoming requests to its secret path are no longer accepted.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('subscription_delete_failed', $exception);
            Flash::put('error', 'The provider event subscription could not be deleted. Retry after checking provider connectivity.');
        }
        return Response::redirect('/app/messages');
    }

    private function linkFor(int $ownerId): ?array
    {
        $statement = $this->pdo->prepare('SELECT ns_user, ns_domain, timezone FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
        $statement->execute([':user_id' => $ownerId]);
        $link = $statement->fetch();
        return is_array($link) ? $link : null;
    }

    private function localId(array $params): ?int
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        return $id !== false && $id > 0 ? (int) $id : null;
    }

    private function recordAudit(Request $request, array $user, string $action, int $subscriptionId, string $model): void
    {
        (new AuditLog($this->pdo))->record(
            (int) $user['id'],
            $action,
            'subscription',
            (string) $subscriptionId,
            $model,
            $request->remoteAddress,
            $request->userAgent
        );
    }

    private function logProviderFailure(string $event, NetSapiensException $exception): void
    {
        $this->logger->warning($event, [
            'reference_id' => RequestContext::referenceId(),
            'error_code' => $exception->errorCode,
            'http_status' => $exception->httpStatus,
        ]);
    }
}
