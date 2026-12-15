<?php
$subscriptionByModel = [];
foreach ($subscriptions as $subscriptionRow) {
    $subscriptionByModel[(string) $subscriptionRow['model']] = $subscriptionRow;
}
$subscriptionModels = [
    'message' => 'Message events',
    'messagesession' => 'Session events',
];
?>
<section class="page-heading">
    <div>
        <div class="eyebrow">Provider integration</div>
        <h1>Message synchronization</h1>
        <p class="muted">Manage your scoped NetSapiens event subscriptions and reconcile recent provider data if an event was missed. Browse cached conversations in the <a href="<?= e(app_url('/app/inbox')) ?>">Inbox</a>.</p>
    </div>
    <?php if ($nsLink !== null): ?>
        <form action="<?= e(app_url('/app/messages/reconcile')) ?>" method="post">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <button class="button button-primary" type="submit">Reconcile recent messages</button>
        </form>
    <?php endif; ?>
</section>

<?php if ($nsLink === null): ?>
    <div class="notice notice-warning" role="status">
        <strong>NetSapiens identity not linked.</strong>
        <p>Ask a Super Admin to link your account to a provider user and domain before synchronizing messages or creating subscriptions.</p>
    </div>
<?php elseif (!$publicUrlConfigured): ?>
    <div class="notice notice-warning" role="status">
        <strong>Webhook callback URL is not configured.</strong>
        <p>A Super Admin must set the canonical public HTTPS app URL before subscriptions can be created. <?php if (($currentUser['role'] ?? '') === 'super_admin'): ?>Set it under <a href="<?= e(app_url('/admin/config')) ?>">Configuration</a>.<?php else: ?>Please contact your Super Admin.<?php endif; ?> Include <code>/smsapp</code> when this app is mounted at that path.</p>
    </div>
<?php endif; ?>

<?php if ($nsLink !== null): ?>
<section class="panel">
    <div class="panel-heading">
        <div><div class="eyebrow">Provider identity</div><h2><?= e($nsLink['ns_user']) ?>@<?= e($nsLink['ns_domain']) ?></h2></div>
        <span class="status-pill">User-scoped</span>
    </div>
    <p class="muted">Webhook subscriptions are restricted to this linked user and domain. Callback URLs contain a random secret path and are stored encrypted; the secret is never shown in this page.</p>
</section>

<section class="subscription-grid" aria-label="Event subscriptions">
    <?php foreach ($subscriptionModels as $model => $label): ?>
        <?php $subscription = $subscriptionByModel[$model] ?? null; ?>
        <article class="panel subscription-card">
            <div class="panel-heading">
                <div><div class="eyebrow">NetSapiens event model</div><h2><?= e($label) ?></h2></div>
                <?php if ($subscription !== null): ?>
                    <span class="status-pill status-<?= e($subscription['status']) ?>"><?= e($subscription['status']) ?></span>
                <?php else: ?>
                    <span class="status-pill status-idle">Not created</span>
                <?php endif; ?>
            </div>
            <?php if ($subscription === null): ?>
                <p class="muted">Create a subscription to receive <?= $model === 'message' ? 'SMS/MMS message and status' : 'session change, read, unread, and delete' ?> events.</p>
                <form action="<?= e(app_url('/app/messages/subscriptions/' . $model . '/create')) ?>" method="post">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button class="button button-secondary" type="submit" <?= $publicUrlConfigured ? '' : 'disabled' ?>>Create subscription</button>
                </form>
            <?php else: ?>
                <dl class="subscription-meta">
                    <div><dt>Provider ID</dt><dd><?= e($subscription['external_id']) ?></dd></div>
                    <div><dt>Remote status</dt><dd><?= e($subscription['remote_status'] ?: 'not verified') ?></dd></div>
                    <div><dt>Posts / errors</dt><dd><?= e((string) $subscription['remote_posts_count']) ?> / <?= e((string) $subscription['remote_error_count']) ?></dd></div>
                    <div><dt>Expires</dt><dd><?= e($subscription['expires_at'] ?? 'Provider default') ?></dd></div>
                    <div><dt>Last verified</dt><dd><?= e($subscription['last_verified_at'] ?? 'Never') ?></dd></div>
                    <div><dt>Last reconciliation</dt><dd><?= e($subscription['last_reconciled_at'] ?? 'Never') ?></dd></div>
                </dl>
                <div class="subscription-actions">
                    <form action="<?= e(app_url('/app/messages/subscriptions/' . (int) $subscription['id'] . '/verify')) ?>" method="post">
                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                        <button class="button button-secondary button-small" type="submit">Verify</button>
                    </form>
                    <form action="<?= e(app_url('/app/messages/subscriptions/' . (int) $subscription['id'] . '/update')) ?>" method="post" class="form-stack subscription-update">
                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                        <label for="preferred-server-<?= (int) $subscription['id'] ?>">Preferred provider server</label>
                        <input id="preferred-server-<?= (int) $subscription['id'] ?>" name="preferred_server" maxlength="255" value="<?= e($subscription['preferred_server'] ?? '') ?>" placeholder="Optional hostname">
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
</section>
<?php endif; ?>

<p class="security-note">NetSapiens event delivery is periodic and may lag changes by several seconds. Reconciliation refreshes up to 25 recent sessions and 100 messages per session; use it to recover missed events, not as a complete historical export.</p>
