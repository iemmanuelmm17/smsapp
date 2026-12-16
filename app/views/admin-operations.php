<?php
$overview = is_array($overview ?? null) ? $overview : [];
$report = is_array($report ?? null) ? $report : [];
$webhookHealth = is_array($overview['webhook_health'] ?? null) ? $overview['webhook_health'] : [];
$webhookCounts = is_array($webhookHealth['counts'] ?? null) ? $webhookHealth['counts'] : [];
$subscriptions = is_array($webhookHealth['subscriptions'] ?? null) ? $webhookHealth['subscriptions'] : [];
$owners = is_array($overview['owners'] ?? null) ? $overview['owners'] : [];
$dailyMessages = is_array($report['daily_messages'] ?? null) ? $report['daily_messages'] : [];
$reportDays = (int) ($report['days'] ?? 30);
if (!in_array($reportDays, [7, 30, 90], true)) {
    $reportDays = 30;
}
$reportStart = (string) ($report['start'] ?? '');
$reportEnd = (string) ($report['end'] ?? '');
$uncertainDeliveryCount = (int) ($overview['uncertain_sends'] ?? 0) + (int) ($overview['uncertain_emails'] ?? 0);
$globalExportUrl = app_url('/admin/reports.csv?days=' . $reportDays);
?>
<div class="operations-page">
    <section class="operations-hero" aria-labelledby="operations-title">
        <div class="operations-hero-copy">
            <div class="eyebrow"><span class="operations-live-indicator" aria-hidden="true"></span>Super Admin · Operations</div>
            <h1 id="operations-title">Operations and delivery health.</h1>
            <p class="muted">Global counters and provider subscription health. No webhook payloads, message text, recipient numbers, or credentials are displayed.</p>
            <div class="operations-hero-actions">
                <a class="button button-primary" href="<?= e($globalExportUrl) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 20h16"/></svg>
                    <span>Export global CSV</span>
                </a>
                <a class="button button-quiet" href="<?= e(app_url('/admin/config')) ?>">Configuration</a>
            </div>
        </div>
        <aside class="operations-period-card" aria-label="Global report period">
            <div class="operations-period-heading"><span>Selected report window · UTC</span><strong>Last <?= $reportDays ?> days</strong></div>
            <div class="operations-period-range"><time datetime="<?= e($reportStart) ?>"><?= e($reportStart) ?></time><span aria-hidden="true">→</span><time datetime="<?= e($reportEnd) ?>"><?= e($reportEnd) ?></time></div>
            <nav class="operations-period-nav" aria-label="Select global report period">
                <?php foreach ([7, 30, 90] as $period): ?>
                    <a class="operations-period-option <?= $reportDays === $period ? 'is-current' : '' ?>" href="<?= e(app_url('/admin/operations?days=' . $period)) ?>"<?= $reportDays === $period ? ' aria-current="page"' : '' ?>>Last <?= $period ?> days</a>
                <?php endforeach; ?>
            </nav>
        </aside>
    </section>

    <nav class="operations-section-nav" aria-label="Operations dashboard sections">
        <a href="#ops-overview">Overview</a>
        <a href="#ops-webhooks">Webhook health</a>
        <a href="#ops-global-activity">Global activity</a>
        <a href="#ops-account-usage">Account usage</a>
    </nav>

    <section class="operations-metrics" id="ops-overview" aria-label="Global operational counters">
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19v-1.4a5.5 5.5 0 0 1 11 0V19M16 5.3a3.2 3.2 0 0 1 0 6.1M17 14.4a5.5 5.5 0 0 1 3.5 5.1"/></svg></span><span class="metric-label">Active accounts</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['active_users'] ?? 0) ?></strong><span class="metric-footnote">Enabled user accounts</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2Z"/><path d="M3.5 14h4l1.8 2.2h5.4l1.8-2.2h4"/></svg></span><span class="metric-label">Active conversations</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['active_conversations'] ?? 0) ?></strong><span class="metric-footnote">Not locally or remotely deleted</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5h16v11H9l-5 4V5Z"/><path d="M8 9h8M8 12.5h5"/></svg></span><span class="metric-label">Messages · 30 days</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['messages_30d'] ?? 0) ?></strong><span class="metric-footnote">Cached, non-deleted messages</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M6 4v6M18 4v6M5 12h6v6H5zM14 13h5M14 17h5"/></svg></span><span class="metric-label">Queued webhooks</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['queued_webhooks'] ?? 0) ?></strong><span class="metric-footnote">Waiting for event processing</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 9a7 7 0 0 1 11.8-2L20 12M4 12l2.1 5a7 7 0 0 0 11.8-2"/></svg></span><span class="metric-label">Processing webhooks</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['processing_webhooks'] ?? 0) ?></strong><span class="metric-footnote">Aged items may need recovery review</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/></svg></span><span class="metric-label">Webhook failures · 30 days</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['failed_webhooks_30d'] ?? 0) ?></strong><span class="metric-footnote">Failure count only; payloads are not shown</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg></span><span class="metric-label">Queued outbound sends</span></div>
            <strong class="operations-metric-value"><?= (int) ($overview['queued_sends'] ?? 0) ?></strong><span class="metric-footnote">Scheduled and campaign recipients</span>
        </article>
        <article class="metric-card operations-metric">
            <div class="operations-metric-heading"><span class="operations-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 21 20H3L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span><span class="metric-label">Uncertain delivery</span></div>
            <strong class="operations-metric-value"><?= $uncertainDeliveryCount ?></strong><span class="metric-footnote">Requires owner/operator review</span>
        </article>
    </section>

    <section class="panel operations-section" id="ops-webhooks" aria-labelledby="webhook-health-heading">
        <div class="panel-heading operations-panel-heading">
            <div><div class="eyebrow">Webhook pipeline</div><h2 id="webhook-health-heading">Event and subscription health</h2></div>
            <span class="operations-summary-pill"><?= (int) ($webhookHealth['purged_payloads'] ?? 0) ?> aged payloads purged</span>
        </div>
        <?php if ($webhookCounts === []): ?>
            <p class="muted">Webhook event counts are not available.</p>
        <?php else: ?>
            <div class="operations-webhook-counts" aria-label="Webhook event rows by state">
                <?php foreach ($webhookCounts as $status => $count): ?>
                    <article class="operations-state-card"><span><?= e(ucfirst((string) $status)) ?></span><strong><?= (int) $count ?></strong><small>Event rows</small></article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <dl class="operations-webhook-timestamps">
            <div><dt>Oldest queued</dt><dd><?= e((string) ($webhookHealth['oldest_queued_at'] ?? 'None')) ?></dd></div>
            <div><dt>Oldest processing</dt><dd><?= e((string) ($webhookHealth['oldest_processing_at'] ?? 'None')) ?></dd></div>
        </dl>
        <p class="operations-privacy-note">Times are UTC. Event bodies and callback secrets are never included.</p>
        <?php if ($subscriptions === []): ?>
            <div class="operations-empty" role="status"><strong>No provider subscriptions are registered.</strong><p>Subscription health appears here after a linked account registers event models.</p></div>
        <?php else: ?>
            <div class="operations-table-heading"><h3>Registered provider subscriptions</h3><span>Up to 100 rows</span></div>
            <div class="table-wrap operations-table-wrap"><table class="data-table report-data-table operations-subscription-table"><thead><tr><th scope="col">Owner</th><th scope="col">Model / scope</th><th scope="col">State</th><th scope="col">Provider counters</th><th scope="col">Last verified / reconciled</th></tr></thead><tbody>
                <?php foreach ($subscriptions as $subscription): ?>
                    <?php
                    $ownerUsername = (string) ($subscription['owner_username'] ?? 'Unknown');
                    $ownerId = (int) ($subscription['owner_user_id'] ?? 0);
                    $subscriptionState = (string) ($subscription['status'] ?? 'unknown');
                    $remoteStatus = trim((string) ($subscription['remote_status'] ?? ''));
                    $expiresAt = $subscription['expires_at'] ?? null;
                    ?>
                    <tr>
                        <td data-label="Owner"><strong><?= e($ownerUsername) ?></strong><span class="operations-cell-subtext">Account #<?= $ownerId ?></span></td>
                        <td data-label="Model / scope"><strong><?= e((string) ($subscription['model'] ?? '')) ?></strong><span class="operations-cell-subtext"><?= e((string) ($subscription['subscription_user'] ?? '')) ?>@<?= e((string) ($subscription['subscription_domain'] ?? '')) ?></span></td>
                        <td data-label="State"><span class="operations-state-label"><?= e(ucfirst($subscriptionState)) ?></span><?php if ($remoteStatus !== ''): ?><span class="operations-cell-subtext">Provider: <?= e($remoteStatus) ?></span><?php endif; ?><?php if ($expiresAt !== null): ?><span class="operations-cell-subtext">Expires <?= e((string) $expiresAt) ?></span><?php endif; ?></td>
                        <td data-label="Provider counters"><?= (int) ($subscription['remote_posts_count'] ?? 0) ?> posts · <?= (int) ($subscription['remote_error_count'] ?? 0) ?> errors</td>
                        <td data-label="Last verified / reconciled"><span><?= e((string) ($subscription['last_verified_at'] ?? 'Not verified')) ?></span><span class="operations-cell-subtext">Reconcile: <?= e((string) ($subscription['last_reconciled_at'] ?? 'Never')) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>

    <section class="panel operations-section" id="ops-global-activity" aria-labelledby="global-report-heading">
        <div class="panel-heading operations-panel-heading">
            <div><div class="eyebrow">Delivery and usage</div><h2 id="global-report-heading">Global message activity</h2></div>
            <span class="operations-summary-pill"><?= $reportDays ?>-day window</span>
        </div>
        <p class="operations-period-caption">UTC period: <strong><?= e($reportStart) ?></strong> through <strong><?= e($reportEnd) ?></strong>. CSV contains daily counts and account usernames only, not conversation content.</p>
        <?php if ($dailyMessages === []): ?>
            <div class="operations-empty" role="status"><strong>No messages were recorded in this period.</strong><p>Try another reporting window to review global activity.</p></div>
        <?php else: ?>
            <div class="table-wrap operations-table-wrap"><table class="data-table report-data-table operations-global-table"><thead><tr><th scope="col">UTC date</th><th scope="col">Owner</th><th scope="col">Direction</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Count</th></tr></thead><tbody>
                <?php foreach ($dailyMessages as $row): ?>
                    <tr><td data-label="UTC date"><?= e((string) ($row['day'] ?? '')) ?></td><td data-label="Owner"><strong><?= e((string) ($row['username'] ?? '')) ?></strong><span class="operations-cell-subtext">Account #<?= (int) ($row['owner_id'] ?? 0) ?></span></td><td data-label="Direction"><?= e((string) ($row['direction'] ?? '')) ?></td><td data-label="Type"><?= e((string) ($row['type'] ?? '')) ?></td><td data-label="Status"><?= e((string) ($row['status'] ?? '')) ?></td><td data-label="Count"><?= (int) ($row['total'] ?? 0) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>

    <section class="panel operations-section" id="ops-account-usage" aria-labelledby="owner-usage-heading">
        <div class="panel-heading operations-panel-heading">
            <div><div class="eyebrow">Tenant totals · Rolling 30 days</div><h2 id="owner-usage-heading">Account usage</h2></div>
            <span class="operations-summary-pill">Up to 200 accounts</span>
        </div>
        <?php if ($owners === []): ?>
            <div class="operations-empty" role="status"><strong>No accounts are configured.</strong></div>
        <?php else: ?>
            <div class="table-wrap operations-table-wrap"><table class="data-table report-data-table operations-owner-table"><thead><tr><th scope="col">Account</th><th scope="col">State</th><th scope="col">Conversations</th><th scope="col">Messages · 30d</th><th scope="col">Active campaigns</th><th scope="col">Queued email</th></tr></thead><tbody>
                <?php foreach ($owners as $owner): ?>
                    <tr><td data-label="Account"><strong><?= e((string) ($owner['username'] ?? '')) ?></strong><span class="operations-cell-subtext">Account #<?= (int) ($owner['owner_id'] ?? 0) ?></span></td><td data-label="State"><?= e((string) ($owner['account_status'] ?? '')) ?></td><td data-label="Conversations"><?= (int) ($owner['conversations'] ?? 0) ?></td><td data-label="Messages · 30d"><?= (int) ($owner['messages_30d'] ?? 0) ?></td><td data-label="Active campaigns"><?= (int) ($owner['active_campaigns'] ?? 0) ?></td><td data-label="Queued email"><?= (int) ($owner['queued_emails'] ?? 0) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
</div>
