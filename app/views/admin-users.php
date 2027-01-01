<?php
$managedUsers = is_array($users ?? null) ? $users : [];
$registeredNumbers = is_array($smsNumbers ?? null) ? $smsNumbers : [];
$accountsWithProviderLinks = count(array_filter($managedUsers, static fn (array $account): bool => (string) ($account['ns_user'] ?? '') !== '' && (string) ($account['ns_domain'] ?? '') !== ''));
$activeAccounts = count(array_filter($managedUsers, static fn (array $account): bool => (string) ($account['status'] ?? '') === 'active'));
$activeNumbers = count(array_filter($registeredNumbers, static fn (array $number): bool => (int) ($number['active'] ?? 0) === 1));
$linkedAccounts = is_array($linkedUsers ?? null) ? $linkedUsers : [];
$userErrors = is_array($userErrors ?? null) ? $userErrors : [];
$userFormValues = is_array($userFormValues ?? null) ? $userFormValues : [];
$senderFilters = is_array($senderFilters ?? null) ? $senderFilters : [];
$senderExportQuery = http_build_query(array_filter($senderFilters, static fn ($value): bool => is_string($value) && $value !== ''), '', '&', PHP_QUERY_RFC3986);
$senderExportUrl = app_url('/admin/sms-numbers/export' . ($senderExportQuery !== '' ? '?' . $senderExportQuery : ''));

