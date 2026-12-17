<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use PDOException;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\Support\HttpException;
use Throwable;

/** Tenant-scoped contact cache, provider CRUD, local groups, and app-level sharing. */
final class ContactsService
{
    private const FIELD_LIMITS = [
        'first_name' => 128,
        'middle_name' => 128,
        'last_name' => 128,
        'email' => 254,
        'company' => 200,
        'work_phone' => 64,
        'cell_phone' => 64,
        'fax_phone' => 64,
        'home_phone' => 64,
        'notes' => 2000,
        'tags' => 500,
    ];
    private const MAX_IMPORT_BYTES = 1_048_576;
    private const MAX_IMPORT_ROWS = 1000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly MessagingProviderInterface $provider
    ) {
    }

    /** @return array{ns_user:string,ns_domain:string}|null */
    public function identityFor(int $ownerId): ?array
    {
        $query = $this->pdo->prepare(
            'SELECT ns_user, ns_domain FROM user_ns_links WHERE user_id = :owner_id LIMIT 1'
        );
        $query->execute([':owner_id' => $ownerId]);
        $identity = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($identity)
            || !is_string($identity['ns_user'] ?? null)
            || !is_string($identity['ns_domain'] ?? null)
            || $identity['ns_user'] === ''
            || $identity['ns_domain'] === '') {
            return null;
        }
        return ['ns_user' => $identity['ns_user'], 'ns_domain' => $identity['ns_domain']];
    }

    /** @return list<array<string, mixed>> */
    public function contacts(int $ownerId, string $search = ''): array
    {
        [$where, $parameters] = $this->visibility($ownerId);
        $search = trim($search);
        if ($search !== '') {
            if (strlen($search) > 128) {
                throw new HttpException(422, 'contact_search_too_long', 'Keep contact searches to 128 characters or fewer.');
            }
            $escape = chr(92);
            $escaped = str_replace([$escape, '%', '_'], [$escape . $escape, $escape . '%', $escape . '_'], $search);
            $searchConditions = [];
            foreach (['full_name', 'company', 'phone_numbers', 'email_addresses', 'notes', 'tags'] as $index => $column) {
                $parameter = ':contact_search_' . $index;
                $searchConditions[] = 'c.' . $column . ' LIKE ' . $parameter . " ESCAPE '" . $escape . "'";
                $parameters[$parameter] = '%' . $escaped . '%';
            }
            $where[] = '(' . implode(' OR ', $searchConditions) . ')';
        }

        $query = $this->pdo->prepare(
            'SELECT c.*, CASE WHEN c.owner_user_id = :owner_case THEN 1 ELSE 0 END AS is_owner,
                    CASE WHEN c.owner_user_id = :owner_permission THEN \'edit\'
                         WHEN c.scope = \'shared\' THEN \'edit\'
                         ELSE COALESCE(cs.permission, \'read\') END AS permission
             FROM contacts_cache c
             LEFT JOIN contact_shares cs ON cs.contact_id = c.id AND cs.shared_with_user_id = :share_viewer
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.full_name COLLATE NOCASE, c.id DESC'
        );
        $parameters[':owner_case'] = $ownerId;
        $parameters[':owner_permission'] = $ownerId;
        $parameters[':share_viewer'] = $ownerId;
        $query->execute($parameters);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows)) {
            return [];
        }

        $contacts = [];
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $contact = $this->hydrate($row);
            $contact['is_owner'] = (int) ($row['is_owner'] ?? 0) === 1;
            $contact['permission'] = (string) ($row['permission'] ?? 'read');
            $contacts[] = $contact;
            $ids[] = (int) $row['id'];
        }
        $groupMap = $this->groupMemberships($ownerId, $ids);
        foreach ($contacts as &$contact) {
            $contact['group_ids'] = $groupMap[(int) $contact['id']]['ids'] ?? [];
            $contact['group_names'] = $groupMap[(int) $contact['id']]['names'] ?? [];
        }
        unset($contact);
        return $contacts;
    }

    /** @return array<string, mixed> */
    public function createContact(int $ownerId, array $input, string $scope = 'app_shared'): array
    {
        if (!in_array($scope, ['personal', 'shared', 'app_shared'], true)) {
            throw new HttpException(422, 'invalid_contact_scope', 'Choose a personal, shared, or app-only contact.');
        }
        $data = $this->normalizeInput($input, $scope !== 'app_shared');
        if ($scope !== 'app_shared' && $data['tags'] !== '') {
            throw new HttpException(422, 'provider_tags_not_writable', 'NetSapiens v44.4 exposes contact tags as read data but does not document them as a writable contact field.');
        }
        $identity = $this->identityFor($ownerId);
        $domain = $identity['ns_domain'] ?? '';
        if ($scope !== 'app_shared' && $identity === null) {
            throw new HttpException(409, 'netsapiens_link_required', 'Link this account to a NetSapiens user and domain before creating provider contacts.');
        }

        $contactId = '';
        $providerData = $data;
        if ($scope === 'personal') {
            $providerData = $this->createRemoteContact('personal', (string) $identity['ns_domain'], (string) $identity['ns_user'], $data);
            $contactId = (string) ($providerData['contact_id'] ?? '');
            unset($providerData['contact_id']);
        } elseif ($scope === 'shared') {
            $providerData = $this->createRemoteContact('shared', (string) $identity['ns_domain'], (string) $identity['ns_user'], $data);
            $contactId = (string) ($providerData['contact_id'] ?? '');
            unset($providerData['contact_id']);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $dataToStore = array_replace($data, $providerData);
        $dataToStore['notes'] = $data['notes'];
        $insert = $this->pdo->prepare(
            'INSERT INTO contacts_cache (
                owner_user_id, ns_contact_id, scope, ns_domain, full_name, phone_numbers,
                email_addresses, company, notes, tags, local_opt_status, synced_at,
                created_at, updated_at, provider_data_json
             ) VALUES (
                :owner_user_id, :ns_contact_id, :scope, :ns_domain, :full_name, :phone_numbers,
                :email_addresses, :company, :notes, :tags, \'unknown\', :synced_at,
                :created_at, :updated_at, :provider_data_json
             )'
        );
        try {
            $insert->execute([
                ':owner_user_id' => $scope === 'shared' ? null : $ownerId,
                ':ns_contact_id' => $contactId,
                ':scope' => $scope,
                ':ns_domain' => $domain,
                ':full_name' => $this->fullName($dataToStore),
                ':phone_numbers' => $this->json(['work' => $dataToStore['work_phone'], 'cell' => $dataToStore['cell_phone'], 'fax' => $dataToStore['fax_phone'], 'home' => $dataToStore['home_phone']]),
                ':email_addresses' => $this->json($dataToStore['email'] === '' ? [] : [$dataToStore['email']]),
                ':company' => $dataToStore['company'],
                ':notes' => $dataToStore['notes'],
                ':tags' => $dataToStore['tags'],
                ':synced_at' => $scope === 'app_shared' ? null : $now,
                ':created_at' => $now,
                ':updated_at' => $now,
                ':provider_data_json' => $this->json($dataToStore),
            ]);
        } catch (PDOException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new HttpException(409, 'contact_conflict', 'The contact already exists or could not be added. Refresh the address book and retry.');
            }
            throw $exception;
        }
        return $this->contactById($ownerId, (int) $this->pdo->lastInsertId());
    }

    /** @return array<string, mixed> */
    public function updateContact(int $ownerId, int $contactId, array $input): array
    {
        $contact = $this->contactForUser($ownerId, $contactId);
        if ((string) ($contact['permission'] ?? 'read') !== 'edit') {
            throw new HttpException(403, 'contact_read_only', 'This contact is shared with read-only access.');
        }
        $existingData = $contact['data'];
        $scope = (string) $contact['scope'];
        $data = $this->normalizeInput($input, $scope !== 'app_shared');
        if ($scope !== 'app_shared') {
            if (array_key_exists('tags', $input) && $data['tags'] !== (string) ($existingData['tags'] ?? '')) {
                throw new HttpException(409, 'provider_tags_not_writable', 'NetSapiens v44.4 exposes contact tags as read data but does not document them as a writable contact field.');
            }
            $data['tags'] = (string) ($existingData['tags'] ?? '');
        } elseif (!array_key_exists('tags', $input)) {
            $data['tags'] = (string) ($existingData['tags'] ?? '');
        }
        if (!array_key_exists('notes', $input)) {
            $data['notes'] = (string) ($existingData['notes'] ?? '');
        }
        $data['created_datetime'] = (string) ($existingData['created_datetime'] ?? '');
        if ($scope === 'personal') {
            $identity = $this->providerIdentityForContact($contact);
            $this->provider->updatePersonalContact(
                $identity['ns_domain'],
                $identity['ns_user'],
                (string) $contact['ns_contact_id'],
                $this->providerPayload($data, $this->createdDatetime($contact), true)
            );
        } elseif ($scope === 'shared') {
            $identity = $this->identityFor($ownerId);
            if ($identity === null || $identity['ns_domain'] !== (string) $contact['ns_domain']) {
                throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
            }
            $this->provider->updateSharedContact(
                $identity['ns_domain'],
                (string) $contact['ns_contact_id'],
                $this->providerPayload($data, '', false)
            );
            // Domain contacts have no owner-specific app notes. Keep the provider cache accurate.
            $data['notes'] = (string) ($existingData['notes'] ?? '');
        }
        $this->updateCachedContact($contactId, $data, $scope === 'app_shared' ? null : gmdate('Y-m-d\TH:i:s\Z'));
        return $this->contactById($ownerId, $contactId);
    }

    public function deleteContact(int $ownerId, int $contactId): string
    {
        $contact = $this->contactForUser($ownerId, $contactId);
        $scope = (string) $contact['scope'];
        if ($scope !== 'shared' && !(bool) ($contact['is_owner'] ?? false)) {
            throw new HttpException(403, 'contact_delete_denied', 'Only the contact owner can delete a personal or app-only contact.');
        }
        if ($scope === 'personal') {
            $identity = $this->providerIdentityForContact($contact);
            $this->provider->deletePersonalContact($identity['ns_domain'], $identity['ns_user'], (string) $contact['ns_contact_id']);
        } elseif ($scope === 'shared') {
            $identity = $this->identityFor($ownerId);
            if ($identity === null || $identity['ns_domain'] !== (string) $contact['ns_domain']) {
                throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
            }
            $this->provider->deleteSharedContact($identity['ns_domain'], (string) $contact['ns_contact_id']);
        }
        $delete = $this->pdo->prepare('DELETE FROM contacts_cache WHERE id = :contact_id');
        $delete->execute([':contact_id' => $contactId]);
        if ($delete->rowCount() !== 1) {
            throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
        }
        return $scope;
    }

    /** Fetches the linked user's full address book, partitions shared-domain records, and refreshes both scopes atomically. @return array{personal:int,shared:int,removed:int} */
    public function sync(int $ownerId): array
    {
        $identity = $this->identityFor($ownerId);
        if ($identity === null) {
            throw new HttpException(409, 'netsapiens_link_required', 'Link this account to a NetSapiens user and domain before synchronizing contacts.');
        }

        // This user-scoped address book returns both personal and domain-shared contacts.
        // The reserved shared_domain tag is the provider's marker for the shared cache scope.
        $providerResponse = $this->provider->listPersonalContacts($identity['ns_domain'], $identity['ns_user']);
        $providerItems = $this->contactList($providerResponse);
        $shared = [];
        $personal = [];
        foreach ($providerItems as $index => $item) {
            $parsed = $this->parseSyncedContact($item, 'user', $index + 1);
            if ($this->hasProviderTag($parsed['data']['tags'], 'shared_domain')) {
                $parsed['data']['tags'] = $this->withoutProviderTag($parsed['data']['tags'], 'shared_domain');
                $shared[$parsed['contact_id']] = $parsed;
            } else {
                $personal[$parsed['contact_id']] = $parsed;
            }
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $removed = 0;
        $this->pdo->beginTransaction();
        try {
            $removed += $this->syncScope($ownerId, $identity['ns_domain'], 'personal', $personal, $now, true);
            // Domain contacts are one tenant-wide cache row; preserve app-only notes on that shared row.
            $removed += $this->syncScope(null, $identity['ns_domain'], 'shared', $shared, $now, true);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $personalCount = $this->countForScope($ownerId, $identity['ns_domain'], 'personal');
        $sharedCount = $this->countForScope(null, $identity['ns_domain'], 'shared');
        return ['personal' => $personalCount, 'shared' => $sharedCount, 'removed' => $removed];
    }

    /** @return list<array<string, mixed>> */
    public function duplicates(int $ownerId): array
    {
        $identity = $this->identityFor($ownerId);
        $domain = $identity['ns_domain'] ?? '';
        $query = $this->pdo->prepare(
            "SELECT * FROM contacts_cache
             WHERE owner_user_id = :owner_id
               AND (scope = 'app_shared' OR (scope = 'personal' AND ns_domain = :domain))
             ORDER BY ns_domain, full_name COLLATE NOCASE, id"
        );
        $query->execute([':owner_id' => $ownerId, ':domain' => $domain]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $contacts = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row)) {
                $contacts[] = $this->hydrate($row);
            }
        }

        $pairs = [];
        $seen = [];
        $limit = count($contacts);
        for ($i = 0; $i < $limit; $i++) {
            $left = $contacts[$i];
            $leftKeys = $this->duplicateKeys($left['data']);
            if ($leftKeys === []) {
                continue;
            }
            for ($j = $i + 1; $j < $limit; $j++) {
                $right = $contacts[$j];
                if ($left['scope'] !== $right['scope'] || $left['ns_domain'] !== $right['ns_domain']) {
                    continue;
                }
                if (array_intersect($leftKeys, $this->duplicateKeys($right['data'])) === []) {
                    continue;
                }
                $pairKey = (int) $left['id'] . ':' . (int) $right['id'];
                if (isset($seen[$pairKey])) {
                    continue;
                }
                $seen[$pairKey] = true;
                $pairs[] = ['keep' => $left, 'merge' => $right];
                if (count($pairs) >= 50) {
                    return $pairs;
                }
            }
        }
        return $pairs;
    }

    /** Merges only contacts owned by the signed-in user and in the same scope/domain. */
    public function mergeContacts(int $ownerId, int $keepId, int $mergeId): array
    {
        if ($keepId < 1 || $mergeId < 1 || $keepId === $mergeId) {
            throw new HttpException(422, 'invalid_contact_merge', 'Choose two different contacts to merge.');
        }
        $keep = $this->ownedContact($ownerId, $keepId);
        $merge = $this->ownedContact($ownerId, $mergeId);
        if ((string) $keep['scope'] !== (string) $merge['scope']
            || (string) $keep['ns_domain'] !== (string) $merge['ns_domain']) {
            throw new HttpException(422, 'contact_merge_scope_mismatch', 'Merge contacts from the same address book and tenant.');
        }
        $scope = (string) $keep['scope'];
        if (!in_array($scope, ['personal', 'app_shared'], true)) {
            throw new HttpException(403, 'contact_merge_denied', 'Only contacts owned by your account can be merged.');
        }
        $targetData = $keep['data'];
        $sourceData = $merge['data'];
        $mergedData = $this->mergeData($targetData, $sourceData);
        if ($scope === 'personal' && $mergedData['tags'] !== $targetData['tags']) {
            throw new HttpException(409, 'provider_tags_not_writable', 'NetSapiens v44.4 does not document a contact-tags write field. Consolidate provider tags before merging these contacts.');
        }

        if ($scope === 'personal') {
            $identity = $this->providerIdentityForContact($keep);
            $this->provider->updatePersonalContact(
                $identity['ns_domain'],
                $identity['ns_user'],
                (string) $keep['ns_contact_id'],
                $this->providerPayload($mergedData, $this->createdDatetime($keep), true)
            );
            $this->provider->deletePersonalContact(
                $identity['ns_domain'],
                $identity['ns_user'],
                (string) $merge['ns_contact_id']
            );
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $currentIdentity = $this->identityFor($ownerId);
        $transferDomain = $currentIdentity !== null && $currentIdentity['ns_domain'] === (string) $keep['ns_domain']
            ? (string) $keep['ns_domain']
            : '';
        $canMoveShares = $transferDomain !== '';
        $this->pdo->beginTransaction();
        try {
            $this->updateCachedContact($keepId, $mergedData, $scope === 'app_shared' ? null : $now);
            if ($canMoveShares) {
                $shares = $this->pdo->prepare(
                    "INSERT INTO contact_shares (contact_id, shared_with_user_id, permission, created_by, created_at)
                     SELECT :keep_id, cs.shared_with_user_id, cs.permission, cs.created_by, cs.created_at
                     FROM contact_shares cs
                     JOIN user_ns_links recipient_link ON recipient_link.user_id = cs.shared_with_user_id
                         AND recipient_link.ns_domain = :recipient_domain
                     JOIN users recipient ON recipient.id = cs.shared_with_user_id AND recipient.status = 'active'
                     WHERE cs.contact_id = :merge_id
                     ON CONFLICT(contact_id, shared_with_user_id) DO UPDATE SET
                        permission = CASE WHEN contact_shares.permission = 'edit' OR excluded.permission = 'edit' THEN 'edit' ELSE 'read' END"
                );
                $shares->execute([
                    ':keep_id' => $keepId,
                    ':recipient_domain' => $transferDomain,
                    ':merge_id' => $mergeId,
                ]);
            }
            $members = $this->pdo->prepare(
                "INSERT OR IGNORE INTO contact_group_members (group_id, contact_id, created_at)
                 SELECT m.group_id, :keep_id, m.created_at
                 FROM contact_group_members m JOIN contact_groups g ON g.id = m.group_id
                 WHERE m.contact_id = :merge_id
                   AND (g.owner_user_id = :owner_id OR (
                       :member_domain <> '' AND EXISTS (
                           SELECT 1 FROM contact_shares cs
                           JOIN users recipient ON recipient.id = cs.shared_with_user_id AND recipient.status = 'active'
                           JOIN user_ns_links recipient_link ON recipient_link.user_id = recipient.id
                               AND recipient_link.ns_domain = :member_domain
                           WHERE cs.contact_id = :keep_id_share AND cs.shared_with_user_id = g.owner_user_id
                       )
                   ))"
            );
            $members->execute([
                ':keep_id' => $keepId,
                ':keep_id_share' => $keepId,
                ':merge_id' => $mergeId,
                ':owner_id' => $ownerId,
                ':member_domain' => $transferDomain,
            ]);
            $this->pdo->prepare('DELETE FROM contact_group_members WHERE contact_id = :merge_id')->execute([':merge_id' => $mergeId]);
            $this->pdo->prepare('DELETE FROM contacts_cache WHERE id = :merge_id AND owner_user_id = :owner_id')
                ->execute([':merge_id' => $mergeId, ':owner_id' => $ownerId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        return $this->contactById($ownerId, $keepId);
    }

    /** @return list<array{id:int,name:string,member_count:int}> */
    public function groups(int $ownerId): array
    {
        $identity = $this->identityFor($ownerId);
        $domain = $identity['ns_domain'] ?? '';
        $query = $this->pdo->prepare(
            "SELECT g.id, g.name,
                    COUNT(CASE WHEN
                        (c.owner_user_id = :owner_app_only AND c.scope = 'app_shared')
                        OR (c.owner_user_id = :owner_personal AND c.scope = 'personal'
                            AND :personal_domain <> '' AND c.ns_domain = :personal_contact_domain)
                        OR (c.scope = 'shared' AND :shared_domain <> '' AND c.ns_domain = :shared_contact_domain)
                        OR (cs.id IS NOT NULL AND :share_domain <> '' AND c.ns_domain = :share_contact_domain
                            AND EXISTS (SELECT 1 FROM user_ns_links owner_link
                                        WHERE owner_link.user_id = c.owner_user_id AND owner_link.ns_domain = c.ns_domain))
                    THEN m.contact_id END) AS member_count
             FROM contact_groups g
             LEFT JOIN contact_group_members m ON m.group_id = g.id
             LEFT JOIN contacts_cache c ON c.id = m.contact_id
             LEFT JOIN contact_shares cs ON cs.contact_id = c.id AND cs.shared_with_user_id = :share_viewer
             WHERE g.owner_user_id = :owner_group
             GROUP BY g.id, g.name ORDER BY g.name COLLATE NOCASE, g.id"
        );
        $query->execute([
            ':owner_app_only' => $ownerId,
            ':owner_personal' => $ownerId,
            ':personal_domain' => $domain,
            ':personal_contact_domain' => $domain,
            ':shared_domain' => $domain,
            ':shared_contact_domain' => $domain,
            ':share_domain' => $domain,
            ':share_contact_domain' => $domain,
            ':share_viewer' => $ownerId,
            ':owner_group' => $ownerId,
        ]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'member_count' => (int) $row['member_count'],
        ], is_array($rows) ? $rows : []);
    }

    public function createGroup(int $ownerId, string $name): int
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 80 || preg_match('//u', $name) !== 1) {
            throw new HttpException(422, 'invalid_contact_group', 'Enter a group name up to 80 characters long.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO contact_groups (owner_user_id, name, created_at, updated_at)
                 VALUES (:owner_id, :name, :created_at, :updated_at)'
            );
            $insert->execute([':owner_id' => $ownerId, ':name' => $name, ':created_at' => $now, ':updated_at' => $now]);
        } catch (PDOException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new HttpException(409, 'contact_group_exists', 'A group with that name already exists.');
            }
            throw $exception;
        }
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteGroup(int $ownerId, int $groupId): void
    {
        $delete = $this->pdo->prepare('DELETE FROM contact_groups WHERE id = :group_id AND owner_user_id = :owner_id');
        $delete->execute([':group_id' => $groupId, ':owner_id' => $ownerId]);
        if ($delete->rowCount() !== 1) {
            throw new HttpException(404, 'contact_group_not_found', 'The contact group could not be found.');
        }
    }

    public function setGroupMember(int $ownerId, int $groupId, int $contactId, bool $member): void
    {
        $group = $this->pdo->prepare('SELECT 1 FROM contact_groups WHERE id = :group_id AND owner_user_id = :owner_id');
        $group->execute([':group_id' => $groupId, ':owner_id' => $ownerId]);
        if ($group->fetchColumn() === false) {
            throw new HttpException(404, 'contact_group_not_found', 'The contact group could not be found.');
        }
        // Read access is sufficient: group membership is private to the requesting account.
        $this->contactForUser($ownerId, $contactId);
        if ($member) {
            $insert = $this->pdo->prepare(
                'INSERT INTO contact_group_members (group_id, contact_id, created_at)
                 VALUES (:group_id, :contact_id, :created_at) ON CONFLICT(group_id, contact_id) DO NOTHING'
            );
            try {
                $insert->execute([':group_id' => $groupId, ':contact_id' => $contactId, ':created_at' => gmdate('Y-m-d\TH:i:s\Z')]);
            } catch (PDOException $exception) {
                throw new HttpException(403, 'contact_group_member_denied', 'This contact cannot be added to a group outside its tenant.');
            }
        } else {
            $delete = $this->pdo->prepare('DELETE FROM contact_group_members WHERE group_id = :group_id AND contact_id = :contact_id');
            $delete->execute([':group_id' => $groupId, ':contact_id' => $contactId]);
        }
    }

    /** @return list<array{id:int,username:string,permission:string}> */
    public function sharesForContact(int $ownerId, int $contactId): array
    {
        $contact = $this->ownedContact($ownerId, $contactId);
        if (!in_array((string) $contact['scope'], ['personal', 'app_shared'], true)) {
            return [];
        }
        $query = $this->pdo->prepare(
            'SELECT u.id, u.username, s.permission
             FROM contact_shares s JOIN users u ON u.id = s.shared_with_user_id
             WHERE s.contact_id = :contact_id
             ORDER BY u.username COLLATE NOCASE'
        );
        $query->execute([':contact_id' => $contactId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'permission' => (string) $row['permission'],
        ], is_array($rows) ? $rows : []);
    }

    /** @return list<array{id:int,username:string}> */
    public function shareUsers(int $ownerId): array
    {
        $identity = $this->identityFor($ownerId);
        if ($identity === null) {
            return [];
        }
        $query = $this->pdo->prepare(
            'SELECT u.id, u.username
             FROM users u JOIN user_ns_links l ON l.user_id = u.id
             WHERE u.status = \'active\' AND u.id <> :owner_id AND l.ns_domain = :domain
             ORDER BY u.username COLLATE NOCASE'
        );
        $query->execute([':owner_id' => $ownerId, ':domain' => $identity['ns_domain']]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'username' => (string) $row['username']], is_array($rows) ? $rows : []);
    }

    public function setShare(int $ownerId, int $contactId, int $targetUserId, string $permission): void
    {
        $contact = $this->ownedContact($ownerId, $contactId);
        if (!in_array((string) $contact['scope'], ['personal', 'app_shared'], true)) {
            throw new HttpException(422, 'contact_share_scope_invalid', 'Only personal or app-only contacts can be shared from this screen.');
        }
        if ($targetUserId < 1 || $targetUserId === $ownerId) {
            throw new HttpException(422, 'contact_share_target_invalid', 'Choose another active user in your NetSapiens domain.');
        }
        if (!in_array($permission, ['none', 'read', 'edit'], true)) {
            throw new HttpException(422, 'contact_share_permission_invalid', 'Choose read, edit, or no access.');
        }
        if ($permission === 'none') {
            $delete = $this->pdo->prepare('DELETE FROM contact_shares WHERE contact_id = :contact_id AND shared_with_user_id = :target_id');
            $delete->execute([':contact_id' => $contactId, ':target_id' => $targetUserId]);
            return;
        }
        $identity = $this->identityFor($ownerId);
        if ($identity === null) {
            throw new HttpException(409, 'contact_share_tenant_mismatch', 'Contacts can only be shared within the owner account\'s linked NetSapiens domain.');
        }
        $target = $this->pdo->prepare(
            'SELECT 1 FROM users u JOIN user_ns_links l ON l.user_id = u.id
             WHERE u.id = :target_id AND u.status = \'active\' AND l.ns_domain = :domain LIMIT 1'
        );
        $target->execute([':target_id' => $targetUserId, ':domain' => $identity['ns_domain']]);
        if ($target->fetchColumn() === false) {
            throw new HttpException(403, 'contact_share_tenant_mismatch', 'Contacts can only be shared with active users in the same NetSapiens domain.');
        }
        if ($identity['ns_domain'] !== (string) $contact['ns_domain']) {
            // An app-only contact created before this account was linked has no tenant yet.
            // Bind it once when the owner first shares it; never silently rebind stale grants.
            if ((string) $contact['scope'] !== 'app_shared' || (string) $contact['ns_domain'] !== '') {
                throw new HttpException(409, 'contact_share_tenant_mismatch', 'Contacts can only be shared within the owner account\'s linked NetSapiens domain.');
            }
            $bind = $this->pdo->prepare(
                "UPDATE contacts_cache SET ns_domain = :domain, updated_at = :updated_at
                 WHERE id = :contact_id AND owner_user_id = :owner_id AND scope = 'app_shared' AND ns_domain = ''"
            );
            $bind->execute([
                ':domain' => $identity['ns_domain'],
                ':updated_at' => gmdate('Y-m-d\\TH:i:s\\Z'),
                ':contact_id' => $contactId,
                ':owner_id' => $ownerId,
            ]);
            if ($bind->rowCount() !== 1) {
                throw new HttpException(409, 'contact_share_tenant_mismatch', 'The contact tenant changed. Refresh the address book and retry.');
            }
            $contact['ns_domain'] = $identity['ns_domain'];
        }
        $share = $this->pdo->prepare(
            'INSERT INTO contact_shares (contact_id, shared_with_user_id, permission, created_by, created_at)
             VALUES (:contact_id, :target_id, :permission, :created_by, :created_at)
             ON CONFLICT(contact_id, shared_with_user_id) DO UPDATE SET
                permission = excluded.permission, created_by = excluded.created_by, created_at = excluded.created_at'
        );
        try {
            $share->execute([
                ':contact_id' => $contactId,
                ':target_id' => $targetUserId,
                ':permission' => $permission,
                ':created_by' => $ownerId,
                ':created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (PDOException $exception) {
            throw new HttpException(403, 'contact_share_tenant_mismatch', 'Contacts can only be shared with active users in the same NetSapiens domain.');
        }
    }

    /** Import the documented app CSV headers. Provider scopes are written one row at a time. @return array{imported:int,failed:int,errors:list<array{row:int,code:string}>} */
    public function importCsv(int $ownerId, string $path, string $scope): array
    {
        if (!in_array($scope, ['app_shared', 'personal', 'shared'], true)) {
            throw new HttpException(422, 'invalid_contact_scope', 'Choose an app-only, personal, or shared destination.');
        }
        $size = @filesize($path);
        if (!is_int($size) || $size < 1 || $size > self::MAX_IMPORT_BYTES) {
            throw new HttpException(422, 'contact_import_size', 'Choose a non-empty CSV file no larger than 1 MB.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new HttpException(422, 'contact_import_unreadable', 'The CSV file could not be read. Choose it again and retry.');
        }
        try {
            $header = fgetcsv($handle, 8192, ',', '"', '\\');
            if (!is_array($header) || $header === []) {
                throw new HttpException(422, 'contact_import_header', 'The CSV needs a header row with first_name and last_name columns.');
            }
            $columns = [];
            foreach ($header as $index => $name) {
                if (!is_string($name)) {
                    continue;
                }
                $normalized = strtolower(trim($name));
                $normalized = match ($normalized) {
                    'name-first-name' => 'first_name',
                    'name-middle-name' => 'middle_name',
                    'name-last-name' => 'last_name',
                    'phonenumber-work' => 'work_phone',
                    'phonenumber-cell' => 'cell_phone',
                    'phonenumber-fax' => 'fax_phone',
                    'phonenumber-home' => 'home_phone',
                    default => $normalized,
                };
                if (array_key_exists($normalized, $columns)) {
                    throw new HttpException(422, 'contact_import_header', 'The CSV contains duplicate column names.');
                }
                $columns[$normalized] = (int) $index;
            }
            if (!isset($columns['first_name'], $columns['last_name'])) {
                throw new HttpException(422, 'contact_import_header', 'The CSV needs first_name and last_name columns.');
            }

            $imported = 0;
            $failed = 0;
            $errors = [];
            $rowNumber = 1;
            while (($values = fgetcsv($handle, 8192, ',', '"', '\\')) !== false) {
                $rowNumber++;
                if ($values === [null] || $values === []) {
                    continue;
                }
                if ($rowNumber > self::MAX_IMPORT_ROWS + 1) {
                    throw new HttpException(422, 'contact_import_rows', 'A CSV import can contain at most 1000 contact rows.');
                }
                if (count($values) !== count($header)) {
                    $failed++;
                    if (count($errors) < 20) {
                        $errors[] = ['row' => $rowNumber, 'code' => 'column_count'];
                    }
                    continue;
                }
                $input = [];
                foreach (array_keys(self::FIELD_LIMITS) as $field) {
                    if (isset($columns[$field])) {
                        $input[$field] = (string) ($values[$columns[$field]] ?? '');
                    }
                }
                try {
                    $this->createContact($ownerId, $input, $scope);
                    $imported++;
                } catch (HttpException $exception) {
                    $failed++;
                    if (count($errors) < 20) {
                        $errors[] = ['row' => $rowNumber, 'code' => $exception->publicCode];
                    }
                } catch (NetSapiensException $exception) {
                    $failed++;
                    if (count($errors) < 20) {
                        $errors[] = ['row' => $rowNumber, 'code' => 'provider_' . $exception->errorCode];
                    }
                    // A provider outage is not a per-row validation problem; stop sending writes.
                    if ($scope !== 'app_shared') {
                        break;
                    }
                }
            }
            return ['imported' => $imported, 'failed' => $failed, 'errors' => $errors];
        } finally {
            fclose($handle);
        }
    }

    /** @return array{content:string,filename:string} */
    public function exportCsv(int $ownerId, string $search = ''): array
    {
        $contacts = $this->contacts($ownerId, $search);
        $handle = fopen('php://temp', 'w+b');
        if (!is_resource($handle)) {
            throw new HttpException(500, 'contact_export_failed', 'The contact export could not be generated.');
        }
        $headers = ['first_name', 'middle_name', 'last_name', 'email', 'company', 'work_phone', 'cell_phone', 'fax_phone', 'home_phone', 'notes', 'tags', 'scope'];
        fputcsv($handle, $headers, ',', '"', '\\');
        foreach ($contacts as $contact) {
            $data = $contact['data'];
            $row = [];
            foreach (array_slice($headers, 0, -1) as $field) {
                $row[] = $this->safeCsvCell((string) ($data[$field] ?? ''));
            }
            $row[] = (string) $contact['scope'];
            fputcsv($handle, $row, ',', '"', '\\');
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);
        if (!is_string($content)) {
            throw new HttpException(500, 'contact_export_failed', 'The contact export could not be generated.');
        }
        return ['content' => $content, 'filename' => 'contacts-' . gmdate('Ymd') . '.csv'];
    }

    /** @return array{0:list<string>,1:array<string,int|string>} */
    private function visibility(int $ownerId): array
    {
        $identity = $this->identityFor($ownerId);
        $domain = $identity['ns_domain'] ?? '';
        $where = [
            "((c.owner_user_id = :owner_app_only AND c.scope = 'app_shared')
             OR (c.owner_user_id = :owner_personal AND c.scope = 'personal'
                 AND :owner_domain <> '' AND c.ns_domain = :owner_contact_domain)
             OR (c.scope = 'shared' AND :shared_domain <> '' AND c.ns_domain = :shared_contact_domain)
             OR (cs.id IS NOT NULL AND :share_domain <> '' AND c.ns_domain = :share_contact_domain
                 AND EXISTS (SELECT 1 FROM user_ns_links owner_link
                             WHERE owner_link.user_id = c.owner_user_id AND owner_link.ns_domain = c.ns_domain)))",
        ];
        return [$where, [
            ':owner_app_only' => $ownerId,
            ':owner_personal' => $ownerId,
            ':owner_domain' => $domain,
            ':owner_contact_domain' => $domain,
            ':shared_domain' => $domain,
            ':shared_contact_domain' => $domain,
            ':share_domain' => $domain,
            ':share_contact_domain' => $domain,
        ]];
    }

    /** @return array<string, mixed> */
    private function contactForUser(int $ownerId, int $contactId): array
    {
        [$where, $parameters] = $this->visibility($ownerId);
        $where[] = 'c.id = :selected_contact_id';
        $query = $this->pdo->prepare(
            'SELECT c.*, CASE WHEN c.owner_user_id = :owner_case THEN 1 ELSE 0 END AS is_owner,
                    CASE WHEN c.owner_user_id = :owner_permission THEN \'edit\'
                         WHEN c.scope = \'shared\' THEN \'edit\'
                         ELSE COALESCE(cs.permission, \'read\') END AS permission
             FROM contacts_cache c
             LEFT JOIN contact_shares cs ON cs.contact_id = c.id AND cs.shared_with_user_id = :share_viewer
             WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
        );
        $parameters[':owner_case'] = $ownerId;
        $parameters[':owner_permission'] = $ownerId;
        $parameters[':share_viewer'] = $ownerId;
        $parameters[':selected_contact_id'] = $contactId;
        $query->execute($parameters);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
        }
        $contact = $this->hydrate($row);
        $contact['is_owner'] = (int) ($row['is_owner'] ?? 0) === 1;
        $contact['permission'] = (string) ($row['permission'] ?? 'read');
        return $contact;
    }

    /** @return array<string, mixed> */
    private function ownedContact(int $ownerId, int $contactId): array
    {
        $query = $this->pdo->prepare('SELECT * FROM contacts_cache WHERE id = :contact_id AND owner_user_id = :owner_id LIMIT 1');
        $query->execute([':contact_id' => $contactId, ':owner_id' => $ownerId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
        }
        $contact = $this->hydrate($row);
        $contact['is_owner'] = true;
        $contact['permission'] = 'edit';
        return $contact;
    }

    /** @return array<string, mixed> */
    private function contactById(int $ownerId, int $contactId): array
    {
        return $this->contactForUser($ownerId, $contactId);
    }

    /** @param array<string, mixed> $input @return array<string, string> */
    private function normalizeInput(array $input, bool $providerScope): array
    {
        $normalized = [];
        foreach (self::FIELD_LIMITS as $field => $maximum) {
            $value = $input[$field] ?? '';
            if (!is_string($value) && !is_numeric($value)) {
                throw new HttpException(422, 'invalid_contact_field', 'Contact fields must be plain text.');
            }
            $value = trim((string) $value);
            if (strlen($value) > $maximum || preg_match('//u', $value) !== 1) {
                throw new HttpException(422, 'contact_field_too_long', 'One or more contact fields are too long or use invalid text encoding.');
            }
            if (preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', $value) === 1) {
                throw new HttpException(422, 'invalid_contact_field', 'Contact fields cannot contain control characters.');
            }
            $normalized[$field] = $value;
        }
        if ($normalized['email'] !== '' && filter_var($normalized['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, 'invalid_contact_email', 'Enter a valid email address.');
        }
        $hasValue = false;
        foreach (['first_name', 'middle_name', 'last_name', 'email', 'company', 'work_phone', 'cell_phone', 'fax_phone', 'home_phone'] as $field) {
            if ($normalized[$field] !== '') {
                $hasValue = true;
                break;
            }
        }
        if (!$hasValue) {
            throw new HttpException(422, 'empty_contact', 'Add a name, company, email, or phone number before saving the contact.');
        }
        if ($providerScope && ($normalized['first_name'] === '' || $normalized['last_name'] === '')) {
            throw new HttpException(422, 'contact_name_required', 'NetSapiens contacts require both a first and last name.');
        }
        return $normalized;
    }

    /** @param array<string, string> $data @return array<string, string> */
    private function providerPayload(array $data, string $createdDatetime, bool $personalUpdate): array
    {
        $payload = [
            'name-first-name' => $data['first_name'],
            'name-middle-name' => $data['middle_name'],
            'name-last-name' => $data['last_name'],
            'email' => $data['email'],
            'company' => $data['company'],
            'phonenumber-work' => $data['work_phone'],
            'phonenumber-cell' => $data['cell_phone'],
            'phonenumber-fax' => $data['fax_phone'],
            'phonenumber-home' => $data['home_phone'],
        ];
        if ($personalUpdate) {
            $payload['created-datetime'] = $createdDatetime;
        }
        return $payload;
    }

    /** @param array<string|int, mixed> $response @param array<string, string> $input @return array<string, string> */
    private function createRemoteContact(string $scope, string $domain, string $user, array $input): array
    {
        $payload = $this->providerPayload($input, '', false);
        $response = $scope === 'personal'
            ? $this->provider->createPersonalContact($domain, $user, $payload)
            : $this->provider->createSharedContact($domain, $payload);
        $remote = $this->providerContactFromResponse($response);
        if ($remote === null || $remote['contact_id'] === '') {
            $list = $this->provider->listPersonalContacts($domain, $user);
            $matches = [];
            foreach ($this->contactList($list) as $item) {
                $candidate = $this->parseProviderContact($item);
                $isDomainShared = $this->hasProviderTag($candidate['data']['tags'], 'shared_domain');
                if (($scope === 'shared' && !$isDomainShared) || ($scope === 'personal' && $isDomainShared)) {
                    continue;
                }
                if ($this->sameProviderFields($candidate['data'], $input)) {
                    $matches[] = $candidate;
                }
            }
            if (count($matches) !== 1) {
                // The POST may have been accepted even though its response schema omitted the ID.
                throw new NetSapiensException('contact_create_id_unresolved');
            }
            $remote = $matches[0];
        }
        if ($scope === 'shared') {
            $remote['data']['tags'] = $this->withoutProviderTag($remote['data']['tags'], 'shared_domain');
        }
        $resolved = $input;
        foreach ($remote['data'] as $field => $value) {
            if ($value !== '' || ($input[$field] ?? '') === '') {
                $resolved[$field] = $value;
            }
        }
        $resolved['contact_id'] = $remote['contact_id'];
        return $resolved;
    }

    /** @param array<string|int, mixed> $response @return array{contact_id:string,data:array<string,string>}|null */
    private function providerContactFromResponse(array $response): ?array
    {
        if (array_is_list($response)) {
            foreach ($response as $item) {
                if (is_array($item) && $this->contactId($item) !== '') {
                    return $this->parseProviderContact($item);
                }
            }
            return null;
        }
        foreach (['contact', 'data', 'result'] as $key) {
            if (isset($response[$key]) && is_array($response[$key])) {
                $parsed = $this->providerContactFromResponse($response[$key]);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }
        return $this->contactId($response) === '' ? null : $this->parseProviderContact($response);
    }

    /** @param array<string|int, mixed> $response @return list<array<string|int, mixed>> */
    private function contactList(array $response): array
    {
        if (array_is_list($response)) {
            foreach ($response as $item) {
                if (!is_array($item)) {
                    throw new NetSapiensException('invalid_contact_list_response');
                }
            }
            return $response;
        }
        foreach (['contacts', 'data', 'result'] as $key) {
            if (isset($response[$key]) && is_array($response[$key]) && array_is_list($response[$key])) {
                return $this->contactList($response[$key]);
            }
        }
        throw new NetSapiensException('invalid_contact_list_response');
    }

    private function hasProviderTag(string $tagList, string $expectedTag): bool
    {
        $tags = preg_split('/\s*[,;|]+\s*/u', trim($tagList), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($tags as $tag) {
            if (strcasecmp(trim($tag), $expectedTag) === 0) {
                return true;
            }
        }
        return false;
    }

    private function withoutProviderTag(string $tagList, string $excludedTag): string
    {
        $tags = preg_split('/\s*[,;|]+\s*/u', trim($tagList), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tags = array_values(array_filter(
            $tags,
            static fn (string $tag): bool => strcasecmp(trim($tag), $excludedTag) !== 0
        ));
        return implode(', ', $tags);
    }

    /** @param array<string|int, mixed> $item @return array{contact_id:string,data:array<string,string>} */
    private function parseSyncedContact(array $item, string $scope, int $rowNumber): array
    {
        try {
            return $this->parseProviderContact($item);
        } catch (NetSapiensException $exception) {
            if ($exception->errorCode !== 'invalid_contact_identifier') {
                throw $exception;
            }
            throw new NetSapiensException(
                'invalid_contact_identifier_' . $scope . '_row_' . $rowNumber,
                $exception->httpStatus,
                $exception->retryable,
                $this->contactIdentifierDiagnostic($item)
            );
        }
    }

    /** @param array<string|int, mixed> $item */
    private function contactIdentifierDiagnostic(array $item): string
    {
        $idStates = [];
        foreach (['unique-id', 'unique_id', 'id'] as $key) {
            if (!array_key_exists($key, $item)) {
                $idStates[] = $key . '=absent';
                continue;
            }
            $value = $item[$key];
            $type = match (true) {
                is_string($value) => 'string',
                is_int($value) || is_float($value) => 'number',
                is_bool($value) => 'boolean',
                is_null($value) => 'null',
                is_array($value) => 'array',
                is_object($value) => 'object',
                default => 'unknown',
            };
            $length = is_string($value) ? strlen($value)
                : (is_int($value) || is_float($value) ? strlen((string) $value) : null);
            $idStates[] = $key . '=' . $type . ($length === null ? '' : ':' . $length);
        }
        $fieldNames = [];
        foreach (array_keys($item) as $key) {
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_.-]{1,48}$/D', $key) !== 1) {
                continue;
            }
            $fieldNames[] = $key;
            if (count($fieldNames) >= 24) {
                break;
            }
        }
        return 'id-fields[' . implode('; ', $idStates) . ']; fields['
            . ($fieldNames === [] ? 'none' : implode(', ', $fieldNames)) . ']';
    }

    /** @param array<string|int, mixed> $item @return array{contact_id:string,data:array<string,string>} */
    private function parseProviderContact(array $item): array
    {
        $id = $this->contactId($item);
        if ($id === '' || strlen($id) > 255) {
            throw new NetSapiensException('invalid_contact_identifier');
        }
        $data = [];
        foreach (self::FIELD_LIMITS as $field => $maximum) {
            $providerKey = match ($field) {
                'first_name' => 'name-first-name',
                'middle_name' => 'name-middle-name',
                'last_name' => 'name-last-name',
                'work_phone' => 'phonenumber-work',
                'cell_phone' => 'phonenumber-cell',
                'fax_phone' => 'phonenumber-fax',
                'home_phone' => 'phonenumber-home',
                default => $field,
            };
            if ($field === 'notes') {
                $data[$field] = '';
                continue;
            }
            $aliases = [$providerKey, str_replace('-', '_', $providerKey)];
            $value = '';
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $item) && (is_string($item[$alias]) || is_numeric($item[$alias]))) {
                    $value = (string) $item[$alias];
                    break;
                }
            }
            $value = trim($value);
            if (strlen($value) > $maximum) {
                $value = substr($value, 0, $maximum);
            }
            if (preg_match('//u', $value) !== 1) {
                $value = '';
            }
            $data[$field] = $value;
        }
        $created = $item['created-datetime'] ?? $item['created_datetime'] ?? '';
        if (is_string($created) || is_numeric($created)) {
            $data['created_datetime'] = substr((string) $created, 0, 64);
        } else {
            $data['created_datetime'] = '';
        }
        $data['tags'] = isset($item['tags']) && (is_string($item['tags']) || is_numeric($item['tags']))
            ? substr((string) $item['tags'], 0, self::FIELD_LIMITS['tags'])
            : '';
        return ['contact_id' => $id, 'data' => $data];
    }

    /** @param array<string|int, mixed> $item */
    private function contactId(array $item): string
    {
        foreach (['unique-id', 'unique_id', 'id'] as $key) {
            if (isset($item[$key]) && (is_string($item[$key]) || is_numeric($item[$key]))) {
                return trim((string) $item[$key]);
            }
        }
        return '';
    }

    /** @param array<string, string> $candidate @param array<string, string> $input */
    private function sameProviderFields(array $candidate, array $input): bool
    {
        foreach (['first_name', 'middle_name', 'last_name', 'email', 'company', 'work_phone', 'cell_phone', 'fax_phone', 'home_phone'] as $field) {
            if (trim((string) ($candidate[$field] ?? '')) !== trim((string) ($input[$field] ?? ''))) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, array{contact_id:string,data:array<string,string>}> $records */
    private function syncScope(?int $ownerId, string $domain, string $scope, array $records, string $now, bool $preserveNotes): int
    {
        $query = $ownerId === null
            ? $this->pdo->prepare('SELECT * FROM contacts_cache WHERE scope = :scope AND ns_domain = :domain AND owner_user_id IS NULL')
            : $this->pdo->prepare('SELECT * FROM contacts_cache WHERE scope = :scope AND ns_domain = :domain AND owner_user_id = :owner_id');
        $parameters = [':scope' => $scope, ':domain' => $domain];
        if ($ownerId !== null) {
            $parameters[':owner_id'] = $ownerId;
        }
        $query->execute($parameters);
        $existingRows = $query->fetchAll(PDO::FETCH_ASSOC);
        $existing = [];
        foreach (is_array($existingRows) ? $existingRows : [] as $row) {
            if (is_array($row)) {
                $existing[(string) $row['ns_contact_id']] = $row;
            }
        }
        $present = [];
        $write = $this->pdo->prepare(
            'INSERT INTO contacts_cache (
                owner_user_id, ns_contact_id, scope, ns_domain, full_name, phone_numbers,
                email_addresses, company, notes, tags, local_opt_status, synced_at,
                created_at, updated_at, provider_data_json
             ) VALUES (
                :owner_id, :contact_id, :scope, :domain, :full_name, :phone_numbers,
                :email_addresses, :company, :notes, :tags, :opt_status, :synced_at,
                :created_at, :updated_at, :provider_data_json
             )'
        );
        $update = $this->pdo->prepare(
            'UPDATE contacts_cache SET full_name = :full_name, phone_numbers = :phone_numbers,
                email_addresses = :email_addresses, company = :company, notes = :notes, tags = :tags,
                synced_at = :synced_at, updated_at = :updated_at, provider_data_json = :provider_data_json
             WHERE id = :id'
        );
        foreach ($records as $contactId => $record) {
            $contactId = (string) $contactId;
            $present[$contactId] = true;
            $data = $record['data'];
            $previous = $existing[$contactId] ?? null;
            $notes = $preserveNotes && is_array($previous) ? (string) ($previous['notes'] ?? '') : '';
            $data['notes'] = $notes;
            $args = [
                ':owner_id' => $ownerId,
                ':contact_id' => $contactId,
                ':scope' => $scope,
                ':domain' => $domain,
                ':full_name' => $this->fullName($data),
                ':phone_numbers' => $this->json(['work' => $data['work_phone'], 'cell' => $data['cell_phone'], 'fax' => $data['fax_phone'], 'home' => $data['home_phone']]),
                ':email_addresses' => $this->json($data['email'] === '' ? [] : [$data['email']]),
                ':company' => $data['company'],
                ':notes' => $notes,
                ':tags' => $data['tags'],
                ':synced_at' => $now,
                ':updated_at' => $now,
                ':provider_data_json' => $this->json($data),
            ];
            if (is_array($previous)) {
                $updateArgs = $args;
                unset($updateArgs[':owner_id'], $updateArgs[':contact_id'], $updateArgs[':scope'], $updateArgs[':domain'], $updateArgs[':created_at'], $updateArgs[':opt_status']);
                $updateArgs[':id'] = (int) $previous['id'];
                $update->execute($updateArgs);
            } else {
                $args[':created_at'] = $now;
                $args[':opt_status'] = 'unknown';
                $write->execute($args);
            }
        }

        $removed = 0;
        $delete = $this->pdo->prepare('DELETE FROM contacts_cache WHERE id = :id');
        foreach ($existing as $contactId => $row) {
            if (isset($present[$contactId])) {
                continue;
            }
            $delete->execute([':id' => (int) $row['id']]);
            $removed += $delete->rowCount();
        }
        return $removed;
    }

    private function countForScope(?int $ownerId, string $domain, string $scope): int
    {
        $sql = 'SELECT COUNT(*) FROM contacts_cache WHERE scope = :scope AND ns_domain = :domain';
        $parameters = [':scope' => $scope, ':domain' => $domain];
        if ($ownerId === null) {
            $sql .= ' AND owner_user_id IS NULL';
        } else {
            $sql .= ' AND owner_user_id = :owner_id';
            $parameters[':owner_id'] = $ownerId;
        }
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);
        return (int) $query->fetchColumn();
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row): array
    {
        $data = [];
        $decoded = json_decode((string) ($row['provider_data_json'] ?? '{}'), true);
        if (is_array($decoded) && $decoded !== []) {
            foreach (self::FIELD_LIMITS as $field => $maximum) {
                $value = $decoded[$field] ?? '';
                $data[$field] = is_scalar($value) ? substr((string) $value, 0, $maximum) : '';
            }
            $created = $decoded['created_datetime'] ?? '';
            $data['created_datetime'] = is_scalar($created) ? substr((string) $created, 0, 64) : '';
        } else {
            $phones = json_decode((string) ($row['phone_numbers'] ?? ''), true);
            $emails = json_decode((string) ($row['email_addresses'] ?? ''), true);
            $name = trim((string) ($row['full_name'] ?? ''));
            $parts = $name === '' ? [] : preg_split('/\\s+/u', $name, 2);
            $data = [
                'first_name' => (string) ($parts[0] ?? ''),
                'middle_name' => '',
                'last_name' => (string) ($parts[1] ?? ''),
                'email' => is_array($emails) ? (string) ($emails[0] ?? '') : '',
                'company' => (string) ($row['company'] ?? ''),
                'work_phone' => is_array($phones) ? (string) ($phones['work'] ?? '') : '',
                'cell_phone' => is_array($phones) ? (string) ($phones['cell'] ?? '') : '',
                'fax_phone' => is_array($phones) ? (string) ($phones['fax'] ?? '') : '',
                'home_phone' => is_array($phones) ? (string) ($phones['home'] ?? '') : '',
                'notes' => (string) ($row['notes'] ?? ''),
                'tags' => (string) ($row['tags'] ?? ''),
                'created_datetime' => '',
            ];
        }
        $data['notes'] = (string) ($row['notes'] ?? $data['notes'] ?? '');
        $data['tags'] = (string) ($row['tags'] ?? $data['tags'] ?? '');
        return array_replace($row, [
            'id' => (int) $row['id'],
            'owner_user_id' => isset($row['owner_user_id']) ? (int) $row['owner_user_id'] : null,
            'ns_contact_id' => (string) ($row['ns_contact_id'] ?? ''),
            'scope' => (string) ($row['scope'] ?? ''),
            'ns_domain' => (string) ($row['ns_domain'] ?? ''),
            'full_name' => (string) ($row['full_name'] ?? ''),
            'data' => $data,
        ]);
    }

    /** @param array<string, mixed> $contact @return array{ns_user:string,ns_domain:string} */
    private function providerIdentityForContact(array $contact): array
    {
        $ownerId = filter_var($contact['owner_user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($ownerId === false || $ownerId < 1) {
            throw new HttpException(409, 'contact_provider_identity_missing', 'The NetSapiens identity for this contact is unavailable.');
        }
        $identity = $this->identityFor((int) $ownerId);
        if ($identity === null || $identity['ns_domain'] !== (string) $contact['ns_domain']) {
            throw new HttpException(409, 'contact_provider_identity_changed', 'The contact no longer matches its owner\'s linked NetSapiens identity.');
        }
        return $identity;
    }

    /** @param array<string, mixed> $contact */
    private function createdDatetime(array $contact): string
    {
        $data = is_array($contact['data'] ?? null) ? $contact['data'] : [];
        $created = trim((string) ($data['created_datetime'] ?? ''));
        return $created !== '' ? $created : (string) ($contact['created_at'] ?? '');
    }

    /** @param array<string, string> $data */
    private function updateCachedContact(int $contactId, array $data, ?string $syncedAt): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $this->pdo->prepare(
            'UPDATE contacts_cache SET full_name = :full_name, phone_numbers = :phone_numbers,
                email_addresses = :email_addresses, company = :company, notes = :notes, tags = :tags,
                provider_data_json = :provider_data_json, synced_at = :synced_at, updated_at = :updated_at
             WHERE id = :contact_id'
        );
        $update->execute([
            ':full_name' => $this->fullName($data),
            ':phone_numbers' => $this->json(['work' => $data['work_phone'], 'cell' => $data['cell_phone'], 'fax' => $data['fax_phone'], 'home' => $data['home_phone']]),
            ':email_addresses' => $this->json($data['email'] === '' ? [] : [$data['email']]),
            ':company' => $data['company'],
            ':notes' => $data['notes'],
            ':tags' => $data['tags'],
            ':provider_data_json' => $this->json($data),
            ':synced_at' => $syncedAt,
            ':updated_at' => $now,
            ':contact_id' => $contactId,
        ]);
    }

    /** @param list<int> $contactIds @return array<int, array{ids:list<int>,names:list<string>}> */
    private function groupMemberships(int $ownerId, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $parameters = [':owner_id' => $ownerId];
        $placeholders = [];
        foreach (array_values(array_unique($contactIds)) as $index => $id) {
            $key = ':contact_' . $index;
            $placeholders[] = $key;
            $parameters[$key] = $id;
        }
        $query = $this->pdo->prepare(
            'SELECT m.contact_id, g.id AS group_id, g.name
             FROM contact_group_members m JOIN contact_groups g ON g.id = m.group_id
             WHERE g.owner_user_id = :owner_id AND m.contact_id IN (' . implode(', ', $placeholders) . ')
             ORDER BY g.name COLLATE NOCASE'
        );
        $query->execute($parameters);
        $map = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['contact_id'];
            $map[$id] ??= ['ids' => [], 'names' => []];
            $map[$id]['ids'][] = (int) $row['group_id'];
            $map[$id]['names'][] = (string) $row['name'];
        }
        return $map;
    }

    /** @param array<string, string> $data @return list<string> */
    private function duplicateKeys(array $data): array
    {
        $keys = [];
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $keys[] = 'email:' . $email;
        }
        foreach (['work_phone', 'cell_phone', 'fax_phone', 'home_phone'] as $field) {
            $digits = preg_replace('/\\D+/', '', (string) ($data[$field] ?? ''));
            if (is_string($digits) && strlen($digits) >= 7) {
                $keys[] = 'phone:' . $digits;
            }
        }
        return array_values(array_unique($keys));
    }

    /** @param array<string, string> $target @param array<string, string> $source @return array<string, string> */
    private function mergeData(array $target, array $source): array
    {
        $merged = $target;
        foreach (['first_name', 'middle_name', 'last_name', 'email', 'company', 'work_phone', 'cell_phone', 'fax_phone', 'home_phone'] as $field) {
            if (($merged[$field] ?? '') === '' && ($source[$field] ?? '') !== '') {
                $merged[$field] = $source[$field];
            }
        }
        $notes = array_values(array_filter([
            trim((string) ($target['notes'] ?? '')),
            trim((string) ($source['notes'] ?? '')),
        ], static fn (string $value): bool => $value !== ''));
        $notes = array_values(array_unique($notes));
        $merged['notes'] = substr(implode("\n\n", $notes), 0, self::FIELD_LIMITS['notes']);
        $tags = [];
        foreach ([$target['tags'] ?? '', $source['tags'] ?? ''] as $tagString) {
            foreach (preg_split('/[,;]+/', (string) $tagString) ?: [] as $tag) {
                $tag = trim($tag);
                if ($tag !== '' && !in_array($tag, $tags, true)) {
                    $tags[] = $tag;
                }
            }
        }
        $merged['tags'] = substr(implode(', ', $tags), 0, self::FIELD_LIMITS['tags']);
        $merged['created_datetime'] = (string) ($target['created_datetime'] ?? '');
        return $merged;
    }

    /** @param array<string, string> $data */
    private function fullName(array $data): string
    {
        $name = trim(implode(' ', array_filter([
            trim((string) ($data['first_name'] ?? '')),
            trim((string) ($data['middle_name'] ?? '')),
            trim((string) ($data['last_name'] ?? '')),
        ], static fn (string $part): bool => $part !== '')));
        if ($name === '') {
            $name = trim((string) ($data['company'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string) ($data['email'] ?? ''));
        }
        if ($name === '') {
            foreach (['work_phone', 'cell_phone', 'home_phone', 'fax_phone'] as $field) {
                if (($data[$field] ?? '') !== '') {
                    $name = (string) $data[$field];
                    break;
                }
            }
        }
        return substr($name, 0, 512);
    }

    /** @param array<mixed> $value */
    private function json(array $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encoded)) {
            throw new HttpException(500, 'contact_encoding_failed', 'The contact could not be saved.');
        }
        return $encoded;
    }

    private function safeCsvCell(string $value): string
    {
        if (preg_match('/^[\\x00-\\x20]*[=+\\-@]/u', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }

    private function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes'], true);
    }
}
