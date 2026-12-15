<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use DateTimeZone;
use PDO;
use PDOException;
use SmsApp\Database\AuditLog;
use SmsApp\Database\Seeder;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Flash;
use Throwable;

final class UserAdminController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Auth $auth,
        private readonly PasswordHasher $passwords,
        private readonly View $view,
        private readonly string $appName
    ) {
    }

    public function index(): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        return $this->render($actor, [], []);
    }

    public function create(Request $request): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $form = $request->form;
        $errors = $this->validateNewUser($form);
        if ($errors !== []) {
            return $this->render($actor, $errors, $form, 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        try {
            $this->pdo->beginTransaction();
            $insert = $this->pdo->prepare(
                'INSERT INTO users (username, email, password_hash, role, status, auth_version, timezone, created_at, updated_at)
                 VALUES (:username, :email, :password_hash, :role, \'active\', 1, :timezone, :created_at, :updated_at)'
            );
            $insert->execute([
                ':username' => trim((string) $form['username']),
                ':email' => trim((string) $form['email']),
                ':password_hash' => $this->passwords->hash((string) $form['password']),
                ':role' => (string) $form['role'],
                ':timezone' => (string) $form['timezone'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $newUserId = (int) $this->pdo->lastInsertId();
            $nsUser = trim((string) ($form['ns_user'] ?? ''));
            $nsDomain = trim((string) ($form['ns_domain'] ?? ''));
            if ($nsUser !== '' && $nsDomain !== '') {
                $link = $this->pdo->prepare(
                    'INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at)
                     VALUES (:user_id, :ns_user, :ns_domain, :timezone, :created_at, :updated_at)'
                );
                $link->execute([
                    ':user_id' => $newUserId,
                    ':ns_user' => $nsUser,
                    ':ns_domain' => $nsDomain,
                    ':timezone' => (string) $form['timezone'],
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }
            (new Seeder())->seedFirstUser($this->pdo, $newUserId);
            $audit = new AuditLog($this->pdo);
            foreach (['username', 'email', 'role'] as $field) {
                $audit->record((int) $actor['id'], 'user.created', 'user', (string) $newUserId, $field, $request->remoteAddress, $request->userAgent);
            }
            if ($nsUser !== '') {
                $audit->record((int) $actor['id'], 'user.linked', 'user', (string) $newUserId, 'netsapiens_identity', $request->remoteAddress, $request->userAgent);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof PDOException && str_contains(strtolower($exception->getMessage()), 'unique')) {
                return $this->render($actor, ['That username, email identity, or NetSapiens link is already in use.'], $form, 409);
            }
            throw $exception;
        }

        Flash::put('success', 'User account created. Password values are not logged.');
        return Response::redirect('/admin/users');
    }

    public function setRole(Request $request, array $params): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $userId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        $role = $request->postString('role');
        if ($userId === false || $userId < 1 || !in_array($role, ['super_admin', 'admin', 'user'], true)) {
            return $this->render($actor, ['Choose a valid account role.'], [], 422);
        }
        $target = $this->findUser($userId);
        if ($target === null) {
            return $this->render($actor, ['That account could not be found.'], [], 404);
        }
        if ((int) $actor['id'] === $userId && $role !== 'super_admin') {
            return $this->render($actor, ['You cannot remove your own Super Admin role.'], [], 409);
        }
        if ($target['role'] === $role) {
            Flash::put('info', 'That account already has the selected role.');
            return Response::redirect('/admin/users');
        }
        if ($target['role'] === 'super_admin' && $target['status'] === 'active' && $role !== 'super_admin') {
            $count = (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND status = 'active'")->fetchColumn();
            if ($count <= 1) {
                return $this->render($actor, ['At least one active super administrator must remain.'], [], 409);
            }
        }
        $statement = $this->pdo->prepare('UPDATE users SET role = :role, auth_version = auth_version + 1, updated_at = :updated_at WHERE id = :id');
        $statement->execute([':role' => $role, ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'), ':id' => $userId]);
        (new AuditLog($this->pdo))->record((int) $actor['id'], 'user.role_changed', 'user', (string) $userId, 'role', $request->remoteAddress, $request->userAgent);
        Flash::put('success', 'Account role updated. Existing sessions for that account are invalidated.');
        return Response::redirect('/admin/users');
    }

    public function setStatus(Request $request, array $params): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $userId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        $status = $request->postString('status');
        if ($userId === false || $userId < 1 || !in_array($status, ['active', 'disabled'], true)) {
            return $this->render($actor, ['Choose a valid account status.'], [], 422);
        }
        if ((int) $actor['id'] === $userId && $status === 'disabled') {
            return $this->render($actor, ['You cannot disable your own signed-in account.'], [], 422);
        }
        $target = $this->findUser($userId);
        if ($target === null) {
            return $this->render($actor, ['That account could not be found.'], [], 404);
        }
        if ($target['status'] === $status) {
            Flash::put('info', 'That account already has the selected status.');
            return Response::redirect('/admin/users');
        }
        if ($status === 'disabled' && $target['role'] === 'super_admin') {
            $count = (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND status = 'active'")->fetchColumn();
            if ($count <= 1) {
                return $this->render($actor, ['At least one active super administrator must remain.'], [], 409);
            }
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $this->pdo->prepare('UPDATE users SET status = :status, auth_version = auth_version + 1, updated_at = :updated_at WHERE id = :id');
        $update->execute([':status' => $status, ':updated_at' => $now, ':id' => $userId]);
        (new AuditLog($this->pdo))->record((int) $actor['id'], 'user.status_changed', 'user', (string) $userId, 'status', $request->remoteAddress, $request->userAgent);
        Flash::put('success', 'Account status updated. Existing sessions for that account are invalidated.');
        return Response::redirect('/admin/users');
    }

    public function resetPassword(Request $request, array $params): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $userId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        $password = $request->postString('password');
        $confirmation = $request->postString('password_confirmation');
        if ($userId === false || $userId < 1 || $this->findUser($userId) === null) {
            return $this->render($actor, ['That account could not be found.'], [], 404);
        }
        if (strlen($password) < 14 || strlen($password) > 1024 || !hash_equals($password, $confirmation)) {
            return $this->render($actor, ['Set a password of at least 14 characters and enter it twice.'], [], 422);
        }
        $statement = $this->pdo->prepare(
            'UPDATE users SET password_hash = :password_hash, auth_version = auth_version + 1, updated_at = :updated_at WHERE id = :id'
        );
        $statement->execute([
            ':password_hash' => $this->passwords->hash($password),
            ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ':id' => $userId,
        ]);
        (new AuditLog($this->pdo))->record((int) $actor['id'], 'user.password_reset', 'user', (string) $userId, 'password', $request->remoteAddress, $request->userAgent);
        Flash::put('success', 'Password reset. Existing sessions for that account are invalidated.');
        return Response::redirect('/admin/users');
    }

    public function saveNsLink(Request $request, array $params): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $userId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        $target = $userId === false ? null : $this->findUser((int) $userId);
        if ($userId === false || $userId < 1 || $target === null) {
            return $this->render($actor, ['That account could not be found.'], [], 404);
        }
        $nsUser = trim($request->postString('ns_user'));
        $nsDomain = trim($request->postString('ns_domain'));
        $timezone = trim($request->postString('timezone', 'UTC'));
        if (($nsUser === '') !== ($nsDomain === '')
            || ($nsUser !== '' && !preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $nsUser))
            || ($nsDomain !== '' && !preg_match('/^[A-Za-z0-9.-]{1,255}$/D', $nsDomain))
            || (!in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC')) {
            return $this->render($actor, ['Provide both a valid NetSapiens user and domain, or leave both blank to unlink.'], [], 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        try {
            if ($nsUser === '') {
                $delete = $this->pdo->prepare('DELETE FROM user_ns_links WHERE user_id = :user_id');
                $delete->execute([':user_id' => $userId]);
            } else {
                $upsert = $this->pdo->prepare(
                    'INSERT INTO user_ns_links (user_id, ns_user, ns_domain, timezone, created_at, updated_at)
                     VALUES (:user_id, :ns_user, :ns_domain, :timezone, :created_at, :updated_at)
                     ON CONFLICT(user_id) DO UPDATE SET ns_user = excluded.ns_user, ns_domain = excluded.ns_domain,
                         timezone = excluded.timezone, updated_at = excluded.updated_at'
                );
                $upsert->execute([
                    ':user_id' => $userId,
                    ':ns_user' => $nsUser,
                    ':ns_domain' => $nsDomain,
                    ':timezone' => $timezone,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }
        } catch (PDOException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                return $this->render($actor, ['That NetSapiens identity is already linked to another account.'], [], 409);
            }
            throw $exception;
        }
        (new AuditLog($this->pdo))->record((int) $actor['id'], 'user.ns_link_updated', 'user', (string) $userId, 'netsapiens_identity', $request->remoteAddress, $request->userAgent);
        Flash::put('success', 'NetSapiens user link updated.');
        return Response::redirect('/admin/users');
    }

    private function validateNewUser(array $form): array
    {
        $errors = [];
        $username = trim((string) ($form['username'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $username)) {
            $errors[] = 'Use 3 to 64 letters, numbers, dots, underscores, or hyphens for the username.';
        }
        $email = trim((string) ($form['email'] ?? ''));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Enter a valid email address.';
        }
        if (!in_array((string) ($form['role'] ?? ''), ['super_admin', 'admin', 'user'], true)) {
            $errors[] = 'Choose a valid account role.';
        }
        if (strlen((string) ($form['password'] ?? '')) < 14 || strlen((string) ($form['password'] ?? '')) > 1024
            || !hash_equals((string) ($form['password'] ?? ''), (string) ($form['password_confirmation'] ?? ''))) {
            $errors[] = 'Set a password of at least 14 characters and enter it twice.';
        }
        $nsUser = trim((string) ($form['ns_user'] ?? ''));
        $nsDomain = trim((string) ($form['ns_domain'] ?? ''));
        if (($nsUser === '') !== ($nsDomain === '')
            || ($nsUser !== '' && !preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $nsUser))
            || ($nsDomain !== '' && !preg_match('/^[A-Za-z0-9.-]{1,255}$/D', $nsDomain))) {
            $errors[] = 'Provide both the NetSapiens user and domain, or leave both blank.';
        }
        $timezone = trim((string) ($form['timezone'] ?? 'UTC'));
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC') {
            $errors[] = 'Choose a valid timezone.';
        }
        return $errors;
    }

    private function findUser(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, username, role, status FROM users WHERE id = :id LIMIT 1');
        $statement->execute([':id' => $id]);
        $user = $statement->fetch();
        return is_array($user) ? $user : null;
    }

    private function render(array $actor, array $errors, array $input, int $status = 200): Response
    {
        $statement = $this->pdo->query(
            'SELECT u.id, u.username, u.email, u.role, u.status, u.timezone, u.created_at,
                    l.ns_user, l.ns_domain, l.timezone AS ns_timezone
             FROM users u LEFT JOIN user_ns_links l ON l.user_id = u.id
             ORDER BY CASE u.role WHEN \'super_admin\' THEN 0 WHEN \'admin\' THEN 1 ELSE 2 END, u.username COLLATE NOCASE'
        );
        $users = $statement->fetchAll();
        $formValues = [];
        foreach (['username', 'email', 'role', 'ns_user', 'ns_domain', 'timezone'] as $field) {
            $value = $input[$field] ?? ($field === 'role' ? 'user' : ($field === 'timezone' ? 'UTC' : ''));
            $formValues[$field] = is_string($value) || is_numeric($value) ? (string) $value : '';
        }
        $response = $this->view->page('admin-users', [
            'title' => 'User management',
            'appName' => $this->appName,
            'currentUser' => $actor,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'userErrors' => $errors,
            'users' => $users,
            'userFormValues' => $formValues,
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
        return new Response($status, $response->body, $response->headers);
    }
}
