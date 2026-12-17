<?php
$subscriptions = is_array($subscriptions ?? null) ? $subscriptions : [];
$nsLink = is_array($nsLink ?? null) ? $nsLink : null;
$publicUrlConfigured = (bool) ($publicUrlConfigured ?? false);
$subscriptionByModel = [];
foreach ($subscriptions as $subscriptionRow) {
    if (is_array($subscriptionRow)) {
        $subscriptionByModel[(string) ($subscriptionRow['model'] ?? '')] = $subscriptionRow;
    }
}
$subscriptionModels = [
    'message' => 'Message events',
    'messagesession' => 'Session events',
];
$activeSubscriptionCount = count(array_filter(
    $subscriptions,
    static fn (array $subscription): bool => (string) ($subscription['status'] ?? '') === 'active'
));
$subscriptionCount = count($subscriptions);
?>
<div class="sync-page">
    <section class="sync-hero" aria-labelledby="sync-page-title">
        <div class="sync-hero-copy">
            <div class="eyebrow"><span class="sync-live-indicator" aria-hidden="true"></span>Provider integration · Sync</div>
            <h1 id="sync-page-title">Keep conversations in sync.</h1>
            <p class="muted">Manage user-scoped NetSapiens event subscriptions and refresh recent cached data when an event may have been missed.</p>
            <div class="sync-hero-actions">
                <?php if ($nsLink !== null): ?>
                    <form action="<?= e(app_url('/app/messages/reconcile')) ?>" method="post" class="inline-form">
                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                        <button class="button button-primary" type="submit">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 9a7 7 0 0 1 11.8-2L20 12M4 12l2.1 5a7 7 0 0 0 11.8-2"/></svg>
                            <span>Reconcile recent messages</span>
                        </button>
                    </form>
                <?php endif; ?>
                <a class="button button-quiet" href="<?= e(app_url('/app/inbox')) ?>">Browse Inbox</a>
            </div>
        </div>

        <aside class="sync-account-card" aria-label="Provider synchronization status">
            <div class="sync-account-topline">
                <span class="sync-account-kicker">Synchronization status</span>
                <span class="sync-identity-state <?= $nsLink !== null ? 'is-linked' : 'is-unlinked' ?>"><span aria-hidden="true"></span><?= $nsLink !== null ? 'Identity linked' : 'Not linked' ?></span>
            </div>
            <dl class="sync-account-details">
                <div class="sync-identity-detail"><dt>Provider identity</dt><dd><?= $nsLink !== null ? e((string) ($nsLink['ns_user'] ?? '')) . '@' . e((string) ($nsLink['ns_domain'] ?? '')) : 'Not configured' ?></dd></div>
                <div><dt>Webhook callback URL</dt><dd><?= $publicUrlConfigured ? 'Configured' : 'Needs configuration' ?></dd></div>
                <div><dt>Active subscriptions</dt><dd><?= $activeSubscriptionCount ?> <span>of <?= $subscriptionCount ?> configured</span></dd></div>
                <?php if ($nsLink !== null && ($nsLink['timezone'] ?? '') !== ''): ?><div><dt>Timezone</dt><dd><?= e((string) $nsLink['timezone']) ?></dd></div><?php endif; ?>
            </dl>
            <p class="sync-account-hint">Callback URLs contain a random secret path. The secret is stored encrypted and is never displayed here.</p>
        </aside>
    </section>

    <?php if ($nsLink === null): ?>
        <aside class="sync-alert sync-alert-warning" role="status">
            <span class="sync-alert-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 21 20H3L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span>
            <div><strong>NetSapiens identity not linked</strong><p>Ask a Super Admin to link your account to a provider user and domain before synchronizing messages or creating subscriptions.</p></div>
        </aside>
    <?php elseif (!$publicUrlConfigured): ?>
        <aside class="sync-alert sync-alert-warning" role="status">
            <span class="sync-alert-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 21 20H3L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span>
            <div><strong>Webhook callback URL is not configured</strong><p>A Super Admin must set the canonical public HTTP or HTTPS app URL before subscriptions can be created. <?php if (($currentUser['role'] ?? '') === 'super_admin'): ?>Set it under <a href="<?= e(app_url('/admin/config')) ?>">Configuration</a>.<?php else: ?>Please contact your Super Admin.<?php endif; ?> Include <code>/smsapp</code> when this app is mounted at that path.</p></div>
        </aside>
    <?php endif; ?>

    <?php if ($publicUrlInsecure ?? false): ?>
        <aside class="sync-alert sync-alert-warning" role="status">
            <div><strong>Webhook callback uses HTTP</strong><p>Webhook secrets and message data can be intercepted or altered in transit. Use HTTPS for production.</p></div>
        </aside>
    <?php endif; ?>

    <?php if ($nsLink !== null): ?>
        <nav class="sync-section-nav" aria-label="Synchronization workspace sections">
            <a href="#sync-subscriptions">Event subscriptions</a>
            <a href="#sync-reconciliation">Reconciliation limits</a>
            <a href="<?= e(app_url('/app/inbox')) ?>">Open Inbox <span aria-hidden="true">→</span></a>
        </nav>

        <section class="sync-subscriptions" id="sync-subscriptions" aria-labelledby="sync-subscriptions-heading">
            <div class="sync-section-heading">
                <div><div class="eyebrow">NetSapiens events</div><h2 id="sync-subscriptions-heading">Event subscriptions</h2></div>
                <p class="muted">One subscription per event model, scoped to your linked provider identity.</p>
            </div>
            <div class="sync-subscription-grid" aria-label="Event subscriptions">
                <?php foreach ($subscriptionModels as $model => $label): ?>
                    <?php $subscription = $subscriptionByModel[$model] ?? null; ?>
                    <article class="panel sync-subscription-card">
                        <div class="panel-heading sync-subscription-heading">
                            <div><div class="eyebrow">Event model</div><h3><?= e($label) ?></h3></div>
                            <?php if ($subscription !== null): ?>
                                <span class="status-pill status-<?= e((string) $subscription['status']) ?>"><?= e((string) $subscription['status']) ?></span>
                            <?php else: ?>
                                <span class="status-pill status-idle">Not created</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($subscription === null): ?>
                            <p class="sync-subscription-description">Create a subscription to receive <?= $model === 'message' ? 'SMS/MMS message and status' : 'session change, read, unread, and delete' ?> events.</p>
                            <form action="<?= e(app_url('/app/messages/subscriptions/' . $model . '/create')) ?>" method="post" class="sync-create-form">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <button class="button button-secondary" type="submit" <?= $publicUrlConfigured ? '' : 'disabled' ?>>Create subscription</button>
                            </form>
                        <?php else: ?>
                            <dl class="subscription-meta sync-subscription-meta">
                                <div><dt>Provider ID</dt><dd><?= e((string) ($subscription['external_id'] ?? '')) ?></dd></div>
                                <div><dt>Remote status</dt><dd><?= e((string) (($subscription['remote_status'] ?? '') ?: 'not verified')) ?></dd></div>
                                <div><dt>Posts / errors</dt><dd><?= e((string) ($subscription['remote_posts_count'] ?? 0)) ?> / <?= e((string) ($subscription['remote_error_count'] ?? 0)) ?></dd></div>
                                <div><dt>Expires</dt><dd><?= e((string) ($subscription['expires_at'] ?? 'Provider default')) ?></dd></div>
                                <div><dt>Last verified</dt><dd><?= e((string) ($subscription['last_verified_at'] ?? 'Never')) ?></dd></div>
                                <div><dt>Last reconciliation</dt><dd><?= e((string) ($subscription['last_reconciled_at'] ?? 'Never')) ?></dd></div>
                            </dl>
                            <div class="sync-subscription-actions">
                                <form action="<?= e(app_url('/app/messages/subscriptions/' . (int) $subscription['id'] . '/verify')) ?>" method="post">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <button class="button button-secondary button-small" type="submit">Verify</button>
                                </form>
                                <form action="<?= e(app_url('/app/messages/subscriptions/' . (int) $subscription['id'] . '/update')) ?>" method="post" class="form-stack subscription-update">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <label for="preferred-server-<?= (int) $subscription['id'] ?>">Preferred provider server</label>
                                    <input id="preferred-server-<?= (int) $subscription['id'] ?>" name="preferred_server" maxlength="255" value="<?= e((string) ($subscription['preferred_server'] ?? '')) ?>" placeholder="Optional hostname">
                                    <button class="button button-secondary button-small" type="submit">Update subscription</button>
                                </form>
                                <form action="<?= e(app_url('/app/messages/subscriptions/' . (int) $subscription['id'] . '/delete')) ?>" method="post">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <button class="button button-quiet button-small" type="submit">Delete subscription</button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <aside class="sync-reconciliation-note" id="sync-reconciliation" aria-labelledby="sync-reconciliation-heading">
        <span class="sync-reconciliation-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg></span>
        <div><strong id="sync-reconciliation-heading">Reconciliation is a bounded recovery tool</strong><p>Provider event delivery is periodic and may lag changes by several seconds. A reconciliation refreshes up to 25 recent sessions by default (or up to 100 when selected in the Inbox) and 100 messages per session; use it to recover missed events, not as a complete historical export.</p></div>
    </aside>
</div>
