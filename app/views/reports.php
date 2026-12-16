<?php
$report = is_array($report ?? null) ? $report : [];
$usage = is_array($report['usage'] ?? null) ? $report['usage'] : [];
$deliveries = is_array($report['deliveries'] ?? null) ? $report['deliveries'] : [];
$dailyMessages = is_array($report['daily_messages'] ?? null) ? $report['daily_messages'] : [];
$reportDays = (int) ($report['days'] ?? 30);
if (!in_array($reportDays, [7, 30, 90], true)) {
    $reportDays = 30;
}
$reportStart = (string) ($report['start'] ?? '');
$reportEnd = (string) ($report['end'] ?? '');
$exportUrl = app_url('/app/reports.csv?days=' . $reportDays);
?>
<div class="reports-page">
    <section class="reports-hero" aria-labelledby="reports-title">
        <div class="reports-hero-copy">
            <div class="eyebrow"><span class="reports-live-indicator" aria-hidden="true"></span>Account insights · Reports</div>
            <h1 id="reports-title">Delivery and usage, at a glance.</h1>
            <p class="muted">Account-scoped summaries for your own workspace. No message bodies, recipient numbers, email addresses, or attachment data appear in these reports.</p>
            <div class="reports-hero-actions">
                <a class="button button-primary" href="<?= e($exportUrl) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 20h16"/></svg>
                    <span>Export aggregate CSV</span>
                </a>
                <a class="button button-quiet" href="<?= e(app_url('/app')) ?>">Back to dashboard</a>
            </div>
        </div>

        <aside class="reports-window-card" aria-label="Reporting period">
            <div class="reports-window-heading">
                <span class="reports-window-label">Selected window · UTC</span>
                <strong>Last <?= $reportDays ?> days</strong>
            </div>
            <div class="reports-window-range">
                <time datetime="<?= e($reportStart) ?>"><?= e($reportStart) ?></time>
                <span aria-hidden="true">→</span>
                <time datetime="<?= e($reportEnd) ?>"><?= e($reportEnd) ?></time>
            </div>
            <nav class="reports-period-nav" aria-label="Select report period">
                <?php foreach ([7, 30, 90] as $period): ?>
                    <a class="reports-period-option <?= $reportDays === $period ? 'is-current' : '' ?>" href="<?= e(app_url('/app/reports?days=' . $period)) ?>"<?= $reportDays === $period ? ' aria-current="page"' : '' ?>>Last <?= $period ?> days</a>
                <?php endforeach; ?>
            </nav>
        </aside>
    </section>

    <section class="reports-metrics" aria-label="Usage totals for the selected period">
        <article class="metric-card reports-metric">
            <div class="reports-metric-heading"><span class="reports-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5h16v11H9l-5 4V5Z"/><path d="M8 9h8M8 12.5h5"/></svg></span><span class="metric-label">Cached messages</span></div>
            <strong class="reports-metric-value"><?= (int) ($usage['messages'] ?? 0) ?></strong>
            <span class="metric-footnote">In and out, excluding deleted rows</span>
        </article>
        <article class="metric-card reports-metric">
            <div class="reports-metric-heading"><span class="reports-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19v-1.4a5.5 5.5 0 0 1 11 0V19M16 5.3a3.2 3.2 0 0 1 0 6.1M17 14.4a5.5 5.5 0 0 1 3.5 5.1"/></svg></span><span class="metric-label">Contacts created</span></div>
            <strong class="reports-metric-value"><?= (int) ($usage['contacts_created'] ?? 0) ?></strong>
            <span class="metric-footnote">Personal and app-owned contacts</span>
        </article>
        <article class="metric-card reports-metric">
            <div class="reports-metric-heading"><span class="reports-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg></span><span class="metric-label">Campaigns created</span></div>
            <strong class="reports-metric-value"><?= (int) ($usage['campaigns_created'] ?? 0) ?></strong>
            <span class="metric-footnote">During the selected period</span>
        </article>
        <article class="metric-card reports-metric">
            <div class="reports-metric-heading"><span class="reports-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M6 4v6M18 4v6M5 12h6v6H5zM14 13h5M14 17h5"/></svg></span><span class="metric-label">Scheduled messages</span></div>
            <strong class="reports-metric-value"><?= (int) ($usage['scheduled_messages_created'] ?? 0) ?></strong>
            <span class="metric-footnote">Individual outbound queue items created</span>
        </article>
        <article class="metric-card reports-metric">
            <div class="reports-metric-heading"><span class="reports-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.5"/><path d="m5 17 5-5 3 3 2-2 4 4"/></svg></span><span class="metric-label">Media records added</span></div>
            <strong class="reports-metric-value"><?= (int) ($usage['media_added'] ?? 0) ?></strong>
            <span class="metric-footnote">Private attachments—not bytes or filenames</span>
        </article>
    </section>

    <section class="panel reports-section" aria-labelledby="delivery-outcomes-heading">
        <div class="panel-heading reports-panel-heading">
            <div><div class="eyebrow">Delivery outcomes</div><h2 id="delivery-outcomes-heading">Queue state by work type</h2></div>
            <span class="reports-period-badge"><?= $reportDays ?>-day window</span>
        </div>
        <div class="reports-delivery-grid">
            <?php foreach (['scheduled' => 'Scheduled messages', 'campaign_recipients' => 'Campaign recipients', 'email_notifications' => 'Email notifications'] as $key => $label): ?>
                <?php $deliveryRows = is_array($deliveries[$key] ?? null) ? $deliveries[$key] : []; ?>
                <section class="report-table-block reports-delivery-card" aria-label="<?= e($label) ?>">
                    <div class="reports-delivery-heading"><span class="reports-delivery-mark" aria-hidden="true"></span><h3><?= e($label) ?></h3></div>
                    <?php if ($deliveryRows === []): ?>
                        <p class="reports-empty">No items were created in this period.</p>
                    <?php else: ?>
                        <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">Status</th><th scope="col">Count</th></tr></thead><tbody>
                        <?php foreach ($deliveryRows as $row): ?>
                            <tr><td data-label="Status"><?= e((string) $row['status']) ?></td><td data-label="Count"><?= (int) $row['total'] ?></td></tr>
                        <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel reports-section" aria-labelledby="daily-message-report-heading">
        <div class="panel-heading reports-panel-heading">
            <div><div class="eyebrow">Message activity</div><h2 id="daily-message-report-heading">Daily cached message counts</h2></div>
            <span class="reports-period-badge"><?= count($dailyMessages) ?> grouped rows</span>
        </div>
        <?php if ($dailyMessages === []): ?>
            <p class="reports-empty reports-empty-large">No messages were recorded in the selected period.</p>
        <?php else: ?>
            <div class="table-wrap reports-activity-table"><table class="data-table report-data-table"><thead><tr><th scope="col">UTC date</th><th scope="col">Direction</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Messages</th></tr></thead><tbody>
            <?php foreach ($dailyMessages as $row): ?>
                <tr><td data-label="UTC date"><?= e((string) $row['day']) ?></td><td data-label="Direction"><?= e((string) $row['direction']) ?></td><td data-label="Type"><?= e((string) $row['type']) ?></td><td data-label="Status"><?= e((string) $row['status']) ?></td><td data-label="Messages"><?= (int) $row['total'] ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <aside class="reports-caveat" aria-label="How to interpret provider status">
            <span class="reports-caveat-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg></span>
            <p>Provider status is the status currently cached for each message, not proof of carrier delivery. This local aggregate does not replace provider billing.</p>
        </aside>
    </section>
</div>
