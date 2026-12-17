<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use SmsApp\Database\AuditLog;
use SmsApp\Messaging\PhoneNumber;
use SmsApp\Support\HttpException;
use Throwable;

final class SenderNumberCsv
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return list<array<string,mixed>> */
    public function directory(array $filters = []): array
    {
        $rows = $this->pdo->query("SELECT sn.id, sn.ns_number, sn.ns_domain, sn.owner_ns_user, sn.label, sn.active,
            GROUP_CONCAT(u.username, ', ') AS assigned_users FROM sms_numbers sn
            LEFT JOIN user_numbers un ON un.sms_number_id = sn.id LEFT JOIN users u ON u.id = un.user_id
            GROUP BY sn.id ORDER BY sn.active DESC, sn.ns_number")->fetchAll();
        return array_values(array_filter($rows, static function (array $row) use ($filters): bool {
            $query = (string) ($filters['q'] ?? '');
            if ($query !== '') {
                if (in_array(strtolower($query), ['active', 'inactive'], true) && (strtolower($query) !== ((int) $row['active'] === 1 ? 'active' : 'inactive'))) return false;
                $text = implode(' ', [(string) $row['ns_number'], (string) $row['label'], (string) $row['owner_ns_user'] . '@' . (string) $row['ns_domain'], (string) ($row['assigned_users'] ?? ''), (int) $row['active'] === 1 ? 'active' : 'inactive']);
                $digits = preg_replace('/\D+/', '', $query) ?? '';
                if (stripos($text, $query) === false && !($digits !== '' && preg_match('/^[\d\s()+.-]+$/D', $query) === 1 && str_contains((string) $row['ns_number'], $digits))) return false;
            }
            foreach (['number' => (string) $row['ns_number'] . ' ' . (string) $row['label'], 'identity' => (string) $row['owner_ns_user'] . '@' . (string) $row['ns_domain'], 'assigned' => (string) ($row['assigned_users'] ?? '')] as $key => $haystack) {
                $term = (string) ($filters[$key] ?? '');
                if ($term !== '' && stripos($haystack, $term) === false) {
                    $digits = preg_replace('/\D+/', '', $term) ?? '';
                    if ($key !== 'number' || $digits === '' || preg_match('/^[\d\s()+.-]+$/D', $term) !== 1 || !str_contains((string) $row['ns_number'], $digits)) return false;
                }
            }
            $status = (string) ($filters['status'] ?? '');
            return $status === '' || ($status === 'active') === ((int) $row['active'] === 1);
        }));
    }

    public function export(array $filters): string
    {
        $assignments = $this->pdo->query('SELECT un.sms_number_id, u.username FROM user_numbers un JOIN users u ON u.id = un.user_id ORDER BY u.username COLLATE NOCASE')->fetchAll();
        $byNumber = [];
        foreach ($assignments as $assignment) $byNumber[(int) $assignment['sms_number_id']][] = (string) $assignment['username'];
        $out = fopen('php://temp', 'w+b');
        if ($out === false) throw new HttpException(500, 'sender_export_failed', 'The sender export could not be generated.');
        fputcsv($out, ['number', 'username', 'label', 'ns_user', 'ns_domain', 'status'], ',', '"', '');
        foreach ($this->directory($filters) as $row) {
            foreach ($byNumber[(int) $row['id']] ?? [''] as $username) {
                $cells = [(string) $row['ns_number'], $username, (string) $row['label'], (string) $row['owner_ns_user'], (string) $row['ns_domain'], (int) $row['active'] === 1 ? 'active' : 'inactive'];
                $cells = array_map(static fn (string $v): string => preg_match('/^[\x00-\x20]*[=+@-]/', $v) ? "'" . $v : $v, $cells);
                fputcsv($out, $cells, ',', '"', '');
            }
        }
        rewind($out); $content = stream_get_contents($out); fclose($out);
        if (!is_string($content)) throw new HttpException(500, 'sender_export_failed', 'The sender export could not be generated.');
        return $content;
    }

    public function import(string $path, int $actor, string $ip, string $agent): int
    {
        $size = @filesize($path);
        if (!is_int($size) || $size < 1 || $size > 1048576) throw new HttpException(422, 'sender_csv_size', 'Choose a non-empty CSV file no larger than 1 MB.');
        $file = @fopen($path, 'rb');
        if ($file === false) throw new HttpException(422, 'sender_csv_read', 'The CSV file could not be read.');
        try {
            $headers = fgetcsv($file, 0, ',', '"', '');
            if (!is_array($headers)) throw new HttpException(422, 'sender_csv_header', 'The CSV needs number and username columns.');
            $headers = array_map(static fn ($v): string => strtolower(trim((string) $v)), $headers);
            if (isset($headers[0])) $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]) ?? $headers[0];
            if (count($headers) !== count(array_unique($headers)) || !in_array('number', $headers, true) || !in_array('username', $headers, true)) throw new HttpException(422, 'sender_csv_header', 'The CSV needs unique number and username columns.');
            $this->pdo->beginTransaction();
            $count = 0; $line = 1;
            $audit = new AuditLog($this->pdo);
            while (($values = fgetcsv($file, 0, ',', '"', '')) !== false) {
                $line++;
                if ($values === [null]) continue;
                if (++$count > 1000) throw new HttpException(422, 'sender_csv_rows', 'A CSV import can contain at most 1000 rows.');
                if (count($values) !== count($headers)) throw new HttpException(422, 'sender_csv_row', "Row $line has the wrong number of columns. No rows were imported.");
                $row = array_combine($headers, $values);
                try { $number = PhoneNumber::normalize((string) $row['number']); }
                catch (HttpException) { throw new HttpException(422, 'sender_csv_number', "Row $line has an invalid number. No rows were imported."); }
                $username = trim((string) $row['username']); $label = trim((string) ($row['label'] ?? ''));
                if ($username === '' || strlen($username) > 64 || strlen($label) > 80) throw new HttpException(422, 'sender_csv_user', "Row $line needs a linked username and a label of at most 80 characters. No rows were imported.");
                $q = $this->pdo->prepare('SELECT u.id, l.ns_user, l.ns_domain FROM users u JOIN user_ns_links l ON l.user_id = u.id WHERE u.username = :username LIMIT 1');
                $q->execute([':username' => $username]); $user = $q->fetch();
                if (!is_array($user)) throw new HttpException(422, 'sender_csv_user', "Row $line needs an existing linked username. No rows were imported.");
                foreach (['ns_user', 'ns_domain'] as $field) {
                    if (isset($row[$field]) && trim((string) $row[$field]) !== '' && trim((string) $row[$field]) !== (string) $user[$field]) throw new HttpException(422, 'sender_csv_identity', "Row $line does not match the user's provider identity. No rows were imported.");
                }
                $status = strtolower(trim((string) ($row['status'] ?? 'active')));
                if (!in_array($status, ['active', 'inactive'], true)) throw new HttpException(422, 'sender_csv_status', "Row $line needs status active or inactive. No rows were imported.");
                $q = $this->pdo->prepare('SELECT id, ns_domain, owner_ns_user, active FROM sms_numbers WHERE ns_number = :number');
                $q->execute([':number' => $number]); $existing = $q->fetch(); $now = gmdate('Y-m-d\\TH:i:s\\Z');
                if (is_array($existing)) {
                    if ($existing['ns_domain'] !== $user['ns_domain'] || $existing['owner_ns_user'] !== $user['ns_user']) throw new HttpException(409, 'sender_csv_transfer', "Row $line requires a transfer. Use Edit / reassign to confirm it; no rows were imported.");
                    if ((int) $existing['active'] !== ($status === 'active' ? 1 : 0)) throw new HttpException(409, 'sender_csv_status_change', "Row $line would change a number's status. Change it separately; no rows were imported.");
                    $id = (int) $existing['id'];
                    if (array_key_exists('label', $row)) {
                        $update = $this->pdo->prepare('UPDATE sms_numbers SET label = :label, updated_at = :updated WHERE id = :id');
                        $update->execute([':label' => $label, ':updated' => $now, ':id' => $id]);
                    }
                } else {
                    $insert = $this->pdo->prepare('INSERT INTO sms_numbers (ns_number, ns_domain, owner_ns_user, label, active, created_at, updated_at) VALUES (:number, :domain, :owner, :label, :active, :created, :updated)');
                    $insert->execute([':number' => $number, ':domain' => $user['ns_domain'], ':owner' => $user['ns_user'], ':label' => $label, ':active' => $status === 'active' ? 1 : 0, ':created' => $now, ':updated' => $now]);
                    $id = (int) $this->pdo->lastInsertId();
                }
                $assign = $this->pdo->prepare('INSERT INTO user_numbers (user_id, sms_number_id, assigned_by, assigned_at) VALUES (:user, :number, :actor, :at) ON CONFLICT(user_id, sms_number_id) DO NOTHING');
                $assign->execute([':user' => (int) $user['id'], ':number' => $id, ':actor' => $actor, ':at' => $now]);
                $audit->record($actor, 'sms_number.imported', 'sms_number', (string) $id, 'assignment', $ip, $agent);
            }
            if ($count === 0) throw new HttpException(422, 'sender_csv_empty', 'The CSV contains no sender rows.');
            $this->pdo->commit();
            return $count;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        } finally { fclose($file); }
    }
}
