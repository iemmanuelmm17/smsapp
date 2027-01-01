<?php
declare(strict_types=1);

namespace SmsApp\Administration;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/** Read-only view of stored preparation data; never an authorization decision. */
final class SharedAccessDirectory
{
    private const LIMIT = 200;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Independently page by stable (user ID, identity/number ID) keys. Each call
     * reads one snapshot, but later pages may reflect concurrent changes.
     * Searches are literal with SQLite ASCII case folding; filtered cursors are
     * bound to the normalized search and filter. Cursors are not authorization tokens.
     * @return array{memberships:list<array<string,mixed>>,memberships_next:?string,assignments:list<array<string,mixed>>,assignments_next:?string}
     */
    public function inspect(?string $membershipCursor = null, ?string $assignmentCursor = null, string $search = '', string $filter = 'all'): array
    {
        if (strlen($search) > 128 || preg_match('//u', $search) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $search) === 1) {
            throw new HttpException(400, 'invalid_shared_review_search', 'Enter a valid shared access search.');
        }
        if (!in_array($filter, ['all','review'], true)) {
            throw new HttpException(400, 'invalid_shared_review_filter', 'Choose a valid shared access filter.');
        }
        $search = strtolower(trim($search));
        // Retain existing all-mode cursor compatibility; the NUL prefix cannot
        // occur in a validated search and separates filtered cursor scopes.
        $scope = $filter === 'all' ? $search : "\0review\0" . $search;
        $membershipAfter = self::parseCursor($membershipCursor, $scope);
        $assignmentAfter = self::parseCursor($assignmentCursor, $scope);
        $owns = !$this->pdo->inTransaction();
        if ($owns) $this->pdo->beginTransaction();
        try {
            // The same fixed predicates drive both the filter and per-record
            // explanations, so the UI cannot silently diverge from the query.
            $membershipReasons = [
                'Missing account' => 'u.id IS NULL',
                'Missing identity' => 'i.id IS NULL',
                'Account not active' => "u.id IS NOT NULL AND u.status <> 'active'",
                'No matching legacy link' => 'l.user_id IS NULL',
            ];
            $assignmentReasons = [
                'Missing account' => 'u.id IS NULL',
                'Missing number' => 'n.id IS NULL',
                'Account not active' => "u.id IS NOT NULL AND u.status <> 'active'",
                'Number not active' => 'n.id IS NOT NULL AND n.active <> 1',
                'No matching membership' => 'm.user_id IS NULL',
            ];
            $membershipsQuery = $this->pdo->prepare(
                "SELECT m.user_id,m.identity_id,u.username,u.status AS user_status,i.ns_user,i.ns_domain,
                    CASE WHEN l.user_id IS NOT NULL THEN 1 ELSE 0 END AS legacy_linked,
                    " . self::reasonColumns($membershipReasons) . "
                 FROM provider_identity_memberships m
                 LEFT JOIN users u ON u.id=m.user_id
                 LEFT JOIN provider_identities i ON i.id=m.identity_id
                 LEFT JOIN user_ns_links l ON l.user_id=m.user_id AND l.ns_user=i.ns_user AND l.ns_domain=i.ns_domain"
                 . ($search === '' ? ' WHERE 1=1' : " WHERE instr(lower(COALESCE(u.username,'') || ' ' || COALESCE(i.ns_user,'') || '@' || COALESCE(i.ns_domain,'')), :search) > 0")
                 . ($filter === 'review' ? ' AND (' . self::reasonFilter($membershipReasons) . ')' : '')
                 . ($membershipAfter === null ? '' : ' AND (m.user_id > :user_after OR (m.user_id = :user_equal AND m.identity_id > :identity_after))') .
                 ' ORDER BY m.user_id,m.identity_id LIMIT ' . (self::LIMIT + 1)
            );
            if ($search !== '') $membershipsQuery->bindValue(':search', $search, PDO::PARAM_STR);
            if ($membershipAfter !== null) {
                $membershipsQuery->bindValue(':user_after', $membershipAfter[0], PDO::PARAM_INT);
                $membershipsQuery->bindValue(':user_equal', $membershipAfter[0], PDO::PARAM_INT);
                $membershipsQuery->bindValue(':identity_after', $membershipAfter[1], PDO::PARAM_INT);
            }
            $membershipsQuery->execute();
            $memberships = $membershipsQuery->fetchAll(PDO::FETCH_ASSOC);
            $assignmentsQuery = $this->pdo->prepare(
                "SELECT un.user_id,un.sms_number_id,u.username,u.status AS user_status,
                    n.ns_number,n.label,n.active,n.owner_ns_user,n.ns_domain,
                    CASE WHEN m.user_id IS NOT NULL THEN 1 ELSE 0 END AS membership_found,
                    " . self::reasonColumns($assignmentReasons) . "
                 FROM user_numbers un
                 LEFT JOIN users u ON u.id=un.user_id
                 LEFT JOIN sms_numbers n ON n.id=un.sms_number_id
                 LEFT JOIN provider_identities i ON i.ns_user=n.owner_ns_user AND i.ns_domain=n.ns_domain
                 LEFT JOIN provider_identity_memberships m ON m.identity_id=i.id AND m.user_id=un.user_id"
                 . ($search === '' ? ' WHERE 1=1' : " WHERE instr(lower(COALESCE(u.username,'') || ' ' || COALESCE(n.ns_number,'') || ' ' || COALESCE(n.label,'') || ' ' || COALESCE(n.owner_ns_user,'') || '@' || COALESCE(n.ns_domain,'')), :search) > 0")
                 . ($filter === 'review' ? ' AND (' . self::reasonFilter($assignmentReasons) . ')' : '')
                 . ($assignmentAfter === null ? '' : ' AND (un.user_id > :user_after OR (un.user_id = :user_equal AND un.sms_number_id > :number_after))') .
                 ' ORDER BY un.user_id,un.sms_number_id LIMIT ' . (self::LIMIT + 1)
            );
            if ($search !== '') $assignmentsQuery->bindValue(':search', $search, PDO::PARAM_STR);
            if ($assignmentAfter !== null) {
                $assignmentsQuery->bindValue(':user_after', $assignmentAfter[0], PDO::PARAM_INT);
                $assignmentsQuery->bindValue(':user_equal', $assignmentAfter[0], PDO::PARAM_INT);
                $assignmentsQuery->bindValue(':number_after', $assignmentAfter[1], PDO::PARAM_INT);
            }
            $assignmentsQuery->execute();
            $assignments = $assignmentsQuery->fetchAll(PDO::FETCH_ASSOC);
            self::attachReasons($memberships, $membershipReasons);
            self::attachReasons($assignments, $assignmentReasons);
            $membershipsNext = self::nextCursor($memberships, 'identity_id', $scope);
            $assignmentsNext = self::nextCursor($assignments, 'sms_number_id', $scope);
            if ($owns) $this->pdo->commit();
            return ['memberships'=>$memberships, 'memberships_next'=>$membershipsNext,
                'assignments'=>$assignments, 'assignments_next'=>$assignmentsNext];
        } catch (Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string,string> $predicates */
    private static function reasonColumns(array $predicates): string
    {
        $columns = [];
        foreach (array_values($predicates) as $index => $predicate) {
            $columns[] = 'CASE WHEN (' . $predicate . ') THEN 1 ELSE 0 END AS review_reason_' . $index;
        }
        return implode(', ', $columns);
    }

    /** @param array<string,string> $predicates */
    private static function reasonFilter(array $predicates): string
    {
        return implode(' OR ', array_map(static fn (string $predicate): string => '(' . $predicate . ')', array_values($predicates)));
    }

    /** @param list<array<string,mixed>> $rows @param array<string,string> $predicates */
    private static function attachReasons(array &$rows, array $predicates): void
    {
        foreach ($rows as &$row) {
            $reasons = [];
            foreach (array_keys($predicates) as $index => $label) {
                $field = 'review_reason_' . $index;
                if ((int) $row[$field] === 1) $reasons[] = $label;
                unset($row[$field]);
            }
            $row['review_reasons'] = $reasons;
        }
        unset($row);
    }

    /** @return array{int,int}|null */
    private static function parseCursor(?string $cursor, string $search): ?array
    {
        if ($cursor === null || $cursor === '') return null;
        $expectedScope = $search === '' ? '' : '~' . substr(hash('sha256', $search), 0, 16);
        if ($expectedScope !== '') {
            if (!str_ends_with($cursor, $expectedScope)) {
                throw new HttpException(400, 'invalid_shared_review_cursor', 'The shared access review page is invalid.');
            }
            $cursor = substr($cursor, 0, -strlen($expectedScope));
        }
        if (strlen($cursor) > 41 || preg_match('/^(-?(?:0|[1-9][0-9]*)):(-?(?:0|[1-9][0-9]*))$/D', $cursor, $parts) !== 1) {
            throw new HttpException(400, 'invalid_shared_review_cursor', 'The shared access review page is invalid.');
        }
        $first = filter_var($parts[1], FILTER_VALIDATE_INT);
        $second = filter_var($parts[2], FILTER_VALIDATE_INT);
        if ($first === false || $second === false) {
            throw new HttpException(400, 'invalid_shared_review_cursor', 'The shared access review page is invalid.');
        }
        return [$first, $second];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function nextCursor(array &$rows, string $field, string $search): ?string
    {
        if (count($rows) <= self::LIMIT) return null;
        array_pop($rows);
        $last = $rows[count($rows) - 1];
        return (string) $last['user_id'] . ':' . (string) $last[$field]
            . ($search === '' ? '' : '~' . substr(hash('sha256', $search), 0, 16));
    }
}
