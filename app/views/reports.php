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
$deliveryDetail = is_array($deliveryDetail ?? null) ? $deliveryDetail : null;
$deliveryLabels = ['scheduled' => 'Scheduled messages', 'campaign_recipients' => 'Campaign recipients', 'email_notifications' => 'Email notifications'];
$reportTimezone = new DateTimeZone('UTC');
try {
    $reportTimezone = new DateTimeZone((string) ($currentUser['timezone'] ?? 'UTC'));
} catch (Exception) {
    // Invalid profile timezones fall back to UTC for display.
}
$formatReportTime = static function (mixed $value) use ($reportTimezone): string {
    if (!is_string($value) || trim($value) === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone($reportTimezone)->format('M j, Y · g:i A');
    } catch (Exception) {
        return '—';
    }
};
$detailUrl = static fn (string $type, string $status, int $page = 1): string => app_url('/app/reports?' . http_build_query(['days' => $reportDays, 'type' => $type, 'status' => $status, 'page' => $page], '', '&', PHP_QUERY_RFC3986) . '#delivery-details');
?>
<div class="reports-page">
    <section class="reports-hero" aria-labelledby="reports-title">
        <div class="reports-hero-copy">
            <div class="eyebrow"><span class="reports-live-indicator" aria-hidden="true"></span>Account insights · Reports</div>
            <h1 id="reports-title">Delivery and usage, at a glance.</h1>
            <p class="muted">Account-scoped summaries for your workspace. Select a delivery count for its detailed log; message bodies and attachment data are not shown.</p>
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
                <span class="reports-window-label">Selected window · <?= e($reportTimezone->getName()) ?></span>
                <strong>Last <?= $reportDays ?> days</strong>
            </div>
            <div class="reports-window-range">
                <time datetime="<?= e($reportStart) ?>"><?= e($formatReportTime($reportStart)) ?></time>
                <span aria-hidden="true">→</span>
                <time datetime="<?= e($reportEnd) ?>"><?= e($formatReportTime($reportEnd)) ?></time>
            </div>
            <p class="reports-detail-intro">UTC calendar-day window; end time is exclusive.</p>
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
            <?php foreach ($deliveryLabels as $key => $label): ?>
                <?php $deliveryRows = is_array($deliveries[$key] ?? null) ? $deliveries[$key] : []; ?>
                <section class="report-table-block reports-delivery-card" aria-label="<?= e($label) ?>">
                    <div class="reports-delivery-heading"><span class="reports-delivery-mark" aria-hidden="true"></span><h3><?= e($label) ?></h3></div>
                    <?php if ($deliveryRows === []): ?>
                        <p class="reports-empty">No items were created in this period.</p>
                    <?php else: ?>
                        <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">Status</th><th scope="col">Count</th></tr></thead><tbody>
                        <?php foreach ($deliveryRows as $row): ?>
                            <tr><td data-label="Status"><?= e((string) $row['status']) ?></td><td data-label="Count"><a class="reports-count-link" href="<?= e($detailUrl($key, (string) $row['status'])) ?>" aria-label="View <?= (int) $row['total'] ?> <?= e($label) ?> with status <?= e((string) $row['status']) ?>"><?= (int) $row['total'] ?></a></td></tr>
                        <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    </section>

    <?php if ($deliveryDetail !== null): ?>
        <?php
        $detailType = (string) $deliveryDetail['type'];
        $detailStatus = (string) $deliveryDetail['status'];
        $detailPage = (int) $deliveryDetail['page'];
        $detailRows = is_array($deliveryDetail['rows'] ?? null) ? $deliveryDetail['rows'] : [];
        ?>
        <section class="panel reports-section reports-detail-section" id="delivery-details" aria-labelledby="delivery-details-heading">
            <div class="panel-heading reports-panel-heading">
                <div><div class="eyebrow">Delivery log · <?= $reportDays ?>-day window</div><h2 id="delivery-details-heading"><?= e($deliveryLabels[$detailType]) ?> · <?= e(ucwords(str_replace('_', ' ', $detailStatus))) ?></h2></div>
                <a class="button button-quiet button-small" href="<?= e(app_url('/app/reports?days=' . $reportDays . '#delivery-outcomes-heading')) ?>">Close details</a>
            </div>
            <p class="reports-detail-intro">Items created during the selected period and currently in this status. Times shown in <?= e($reportTimezone->getName()) ?>; the reporting period uses UTC calendar days. Statuses can change after this page is loaded.</p>
            <?php if ($detailRows === []): ?>
                <p class="reports-empty reports-empty-large">No matching items on this page.</p>
            <?php else: ?>
                <div class="reports-detail-list">
                    <?php foreach ($detailRows as $item): ?>
                        <article class="reports-detail-item">
                            <div class="reports-detail-heading"><strong>Item #<?= (int) $item['id'] ?></strong><span class="reports-detail-status"><?= e((string) $item['status']) ?></span></div>
                            <dl class="reports-detail-fields">
                                <?php if ((string) $item['campaign_name'] !== ''): ?><div><dt>Campaign</dt><dd><?= e((string) $item['campaign_name']) ?></dd></div><?php endif; ?>
                                <?php if ((string) $item['sms_number'] !== ''): ?><div><dt>From number</dt><dd><?= e((string) $item['sms_number']) ?></dd></div><?php endif; ?>
                                <?php if ((string) $item['recipient_display'] !== ''): ?><div><dt>Recipient<?= str_contains((string) $item['recipient_display'], ',') ? 's' : '' ?></dt><dd><?= e((string) $item['recipient_display']) ?></dd></div><?php endif; ?>
                                <?php if ((string) $item['message_type'] !== ''): ?><div><dt>Message type</dt><dd><?= e(strtoupper((string) $item['message_type'])) ?></dd></div><?php endif; ?>
                                <div><dt>Created</dt><dd><?= e($formatReportTime($item['created_at'])) ?></dd></div>
                                <div><dt>Last updated</dt><dd><?= e($formatReportTime($item['updated_at'])) ?></dd></div>
                                <?php if (!empty($item['sent_at'])): ?><div><dt>Sent</dt><dd><?= e($formatReportTime($item['sent_at'])) ?></dd></div><?php endif; ?>
                                <?php if (!empty($item['due_at']) && in_array($detailStatus, ['queued', 'claimed', 'sending'], true)): ?><div><dt><?= $detailType === 'scheduled' ? 'Scheduled for' : 'Next attempt' ?></dt><dd><?= e($formatReportTime($item['due_at'])) ?></dd></div><?php endif; ?>
                                <div><dt>Attempts</dt><dd><?= (int) $item['attempts'] ?></dd></div>
                                <?php if (!empty($item['last_error_code'])): ?><div><dt>Last error code</dt><dd><?= e((string) $item['last_error_code']) ?></dd></div><?php endif; ?>
                            </dl>
                            <?php if ($detailType === 'email_notifications' && !empty($item['session_id'])): ?>
                                <a class="reports-detail-conversation" href="<?= e(app_url('/app/inbox?' . http_build_query(['session' => (string) $item['session_id']], '', '&', PHP_QUERY_RFC3986))) ?>">Open related conversation</a>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <nav class="reports-detail-pagination" aria-label="Delivery log pages">
                <?php if ($detailPage > 1): ?><a class="button button-secondary button-small" rel="prev" href="<?= e($detailUrl($detailType, $detailStatus, $detailPage - 1)) ?>">Previous</a><?php endif; ?>
                <span>Page <?= $detailPage ?></span>
                <?php if (!empty($deliveryDetail['has_more'])): ?><a class="button button-secondary button-small" rel="next" href="<?= e($detailUrl($detailType, $detailStatus, $detailPage + 1)) ?>">Next</a><?php endif; ?>
            </nav>
        </section>
    <?php endif; ?>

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
