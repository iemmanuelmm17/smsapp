<?php
$statusLabels = [
    'queued' => 'Queued',
    'claimed' => 'Sending',
    'sent' => 'Sent',
    'failed' => 'Failed',
    'uncertain' => 'Delivery uncertain',
    'cancelled' => 'Cancelled',
];
$preferences = is_array($preferences ?? null) ? $preferences : [];
$notifications = is_array($notifications ?? null) ? $notifications : [];
$smtpAvailable = (bool) ($smtpAvailable ?? false);
$emailEnabled = (bool) ($preferences['email_enabled'] ?? false);
$emailAddress = trim((string) ($preferences['email'] ?? ''));
$queuedCount = (int) ($preferences['queued'] ?? 0);
$failedCount = (int) ($preferences['failed'] ?? 0);
$uncertainCount = (int) ($preferences['uncertain'] ?? 0);
?>
<div class="notifications-page">
    <section class="notifications-hero" aria-labelledby="notifications-title">
        <div class="notifications-hero-copy">
            <div class="eyebrow"><span class="notifications-live-indicator" aria-hidden="true"></span>Inbound message alerts · Email</div>
            <h1 id="notifications-title">Get new messages in your email.</h1>
            <p class="muted">Opt in to queue an email when a new inbound message arrives. Delivery goes only to the address saved on your account.</p>
            <div class="notifications-hero-actions">
                <a class="button button-quiet" href="<?= e(app_url('/app/inbox')) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 5.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2Z"/><path d="M3.5 14h4l1.8 2.2h5.4l1.8-2.2h4"/></svg>
                    <span>Back to Inbox</span>
                </a>
            </div>
        </div>

        <aside class="notifications-account-card" aria-label="Notification delivery status">
            <div class="notifications-account-topline">
                <span class="notifications-account-kicker">Your preference</span>
                <span class="status-pill <?= $emailEnabled ? '' : 'status-idle' ?>"><?= $emailEnabled ? 'Opted in' : 'Opted out' ?></span>
            </div>
            <dl class="notifications-account-details">
                <div><dt>Delivery destination</dt><dd><?= e($emailAddress !== '' ? $emailAddress : 'No email is configured') ?></dd></div>
                <div><dt>SMTP service</dt><dd><?= $smtpAvailable ? 'Enabled by an administrator' : 'Not currently enabled' ?></dd></div>
            </dl>
            <p class="notifications-account-hint">Email delivery is queued and handled by the server-side worker.</p>
        </aside>
    </section>

    <section class="notification-metrics" aria-label="Recent notification queue counts">
        <article class="metric-card notification-metric">
            <span class="notification-metric-icon notification-tone-queued" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg></span>
            <span class="metric-label">Queued or sending</span>
            <strong><?= $queuedCount ?></strong>
            <span class="metric-footnote">Waiting for or in delivery</span>
        </article>
        <article class="metric-card notification-metric">
            <span class="notification-metric-icon notification-tone-failed" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/></svg></span>
            <span class="metric-label">Failed</span>
            <strong><?= $failedCount ?></strong>
            <span class="metric-footnote">May be eligible for manual retry</span>
        </article>
        <article class="metric-card notification-metric">
            <span class="notification-metric-icon notification-tone-uncertain" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 21 20H3L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span>
            <span class="metric-label">Delivery uncertain</span>
            <strong><?= $uncertainCount ?></strong>
            <span class="metric-footnote">Review before accepting a possible duplicate</span>
        </article>
    </section>

    <div class="notifications-workspace-grid">
        <section class="panel notification-preferences-panel" aria-labelledby="notification-preferences-heading">
            <div class="panel-heading notification-panel-heading">
                <div><div class="eyebrow">Your choice</div><h2 id="notification-preferences-heading">Delivery preferences</h2></div>
                <span class="status-pill <?= $emailEnabled ? '' : 'status-idle' ?>"><?= $emailEnabled ? 'Opted in' : 'Opted out' ?></span>
            </div>
            <p class="notification-destination">Account email <strong><?= e($emailAddress !== '' ? $emailAddress : 'No email is configured') ?></strong></p>
            <?php if (!$smtpAvailable): ?>
                <aside class="notification-admin-note" role="status"><strong>Administrator setup required</strong><p>SMTP is not currently enabled. Contact your Super Admin to configure SMTP and the canonical HTTPS app URL before opting in.</p></aside>
                <p class="notification-helper">Turning notifications off cancels items that have not been claimed; an email already being sent may still complete.</p>
            <?php else: ?>
                <p class="notification-helper">SMTP is configured and enabled. Turning notifications off cancels items that have not been claimed; an email already being sent may still complete.</p>
            <?php endif; ?>
            <form action="<?= e(app_url('/app/notifications')) ?>" method="post" class="notification-preference-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <div class="field">
                    <label for="email_enabled">Inbound email notifications</label>
                    <select id="email_enabled" name="email_enabled">
                        <option value="0" <?= !$emailEnabled ? 'selected' : '' ?>>Disabled — do not queue email</option>
                        <option value="1" <?= $emailEnabled ? 'selected' : '' ?><?= !$smtpAvailable ? ' disabled' : '' ?>>Enabled — queue new inbound messages</option>
                    </select>
                </div>
                <button class="button button-primary" type="submit">Save preference</button>
            </form>
        </section>

        <aside class="panel notification-content-panel" aria-labelledby="notification-content-heading">
            <div class="notification-content-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/><path d="M8 12h.01M12 12h.01M16 12h.01"/></svg></div>
            <div class="eyebrow">What arrives</div>
            <h2 id="notification-content-heading">A short conversation snapshot</h2>
            <ul class="notification-content-list">
                <li>The new inbound message and up to six earlier messages</li>
                <li>Group participants when available</li>
                <li>Authenticated links to stored media</li>
            </ul>
            <p class="notification-content-note">Email can contain message text. It is sent only to the email saved on your account.</p>
        </aside>
    </div>

    <section class="panel notification-queue-panel" aria-labelledby="notification-queue-heading">
        <div class="panel-heading notification-panel-heading">
            <div><div class="eyebrow">Owner-scoped queue</div><h2 id="notification-queue-heading">Recent delivery attempts</h2></div>
            <span class="notification-queue-count"><?= count($notifications) ?> recent · up to 30</span>
        </div>
        <?php if ($notifications === []): ?>
            <div class="notification-empty" role="status">
                <span class="notification-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg></span>
                <div><strong>No notification attempts yet</strong><p>When an inbound message notification is queued, its delivery state will appear here.</p></div>
            </div>
        <?php else: ?>
            <div class="table-wrap notification-table-wrap">
                <table class="data-table notification-data-table">
                    <thead><tr><th scope="col">Conversation</th><th scope="col">Message received (UTC)</th><th scope="col">State</th><th scope="col">Attempts</th><th scope="col">Next action / retry</th></tr></thead>
                    <tbody>
                    <?php foreach ($notifications as $notification): ?>
                        <?php
                        $name = trim((string) ($notification['session_name'] ?? ''));
                        if ($name === '') {
                            $name = trim((string) ($notification['remote'] ?? '')) ?: trim((string) ($notification['smsani'] ?? ''));
                        }
                        $notificationStatus = (string) ($notification['status'] ?? 'unknown');
                        $notificationStatusLabel = $statusLabels[$notificationStatus] ?? $notificationStatus;
                        $lastErrorCode = $notification['last_error_code'] ?? null;
                        ?>
                        <tr>
                            <td data-label="Conversation"><span class="notification-conversation-name"><?= e($name !== '' ? $name : 'Conversation') ?></span></td>
                            <td data-label="Message received (UTC)"><time><?= e((string) ($notification['occurred_at'] ?? '')) ?></time></td>
                            <td data-label="State"><span class="status-pill status-<?= e($notificationStatus) ?>"><?= e($notificationStatusLabel) ?></span><?php if ($lastErrorCode !== null): ?><span class="notification-error-code">Code: <?= e((string) $lastErrorCode) ?></span><?php endif; ?></td>
                            <td data-label="Attempts"><span><?= (int) ($notification['attempts'] ?? 0) ?> worker attempts</span><span class="notification-retry-count"><?= (int) ($notification['retry_count'] ?? 0) ?> manual retries</span></td>
                            <td data-label="Next action / retry">
                                <?php if (in_array($notificationStatus, ['failed', 'uncertain'], true)): ?>
                                    <form action="<?= e(app_url('/app/notifications/' . (int) $notification['id'] . '/retry')) ?>" method="post" class="notification-retry-form">
                                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                        <?php if ($notificationStatus === 'uncertain'): ?>
                                            <div class="notification-uncertain-note">This message may already have arrived. A retry could send a duplicate.</div>
                                            <label class="checkbox-field"><input type="checkbox" name="confirm_uncertain" value="1" required><span>I accept that the earlier email may already have arrived.</span></label>
                                        <?php endif; ?>
                                        <button class="button button-secondary button-small" type="submit">Queue retry</button>
                                    </form>
                                <?php elseif ($notificationStatus === 'queued'): ?>
                                    <span><?= e((string) ($notification['next_attempt_at'] ?? '')) ?></span>
                                <?php elseif ($notificationStatus === 'sent'): ?>
                                    <span><?= e((string) ($notification['sent_at'] ?? 'Sent')) ?></span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
