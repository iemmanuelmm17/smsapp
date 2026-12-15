<section class="page-heading">
    <div><div class="eyebrow">Account</div><h1>Account overview</h1><p class="muted">Your access is active and managed by your organization's Super Admin.</p></div>
</section>
<section class="dashboard-grid account-overview">
    <article class="metric-card"><span class="metric-label">Signed-in user</span><strong><?= e($currentUser['username']) ?></strong><span class="metric-footnote"><?= e($currentUser['email']) ?></span></article>
    <article class="metric-card"><span class="metric-label">Access role</span><strong><?= e(str_replace('_', ' ', $currentUser['role'])) ?></strong><span class="metric-footnote">Role checks are enforced on the server.</span></article>
    <article class="metric-card"><span class="metric-label">NetSapiens link</span>
        <?php if ($nsLink !== null): ?><strong><?= e($nsLink['ns_user']) ?>@<?= e($nsLink['ns_domain']) ?></strong><span class="metric-footnote">Timezone: <?= e($nsLink['timezone']) ?></span>
        <?php else: ?><strong>Not linked</strong><span class="metric-footnote">Ask a Super Admin to configure your provider identity.</span><?php endif; ?>
    </article>
</section>
<section class="panel stage-panel">
    <div class="eyebrow">Phase 1 is active</div>
    <h2>Account security and provider setup</h2>
    <p>This release contains first-run installation, Argon2id authentication, role-based access, encrypted Super Admin configuration, and NetSapiens API authentication and connection checks. Inbox and messaging workflows are introduced in the later phases described in the project setup guide.</p>
</section>
