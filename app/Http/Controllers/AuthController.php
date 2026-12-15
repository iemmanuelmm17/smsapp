<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use PDO;
use SmsApp\Database\AuditLog;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Security\Auth;
use SmsApp\Security\LoginThrottle;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Flash;

final class AuthController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Auth $auth,
        private readonly LoginThrottle $throttle,
        private readonly PasswordHasher $passwords,
        private readonly View $view,
        private readonly string $appName
    ) {
    }

    public function showLogin(): Response
    {
        if ($this->auth->user() !== null) {
            return Response::redirect('/');
        }
        return $this->loginPage(null);
    }

    public function login(Request $request): Response
    {
        $username = trim($request->postString('username'));
        $password = $request->postString('password');
        $ip = $request->remoteAddress;

        if ($this->throttle->isLocked($ip, $username)) {
            return $this->loginPage('Sign-in failed. Check your credentials or wait before trying again.', 429);
        }
        if (strlen($username) > 64 || strlen($password) > 1024) {
            $this->throttle->recordFailure($ip, $username);
            return $this->loginPage('Sign-in failed. Check your credentials or wait before trying again.');
        }

        $statement = $this->pdo->prepare(
            'SELECT id, username, email, password_hash, role, status, auth_version, timezone
             FROM users WHERE username = :username COLLATE NOCASE LIMIT 1'
        );
        $statement->execute([':username' => $username]);
        $user = $statement->fetch();

        if (is_array($user)) {
            $hashToCheck = (string) $user['password_hash'];
        } else {
            $fallbackHash = $this->pdo->query('SELECT password_hash FROM users ORDER BY id LIMIT 1')->fetchColumn();
            $hashToCheck = is_string($fallbackHash) ? $fallbackHash : $this->dummyHash();
        }
        $passwordValid = $this->passwords->verify($password, $hashToCheck);
        if (!is_array($user) || !$passwordValid || $user['status'] !== 'active') {
            $this->throttle->recordFailure($ip, $username);
            return $this->loginPage('Sign-in failed. Check your credentials or wait before trying again.');
        }

        $this->throttle->clear($ip, $username);
        if ($this->passwords->needsRehash((string) $user['password_hash'])) {
            $newHash = $this->passwords->hash($password);
            $updateHash = $this->pdo->prepare('UPDATE users SET password_hash = :password_hash, updated_at = :updated_at WHERE id = :id');
            $updateHash->execute([
                ':password_hash' => $newHash,
                ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ':id' => (int) $user['id'],
            ]);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $this->pdo->prepare('UPDATE users SET last_login_at = :last_login_at, updated_at = :updated_at WHERE id = :id');
        $update->execute([':last_login_at' => $now, ':updated_at' => $now, ':id' => (int) $user['id']]);
        $this->auth->establish($user);
        (new AuditLog($this->pdo))->record((int) $user['id'], 'auth.login', 'user', (string) $user['id'], 'last_login_at', $ip, $request->userAgent);
        Flash::put('success', 'You are signed in.');
        return Response::redirect('/');
    }

    public function logout(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user !== null) {
            (new AuditLog($this->pdo))->record((int) $user['id'], 'auth.logout', 'user', (string) $user['id'], null, $request->remoteAddress, $request->userAgent);
        }
        $this->auth->logout();
        return Response::redirect('/login');
    }

    private function loginPage(?string $error, int $status = 200): Response
    {
        $response = $this->view->page('login', [
            'title' => 'Sign in',
            'currentUser' => null,
            'appName' => $this->appName,
            'csrfToken' => (new \SmsApp\Security\Csrf())->token(),
            'flash' => Flash::take(),
            'loginError' => $error,
        ]);
        return new Response($status, $response->body, $response->headers);
    }

    private function dummyHash(): string
    {
        static $hash = null;
        if (!is_string($hash)) {
            $hash = $this->passwords->hash(bin2hex(random_bytes(32)));
        }
        return $hash;
    }
}
