<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use DateTimeZone;
use SmsApp\Administration\SenderNumberCsv;
use SmsApp\Administration\SharedNumberAssignments;
use SmsApp\Administration\SharedAccessDirectory;
use PDO;
use PDOException;
use SmsApp\Database\AuditLog;
use SmsApp\Database\Seeder;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Messaging\PhoneNumber;
use SmsApp\Http\View;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Security\PasswordHasher;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;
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

    public function index(Request $request): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $tab = $request->query['tab'] ?? 'users';
        $tab = is_string($tab) && in_array($tab, ['users', 'senders', 'create', 'register', 'shared-review'], true) ? $tab : 'users';
        $reactivate = filter_var($request->query['reactivate'] ?? null, FILTER_VALIDATE_INT);
        $reviewCursors = ['memberships' => null, 'assignments' => null];
        $reviewSearch = '';
        $reviewFilter = 'all';
        if ($tab === 'shared-review') {
            if (array_key_exists('review_filter', $request->query)) {
                if (!is_string($request->query['review_filter']) || !in_array($request->query['review_filter'], ['all', 'review'], true)) {
                    throw new HttpException(400, 'invalid_shared_review_filter', 'Choose a valid shared access filter.');
                }
                $reviewFilter = $request->query['review_filter'];
            }
            if (array_key_exists('review_search', $request->query)) {
                if (!is_string($request->query['review_search'])) {
                    throw new HttpException(400, 'invalid_shared_review_search', 'Enter a valid shared access search.');
                }
                $reviewSearch = $request->query['review_search'];
            }
            foreach (['memberships' => 'membership_after', 'assignments' => 'assignment_after'] as $kind => $parameter) {
                if (array_key_exists($parameter, $request->query)) {
                    if (!is_string($request->query[$parameter])) {
                        throw new HttpException(400, 'invalid_shared_review_cursor', 'The shared access review page is invalid.');
                    }
                    $reviewCursors[$kind] = $request->query[$parameter] === '' ? null : $request->query[$parameter];
                }
            }
        }
        return $this->render($actor, [], [], 200, $tab, $reactivate === false ? 0 : (int) $reactivate, $this->senderFilters($request), $reviewCursors, $reviewSearch, $reviewFilter);
    }

    public function create(Request $request): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $form = $request->form;
        $errors = $this->validateNewUser($form);
        if ($errors !== []) {
            return $this->render($actor, $errors, $form, 422, 'create');
        }
        $conflicts = $this->newUserConflicts($form);
        if ($conflicts !== []) {
            return $this->render($actor, $conflicts, $form, 409, 'create');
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
                $conflicts = $this->newUserConflicts($form);
                return $this->render($actor, $conflicts !== [] ? $conflicts : ['An account value is already in use. Reload the page and try again.'], $form, 409, 'create');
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

    /** @param array<string,mixed> $form @return list<string> */
    private function newUserConflicts(array $form): array
    {
        $errors = [];
        $query = $this->pdo->prepare('SELECT 1 FROM users WHERE username = :username LIMIT 1');
        $query->execute([':username' => trim((string) ($form['username'] ?? ''))]);
        if ($query->fetchColumn() !== false) {
            $errors[] = 'That username is already in use. Choose another username.';
        }
        $query = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
        $query->execute([':email' => trim((string) ($form['email'] ?? ''))]);
        if ($query->fetchColumn() !== false) {
            $errors[] = 'That email address is already in use. Choose another email address.';
        }
        $nsUser = trim((string) ($form['ns_user'] ?? ''));
        $nsDomain = trim((string) ($form['ns_domain'] ?? ''));
        if ($nsUser !== '' && $nsDomain !== '') {
            $query = $this->pdo->prepare('SELECT 1 FROM user_ns_links WHERE ns_user = :ns_user AND ns_domain = :ns_domain LIMIT 1');
            $query->execute([':ns_user' => $nsUser, ':ns_domain' => $nsDomain]);
            if ($query->fetchColumn() !== false) {
                $errors[] = 'This NetSapiens user and domain are already linked to another account. Sharing one NetSapiens identity is not yet supported.';
            }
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

    public function addSmsNumber(Request $request): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $userId = filter_var($request->postString('user_id'), FILTER_VALIDATE_INT);
        $label = trim($request->postString('label'));
        if ($userId === false || $userId < 1 || strlen($label) > 80) {
            Flash::put('error', 'Choose a linked account and use a label of at most 80 characters.');
            return Response::redirect('/admin/users?tab=senders');
        }
        try {
            $number = PhoneNumber::normalize($request->postString('ns_number'));
        } catch (\SmsApp\Support\HttpException $exception) {
            Flash::put('error', $exception->getMessage());
            return Response::redirect('/admin/users?tab=senders');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        try {
            $this->pdo->beginTransaction();
            $link = $this->pdo->prepare('SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
            $link->execute([':user_id' => $userId]);
            $identity = $link->fetch();
            if (!is_array($identity)) {
                throw new \SmsApp\Support\HttpException(409, 'sender_identity_required', 'Link the local account to its NetSapiens user and domain before assigning a sender number.');
            }
            $transferred = false;
            $lookup = $this->pdo->prepare('SELECT id, ns_domain, owner_ns_user FROM sms_numbers WHERE ns_number = :number LIMIT 1');
            $lookup->execute([':number' => $number]);
            $existing = $lookup->fetch();
            if (is_array($existing)) {
                $smsNumberId = (int) $existing['id'];
                if ($existing['ns_domain'] !== $identity['ns_domain'] || $existing['owner_ns_user'] !== $identity['ns_user']) {
                    if ($request->postString('confirm_transfer') !== '1') {
                        throw new \SmsApp\Support\HttpException(409, 'sender_transfer_confirmation_required', 'This number belongs to another NetSapiens identity. Confirm the transfer after verifying provider authorization.');
                    }
                    // Remove old assignments so returning to a former identity cannot restore stale access.
                    $this->pdo->prepare('DELETE FROM user_numbers WHERE sms_number_id = :id')->execute([':id' => $smsNumberId]);
                    $transferred = true;
                }
                $updateNumber = $this->pdo->prepare('UPDATE sms_numbers SET ns_domain = :domain, owner_ns_user = :owner, label = :label, active = 1, updated_at = :now WHERE id = :id');
                $updateNumber->execute([':domain' => (string) $identity['ns_domain'], ':owner' => (string) $identity['ns_user'], ':label' => $label, ':now' => $now, ':id' => $smsNumberId]);
            } else {
                $insertNumber = $this->pdo->prepare(
                    'INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at)
                     VALUES (:number, :domain, :owner, :label, 1, :created_at, :updated_at)'
                );
                $insertNumber->execute([
                    ':number' => $number,
                    ':domain' => (string) $identity['ns_domain'],
                    ':owner' => (string) $identity['ns_user'],
                    ':label' => $label,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                $smsNumberId = (int) $this->pdo->lastInsertId();
            }
            (new SharedNumberAssignments($this->pdo))->assign((int) $userId, $smsNumberId, (int) $actor['id'], $now);
            $audit = new AuditLog($this->pdo);
            if ($transferred) {
                $audit->record((int) $actor['id'], 'sms_number.transferred', 'sms_number', (string) $smsNumberId, 'identity', $request->remoteAddress, $request->userAgent);
            }
            $audit->record((int) $actor['id'], 'sms_number.assigned', 'sms_number', (string) $smsNumberId, 'assignment', $request->remoteAddress, $request->userAgent);
            $this->pdo->commit();
            Flash::put('success', $transferred ? 'The sender number was transferred and old assignments were removed. Confirm it is authorized by your provider.' : 'The sender number is active and assigned to the linked NetSapiens account.');
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Flash::put('error', 'The sender number could not be saved. Please try again.');
        } catch (\SmsApp\Support\HttpException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Flash::put('error', $exception->getMessage());
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Flash::put('error', 'The sender number could not be saved. Check the linked identity and try again.');
        }
        return Response::redirect('/admin/users?tab=senders');
    }

    public function deactivateSmsNumber(Request $request, array $params): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $numberId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        if ($numberId === false || $numberId < 1) {
            Flash::put('error', 'That sender number could not be found.');
            return Response::redirect('/admin/users?tab=senders');
        }
        $statement = $this->pdo->prepare('UPDATE sms_numbers SET active = 0, updated_at = :now WHERE id = :id');
        $statement->execute([':now' => gmdate('Y-m-d\TH:i:s\Z'), ':id' => (int) $numberId]);
        if ($statement->rowCount() !== 1) {
            Flash::put('error', 'That sender number could not be found.');
            return Response::redirect('/admin/users?tab=senders');
        }
        (new AuditLog($this->pdo))->record((int) $actor['id'], 'sms_number.deactivated', 'sms_number', (string) $numberId, 'active', $request->remoteAddress, $request->userAgent);
        Flash::put('success', 'The sender number was deactivated. Existing queued messages will fail their sender check rather than send from it.');
        return Response::redirect('/admin/users?tab=senders');
    }

    /** @return array<string,string> */
    private function senderFilters(Request $request): array
    {
        $filters = [];
        foreach (['q', 'number', 'identity', 'assigned'] as $field) {
            $value = $request->query[$field] ?? '';
            $filters[$field] = is_string($value) ? substr(trim($value), 0, 128) : '';
        }
        $status = $request->query['status'] ?? '';
        $filters['status'] = is_string($status) && in_array($status, ['active', 'inactive'], true) ? $status : '';
        return $filters;
    }

    public function exportSmsNumbers(Request $request): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        $content = (new SenderNumberCsv($this->pdo))->export($this->senderFilters($request));
        (new AuditLog($this->pdo))->record((int) $actor['id'], 'sms_number.exported', 'sms_number', null, 'csv', $request->remoteAddress, $request->userAgent);
        return new Response(200, $content, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="sender-numbers-' . gmdate('Ymd') . '.csv"', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function importSmsNumbers(Request $request): Response
    {
        $actor = $this->auth->requireRole('super_admin');
        try {
            $upload = $request->uploadedFile('sender_csv');
            if ($upload === null || $upload['error'] !== UPLOAD_ERR_OK || $upload['tmp_name'] === '') throw new \SmsApp\Support\HttpException(422, 'sender_csv_upload', 'Choose a CSV file to import.');
            if (strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv' || (PHP_SAPI !== 'cli' && !is_uploaded_file($upload['tmp_name']))) throw new \SmsApp\Support\HttpException(422, 'sender_csv_upload', 'Choose a valid uploaded .csv file.');
            $count = (new SenderNumberCsv($this->pdo))->import($upload['tmp_name'], (int) $actor['id'], $request->remoteAddress, $request->userAgent);
            Flash::put('success', sprintf('%d sender row(s) imported.', $count));
        } catch (\SmsApp\Support\HttpException $e) {
            Flash::put('error', $e->getMessage());
        } catch (Throwable $e) {
            Flash::put('error', 'The CSV could not be imported. No rows were saved.');
        }
        return Response::redirect('/admin/users?tab=senders');
    }

    private function render(array $actor, array $errors, array $input, int $status = 200, string $tab = 'users', int $reactivate = 0, array $filters = [], array $reviewCursors = [], string $reviewSearch = '', string $reviewFilter = 'all'): Response
    {
        $statement = $this->pdo->query(
            'SELECT u.id, u.username, u.email, u.role, u.status, u.timezone, u.created_at,
                    l.ns_user, l.ns_domain, l.timezone AS ns_timezone
             FROM users u LEFT JOIN user_ns_links l ON l.user_id = u.id
             ORDER BY CASE u.role WHEN \'super_admin\' THEN 0 WHEN \'admin\' THEN 1 ELSE 2 END, u.username COLLATE NOCASE'
        );
        $users = $statement->fetchAll();
        $linkedUsers = array_values(array_filter($users, static fn (array $candidate): bool => is_string($candidate['ns_user'] ?? null) && $candidate['ns_user'] !== '' && is_string($candidate['ns_domain'] ?? null) && $candidate['ns_domain'] !== ''));
        $smsNumbers = (new SenderNumberCsv($this->pdo))->directory($filters);
        $formValues = [];
        foreach (['username', 'email', 'role', 'ns_user', 'ns_domain', 'timezone'] as $field) {
            $value = $input[$field] ?? ($field === 'role' ? 'user' : ($field === 'timezone' ? (string) ($actor['timezone'] ?? 'UTC') : ''));
            $formValues[$field] = is_string($value) || is_numeric($value) ? (string) $value : '';
        }
        $response = $this->view->page('admin-users', [
            'title' => 'User management',
            'appName' => $this->appName,
            'currentUser' => $actor,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'userErrors' => $errors,
            'activeTab' => $tab,
            'reactivateNumberId' => $reactivate,
            'senderFilters' => $filters,
            'users' => $users,
            'linkedUsers' => $linkedUsers,
            'smsNumbers' => $smsNumbers,
            'sharedAccessReview' => $tab === 'shared-review'
                ? (new SharedAccessDirectory($this->pdo))->inspect($reviewCursors['memberships'] ?? null, $reviewCursors['assignments'] ?? null, $reviewSearch, $reviewFilter)
                : null,
            'reviewCursors' => $reviewCursors,
            'reviewSearch' => trim($reviewSearch),
            'reviewFilter' => $reviewFilter,
            'userFormValues' => $formValues,
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
        return new Response($status, $response->body, $response->headers);
    }
}
