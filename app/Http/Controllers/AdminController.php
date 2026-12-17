<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use SmsApp\Config\SettingsRepository;
use SmsApp\Config\SettingsValidator;
use SmsApp\Database\AuditLog;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;
use SmsApp\Support\RequestContext;

final class AdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly SettingsRepository $settings,
        private readonly SettingsValidator $validator,
        private readonly MessagingProviderInterface $provider,
        private readonly View $view,
        private readonly \PDO $pdo,
        private readonly string $appName
    ) {
    }

    public function showConfig(): Response
    {
        $user = $this->auth->requireRole('super_admin');
        return $this->renderConfig($user, [], []);
    }

    public function saveConfig(Request $request): Response
    {
        $user = $this->auth->requireRole('super_admin');
        $current = $this->settings->all();
        $result = $this->validator->validate($request->form, $current);
        if ($result['errors'] !== []) {
            return $this->renderConfig($user, $result['errors'], $request->form, 422);
        }

        $this->settings->save($result['settings']);
        $audit = new AuditLog($this->pdo);
        foreach ($result['changed'] as $fieldName) {
            $audit->record(
                (int) $user['id'],
                'settings.updated',
                'settings',
                null,
                $fieldName,
                $request->remoteAddress,
                $request->userAgent
            );
        }
        Flash::put('success', 'Configuration saved. Secret values are stored encrypted and are never written to the audit log.');
        return Response::redirect('/admin/config');
    }

    public function testConnection(): Response
    {
        $this->auth->requireRole('super_admin');
        $result = $this->provider->testConnection();
        if (!$result->success) {
            return Response::json([
                'ok' => false,
                'error' => [
                    'code' => 'netsapiens_connection_failed',
                    'message' => $result->summary,
                ],
                'reference_id' => RequestContext::referenceId(),
            ], 502);
        }
        return Response::json([
            'ok' => true,
            'data' => [
                'message' => $result->summary,
                'elapsed_ms' => $result->elapsedMilliseconds,
            ],
        ]);
    }

    public function testToken(): Response
    {
        $this->auth->requireRole('super_admin');
        $result = $this->provider->testToken();
        if (!$result->success) {
            return Response::json([
                'ok' => false,
                'error' => [
                    'code' => 'netsapiens_authentication_failed',
                    'message' => $result->summary,
                ],
                'reference_id' => RequestContext::referenceId(),
            ], 502);
        }
        return Response::json([
            'ok' => true,
            'data' => [
                'message' => $result->summary,
                'expires_at' => $result->expiresAt,
            ],
        ]);
    }

    private function renderConfig(array $user, array $errors, array $input, int $status = 200): Response
    {
        $saved = $this->settings->all();
        $app = $saved['app'];
        $ns = $saved['netsapiens'];
        $smtp = $saved['smtp'];
        $mediaHosts = is_array($ns['media_hosts'] ?? null)
            ? array_values(array_filter($ns['media_hosts'], 'is_string'))
            : [];
        $values = [
            'app_name' => $this->inputValue($input, 'app_name', (string) $app['name']),
            'timezone' => $this->inputValue($input, 'timezone', (string) $app['timezone']),
            'public_url' => $this->inputValue($input, 'public_url', (string) ($app['public_url'] ?? '')),
            'smtp_enabled' => $this->inputValue($input, 'smtp_enabled', !empty($smtp['enabled']) ? '1' : '0'),
            'smtp_host' => $this->inputValue($input, 'smtp_host', (string) ($smtp['host'] ?? '')),
            'smtp_port' => $this->inputValue($input, 'smtp_port', (string) ($smtp['port'] ?? 587)),
            'smtp_encryption' => $this->inputValue($input, 'smtp_encryption', (string) ($smtp['encryption'] ?? 'starttls')),
            'smtp_username' => $this->inputValue($input, 'smtp_username', (string) ($smtp['username'] ?? '')),
            'smtp_password_mask' => $this->settings->maskSecret((string) ($smtp['password'] ?? '')),
            'smtp_from_email' => $this->inputValue($input, 'smtp_from_email', (string) ($smtp['from_email'] ?? '')),
            'smtp_from_name' => $this->inputValue($input, 'smtp_from_name', (string) ($smtp['from_name'] ?? 'SMSApp')),
            'smtp_timeout' => $this->inputValue($input, 'smtp_timeout', (string) ($smtp['timeout'] ?? 15)),
            'base_url' => $this->inputValue($input, 'base_url', (string) $ns['base_url']),
            'media_hosts' => $this->inputValue($input, 'media_hosts', implode("\n", $mediaHosts)),
            'api_version_path' => $this->inputValue($input, 'api_version_path', (string) $ns['api_version_path']),
            'auth_mode' => $this->inputValue($input, 'auth_mode', (string) $ns['auth_mode']),
            'api_key_mask' => $this->settings->maskSecret((string) $ns['api_key']),
            'client_id' => $this->inputValue($input, 'client_id', (string) $ns['client_id']),
            'client_secret_mask' => $this->settings->maskSecret((string) $ns['client_secret']),
            'username' => $this->inputValue($input, 'username', (string) $ns['username']),
            'password_mask' => $this->settings->maskSecret((string) $ns['password']),
            'default_domain' => $this->inputValue($input, 'default_domain', (string) $ns['default_domain']),
            'reseller' => $this->inputValue($input, 'reseller', (string) $ns['reseller']),
            'verify_tls' => $this->inputValue($input, 'verify_tls', $ns['verify_tls'] ? '1' : '0'),
            'connect_timeout' => $this->inputValue($input, 'connect_timeout', (string) $ns['connect_timeout']),
            'request_timeout' => $this->inputValue($input, 'request_timeout', (string) $ns['request_timeout']),
            'rate_limit_per_minute' => $this->inputValue($input, 'rate_limit_per_minute', (string) $ns['rate_limit_per_minute']),
        ];

        $auditStatement = $this->pdo->query(
            'SELECT a.created_at, a.action, a.entity_type, a.entity_id, a.field_name, u.username AS actor_username
             FROM audit_log a LEFT JOIN users u ON u.id = a.actor_user_id
             ORDER BY a.id DESC LIMIT 30'
        );
        $auditEntries = $auditStatement->fetchAll();

        $response = $this->view->page('admin-config', [
            'title' => 'Super Admin configuration',
            'appName' => (string) $app['name'] ?: $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'configErrors' => $errors,
            'configValues' => $values,
            'auditEntries' => $auditEntries,
            'insecureHttpWarning' => str_starts_with(strtolower($values['base_url']), 'http://'),
        ]);
        return new Response($status, $response->body, $response->headers);
    }

    private function inputValue(array $input, string $key, string $fallback): string
    {
        $value = $input[$key] ?? $fallback;
        return is_string($value) || is_numeric($value) ? (string) $value : $fallback;
    }
}
