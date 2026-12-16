<?php
declare(strict_types=1);

namespace SmsApp\Operations;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Explicit, bounded cleanup. Conversation content and delivery/audit history are never purged here. */
final class MaintenanceService
{
    private const WEBHOOK_PAYLOAD_RETENTION_DAYS = 90;
    private const AUTH_ARTIFACT_RETENTION_DAYS = 90;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{webhook_payloads:int,expired_consent_records:int,old_login_attempts:int,old_rate_limit_rows:int} */
    public function preview(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));
        $nowText = $utcNow->format('Y-m-d\TH:i:s\Z');
        $webhookCutoff = $utcNow->modify('-' . self::WEBHOOK_PAYLOAD_RETENTION_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
        $authCutoffEpoch = $utcNow->getTimestamp() - self::AUTH_ARTIFACT_RETENTION_DAYS * 86400;
        $rateLimitCutoff = $webhookCutoff;

        return [
            'webhook_payloads' => $this->count(
                "SELECT COUNT(*) FROM webhook_events
                 WHERE status IN ('processed', 'failed', 'ignored') AND received_at < :cutoff
                   AND payload_purged_at IS NULL AND length(payload_ciphertext) > 0",
                [':cutoff' => $webhookCutoff]
            ),
            'expired_consent_records' => $this->count(
                'SELECT COUNT(*) FROM consent_log WHERE retained_until <= :now',
                [':now' => $nowText]
            ),
            'old_login_attempts' => $this->count(
                'SELECT COUNT(*) FROM login_attempts WHERE updated_at < :cutoff',
                [':cutoff' => $authCutoffEpoch]
            ),
            'old_rate_limit_rows' => $this->count(
                'SELECT COUNT(*) FROM api_rate_limits WHERE updated_at < :cutoff',
                [':cutoff' => $rateLimitCutoff]
            ),
        ];
    }

    /** @return array{webhook_payloads:int,expired_consent_records:int,old_login_attempts:int,old_rate_limit_rows:int} */
    public function apply(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));
        $nowText = $utcNow->format('Y-m-d\TH:i:s\Z');
        $webhookCutoff = $utcNow->modify('-' . self::WEBHOOK_PAYLOAD_RETENTION_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
        $authCutoffEpoch = $utcNow->getTimestamp() - self::AUTH_ARTIFACT_RETENTION_DAYS * 86400;
        $rateLimitCutoff = $webhookCutoff;

        $this->pdo->beginTransaction();
        try {
            $webhooks = $this->pdo->prepare(
                "UPDATE webhook_events SET payload_ciphertext = X'', payload_purged_at = :purged_at
                 WHERE status IN ('processed', 'failed', 'ignored') AND received_at < :cutoff
                   AND payload_purged_at IS NULL AND length(payload_ciphertext) > 0"
            );
            $webhooks->execute([':purged_at' => $nowText, ':cutoff' => $webhookCutoff]);

            $consent = $this->pdo->prepare('DELETE FROM consent_log WHERE retained_until <= :now');
            $consent->execute([':now' => $nowText]);

            $attempts = $this->pdo->prepare('DELETE FROM login_attempts WHERE updated_at < :cutoff');
            $attempts->execute([':cutoff' => $authCutoffEpoch]);

            $rateLimits = $this->pdo->prepare('DELETE FROM api_rate_limits WHERE updated_at < :cutoff');
            $rateLimits->execute([':cutoff' => $rateLimitCutoff]);

            $result = [
                'webhook_payloads' => $webhooks->rowCount(),
                'expired_consent_records' => $consent->rowCount(),
                'old_login_attempts' => $attempts->rowCount(),
                'old_rate_limit_rows' => $rateLimits->rowCount(),
            ];
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array<string,int> */
    private function count(string $sql, array $parameters): int
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);
        return (int) $query->fetchColumn();
    }
}
