<?php
declare(strict_types=1);

namespace SmsApp\Security;

use PDO;
use SmsApp\Support\HttpException;

final class Auth
{
    private ?array $cachedUser = null;
    private bool $resolved = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Csrf $csrf,
        private readonly int $idleTimeoutMinutes = 30
    ) {
    }

    public function user(bool $touch = true): ?array
    {
        if ($this->resolved) {
            return $this->cachedUser;
        }
        $this->resolved = true;
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
        $authVersion = filter_var($_SESSION['auth_version'] ?? null, FILTER_VALIDATE_INT);
        $lastActivity = filter_var($_SESSION['last_activity'] ?? null, FILTER_VALIDATE_INT);
        if ($userId === false || $authVersion === false || $lastActivity === false) {
            return null;
        }
        if ($lastActivity < time() - max(5, $this->idleTimeoutMinutes) * 60) {
            $this->logout();
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT id, username, email, role, status, auth_version, timezone, last_login_at
             FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute([':id' => $userId]);
        $user = $statement->fetch();
        if (!is_array($user) || $user['status'] !== 'active' || (int) $user['auth_version'] !== $authVersion) {
            $this->logout();
            return null;
        }
        if ($touch) {
            $_SESSION['last_activity'] = time();
        }
        $this->cachedUser = $user;
        return $this->cachedUser;
    }

    public function establish(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['auth_version'] = (int) $user['auth_version'];
        $_SESSION['last_activity'] = time();
        $this->csrf->rotate();
        $this->cachedUser = $user;
        $this->resolved = true;
    }

    public function requireUser(bool $touch = true): array
    {
        $user = $this->user($touch);
        if ($user === null) {
            throw new HttpException(401, 'authentication_required', 'Please sign in to continue.');
        }
        return $user;
    }

    public function requireRole(string ...$roles): array
    {
        $user = $this->requireUser();
        if (!in_array((string) $user['role'], $roles, true)) {
            throw new HttpException(403, 'access_denied', 'You do not have permission to access this page.');
        }
        return $user;
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'],
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Strict',
            ]);
        }
        session_destroy();
        $this->cachedUser = null;
        $this->resolved = true;
    }
}
