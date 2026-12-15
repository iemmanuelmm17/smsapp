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
    <div class="eyebrow">Phase 4 · Messaging</div>
    <h2>Send with consent and delivery controls</h2>
    <p>Compose SMS or MMS, send to a consent-checked group, schedule messages, manage quiet hours, record recipient preferences, and pause or resume campaigns. Provider writes run from the idempotent Windows worker rather than a browser request.</p>
    <div class="button-row">
        <a class="button button-primary" href="<?= e(app_url('/app/outbound')) ?>">Compose or manage campaigns</a>
        <a class="button button-secondary" href="<?= e(app_url('/app/inbox')) ?>">Open inbox</a>
    </div>
</section>
<section class="panel">
    <div class="eyebrow">Provider sync</div>
    <h2>Session and message synchronization</h2>
    <p>Manage user-scoped NetSapiens webhook subscriptions, inspect the local session/message cache, and run a bounded reconciliation when webhook delivery is missed.</p>
    <div class="button-row"><a class="button button-secondary" href="<?= e(app_url('/app/messages')) ?>">Open synchronization settings</a></div>
</section>
