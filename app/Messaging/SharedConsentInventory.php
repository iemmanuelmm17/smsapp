<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/**
 * Read-only, aggregate inventory of legacy owner-scoped compliance records.
 * Not authorization, a shared consent policy, or permission to send.
 * Caller must use a consistent read transaction.
 */
final class SharedConsentInventory
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,int> */
    public function inspect(): array
    {
        $result = array_fill_keys([
            'consent_rows', 'opt_out_rows', 'consent_rows_invalid_number', 'opt_out_rows_invalid_number',
            'valid_normalized_pairs', 'valid_owner_exact_pairs', 'pairs_with_multiple_owners',
            'multi_owner_pairs_with_block_and_nonblock', 'multi_owner_pairs_with_block',
            'pairs_with_multiple_exact_representations_for_one_owner',
        ], 0);
        $pairs = [];
        // Ordering matches OutboundService::consentState for each exact pair.
        $consent = $this->pdo->query('SELECT owner_user_id,sms_number,remote_number,consent_status FROM consent_log ORDER BY occurred_at DESC,id DESC');
        while ($row = $consent->fetch(PDO::FETCH_ASSOC)) {
            $result['consent_rows']++;
            $keys = $this->keys((string) $row['sms_number'], (string) $row['remote_number']);
            if ($keys === null) { $result['consent_rows_invalid_number']++; continue; }
            [$pair, $exact] = $keys;
            $owner = (int) $row['owner_user_id'];
            if (!isset($pairs[$pair][$owner][$exact]['status'])) {
                $pairs[$pair][$owner][$exact]['status'] = (string) $row['consent_status'];
            }
        }
        // SQLite comparison is intentional: it mirrors the current owner-scoped
        // opt-out check; it does not establish timestamp validity or chronology.
        $optOuts = $this->pdo->query('SELECT owner_user_id,sms_number,remote_number,CASE WHEN opted_in_at IS NULL OR opted_out_at > opted_in_at THEN 1 ELSE 0 END AS blocked FROM opt_outs');
        while ($row = $optOuts->fetch(PDO::FETCH_ASSOC)) {
            $result['opt_out_rows']++;
            $keys = $this->keys((string) $row['sms_number'], (string) $row['remote_number']);
            if ($keys === null) { $result['opt_out_rows_invalid_number']++; continue; }
            [$pair, $exact] = $keys;
            $owner = (int) $row['owner_user_id'];
            $pairs[$pair][$owner][$exact]['opt_out_blocked'] = (int) $row['blocked'] === 1;
        }
        foreach ($pairs as $owners) {
            $result['valid_normalized_pairs']++;
            $blockedOwners = [];
            $nonblockedOwners = [];
            $multipleExact = false;
            foreach ($owners as $owner => $exactPairs) {
                $result['valid_owner_exact_pairs'] += count($exactPairs);
                $multipleExact = $multipleExact || count($exactPairs) > 1;
                foreach ($exactPairs as $state) {
                    $blocked = ($state['opt_out_blocked'] ?? false)
                        || in_array($state['status'] ?? '', ['opted_out', 'revoked'], true);
                    if ($blocked) $blockedOwners[$owner] = true;
                    else $nonblockedOwners[$owner] = true;
                }
            }
            if ($multipleExact) $result['pairs_with_multiple_exact_representations_for_one_owner']++;
            if (count($owners) < 2) continue;
            $result['pairs_with_multiple_owners']++;
            if ($blockedOwners !== []) $result['multi_owner_pairs_with_block']++;
            foreach ($blockedOwners as $owner => $_) {
                // A nonblocked exact representation belonging to a different
                // owner, not just an alternate spelling for the same owner.
                if (count($nonblockedOwners) > (isset($nonblockedOwners[$owner]) ? 1 : 0)) {
                    $result['multi_owner_pairs_with_block_and_nonblock']++;
                    break;
                }
            }
        }
        return $result;
    }

    /** @return array{string,string}|null */
    private function keys(string $sms, string $remote): ?array
    {
        try {
            $localKey = PhoneNumber::normalize($sms);
            $remoteKey = PhoneNumber::normalize($remote);
        } catch (HttpException) {
            return null;
        }
        // Candidate equivalence only: no claim of number identity or consent scope.
        if (strlen($localKey) === 11 && str_starts_with($localKey, '1')) $localKey = substr($localKey, 1);
        if (strlen($remoteKey) === 11 && str_starts_with($remoteKey, '1')) $remoteKey = substr($remoteKey, 1);
        return [$localKey . ':' . $remoteKey, strlen($sms) . ':' . $sms . $remote];
    }
}