$activeTab = in_array($activeTab ?? '', ['users', 'senders', 'create', 'register', 'shared-review'], true) ? $activeTab : 'users';
$sharedAccessReview = is_array($sharedAccessReview ?? null) ? $sharedAccessReview : [];
$reviewMemberships = is_array($sharedAccessReview['memberships'] ?? null) ? $sharedAccessReview['memberships'] : [];
$reviewAssignments = is_array($sharedAccessReview['assignments'] ?? null) ? $sharedAccessReview['assignments'] : [];
$reviewCursors = is_array($reviewCursors ?? null) ? $reviewCursors : [];
$reviewSearch = is_string($reviewSearch ?? null) ? $reviewSearch : '';
$reviewFilter = ($reviewFilter ?? 'all') === 'review' ? 'review' : 'all';
$reviewUrl = static function (?string $membership, ?string $assignment, string $fragment) use ($reviewSearch, $reviewFilter): string {
    $params = ['tab' => 'shared-review'];
    if ($reviewSearch !== '') $params['review_search'] = $reviewSearch;
    if ($reviewFilter !== 'all') $params['review_filter'] = $reviewFilter;
    if ($membership !== null && $membership !== '') $params['membership_after'] = $membership;
    if ($assignment !== null && $assignment !== '') $params['assignment_after'] = $assignment;
    return app_url('/admin/users?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '#' . $fragment);
};
$reactivateNumber = null;
foreach ($registeredNumbers as $number) {
    if ((int) ($number['id'] ?? 0) === (int) ($reactivateNumberId ?? 0)) {
        $reactivateNumber = $number;
        break;
    }
}
$formatSender = static function (string $number): string {
    if (preg_match('/^1?([0-9]{3})([0-9]{3})([0-9]{4})$/D', $number, $m)) {
        return '+1 (' . $m[1] . ') ' . $m[2] . '-' . $m[3];
    }
    return $number;
};
?>
<div class="user-admin-page">
    <section class="user-admin-hero" aria-labelledby="user-admin-title">
        <div class="user-admin-hero-copy">
            <div class="eyebrow"><span class="user-admin-hero-dot" aria-hidden="true"></span>Super Admin · Access management</div>
            <h1 id="user-admin-title">Users and sender access.</h1>
            <p class="muted">Manage workspace accounts, NetSapiens identities, and provider-authorized sender numbers from one place.</p>

        </div>
        <aside class="user-admin-hero-card" aria-label="Account and access overview">
            <div class="user-admin-hero-card-heading"><span>Account directory</span><strong><?= count($managedUsers) ?> total</strong></div>
            <div class="user-admin-hero-card-row"><span>Active accounts</span><strong><?= $activeAccounts ?></strong></div>
            <div class="user-admin-hero-card-row"><span>Provider-linked</span><strong><?= $accountsWithProviderLinks ?></strong></div>
            <div class="user-admin-hero-card-row"><span>Active sender numbers</span><strong><?= $activeNumbers ?></strong></div>
            <a href="<?= e(app_url('/admin/users')) ?>">Review user accounts <span aria-hidden="true">→</span></a>
        </aside>
    </section>

    <nav class="user-admin-section-nav" aria-label="User management sections">
        <a href="<?= e(app_url('/admin/users')) ?>"<?= $activeTab === 'users' || $activeTab === 'create' ? ' aria-current="page"' : '' ?>>User accounts</a>
        <a href="<?= e(app_url('/admin/users?tab=senders')) ?>"<?= in_array($activeTab, ['senders', 'register'], true) ? ' aria-current="page"' : '' ?>>Sender numbers</a>
        <a href="<?= e(app_url('/admin/users?tab=shared-review')) ?>"<?= $activeTab === 'shared-review' ? ' aria-current="page"' : '' ?>>Shared access review</a>
    </nav>

    <?php if ($userErrors !== []): ?>
        <div class="notice notice-error user-admin-errors" role="alert" aria-labelledby="user-admin-error-heading">
            <strong id="user-admin-error-heading">Action was not completed</strong>
            <p>Review the details below and try again.</p>
            <ul><?php foreach ($userErrors as $error): ?><li><?= e((string) $error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <?php if ($activeTab === 'shared-review'): ?>
    <section class="panel user-admin-section" aria-labelledby="shared-review-heading">
        <div class="panel-heading user-admin-panel-heading"><div><div class="eyebrow">Read-only preparation</div><h2 id="shared-review-heading">Shared access review</h2></div></div>
        <div class="notice notice-info">Shared inbox access is not enabled. These are stored membership and assignment records, not proof of provider authorization or current inbox access. No changes can be made here.</div>
        <form action="<?= e(app_url('/admin/users')) ?>" method="get" class="user-admin-sender-search" role="search" aria-label="Search shared access records">
            <input type="hidden" name="tab" value="shared-review">
            <div class="field"><label for="shared-review-search">Search records</label><input type="search" id="shared-review-search" name="review_search" maxlength="128" value="<?= e($reviewSearch) ?>" placeholder="Username, identity, number, or label"></div>
            <div class="field"><label for="shared-review-filter">Record filter</label><select id="shared-review-filter" name="review_filter"><option value="all"<?= $reviewFilter === 'all' ? ' selected' : '' ?>>All records</option><option value="review"<?= $reviewFilter === 'review' ? ' selected' : '' ?>>Records to review</option></select></div>
            <div class="button-row"><button class="button button-secondary button-small" type="submit">Apply</button><a class="button button-quiet button-small" href="<?= e(app_url('/admin/users?tab=shared-review')) ?>">Clear</a></div>
        </form>
        <p class="user-admin-section-intro">Search matches username and identity fields in both lists; number and label match assignments only. Search is literal, uses ASCII case folding, and appears in the page URL. Clear the search to see missing-reference records.</p>
        <p class="user-admin-section-intro">Records to review include missing references, disabled accounts, additional memberships, inactive numbers and assignments without matching memberships. Conditions can overlap and may be intentional. No listed condition does not establish access or readiness; this is not an audit. Search can hide records.</p>
        <h3 id="review-memberships">Identity memberships</h3>
        <p class="user-admin-section-intro">Legacy-linked memberships mirror the current one-to-one link. Other memberships are preparation data and are not active shared inbox permissions.</p>
        <?php if ($reviewMemberships === []): ?><p>No membership records on this page.</p><?php else: ?>
        <div class="table-wrap user-admin-number-table-wrap"><table class="data-table report-data-table user-admin-number-table">
            <thead><tr><th scope="col">Account</th><th scope="col">Identity</th><th scope="col">Record</th><th scope="col">Review conditions</th></tr></thead><tbody>
            <?php foreach ($reviewMemberships as $membership): ?>
                <tr><td data-label="Account"><?= e((string) ($membership['username'] ?? ('Missing account #' . (int) $membership['user_id']))) ?><span class="user-admin-table-subtext"><?= e((string) ($membership['user_status'] ?? 'missing')) ?></span></td>
                    <td data-label="Identity"><?= $membership['ns_user'] !== null && $membership['ns_domain'] !== null ? e((string) $membership['ns_user'] . '@' . (string) $membership['ns_domain']) : e('Missing identity #' . (int) $membership['identity_id']) ?></td>
                    <td data-label="Record"><?= $membership['ns_user'] === null || $membership['ns_domain'] === null ? 'Identity unavailable' : ((int) $membership['legacy_linked'] === 1 ? 'Legacy-linked' : 'Additional membership') ?></td>
                    <td data-label="Review conditions"><?= e(($membership['review_reasons'] ?? []) === [] ? 'None of the listed conditions' : implode('; ', $membership['review_reasons'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div><?php endif; ?>
        <div class="button-row" aria-label="Membership pages">
            <?php if (($reviewCursors['memberships'] ?? null) !== null): ?><a class="button button-quiet button-small" href="<?= e($reviewUrl(null, $reviewCursors['assignments'] ?? null, 'review-memberships')) ?>">First memberships</a><?php endif; ?>
            <?php if (($sharedAccessReview['memberships_next'] ?? null) !== null): ?><a class="button button-secondary button-small" href="<?= e($reviewUrl($sharedAccessReview['memberships_next'], $reviewCursors['assignments'] ?? null, 'review-memberships')) ?>">Next memberships</a><?php endif; ?>
        </div>
        <h3 id="review-assignments">Number assignments</h3>
        <p class="user-admin-section-intro">A matching membership does not establish effective access. Inactive numbers and accounts are included.</p>
        <?php if ($reviewAssignments === []): ?><p>No assignment records on this page.</p><?php else: ?>
        <div class="table-wrap user-admin-number-table-wrap"><table class="data-table report-data-table user-admin-number-table">
            <thead><tr><th scope="col">Account</th><th scope="col">Number</th><th scope="col">Provider identity</th><th scope="col">Membership record</th><th scope="col">Review conditions</th></tr></thead><tbody>
            <?php foreach ($reviewAssignments as $assignment): ?>
                <tr><td data-label="Account"><?= e((string) ($assignment['username'] ?? ('Missing account #' . (int) $assignment['user_id']))) ?><span class="user-admin-table-subtext"><?= e((string) ($assignment['user_status'] ?? 'missing')) ?></span></td>
                    <td data-label="Number"><?= $assignment['ns_number'] !== null ? e($formatSender((string) $assignment['ns_number'])) : e('Missing number #' . (int) $assignment['sms_number_id']) ?><span class="user-admin-table-subtext"><?= $assignment['active'] === null ? 'missing' : ((int) $assignment['active'] === 1 ? 'active' : 'inactive') ?></span></td>
                    <td data-label="Provider identity"><?= $assignment['owner_ns_user'] !== null && $assignment['ns_domain'] !== null ? e((string) $assignment['owner_ns_user'] . '@' . (string) $assignment['ns_domain']) : 'Unavailable' ?></td>
                    <td data-label="Membership record"><?= (int) $assignment['membership_found'] === 1 ? 'Present' : 'Missing' ?></td>
                    <td data-label="Review conditions"><?= e(($assignment['review_reasons'] ?? []) === [] ? 'None of the listed conditions' : implode('; ', $assignment['review_reasons'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div><?php endif; ?>
        <div class="button-row" aria-label="Assignment pages">
            <?php if (($reviewCursors['assignments'] ?? null) !== null): ?><a class="button button-quiet button-small" href="<?= e($reviewUrl($reviewCursors['memberships'] ?? null, null, 'review-assignments')) ?>">First assignments</a><?php endif; ?>
            <?php if (($sharedAccessReview['assignments_next'] ?? null) !== null): ?><a class="button button-secondary button-small" href="<?= e($reviewUrl($reviewCursors['memberships'] ?? null, $sharedAccessReview['assignments_next'], 'review-assignments')) ?>">Next assignments</a><?php endif; ?>
        </div>
        <p class="user-admin-section-intro">Each list shows up to 200 records per page. Changes between pages may affect results; this is not an access audit.</p>
    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'users'): ?>
    <section class="panel user-admin-section" id="managed-users" aria-labelledby="managed-users-heading">
        <div class="panel-heading user-admin-panel-heading">
            <div><div class="eyebrow">Workspace accounts</div><h2 id="managed-users-heading">Current users</h2></div>
            <div class="user-admin-header-actions"><span class="user-admin-count-pill"><?= count($managedUsers) ?> accounts</span><a class="button button-primary button-small" href="<?= e(app_url('/admin/users?tab=create')) ?>">+ Create account</a></div>
        </div>
        <?php if ($managedUsers === []): ?>
            <div class="user-admin-empty" role="status"><strong>No user accounts are available.</strong><p>Create an account to begin assigning workspace access.</p></div>
        <?php else: ?>
            <div class="field user-admin-search"><label for="user-directory-search">Search accounts</label><input type="search" id="user-directory-search" placeholder="Search username, email, role, or provider" data-user-search></div>
            <p class="user-admin-search-empty" data-user-search-empty hidden>No matching accounts.</p>
            <div class="user-admin-directory">
                <?php foreach ($managedUsers as $managedUser): ?>
                    <?php
                    $managedUserId = (int) ($managedUser['id'] ?? 0);
                    $managedUsername = (string) ($managedUser['username'] ?? 'Unknown account');
                    $managedStatus = (string) ($managedUser['status'] ?? 'unknown');
                    $managedRole = (string) ($managedUser['role'] ?? 'user');
                    $providerUser = (string) ($managedUser['ns_user'] ?? '');
                    $providerDomain = (string) ($managedUser['ns_domain'] ?? '');
                    $isProviderLinked = $providerUser !== '' && $providerDomain !== '';
                    $isCurrentAccount = $managedUserId > 0 && $managedUserId === (int) ($currentUser['id'] ?? 0);
                    $userInitial = strtoupper(substr($managedUsername, 0, 1));
                    ?>
                    <details class="user-admin-account-card" data-user-row data-user-search-text="<?= e($managedUsername . ' ' . (string) ($managedUser['email'] ?? '') . ' ' . $managedRole . ' ' . $providerUser . '@' . $providerDomain) ?>">
                        <summary class="user-admin-account-summary">
                            <span class="user-admin-avatar" aria-hidden="true"><?= e($userInitial !== '' ? $userInitial : 'U') ?></span>
                            <span class="user-admin-summary-identity"><strong><?= e($managedUsername) ?><?= $isCurrentAccount ? ' (you)' : '' ?></strong><small><?= e((string) ($managedUser['email'] ?? '')) ?></small></span>
                            <span class="user-admin-role-badge"><?= e(str_replace('_', ' ', $managedRole)) ?></span>
                            <span class="user-admin-status-badge is-<?= e($managedStatus) ?>"><span aria-hidden="true"></span><?= e($managedStatus) ?></span>
                            <span class="user-admin-summary-provider"><?= $isProviderLinked ? e($providerUser . '@' . $providerDomain) : 'Not linked' ?></span>
                            <span class="user-admin-manage-label">Manage <span aria-hidden="true">⌄</span></span>
                        </summary>
                        <div class="user-admin-account-controls">
                            <section class="user-admin-control-group" aria-labelledby="access-<?= $managedUserId ?>-heading">
                                <div class="user-admin-control-heading"><span class="user-admin-control-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 6v5c0 5-3.4 8.2-8 10-4.6-1.8-8-5-8-10V6l8-3Z"/><path d="m9 12 2 2 4-4"/></svg></span><div><h4 id="access-<?= $managedUserId ?>-heading">Account access</h4><p>Role and sign-in status</p></div></div>
                                <form action="<?= e(app_url('/admin/users/' . $managedUserId . '/role')) ?>" method="post" class="user-admin-setting-form">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <div class="field"><label for="role_<?= $managedUserId ?>">Workspace role</label><select id="role_<?= $managedUserId ?>" name="role">
                                        <option value="super_admin" <?= $managedRole === 'super_admin' ? 'selected' : '' ?>>Super Admin</option>
                                        <option value="admin" <?= $managedRole === 'admin' ? 'selected' : '' ?>>Admin</option>
                                        <option value="user" <?= $managedRole === 'user' ? 'selected' : '' ?>>User</option>
                                    </select></div>
                                    <button class="button button-small button-secondary" type="submit">Update role</button>
                                </form>
                                <form action="<?= e(app_url('/admin/users/' . $managedUserId . '/status')) ?>" method="post" class="user-admin-setting-form">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <div class="field"><label for="status_<?= $managedUserId ?>">Account status</label><select id="status_<?= $managedUserId ?>" name="status" aria-label="Set status for <?= e($managedUsername) ?>">
                                        <option value="active" <?= $managedStatus === 'active' ? 'selected' : '' ?>>Active</option>
                                        <option value="disabled" <?= $managedStatus === 'disabled' ? 'selected' : '' ?>>Disabled</option>
                                    </select></div>
                                    <button class="button button-small button-secondary" type="submit">Save status</button>
                                </form>
                                <p class="user-admin-control-help">Role and status changes invalidate that account’s existing sessions.</p>
                            </section>

                            <section class="user-admin-control-group" aria-labelledby="provider-<?= $managedUserId ?>-heading">
                                <div class="user-admin-control-heading"><span class="user-admin-control-icon is-teal" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="12" r="3.5"/><circle cx="16.5" cy="12" r="3.5"/><path d="M11 12h2M7.5 8.5v7M16.5 8.5v7"/></svg></span><div><h4 id="provider-<?= $managedUserId ?>-heading">NetSapiens identity</h4><p><?= $isProviderLinked ? 'Linked provider account' : 'No provider account linked' ?></p></div></div>
                                <?php if ($isProviderLinked): ?><div class="user-admin-provider-current"><span>Current link</span><strong><?= e($providerUser) ?><span aria-hidden="true">@</span><?= e($providerDomain) ?></strong></div><?php else: ?><div class="user-admin-provider-current is-unlinked"><span>Provider link</span><strong>Not linked</strong></div><?php endif; ?>
                                <form action="<?= e(app_url('/admin/users/' . $managedUserId . '/netsapiens')) ?>" method="post" class="user-admin-provider-form">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <div class="field"><label for="ns_user_<?= $managedUserId ?>">NetSapiens username</label><input id="ns_user_<?= $managedUserId ?>" name="ns_user" maxlength="255" placeholder="Provider username" value="<?= e($providerUser) ?>"></div>
                                    <div class="field"><label for="ns_domain_<?= $managedUserId ?>">NetSapiens domain</label><input id="ns_domain_<?= $managedUserId ?>" name="ns_domain" maxlength="255" placeholder="domain.example" value="<?= e($providerDomain) ?>"></div>
                                    <div class="field"><label for="ns_timezone_<?= $managedUserId ?>">Provider timezone</label><input id="ns_timezone_<?= $managedUserId ?>" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" placeholder="IANA timezone" value="<?= e((string) ($managedUser['ns_timezone'] ?? $managedUser['timezone'] ?? 'UTC')) ?>"></div>
                                    <button class="button button-small button-secondary" type="submit">Save provider link</button>
                                </form>
                                <p class="user-admin-control-help">Enter both username and domain to link. Leave both blank to unlink.</p>
                            </section>

                            <section class="user-admin-control-group user-admin-security-group" aria-labelledby="security-<?= $managedUserId ?>-heading">
                                <div class="user-admin-control-heading"><span class="user-admin-control-icon is-violet" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg></span><div><h4 id="security-<?= $managedUserId ?>-heading">Account security</h4><p>Password and active sessions</p></div></div>
                                <p class="user-admin-security-note">A password reset immediately invalidates existing sessions for this account.</p>
                                <details class="user-admin-password-details">
                                    <summary><span>Reset password</span><span class="user-admin-disclosure-icon" aria-hidden="true">+</span></summary>
                                    <form action="<?= e(app_url('/admin/users/' . $managedUserId . '/password')) ?>" method="post" class="user-admin-password-form">
                                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                        <div class="field"><label for="pw_<?= $managedUserId ?>">New password</label><input id="pw_<?= $managedUserId ?>" name="password" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required><span class="field-help">Use at least 14 characters.</span></div>
                                        <div class="field"><label for="pw2_<?= $managedUserId ?>">Confirm new password</label><input id="pw2_<?= $managedUserId ?>" name="password_confirmation" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required></div>
                                        <button class="button button-small button-secondary" type="submit">Reset password</button>
                                    </form>
                                </details>
                            </section>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php endif; ?>
    <?php if ($activeTab === 'senders'): ?>
    <section class="panel user-admin-section" id="sender-numbers" aria-labelledby="sender-numbers-heading">
        <div class="panel-heading user-admin-panel-heading">
            <div><div class="eyebrow">Outbound access</div><h2 id="sender-numbers-heading">Sender numbers</h2></div>
            <div class="user-admin-header-actions"><span class="user-admin-count-pill"><?= $activeNumbers ?> active · <?= count($registeredNumbers) ?> shown</span><a class="button button-primary button-small" href="<?= e(app_url('/admin/users?tab=register')) ?>">+ Register / assign number</a></div>
        </div>
        <p class="user-admin-section-intro">Register only numbers provisioned for the selected NetSapiens user and domain. SMSApp does not discover or provision provider numbers. Only matching active assignments are available to senders.</p>
        <form action="<?= e(app_url('/admin/users')) ?>" method="get" class="user-admin-sender-search" role="search" aria-label="Search sender numbers">
            <input type="hidden" name="tab" value="senders">
            <div class="field"><label for="sender-search">Search sender numbers</label><input type="search" id="sender-search" name="q" maxlength="128" value="<?= e((string) ($senderFilters['q'] ?? '')) ?>" placeholder="Number, label, identity, user, or status"></div>
            <div class="button-row"><button class="button button-secondary button-small" type="submit">Search</button><a class="button button-quiet button-small" href="<?= e(app_url('/admin/users?tab=senders')) ?>">Clear</a></div>
        </form>
        <details class="user-admin-register-panel user-admin-csv-panel">
            <summary class="user-admin-register-toggle">Import / export CSV</summary>
            <div class="user-admin-csv-content">
                <p class="user-admin-inline-help">Import up to 1,000 provider-authorized numbers (1 MB). Required columns: <code>number</code>, <code>username</code>; optional: <code>label</code>, <code>ns_user</code>, <code>ns_domain</code>, <code>status</code> (active or inactive). The username must already be linked. All rows succeed together or none are saved.</p>
                <p class="user-admin-inline-help">Imports cannot transfer an existing number to another identity or change its status. Use the individual actions instead. Unassigned export rows need a linked username before import. Spreadsheet-safe exports may prefix formula-like text with an apostrophe.</p>
                <form action="<?= e(app_url('/admin/sms-numbers/import')) ?>" method="post" enctype="multipart/form-data" class="user-admin-csv-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <div class="field"><label for="sender-csv">CSV file</label><input id="sender-csv" name="sender_csv" type="file" accept=".csv,text/csv" required></div>
                    <button class="button button-primary button-small" type="submit">Import CSV</button>
                    <a class="button button-secondary button-small" href="<?= e(app_url('/assets/sender-numbers-template.csv')) ?>" download>Download template</a>
                    <a class="button button-secondary button-small" href="<?= e($senderExportUrl) ?>">Export <?= $senderExportQuery !== '' ? 'filtered ' : '' ?>CSV</a>
                </form>
            </div>
        </details>
        <?php if ($registeredNumbers === []): ?>
            <div class="user-admin-empty" role="status"><strong>No sender numbers match this view.</strong><p>Clear filters or register a provider-authorized number after linking a local account to its NetSapiens identity.</p></div>
        <?php else: ?>
            <div class="table-wrap user-admin-number-table-wrap"><table class="data-table report-data-table user-admin-number-table">
                <thead><tr><th scope="col">Sender number</th><th scope="col">NetSapiens identity</th><th scope="col">Assigned accounts</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                <tbody><?php foreach ($registeredNumbers as $smsNumber): ?>
                    <?php $numberIsActive = (int) ($smsNumber['active'] ?? 0) === 1; $smsNumberId = (int) ($smsNumber['id'] ?? 0); ?>
                    <tr>
                        <td data-label="Sender number"><strong><?= e($formatSender((string) ($smsNumber['ns_number'] ?? ''))) ?></strong><?php if (trim((string) ($smsNumber['label'] ?? '')) !== '' && trim((string) $smsNumber['label']) !== (string) ($smsNumber['ns_number'] ?? '')): ?><span class="user-admin-table-subtext"><?= e((string) $smsNumber['label']) ?></span><?php endif; ?></td>
                        <td data-label="NetSapiens identity"><?= e((string) ($smsNumber['owner_ns_user'] ?? '')) ?><span aria-hidden="true">@</span><?= e((string) ($smsNumber['ns_domain'] ?? '')) ?></td>
                        <td data-label="Assigned accounts"><?= e((string) (($smsNumber['assigned_users'] ?? '') !== '' ? $smsNumber['assigned_users'] : 'None')) ?></td>
                        <td data-label="Status"><span class="user-admin-status-badge is-<?= $numberIsActive ? 'active' : 'disabled' ?>"><span aria-hidden="true"></span><?= $numberIsActive ? 'Active' : 'Inactive' ?></span></td>
                        <td data-label="Action"><?php if ($numberIsActive): ?>
                            <a class="button button-small button-secondary" href="<?= e(app_url('/admin/users?tab=register&reactivate=' . $smsNumberId . '#register-number')) ?>">Edit / reassign</a>
                            <form action="<?= e(app_url('/admin/sms-numbers/' . $smsNumberId . '/deactivate')) ?>" method="post" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <button class="button button-small button-secondary" type="submit">Deactivate</button>
                            </form>
                        <?php else: ?><a class="button button-small button-secondary" href="<?= e(app_url('/admin/users?tab=register&reactivate=' . $smsNumberId . '#register-number')) ?>">Reactivate / assign</a><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>

    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'register'): ?>
    <section class="panel user-admin-section user-admin-create-section" id="register-number" aria-labelledby="register-number-heading">
        <div class="panel-heading user-admin-panel-heading"><div><div class="eyebrow">Outbound access</div><h2 id="register-number-heading"><?= $reactivateNumber !== null ? 'Edit or reassign sender number' : 'Register a sender number' ?></h2></div><a class="button button-quiet button-small" href="<?= e(app_url('/admin/users?tab=senders')) ?>">← Back to sender numbers</a></div>
            <div class="user-admin-register-heading"><span class="user-admin-control-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg></span><div><h3>Register a sender number</h3><p>Assign an existing provider number to a linked local account.</p></div></div>
            <form action="<?= e(app_url('/admin/sms-numbers')) ?>" method="post" class="form-stack user-admin-number-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <?php if ($linkedAccounts === []): ?>
                    <p class="user-admin-inline-help">Create or link an account to NetSapiens first. Once linked, it will appear here.</p>
                <?php else: ?>
                    <div class="field-grid user-admin-number-fields">
                        <div class="field"><label for="sms_number_user">Linked local account</label><select id="sms_number_user" name="user_id" required>
                            <option value="">Choose a linked account</option>
                            <?php foreach ($linkedAccounts as $linkedUser): ?><option value="<?= (int) $linkedUser['id'] ?>"><?= e((string) $linkedUser['username']) ?> · <?= e((string) $linkedUser['ns_user']) ?>@<?= e((string) $linkedUser['ns_domain']) ?></option><?php endforeach; ?>
                        </select></div>
                        <div class="field"><label for="sms_number_value">SMS sender number</label><input id="sms_number_value" name="ns_number" type="tel" maxlength="24" placeholder="15551234567" value="<?= e((string) ($reactivateNumber['ns_number'] ?? '')) ?>" required><span class="field-help">Enter the provider-authorized number as 7 to 15 digits.</span></div>
                        <div class="field"><label for="sms_number_label">Label <span class="user-admin-optional">Optional</span></label><input id="sms_number_label" name="label" maxlength="80" placeholder="Support line" value="<?= e((string) ($reactivateNumber['label'] ?? '')) ?>"></div>
                    </div>
                    <label class="user-admin-transfer-confirm"><input type="checkbox" name="confirm_transfer" value="1"> <span>Allow transfer from another NetSapiens identity. I have verified this number is authorized for the selected provider account.</span></label>
                    <p class="user-admin-inline-help">A transfer removes previous assignments. Their queued sends will fail the sender check; sends already in progress may still complete. SMSApp does not transfer or provision the number with your provider.</p>
                    <div class="button-row user-admin-form-actions"><button class="button button-primary" type="submit">Register and assign</button></div>
                <?php endif; ?>
            </form>
    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'create'): ?>
    <section class="panel user-admin-section user-admin-create-section" id="create-user" aria-labelledby="create-user-heading">
        <div class="panel-heading user-admin-panel-heading">
            <div><div class="eyebrow">New workspace access</div><h2 id="create-user-heading">Create a user account</h2></div>
            <a class="button button-quiet button-small" href="<?= e(app_url('/admin/users')) ?>">← Back to accounts</a>
        </div>
        <p class="user-admin-section-intro">Create sign-in credentials and choose a role. A NetSapiens link is optional and can also be added later.</p>
        <form action="<?= e(app_url('/admin/users')) ?>" method="post" class="form-stack user-admin-create-form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <fieldset>
                <legend>Account profile</legend>
                <div class="field-grid">
                    <div class="field"><label for="new_username">Username</label><input id="new_username" name="username" minlength="3" maxlength="64" pattern="[A-Za-z0-9._-]+" required autocomplete="username" value="<?= e((string) ($userFormValues['username'] ?? '')) ?>"><span class="field-help">3 to 64 letters, numbers, dots, underscores, or hyphens.</span></div>
                    <div class="field"><label for="new_email">Email</label><input id="new_email" name="email" type="email" maxlength="254" autocomplete="email" required value="<?= e((string) ($userFormValues['email'] ?? '')) ?>"></div>
                    <div class="field"><label for="new_role">Role</label><select id="new_role" name="role"><option value="user" <?= ($userFormValues['role'] ?? 'user') === 'user' ? 'selected' : '' ?>>User</option><option value="admin" <?= ($userFormValues['role'] ?? '') === 'admin' ? 'selected' : '' ?>>Admin</option><option value="super_admin" <?= ($userFormValues['role'] ?? '') === 'super_admin' ? 'selected' : '' ?>>Super Admin</option></select><span class="field-help">Choose the minimum access needed for this account.</span></div>
                    <div class="field"><label for="new_timezone">Timezone</label><input id="new_timezone" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" required value="<?= e((string) ($userFormValues['timezone'] ?? 'UTC')) ?>"><span class="field-help">Start typing to search available timezones.</span></div>
                </div>
            </fieldset>
            <fieldset>
                <legend>NetSapiens identity <span class="user-admin-optional">Optional</span></legend>
                <p class="user-admin-fieldset-copy">Provide both the provider username and domain to link this account now, or leave both blank and link later.</p>
                <div class="field-grid">
                    <div class="field"><label for="new_ns_user">NetSapiens username</label><input id="new_ns_user" name="ns_user" maxlength="255" autocomplete="off" value="<?= e((string) ($userFormValues['ns_user'] ?? '')) ?>"></div>
                    <div class="field"><label for="new_ns_domain">NetSapiens domain</label><input id="new_ns_domain" name="ns_domain" maxlength="255" autocomplete="off" value="<?= e((string) ($userFormValues['ns_domain'] ?? '')) ?>"></div>
                </div>
            </fieldset>
            <fieldset>
                <legend>Initial password</legend>
                <p class="user-admin-fieldset-copy">Passwords must contain at least 14 characters. For security, password values are not retained if account creation fails.</p>
                <div class="field-grid">
                    <div class="field"><label for="new_password">Password</label><input id="new_password" name="password" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required></div>
                    <div class="field"><label for="new_password_confirmation">Confirm password</label><input id="new_password_confirmation" name="password_confirmation" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required></div>
                </div>
                <p class="user-admin-password-feedback" data-password-feedback aria-live="polite" hidden><span data-password-length>○ At least 14 characters</span> <span data-password-match>○ Passwords match</span></p>
            </fieldset>
            <div class="button-row user-admin-form-actions"><button class="button button-primary" type="submit">Create account</button></div>
        </form>
    </section>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/partials/timezone-suggestions.php'; ?>
