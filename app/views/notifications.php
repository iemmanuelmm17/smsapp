<?php
$statusLabels = [
    'queued' => 'Queued',
    'claimed' => 'Sending',
    'sent' => 'Sent',
    'failed' => 'Failed',
    'uncertain' => 'Delivery uncertain',
    'cancelled' => 'Cancelled',
];
?>
<section class="page-heading">
    <div>
        <div class="eyebrow">Phase 7 · Notifications</div>
        <h1>Email notifications</h1>
        <p class="muted">Opt in to a queued SMTP email when a new inbound message arrives. Each email contains the new message and up to six earlier messages, the group participants when available, and authenticated links to stored media.</p>
    </div>
    <a class="button button-secondary" href="<?= e(app_url('/app/inbox')) ?>">Back to inbox</a>
</section>

<section class="panel" aria-labelledby="notification-preferences-heading">
    <div class="panel-heading">
        <div><div class="eyebrow">Your choice</div><h2 id="notification-preferences-heading">Notification preference</h2></div>
        <span class="status-pill"><?= $preferences['email_enabled'] ? 'Opted in' : 'Opted out' ?></span>
    </div>
    <p>Delivery destination: <strong><?= e($preferences['email'] !== '' ? $preferences['email'] : 'No email is configured') ?></strong></p>
    <p class="field-help">Only the email saved on your account is used. SMTP is <?= $smtpAvailable ? 'configured and enabled' : 'not currently enabled by an administrator' ?>. Enabling requires administrator-configured SMTP and a canonical HTTPS app URL. Disabling notifications cancels messages that have not been claimed; a message already being sent may still complete.</p>
    <form action="<?= e(app_url('/app/notifications')) ?>" method="post" class="field-grid">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <div class="field">
            <label for="email_enabled">Inbound email notifications</label>
            <select id="email_enabled" name="email_enabled">
                <option value="0" <?= !$preferences['email_enabled'] ? 'selected' : '' ?>>Disabled — do not queue email</option>
                <option value="1" <?= $preferences['email_enabled'] ? 'selected' : '' ?><?= !$smtpAvailable ? ' disabled' : '' ?>>Enabled — queue new inbound messages</option>
            </select>
        </div>
        <div class="form-actions field-wide"><button class="button button-primary" type="submit">Save preference</button></div>
    </form>
</section>

<section class="panel" aria-labelledby="notification-queue-heading">
    <div class="panel-heading">
        <div><div class="eyebrow">Queue</div><h2 id="notification-queue-heading">Recent delivery attempts</h2></div>
        <span class="status-pill"><?= (int) $preferences['queued'] ?> queued · <?= (int) $preferences['failed'] ?> failed · <?= (int) $preferences['uncertain'] ?> uncertain</span>
    </div>
    <?php if ($notifications === []): ?>
        <p class="muted">No email notifications have been queued.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th scope="col">Conversation</th><th scope="col">Message received (UTC)</th><th scope="col">State</th><th scope="col">Attempts</th><th scope="col">Next action / retry</th></tr></thead>
                <tbody>
                <?php foreach ($notifications as $notification): ?>
                    <?php
                    $name = trim((string) ($notification['session_name'] ?? ''));
                    if ($name === '') {
                        $name = trim((string) ($notification['remote'] ?? '')) ?: trim((string) ($notification['smsani'] ?? ''));
                    }
                    ?>
                    <tr>
                        <td><?= e($name !== '' ? $name : 'Conversation') ?></td>
                        <td><?= e((string) ($notification['occurred_at'] ?? '')) ?></td>
                        <td><span class="status-pill status-<?= e((string) $notification['status']) ?>"><?= e($statusLabels[(string) $notification['status']] ?? $notification['status']) ?></span><?php if ($notification['last_error_code'] !== null): ?><br><span class="field-help">Code: <?= e((string) $notification['last_error_code']) ?></span><?php endif; ?></td>
                        <td><?= e((string) $notification['attempts']) ?> worker attempts · <?= e((string) $notification['retry_count']) ?> manual retries</td>
                        <td>
                            <?php if (in_array($notification['status'], ['failed', 'uncertain'], true)): ?>
                                <form action="<?= e(app_url('/app/notifications/' . (int) $notification['id'] . '/retry')) ?>" method="post" class="compact-form">
                                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                    <?php if ($notification['status'] === 'uncertain'): ?>
                                        <label class="checkbox-field"><input type="checkbox" name="confirm_uncertain" value="1" required><span>I accept that the earlier email may already have arrived.</span></label>
                                    <?php endif; ?>
                                    <button class="button button-secondary button-small" type="submit">Queue retry</button>
                                </form>
                            <?php elseif ($notification['status'] === 'queued'): ?>
                                <span><?= e((string) $notification['next_attempt_at']) ?></span>
                            <?php elseif ($notification['status'] === 'sent'): ?>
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
