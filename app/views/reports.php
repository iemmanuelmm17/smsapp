<section class="page-heading">
    <div>
        <div class="eyebrow">Operations · Owner report</div>
        <h1>Delivery and usage reports</h1>
        <p class="muted">Aggregated counts for your own account only. Reports include no message bodies, recipient numbers, email addresses, or attachment data.</p>
    </div>
    <div class="button-row">
        <a class="button button-secondary" href="<?= e(app_url('/app/reports.csv?days=' . (int) $report['days'])) ?>">Export CSV</a>
        <a class="button button-quiet" href="<?= e(app_url('/app')) ?>">Dashboard</a>
    </div>
</section>

<section class="panel" aria-labelledby="report-period-heading">
    <div class="panel-heading">
        <div><div class="eyebrow">UTC reporting window</div><h2 id="report-period-heading"><?= e($report['start']) ?> through <?= e($report['end']) ?></h2></div>
    </div>
    <div class="button-row" role="group" aria-label="Select report period">
        <?php foreach ([7, 30, 90] as $period): ?>
            <a class="button <?= (int) $report['days'] === $period ? 'button-primary' : 'button-secondary' ?>" href="<?= e(app_url('/app/reports?days=' . $period)) ?>"<?= (int) $report['days'] === $period ? ' aria-current="page"' : '' ?>>Last <?= $period ?> days</a>
        <?php endforeach; ?>
    </div>
</section>

<section class="dashboard-grid" aria-label="Usage totals">
    <article class="metric-card"><span class="metric-label">Cached messages</span><strong><?= (int) $report['usage']['messages'] ?></strong><span class="metric-footnote">In and out, excluding deleted message rows</span></article>
    <article class="metric-card"><span class="metric-label">Contacts created</span><strong><?= (int) $report['usage']['contacts_created'] ?></strong><span class="metric-footnote">Personal and app-owned contacts</span></article>
    <article class="metric-card"><span class="metric-label">Campaigns created</span><strong><?= (int) $report['usage']['campaigns_created'] ?></strong><span class="metric-footnote">During the selected period</span></article>
    <article class="metric-card"><span class="metric-label">Scheduled messages</span><strong><?= (int) $report['usage']['scheduled_messages_created'] ?></strong><span class="metric-footnote">Individual outbound queue items created</span></article>
    <article class="metric-card"><span class="metric-label">Media records added</span><strong><?= (int) $report['usage']['media_added'] ?></strong><span class="metric-footnote">Private attachments, not bytes or filenames</span></article>
</section>

<section class="panel" aria-labelledby="delivery-outcomes-heading">
    <div class="panel-heading"><div><div class="eyebrow">Delivery outcomes</div><h2 id="delivery-outcomes-heading">Queue state by work type</h2></div></div>
    <div class="report-grid">
        <?php foreach (['scheduled' => 'Scheduled messages', 'campaign_recipients' => 'Campaign recipients', 'email_notifications' => 'Email notifications'] as $key => $label): ?>
            <section class="report-table-block" aria-label="<?= e($label) ?>">
                <h3><?= e($label) ?></h3>
                <?php if ($report['deliveries'][$key] === []): ?>
                    <p class="muted">No items were created in this period.</p>
                <?php else: ?>
                    <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">Status</th><th scope="col">Count</th></tr></thead><tbody>
                    <?php foreach ($report['deliveries'][$key] as $row): ?>
                        <tr><td data-label="Status"><?= e((string) $row['status']) ?></td><td data-label="Count"><?= (int) $row['total'] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
</section>

<section class="panel" aria-labelledby="daily-message-report-heading">
    <div class="panel-heading"><div><div class="eyebrow">Message activity</div><h2 id="daily-message-report-heading">Daily cached message counts</h2></div><span class="status-pill"><?= count($report['daily_messages']) ?> grouped rows</span></div>
    <?php if ($report['daily_messages'] === []): ?>
        <p class="muted">No messages were recorded in the selected period.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table report-data-table"><thead><tr><th scope="col">UTC date</th><th scope="col">Direction</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Messages</th></tr></thead><tbody>
        <?php foreach ($report['daily_messages'] as $row): ?>
            <tr><td data-label="UTC date"><?= e((string) $row['day']) ?></td><td data-label="Direction"><?= e((string) $row['direction']) ?></td><td data-label="Type"><?= e((string) $row['type']) ?></td><td data-label="Status"><?= e((string) $row['status']) ?></td><td data-label="Messages"><?= (int) $row['total'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
    <p class="field-help">Provider status is the status currently cached for each message, not proof of carrier delivery. This report is a local aggregate and does not replace provider billing.</p>
</section>
