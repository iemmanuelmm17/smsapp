<section class="page-heading">
    <div>
        <div class="eyebrow">Phase 8 · Super Admin</div>
        <h1>Operations and delivery health</h1>
        <p class="muted">Global counters and provider subscription health. No webhook payloads, message text, recipient numbers, or credentials are displayed.</p>
    </div>
    <div class="button-row">
        <a class="button button-secondary" href="<?= e(app_url('/admin/reports.csv?days=' . (int) $report['days'])) ?>">Export global CSV</a>
        <a class="button button-quiet" href="<?= e(app_url('/admin/config')) ?>">Configuration</a>
    </div>
</section>

<section class="dashboard-grid" aria-label="Global operations metrics">
    <article class="metric-card"><span class="metric-label">Active accounts</span><strong><?= (int) $overview['active_users'] ?></strong><span class="metric-footnote">Enabled user accounts</span></article>
    <article class="metric-card"><span class="metric-label">Active conversations</span><strong><?= (int) $overview['active_conversations'] ?></strong><span class="metric-footnote">Not locally or remotely deleted</span></article>
    <article class="metric-card"><span class="metric-label">Messages · 30 days</span><strong><?= (int) $overview['messages_30d'] ?></strong><span class="metric-footnote">Cached, non-deleted messages</span></article>
    <article class="metric-card"><span class="metric-label">Queued webhooks</span><strong><?= (int) $overview['queued_webhooks'] ?></strong><span class="metric-footnote">Waiting for event processing</span></article>
    <article class="metric-card"><span class="metric-label">Processing webhooks</span><strong><?= (int) $overview['processing_webhooks'] ?></strong><span class="metric-footnote">Aged items may need recovery review</span></article>
    <article class="metric-card"><span class="metric-label">Webhook failures · 30 days</span><strong><?= (int) $overview['failed_webhooks_30d'] ?></strong><span class="metric-footnote">Failure count only; payloads are not shown</span></article>
    <article class="metric-card"><span class="metric-label">Queued outbound sends</span><strong><?= (int) $overview['queued_sends'] ?></strong><span class="metric-footnote">Scheduled and campaign recipients</span></article>
    <article class="metric-card"><span class="metric-label">Uncertain delivery</span><strong><?= (int) $overview['uncertain_sends'] + (int) $overview['uncertain_emails'] ?></strong><span class="metric-footnote">Requires owner/operator review</span></article>
</section>

<section class="panel" aria-labelledby="webhook-health-heading">
    <div class="panel-heading"><div><div class="eyebrow">Webhook pipeline</div><h2 id="webhook-health-heading">Event and subscription health</h2></div><span class="status-pill"><?= (int) $overview['webhook_health']['purged_payloads'] ?> aged payloads purged</span></div>
    <div class="dashboard-grid compact-metrics">
        <?php foreach ($overview['webhook_health']['counts'] as $status => $count): ?>
            <article class="metric-card"><span class="metric-label"><?= e(ucfirst((string) $status)) ?></span><strong><?= (int) $count ?></strong><span class="metric-footnote">Event rows</span></article>
        <?php endforeach; ?>
    </div>
    <p class="field-help">Oldest queued: <?= e($overview['webhook_health']['oldest_queued_at'] ?? 'None') ?> · Oldest processing: <?= e($overview['webhook_health']['oldest_processing_at'] ?? 'None') ?>. Queue timestamps are UTC. Event bodies and callback secrets are never included.</p>
    <?php if ($overview['webhook_health']['subscriptions'] === []): ?>
        <p class="muted">No provider subscriptions are registered.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">Owner</th><th scope="col">Model / scope</th><th scope="col">State</th><th scope="col">Provider counters</th><th scope="col">Last verified / reconciled</th></tr></thead><tbody>
        <?php foreach ($overview['webhook_health']['subscriptions'] as $subscription): ?>
            <tr>
                <td data-label="Owner"><?= e((string) ($subscription['owner_username'] ?? 'Unknown')) ?> · #<?= (int) $subscription['owner_user_id'] ?></td>
                <td data-label="Model / scope"><?= e((string) $subscription['model']) ?><br><span class="field-help"><?= e((string) $subscription['subscription_user']) ?>@<?= e((string) $subscription['subscription_domain']) ?></span></td>
                <td data-label="State"><?= e((string) $subscription['status']) ?><?php if ((string) $subscription['remote_status'] !== ''): ?><br><span class="field-help">Provider: <?= e((string) $subscription['remote_status']) ?></span><?php endif; ?><?php if ($subscription['expires_at'] !== null): ?><br><span class="field-help">Expires <?= e((string) $subscription['expires_at']) ?></span><?php endif; ?></td>
                <td data-label="Provider counters"><?= (int) $subscription['remote_posts_count'] ?> posts · <?= (int) $subscription['remote_error_count'] ?> errors</td>
                <td data-label="Last verified / reconciled"><?= e((string) ($subscription['last_verified_at'] ?? 'Not verified')) ?><br><span class="field-help">Reconcile: <?= e((string) ($subscription['last_reconciled_at'] ?? 'Never')) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>

