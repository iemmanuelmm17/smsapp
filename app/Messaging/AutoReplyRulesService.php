<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/** Owner-scoped CRUD and validation for user-managed automatic reply rules. */
final class AutoReplyRulesService
{
    private const MAX_RULES_PER_OWNER = 100;
    private const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly OutboundService $outbound
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function rules(int $ownerId, int $limit = 100): array
    {
        $query = $this->pdo->prepare(
            'SELECT id, sms_number, name, priority, enabled, schedule_type, starts_at, ends_at,
                    timezone, message_text, keyword_triggers, cooldown_hours
             FROM auto_replies WHERE owner_user_id = :owner
             ORDER BY priority DESC, id ASC LIMIT :limit'
        );
        $query->bindValue(':owner', $ownerId, PDO::PARAM_INT);
        $query->bindValue(':limit', max(1, min(self::MAX_RULES_PER_OWNER, $limit)), PDO::PARAM_INT);
        $query->execute();
        $rules = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rules as &$rule) {
            $decoded = json_decode((string) $rule['keyword_triggers'], true);
            $rule['triggers'] = is_array($decoded) && array_is_list($decoded)
                ? array_values(array_filter($decoded, static fn (mixed $item): bool => is_string($item)))
                : [];
            $rule['enabled'] = (int) $rule['enabled'] === 1;
            $rule['priority'] = (int) $rule['priority'];
            $rule['cooldown_hours'] = (int) $rule['cooldown_hours'];
            $windows = $this->pdo->prepare(
                'SELECT day_of_week, start_time, end_time FROM auto_reply_windows
                 WHERE auto_reply_id = :rule AND enabled = 1 ORDER BY day_of_week, window_order, id LIMIT 100'
            );
            $windows->execute([':rule' => (int) $rule['id']]);
            $rule['windows'] = [];
            foreach ($windows->fetchAll(PDO::FETCH_ASSOC) as $window) {
                $rule['windows'][(int) $window['day_of_week']][] = [
                    'start_time' => (string) $window['start_time'],
                    'end_time' => (string) $window['end_time'],
                ];
            }
        }
        unset($rule);
        return $rules;
    }

    /** @return array<string,mixed>|null */
    public function find(int $ownerId, int $ruleId): ?array
    {
        foreach ($this->rules($ownerId) as $rule) {
            if ((int) $rule['id'] === $ruleId) {
                return $rule;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $input */
    public function save(int $ownerId, array $input): int
    {
        $ruleId = self::positiveInteger($input['id'] ?? null, true);
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || strlen($name) > 80 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new HttpException(422, 'invalid_auto_reply_name', 'Rule names must contain 1 to 80 printable characters.');
        }

        $smsNumber = PhoneNumber::normalize((string) ($input['sms_number'] ?? ''));
        $available = false;
        foreach ($this->outbound->senderNumbers($ownerId) as $sender) {
            if ((string) $sender['ns_number'] === $smsNumber) {
                $available = true;
                break;
            }
        }
        if (!$available) {
            throw new HttpException(403, 'sender_number_not_assigned', 'Choose an active sender number assigned to your linked NetSapiens identity.');
        }

        $priority = filter_var($input['priority'] ?? null, FILTER_VALIDATE_INT);
        if ($priority === false || $priority < -100_000 || $priority > 100_000) {
            throw new HttpException(422, 'invalid_auto_reply_priority', 'Priority must be a whole number between -100,000 and 100,000. Higher values run first.');
        }
        $cooldown = filter_var($input['cooldown_hours'] ?? null, FILTER_VALIDATE_INT);
        if ($cooldown === false || $cooldown < 0 || $cooldown > 8760) {
            throw new HttpException(422, 'invalid_auto_reply_cooldown', 'Cooldown must be a whole number from 0 to 8,760 hours.');
        }
        $scheduleType = (string) ($input['schedule_type'] ?? '');
        if (!in_array($scheduleType, ['date_range', 'weekly'], true)) {
            throw new HttpException(422, 'invalid_auto_reply_schedule', 'Choose a date range or weekly schedule.');
        }
        $timezoneName = trim((string) ($input['timezone'] ?? ''));
        if (!in_array($timezoneName, DateTimeZone::listIdentifiers(), true) && $timezoneName !== 'UTC') {
            throw new HttpException(422, 'invalid_timezone', 'Choose a valid IANA timezone for this rule.');
        }
        try {
            $timezone = new DateTimeZone($timezoneName);
        } catch (Throwable) {
            throw new HttpException(422, 'invalid_timezone', 'Choose a valid IANA timezone for this rule.');
        }
        $startsAt = self::normalizeDate((string) ($input['starts_at'] ?? ''));
        $endsAt = self::normalizeDate((string) ($input['ends_at'] ?? ''));
        if (($startsAt !== null && $endsAt !== null && $startsAt > $endsAt)
            || ($scheduleType === 'date_range' && $startsAt === null && $endsAt === null)) {
            throw new HttpException(422, 'invalid_auto_reply_date_range', 'A date-range rule needs at least one valid date and the end date cannot precede the start date.');
        }

        $triggers = self::parseTriggers((string) ($input['keywords'] ?? ''));
        if ($triggers === []) {
            throw new HttpException(422, 'auto_reply_keyword_required', 'Enter at least one keyword trigger, one per line.');
        }
        $body = trim((string) ($input['message_text'] ?? ''));
        $bodyLength = function_exists('mb_strlen') ? mb_strlen($body, 'UTF-8') : strlen($body);
        if ($body === '' || $bodyLength > 5000 || strlen($body) > 20_000) {
            throw new HttpException(422, 'invalid_auto_reply_text', 'The automatic reply must contain 1 to 5,000 characters.');
        }

        $windows = self::parseWindows(is_array($input['windows'] ?? null) ? $input['windows'] : []);
        if ($scheduleType === 'weekly' && $windows === []) {
            throw new HttpException(422, 'auto_reply_window_required', 'Enable at least one weekday window for a weekly rule.');
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $triggersJson = json_encode($triggers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->pdo->beginTransaction();
        try {
            if ($ruleId !== null) {
                $exists = $this->pdo->prepare('SELECT id FROM auto_replies WHERE id = :id AND owner_user_id = :owner LIMIT 1');
                $exists->execute([':id' => $ruleId, ':owner' => $ownerId]);
                if ($exists->fetchColumn() === false) {
                    throw new HttpException(404, 'auto_reply_not_found', 'That automatic reply rule could not be found.');
                }
                $update = $this->pdo->prepare(
                    'UPDATE auto_replies SET sms_number = :sms, name = :name, priority = :priority, enabled = :enabled,
                        schedule_type = :schedule_type, starts_at = :starts_at, ends_at = :ends_at,
                        timezone = :timezone, message_text = :message_text, keyword_triggers = :triggers,
                        cooldown_hours = :cooldown, updated_at = :updated
                     WHERE id = :id AND owner_user_id = :owner'
                );
                $update->execute([
                    ':sms' => $smsNumber,
                    ':name' => $name,
                    ':priority' => $priority,
                    ':enabled' => !empty($input['enabled']) ? 1 : 0,
                    ':schedule_type' => $scheduleType,
                    ':starts_at' => $startsAt,
                    ':ends_at' => $endsAt,
                    ':timezone' => $timezone->getName(),
                    ':message_text' => $body,
                    ':triggers' => $triggersJson,
                    ':cooldown' => $cooldown,
                    ':updated' => $now,
                    ':id' => $ruleId,
                    ':owner' => $ownerId,
                ]);
                $savedId = $ruleId;
            } else {
                $count = $this->pdo->prepare('SELECT COUNT(*) FROM auto_replies WHERE owner_user_id = :owner');
                $count->execute([':owner' => $ownerId]);
                if ((int) $count->fetchColumn() >= self::MAX_RULES_PER_OWNER) {
                    throw new HttpException(422, 'auto_reply_rule_limit_reached', 'An account can have at most 100 automatic reply rules.');
                }
                $insert = $this->pdo->prepare(
                    'INSERT INTO auto_replies (
                        owner_user_id, sms_number, name, priority, enabled, schedule_type,
                        starts_at, ends_at, timezone, message_text, keyword_triggers,
                        cooldown_hours, created_at, updated_at
                     ) VALUES (
                        :owner, :sms, :name, :priority, :enabled, :schedule_type,
                        :starts_at, :ends_at, :timezone, :message_text, :triggers,
                        :cooldown, :created, :updated
                     )'
                );
                $insert->execute([
                    ':owner' => $ownerId,
                    ':sms' => $smsNumber,
                    ':name' => $name,
                    ':priority' => $priority,
                    ':enabled' => !empty($input['enabled']) ? 1 : 0,
                    ':schedule_type' => $scheduleType,
                    ':starts_at' => $startsAt,
                    ':ends_at' => $endsAt,
                    ':timezone' => $timezone->getName(),
                    ':message_text' => $body,
                    ':triggers' => $triggersJson,
                    ':cooldown' => $cooldown,
                    ':created' => $now,
                    ':updated' => $now,
                ]);
                $savedId = (int) $this->pdo->lastInsertId();
            }

            $removeWindows = $this->pdo->prepare('DELETE FROM auto_reply_windows WHERE auto_reply_id = :rule');
            $removeWindows->execute([':rule' => $savedId]);
            if ($scheduleType === 'weekly') {
                $insertWindow = $this->pdo->prepare(
                    'INSERT INTO auto_reply_windows (auto_reply_id, day_of_week, enabled, start_time, end_time, window_order, created_at)
                     VALUES (:rule, :day, 1, :start, :end, 0, :created)'
                );
                foreach ($windows as $window) {
                    $insertWindow->execute([
                        ':rule' => $savedId,
                        ':day' => $window['day'],
                        ':start' => $window['start'],
                        ':end' => $window['end'],
                        ':created' => $now,
                    ]);
                }
            }
            if (empty($input['enabled'])) {
                $this->cancelQueuedRuleReplies($ownerId, $savedId, $now);
            }
            $this->pdo->commit();
            return $savedId;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function delete(int $ownerId, int $ruleId): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->pdo->beginTransaction();
        try {
            $this->cancelQueuedRuleReplies($ownerId, $ruleId, $now);
            $delete = $this->pdo->prepare('DELETE FROM auto_replies WHERE id = :id AND owner_user_id = :owner');
            $delete->execute([':id' => $ruleId, ':owner' => $ownerId]);
            if ($delete->rowCount() !== 1) {
                throw new HttpException(404, 'auto_reply_not_found', 'That automatic reply rule could not be found.');
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function cancelQueuedRuleReplies(int $ownerId, int $ruleId, string $now): void
    {
        $events = $this->pdo->prepare(
            "UPDATE auto_reply_events SET status = 'cancelled', detail_code = 'auto_reply_disabled', updated_at = :now
             WHERE owner_user_id = :owner AND status = 'queued' AND scheduled_message_id IN (
                 SELECT id FROM scheduled_messages WHERE owner_user_id = :scheduled_owner
                   AND auto_reply_rule_id = :rule AND status = 'queued'
             )"
        );
        $events->execute([':now' => $now, ':owner' => $ownerId, ':scheduled_owner' => $ownerId, ':rule' => $ruleId]);
        $scheduled = $this->pdo->prepare(
            "UPDATE scheduled_messages SET status = 'cancelled', last_error_code = 'auto_reply_disabled', updated_at = :now
             WHERE owner_user_id = :owner AND auto_reply_rule_id = :rule AND status = 'queued'"
        );
        $scheduled->execute([':now' => $now, ':owner' => $ownerId, ':rule' => $ruleId]);
    }

    private static function positiveInteger(mixed $value, bool $nullable): ?int
    {
        if ($nullable && ($value === null || trim((string) $value) === '')) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < 1) {
            throw new HttpException(422, 'invalid_auto_reply_id', 'The automatic reply rule identifier is invalid.');
        }
        return (int) $number;
    }

    private static function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new HttpException(422, 'invalid_auto_reply_date', 'Use a valid date in YYYY-MM-DD format.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date instanceof DateTimeImmutable || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value) {
            throw new HttpException(422, 'invalid_auto_reply_date', 'Use a valid date in YYYY-MM-DD format.');
        }
        return $value;
    }

    /** @return list<string> */
    private static function parseTriggers(string $value): array
    {
        if (strlen($value) > 4_000) {
            throw new HttpException(422, 'auto_reply_keywords_too_large', 'The keyword list is too large.');
        }
        $parts = preg_split('/[;\r\n]+/u', $value) ?: [];
        $triggers = [];
        foreach ($parts as $part) {
            $keyword = trim($part);
            if ($keyword === '') {
                continue;
            }
            if (strlen($keyword) > 256 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $keyword) === 1) {
                throw new HttpException(422, 'invalid_auto_reply_keyword', 'Each keyword must be no more than 256 bytes and contain printable text.');
            }
            foreach ($triggers as $existing) {
                if (strcasecmp($existing, $keyword) === 0) {
                    continue 2;
                }
            }
            $triggers[] = $keyword;
            if (count($triggers) > 50) {
                throw new HttpException(422, 'too_many_auto_reply_keywords', 'Use no more than 50 unique keyword triggers per rule.');
            }
        }
        return $triggers;
    }

    /** @param array<int|string,mixed> $input @return list<array{day:int,start:string,end:string}> */
    private static function parseWindows(array $input): array
    {
        $windows = [];
        for ($day = 0; $day <= 6; $day++) {
            $entry = $input[$day] ?? $input[(string) $day] ?? null;
            if (!is_array($entry) || empty($entry['enabled'])) {
                continue;
            }
            $start = trim((string) ($entry['start'] ?? ''));
            $end = trim((string) ($entry['end'] ?? ''));
            if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $start) !== 1
                || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $end) !== 1) {
                throw new HttpException(422, 'invalid_auto_reply_window', self::DAY_NAMES[$day] . ' needs valid start and end times.');
            }
            $windows[] = ['day' => $day, 'start' => $start, 'end' => $end];
        }
        return $windows;
    }
}