<section class="panel" aria-labelledby="global-report-heading">
    <div class="panel-heading"><div><div class="eyebrow">Delivery and usage</div><h2 id="global-report-heading">Global message activity</h2></div></div>
    <div class="button-row" role="group" aria-label="Select global report period">
        <?php foreach ([7, 30, 90] as $period): ?>
            <a class="button <?= (int) $report['days'] === $period ? 'button-primary' : 'button-secondary' ?>" href="<?= e(app_url('/admin/operations?days=' . $period)) ?>"<?= (int) $report['days'] === $period ? ' aria-current="page"' : '' ?>>Last <?= $period ?> days</a>
        <?php endforeach; ?>
    </div>
    <p class="field-help">UTC period: <?= e($report['start']) ?> through <?= e($report['end']) ?>. CSV contains daily counts and account usernames only, not conversation content.</p>
    <?php if ($report['daily_messages'] === []): ?>
        <p class="muted">No messages were recorded in this period.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">UTC date</th><th scope="col">Owner</th><th scope="col">Direction</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Count</th></tr></thead><tbody>
        <?php foreach ($report['daily_messages'] as $row): ?>
            <tr><td data-label="UTC date"><?= e((string) $row['day']) ?></td><td data-label="Owner"><?= e((string) $row['username']) ?> · #<?= (int) $row['owner_id'] ?></td><td data-label="Direction"><?= e((string) $row['direction']) ?></td><td data-label="Type"><?= e((string) $row['type']) ?></td><td data-label="Status"><?= e((string) $row['status']) ?></td><td data-label="Count"><?= (int) $row['total'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>

<section class="panel" aria-labelledby="owner-usage-heading">
    <div class="panel-heading"><div><div class="eyebrow">Tenant totals</div><h2 id="owner-usage-heading">Account usage · last 30 days</h2></div><span class="status-pill">Up to 200 accounts</span></div>
    <?php if ($overview['owners'] === []): ?>
        <p class="muted">No accounts are configured.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">Account</th><th scope="col">State</th><th scope="col">Conversations</th><th scope="col">Messages · 30d</th><th scope="col">Active campaigns</th><th scope="col">Queued email</th></tr></thead><tbody>
        <?php foreach ($overview['owners'] as $owner): ?>
            <tr><td data-label="Account"><?= e((string) $owner['username']) ?> · #<?= (int) $owner['owner_id'] ?></td><td data-label="State"><?= e((string) $owner['account_status']) ?></td><td data-label="Conversations"><?= (int) $owner['conversations'] ?></td><td data-label="Messages · 30d"><?= (int) $owner['messages_30d'] ?></td><td data-label="Active campaigns"><?= (int) $owner['active_campaigns'] ?></td><td data-label="Queued email"><?= (int) $owner['queued_emails'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>
