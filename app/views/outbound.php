<?php
$senderOptions = is_array($senders) ? $senders : [];
$defaultSender = $senderOptions[0]['ns_number'] ?? '';
$preferences = is_array($preferences ?? null) ? $preferences : [];
$recipientText = is_string($prefillRecipients ?? null) ? $prefillRecipients : '';
$prefillSession = is_string($prefillSessionId ?? null) ? $prefillSessionId : '';
$composeSender = $prefillSession !== '' ? (string) ($replySenderSuggestion ?? '') : (string) $defaultSender;
$cachedReplyNumber = is_string($cachedReplyNumber ?? null) ? trim($cachedReplyNumber) : '';
if (strlen($cachedReplyNumber) > 80) $cachedReplyNumber = '';
$replyRules = is_array($autoReplyRules ?? null) ? $autoReplyRules : [];
$scheduledRows = is_array($scheduledMessages ?? null) ? $scheduledMessages : [];
$campaignRows = is_array($campaigns ?? null) ? $campaigns : [];
$recentConsentRows = is_array($recentConsents ?? null) ? $recentConsents : [];
$queuedMessageCount = count(array_filter($scheduledRows, static fn (array $row): bool => in_array((string) ($row['status'] ?? ''), ['queued', 'claimed'], true)));
$activeCampaignCount = count(array_filter($campaignRows, static fn (array $row): bool => in_array((string) ($row['status'] ?? ''), ['queued', 'running'], true)));
$editing = is_array($editingRule ?? null) ? $editingRule : null;
$activeView = is_string($activeView ?? null) && in_array($activeView, ['compose', 'queue', 'consent', 'automation'], true)
    ? $activeView
    : 'compose';
$activeComposerMode = is_string($activeComposerMode ?? null) && in_array($activeComposerMode, ['single', 'campaign'], true)
    ? $activeComposerMode
    : 'single';
$formatPhoneNumber = static function (mixed $value): string {
    $raw = trim((string) $value);
    $digits = preg_replace('/\\D+/', '', $raw) ?? '';
    if (strlen($digits) === 10) {
        return '+1 (' . substr($digits, 0, 3) . ') ' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
    }
    if (preg_match('/^1(\\d{3})(\\d{3})(\\d{4})$/D', $digits, $parts) === 1) {
        return '+1 (' . $parts[1] . ') ' . $parts[2] . '-' . $parts[3];
    }
    return str_starts_with($raw, '+') ? '+' . $digits : $raw;
};
$selectedRuleSender = (string) ($editing['sms_number'] ?? $defaultSender);
$selectedRuleTimezone = (string) ($editing['timezone'] ?? ($preferences['timezone'] ?? 'UTC'));
$selectedRuleWindows = is_array($editing['windows'] ?? null) ? $editing['windows'] : [];
$ruleDays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$formatRuleSchedule = static function (array $rule) use ($ruleDays): string {
    if (($rule['schedule_type'] ?? '') === 'date_range') {
        return (string) ($rule['starts_at'] ?: 'Any start') . ' – ' . (string) ($rule['ends_at'] ?: 'No end');
    }
    $parts = [];
    foreach (($rule['windows'] ?? []) as $day => $windows) {
        if (!isset($ruleDays[(int) $day]) || !is_array($windows)) {
            continue;
        }
        foreach ($windows as $window) {
            $parts[] = $ruleDays[(int) $day] . ' ' . (string) ($window['start_time'] ?? '') . '–' . (string) ($window['end_time'] ?? '');
        }
    }
    return $parts === [] ? 'No active windows' : implode(', ', $parts);
};
$renderSenderOptions = static function (string $selected) use ($senderOptions, $formatPhoneNumber): void {
    foreach ($senderOptions as $sender):
        $number = (string) $sender['ns_number'];
        $formattedNumber = $formatPhoneNumber($number);
        $label = trim((string) ($sender['label'] ?? ''));
        $showLabel = $label !== '' && !in_array($label, [$number, $formattedNumber], true);
        ?>
        <option value="<?= e($number) ?>" <?= $selected === $number ? 'selected' : '' ?>><?= $showLabel ? e($label) . ' · ' : '' ?><?= e($formattedNumber) ?></option>
        <?php
    endforeach;
};
$consentLabel = static fn (string $status): string => match ($status) {
    'opted_in' => 'Opted in',
    'opted_out' => 'Opted out',
    default => 'Revoked',
};
$consentClass = static fn (string $status): string => match ($status) {
    'opted_in' => 'is-opted-in',
    'opted_out' => 'is-opted-out',
    default => 'is-revoked',
};
$outboundViews = [
    'compose' => 'Compose & campaigns',
    'queue' => 'Scheduled & queue',
    'consent' => 'Consent & compliance',
    'automation' => 'Automation & rules',
];
$outboundViewDescriptions = [
    'compose' => 'Write a one-to-one message or set up a permission-based campaign. Delivery checks remain enforced before every provider send.',
    'queue' => 'Track scheduled messages, campaign progress, and delivery controls in one place.',
    'consent' => 'Record recipient preferences and review the evidence kept with each consent update.',
    'automation' => 'Set account quiet hours and manage inbound automatic-reply rules.',
];
$activeViewLabel = $outboundViews[$activeView];
?>
<div class="outbound-page">
<section class="page-heading outbound-hero" aria-labelledby="outbound-page-title">
    <div class="outbound-hero-copy">
        <div class="eyebrow"><span class="outbound-live-indicator" aria-hidden="true"></span>Outbound workspace · <?= e($activeViewLabel) ?></div>
        <h1 id="outbound-page-title"><?= e($activeViewLabel) ?></h1>
        <p class="muted"><?= e($outboundViewDescriptions[$activeView]) ?></p>
        <div class="outbound-hero-actions">
            <a class="button button-quiet" href="<?= e(app_url('/app/inbox')) ?>">Back to Inbox</a>
        </div>
    </div>
    <dl class="outbound-summary" aria-label="Recent outbound workspace summary">
        <div><dt>Active lines</dt><dd><?= count($senderOptions) ?><span>Ready to send</span></dd></div>
        <div><dt>In queue</dt><dd><?= $queuedMessageCount ?><span>Scheduled messages</span></dd></div>
        <div><dt>Running</dt><dd><?= $activeCampaignCount ?><span>Queued or active</span></dd></div>
    </dl>
</section>

<nav class="outbound-section-nav" aria-label="Outbound workspace sections">
    <?php foreach ($outboundViews as $viewKey => $viewLabel): ?>
        <a href="<?= e(app_url('/app/outbound?view=' . rawurlencode($viewKey))) ?>"<?= $activeView === $viewKey ? ' aria-current="page"' : '' ?>><?= e($viewLabel) ?></a>
    <?php endforeach; ?>
</nav>

<?php if (in_array($activeView, ['compose', 'consent'], true) && $senderOptions === []): ?>
    <div class="notice notice-warning" role="status">
        <strong>No active sender number is assigned.</strong>
        <p>A Super Admin must link this account to NetSapiens and register an authorized sender number under <a href="<?= e(app_url('/admin/users')) ?>">User management</a>.</p>
    </div>
<?php endif; ?>

<?php if ($activeView === 'compose'): ?>
<div class="outbound-composer-workspace">
    <div class="outbound-mode-switch" role="tablist" aria-label="Choose an outbound message type">
        <button id="outbound-single-tab" type="button" role="tab" aria-controls="outbound-single-panel" aria-selected="<?= $activeComposerMode === 'single' ? 'true' : 'false' ?>" data-outbound-mode-trigger="single"<?= $activeComposerMode === 'single' ? '' : ' tabindex="-1"' ?>>Single message</button>
        <button id="outbound-campaign-tab" type="button" role="tab" aria-controls="outbound-campaign-panel" aria-selected="<?= $activeComposerMode === 'campaign' ? 'true' : 'false' ?>" data-outbound-mode-trigger="campaign"<?= $activeComposerMode === 'campaign' ? '' : ' tabindex="-1"' ?>>Bulk campaign</button>
    </div>
    <div id="outbound-single-panel" class="outbound-mode-panel" role="tabpanel" aria-labelledby="outbound-single-tab" data-outbound-mode-panel="single">
    <section class="panel outbound-compose-panel outbound-card" id="compose" aria-labelledby="compose-heading">
        <div class="panel-heading"><div><div class="eyebrow">01 · One-time delivery</div><h2 id="compose-heading">New message</h2></div><span class="outbound-card-mark" aria-hidden="true">SMS <b>+</b> MMS</span></div>
        <p class="field-help">Enter one or more recipients separated by commas or new lines. Group sends stop as a whole if any recipient has an active opt-out block.</p>
        <form action="<?= e(app_url('/app/outbound/message')) ?>" method="post" enctype="multipart/form-data" class="form-stack">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <?php if ($prefillSession !== ''): ?><input type="hidden" name="session_id" value="<?= e($prefillSession) ?>"><div class="notice notice-info">Replying in an existing conversation. Its participant list is checked again when the message is queued.<br>Cached conversation number (normalized): <strong><?= $cachedReplyNumber !== '' ? e($cachedReplyNumber) : 'Unavailable' ?></strong>. This is cached information, not provider verification.</div><?php endif; ?>
            <div class="field-grid">
                <div class="field"><label for="message_sender">From number</label><select id="message_sender" name="sms_number" required <?= $senderOptions === [] ? 'disabled' : '' ?><?= $prefillSession !== '' ? ' aria-describedby="message-sender-help"' : '' ?>><?php if ($prefillSession !== '' && $composeSender === ''): ?><option value="" selected disabled>Choose a sender number</option><?php endif; ?><?php $renderSenderOptions($composeSender); ?></select><?php if ($prefillSession !== '' && $composeSender === ''): ?><span id="message-sender-help" class="field-help">The cached conversation number has no unique assigned match. Choose and verify the sender before replying. A different sender may appear in another conversation.</span><?php elseif ($prefillSession !== ''): ?><span id="message-sender-help" class="field-help">Suggested from the cached conversation number; verify before sending. A different sender may appear in another conversation.</span><?php endif; ?></div>
                <div class="field"><label for="message_schedule">Send at (optional)</label><input id="message_schedule" name="scheduled_local" type="datetime-local"><span class="field-help">Leave blank to send now; quiet hours may defer delivery. Future times use <?= e($preferences['timezone'] ?? 'UTC') ?> local time.</span></div>
            </div>
            <div class="field outbound-recipient-field" data-recipient-field data-recipient-limit="100">
                <label for="message_recipients"><?= $prefillSession !== '' ? 'Conversation participants' : 'Recipient phone number(s)' ?></label>
                <textarea id="message_recipients" name="recipients" rows="3" maxlength="20000" placeholder="+1 (555) 123-4567&#10;+1 (555) 765-4321" required data-recipient-input data-recipient-limit="100" <?= $prefillSession !== '' ? 'readonly aria-readonly="true"' : '' ?>><?= e($recipientText) ?></textarea>
                <div class="recipient-tools">
                    <?php if ($prefillSession === ''): ?><label class="recipient-csv-trigger">Upload CSV<input class="recipient-csv-input" type="file" accept=".csv,text/csv" data-recipient-csv></label><?php endif; ?>
                    <span class="recipient-count" data-recipient-count role="status" aria-live="polite">No recipients yet</span>
                </div>
                <?php if ($prefillSession === ''): ?><p class="field-help">Up to 100 unique numbers, separated by commas or new lines. CSV is read locally; use a <code>phone</code>/<code>number</code> column or one number per row.</p><?php endif; ?>
                <div class="recipient-chip-list" data-recipient-chips role="list" aria-label="Recipient validation preview"></div>
                <span class="recipient-import-status" data-recipient-csv-status role="status" aria-live="polite"></span>
            </div>
            <div class="field"><label for="message_body">Text message (optional with image)</label><textarea id="message_body" name="body" rows="4" maxlength="5000" placeholder="Write a text message…"></textarea><span class="field-help">Up to 5,000 characters. Attach an image without text for an image-only MMS; when both are provided, the app sends a separate SMS and MMS.</span></div>
            <div class="field image-upload-field">
                <label for="message_attachment">Image (optional)</label>
                <input class="outbound-file-input" id="message_attachment" name="attachment" type="file" accept="image/jpeg,image/png,image/webp" data-image-compress data-preview-target="message_image_preview" <?= $senderOptions === [] ? 'disabled' : '' ?>>
                <label class="outbound-upload-dropzone" for="message_attachment" data-image-dropzone>
                    <span class="outbound-dropzone-icon" aria-hidden="true">＋</span>
                    <span class="outbound-dropzone-copy"><strong>Drag and drop an image</strong><span>or <b>browse files</b></span></span>
                    <span class="outbound-dropzone-meta" data-image-dropzone-status>JPG · PNG · WebP<br>Up to 10 MiB</span>
                </label>
                <span class="field-help">Images are validated and compressed to 5 MB or less before private storage.</span>
                <div class="image-preview outbound-image-preview" data-image-preview-container hidden><img id="message_image_preview" alt="Selected message attachment preview"><span data-image-preview-status role="status" aria-live="polite"></span><button class="button button-small button-quiet" type="button" data-image-clear>Remove image</button></div>
            </div>
            <div class="button-row"><button class="button button-primary" type="submit" <?= $senderOptions === [] ? 'disabled' : '' ?>>Send message</button></div>
        </form>
    </section>
    </div>
    <div id="outbound-campaign-panel" class="outbound-mode-panel" role="tabpanel" aria-labelledby="outbound-campaign-tab" data-outbound-mode-panel="campaign">
    <section class="panel outbound-card outbound-campaign-card" id="campaign-create" aria-labelledby="campaign-create-heading">
        <div class="panel-heading"><div><div class="eyebrow">02 · Permission-based sending</div><h2 id="campaign-create-heading">Start a campaign</h2></div><span class="outbound-card-mark">Up to 500</span></div>
        <p class="field-help">Campaigns send one message per recipient so each opt-out can be checked independently. Throttling, pause/resume, per-recipient status, and bounded retries are handled by the worker.</p>
        <form action="<?= e(app_url('/app/outbound/campaign')) ?>" method="post" enctype="multipart/form-data" class="form-stack">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <div class="field"><label for="campaign_name">Campaign name</label><input id="campaign_name" name="name" maxlength="100" required placeholder="Appointment reminders"></div>
            <div class="field-grid">
                <div class="field"><label for="campaign_sender">From number</label><select id="campaign_sender" name="sms_number" required <?= $senderOptions === [] ? 'disabled' : '' ?>><?php $renderSenderOptions($defaultSender); ?></select></div>
                <div class="field"><label for="campaign_schedule">Start at (optional)</label><input id="campaign_schedule" name="scheduled_local" type="datetime-local"><span class="field-help">Leave blank to start as soon as the worker runs.</span></div>
                <div class="field"><label for="campaign_throttle">Messages per minute</label><input id="campaign_throttle" name="throttle_per_minute" type="number" min="1" max="60" value="30" required></div>
            </div>
            <div class="field outbound-recipient-field" data-recipient-field data-recipient-limit="500">
                <label for="campaign_recipients">Recipients</label>
                <textarea id="campaign_recipients" name="recipients" rows="4" maxlength="20000" placeholder="+1 (555) 123-4567&#10;+1 (555) 765-4321" required data-recipient-input data-recipient-limit="500"></textarea>
                <div class="recipient-tools">
                    <label class="recipient-csv-trigger">Upload CSV<input class="recipient-csv-input" type="file" accept=".csv,text/csv" data-recipient-csv></label>
                    <span class="recipient-count" data-recipient-count role="status" aria-live="polite">No recipients yet</span>
                </div>
                <p class="field-help">Maximum 500 unique numbers. No recorded opt-in is required; active opt-out blocks are enforced per recipient. CSV is read locally and should include a <code>phone</code>/<code>number</code> column or one number per row.</p>
                <div class="recipient-chip-list" data-recipient-chips role="list" aria-label="Recipient validation preview"></div>
                <span class="recipient-import-status" data-recipient-csv-status role="status" aria-live="polite"></span>
            </div>
            <div class="field"><label for="campaign_body">Message</label><textarea id="campaign_body" name="body" rows="3" maxlength="5000" required></textarea></div>
            <div class="field image-upload-field">
                <label for="campaign_attachment">Image (optional)</label>
                <input class="outbound-file-input" id="campaign_attachment" name="attachment" type="file" accept="image/jpeg,image/png,image/webp" data-image-compress data-preview-target="campaign_image_preview" <?= $senderOptions === [] ? 'disabled' : '' ?>>
                <label class="outbound-upload-dropzone" for="campaign_attachment" data-image-dropzone>
                    <span class="outbound-dropzone-icon" aria-hidden="true">＋</span>
                    <span class="outbound-dropzone-copy"><strong>Drag and drop an image</strong><span>or <b>browse files</b></span></span>
                    <span class="outbound-dropzone-meta" data-image-dropzone-status>JPG · PNG · WebP<br>Up to 10 MiB</span>
                </label>
                <span class="field-help">Images are validated and compressed to 5 MB or less before private storage.</span>
                <div class="image-preview outbound-image-preview" data-image-preview-container hidden><img id="campaign_image_preview" alt="Selected campaign image preview"><span data-image-preview-status role="status" aria-live="polite"></span><button class="button button-small button-quiet" type="button" data-image-clear>Remove image</button></div>
            </div>
            <div class="outbound-campaign-permission-note" role="note"><strong>Permission-first sending</strong><span>Active opt-outs stay blocked for each recipient. You must be authorized to message everyone listed; campaign sends are throttled and rechecked by the worker.</span></div>
            <label class="checkbox-field outbound-campaign-confirm"><input type="checkbox" name="confirm_consent" value="1" required><span>I confirm I’m authorized to send this campaign to the listed recipients.</span></label>
            <div class="button-row"><button class="button button-primary" type="submit" <?= $senderOptions === [] ? 'disabled' : '' ?>>Create campaign</button></div>
        </form>
    </section>
    </div>
</div>
<?php endif; ?>

<?php if ($activeView === 'consent'): ?>
<section class="panel outbound-card outbound-consent-card" id="consent" aria-labelledby="consent-heading">
        <div class="panel-heading"><div><div class="eyebrow">03 · STOP / START controls</div><h2 id="consent-heading">Record recipient consent</h2></div><span class="outbound-card-mark">Owner-scoped</span></div>
        <p class="field-help">Consent records are optional for sending. Record preferences accurately; an opted-out or revoked recipient stays blocked until a later opt-in is recorded. Application records do not replace required legal review.</p>
        <form action="<?= e(app_url('/app/outbound/consent')) ?>" method="post" class="form-stack">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <div class="field-grid">
                <div class="field"><label for="consent_sender">Sender number</label><select id="consent_sender" name="sms_number" required <?= $senderOptions === [] ? 'disabled' : '' ?>><?php $renderSenderOptions($defaultSender); ?></select></div>
                <div class="field"><label for="consent_remote">Recipient number</label><input id="consent_remote" name="remote_number" type="tel" maxlength="24" required placeholder="15551234567"></div>
                <div class="field"><label for="consent_status">Status</label><select id="consent_status" name="consent_status"><option value="opted_in">Opted in</option><option value="opted_out">Opted out</option><option value="revoked">Revoked</option></select></div>
                <div class="field"><label for="consent_source">Evidence source</label><input id="consent_source" name="source" maxlength="100" required placeholder="Web form, signed form, verbal…"></div>
            </div>
            <div class="field"><label for="consent_text">Evidence note</label><textarea id="consent_text" name="consent_text" rows="2" maxlength="1000" placeholder="Describe the permission or opt-out record (avoid unnecessary sensitive information)."></textarea></div>
            <div class="button-row"><button class="button button-secondary" type="submit" <?= $senderOptions === [] ? 'disabled' : '' ?>>Save consent record</button></div>
        </form>
        <?php if ($recentConsentRows !== []): ?>
            <div class="table-wrap"><table class="data-table compact-table"><thead><tr><th>Recipient</th><th>Sender</th><th>Status</th><th>Source · recorded UTC</th></tr></thead><tbody>
                <?php foreach ($recentConsentRows as $consent): ?>
                    <tr>
                        <td data-label="Recipient"><?= e($formatPhoneNumber($consent['remote_number'] ?? '')) ?></td>
                        <td data-label="Sender"><?= e($formatPhoneNumber($consent['sms_number'] ?? '')) ?></td>
                        <td data-label="Status"><span class="consent-status-badge <?= e($consentClass((string) ($consent['consent_status'] ?? ''))) ?>"><?= e($consentLabel((string) ($consent['consent_status'] ?? ''))) ?></span></td>
                        <td data-label="Source / recorded"><strong><?= e($consent['source'] ?? '') ?></strong><span class="table-subtext">Recorded <?= e($consent['occurred_at'] ?? '') ?> UTC</span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($activeView === 'automation'): ?>
<div class="outbound-automation-preferences">
    <section class="panel outbound-card" id="preferences" aria-labelledby="preferences-heading">
        <div class="panel-heading"><div><div class="eyebrow">04 · Personal delivery window</div><h2 id="preferences-heading">Quiet hours</h2></div><span class="outbound-card-mark"><?= (int) ($preferences['quiet_hours_enabled'] ?? 0) === 1 ? 'Enabled' : 'Optional' ?></span></div>
        <p class="field-help">Any queued message due inside this window will be deferred to the next local end time. Preferences apply to scheduled messages and campaigns for this account.</p>
        <form action="<?= e(app_url('/app/outbound/preferences')) ?>" method="post" class="form-stack">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <label class="checkbox-field"><input type="checkbox" name="quiet_hours_enabled" value="1" <?= (int) ($preferences['quiet_hours_enabled'] ?? 0) === 1 ? 'checked' : '' ?>><span>Enable quiet hours</span></label>
            <div class="field-grid">
                <div class="field"><label for="quiet_start">Quiet from</label><input id="quiet_start" name="quiet_hours_start" type="time" value="<?= e($preferences['quiet_hours_start'] ?? '21:00') ?>" required></div>
                <div class="field"><label for="quiet_end">Quiet until</label><input id="quiet_end" name="quiet_hours_end" type="time" value="<?= e($preferences['quiet_hours_end'] ?? '08:00') ?>" required></div>
                <div class="field"><label for="quiet_timezone">Timezone</label><input id="quiet_timezone" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" value="<?= e((string) ($preferences['timezone'] ?? 'UTC')) ?>" required><span class="field-help">Start typing to search available timezones.</span></div>
            </div>
            <div class="button-row"><button class="button button-secondary" type="submit">Save quiet hours</button></div>
        </form>
    </section>
</div>

<section class="panel outbound-card outbound-rules-card" id="auto-replies" aria-labelledby="auto-replies-heading">
    <div class="panel-heading"><div><div class="eyebrow">05 · Inbound automation</div><h2 id="auto-replies-heading"><?= $editing !== null ? 'Edit automatic reply rule' : 'Automatic reply rules' ?></h2></div><span class="status-pill"><?= count($replyRules) ?> rules</span></div>
    <p class="field-help">Inbound STOP/START updates the sender-and-recipient preference before any reply is queued. HELP gets a standard response, or an active matching rule. Custom auto-replies need no recorded opt-in, but active opt-outs suppress them. Rules are checked by priority, local date/weekly windows, and sender/recipient/rule-scoped cooldowns.</p>
    <?php if ($senderOptions === []): ?>
        <div class="notice notice-warning">An active sender number is required before you can create an automatic reply rule.</div>
    <?php else: ?>
        <form action="<?= e(app_url('/app/outbound/auto-replies')) ?>" method="post" class="form-stack">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="id" value="<?= $editing !== null ? (int) $editing['id'] : '' ?>">
            <div class="field-grid">
                <div class="field"><label for="rule_name">Rule name</label><input id="rule_name" name="name" maxlength="80" required value="<?= e($editing['name'] ?? '') ?>" placeholder="Store hours request"></div>
                <div class="field"><label for="rule_sender">Sender number</label><select id="rule_sender" name="sms_number" required><?php $renderSenderOptions($selectedRuleSender); ?></select></div>
                <div class="field"><label for="rule_priority">Priority</label><input id="rule_priority" name="priority" type="number" min="-100000" max="100000" value="<?= e($editing['priority'] ?? 100) ?>" required><span class="field-help">Higher values are evaluated first; ties use creation order.</span></div>
                <div class="field"><label for="rule_schedule_type">Schedule</label><select id="rule_schedule_type" name="schedule_type" required><option value="weekly" <?= ($editing['schedule_type'] ?? 'weekly') === 'weekly' ? 'selected' : '' ?>>Weekly windows</option><option value="date_range" <?= ($editing['schedule_type'] ?? '') === 'date_range' ? 'selected' : '' ?>>Date range</option></select></div>
                <div class="field"><label for="rule_starts_at">Active from (optional for weekly)</label><input id="rule_starts_at" name="starts_at" type="date" value="<?= e($editing['starts_at'] ?? '') ?>"></div>
                <div class="field"><label for="rule_ends_at">Active through (end date inclusive)</label><input id="rule_ends_at" name="ends_at" type="date" value="<?= e($editing['ends_at'] ?? '') ?>"></div>
                <div class="field"><label for="rule_timezone">Schedule timezone</label><input id="rule_timezone" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" value="<?= e($selectedRuleTimezone) ?>" required><span class="field-help">Start typing to search available timezones.</span></div>
                <div class="field"><label for="rule_cooldown">Cooldown (hours)</label><input id="rule_cooldown" name="cooldown_hours" type="number" min="0" max="8760" value="<?= e($editing['cooldown_hours'] ?? 24) ?>" required><span class="field-help">Set 0 to disable cooldown.</span></div>
            </div>
            <div class="field"><label for="rule_keywords">Keyword triggers</label><textarea id="rule_keywords" name="keywords" rows="3" maxlength="4000" required placeholder="hours&#10;open now"><?= e($editing !== null ? implode("\n", $editing['triggers'] ?? []) : '') ?></textarea><span class="field-help">One keyword or phrase per line. Matching is case-insensitive and uses substring matching. STOP, START, and HELP are reserved compliance keywords.</span></div>
            <div class="field"><label for="rule_response">Automatic reply</label><textarea id="rule_response" name="message_text" rows="3" maxlength="5000" required placeholder="Our hours are Monday to Friday, 9 AM to 5 PM."><?= e($editing['message_text'] ?? '') ?></textarea></div>
            <fieldset class="auto-reply-week-grid"><legend>Weekly windows (only used for a weekly schedule)</legend>
                <?php foreach ($ruleDays as $day => $dayName): ?>
                    <?php $dayWindows = $selectedRuleWindows[$day] ?? []; $dayWindow = is_array($dayWindows) && isset($dayWindows[0]) ? $dayWindows[0] : []; ?>
                    <div class="auto-reply-day">
                        <label class="checkbox-field"><input type="checkbox" name="day_<?= $day ?>_enabled" value="1" <?= $dayWindow !== [] ? 'checked' : '' ?>><span><?= e($dayName) ?></span></label>
                        <label class="visually-hidden" for="day_<?= $day ?>_start">Start time <?= e($dayName) ?></label><input id="day_<?= $day ?>_start" name="day_<?= $day ?>_start" type="time" value="<?= e($dayWindow['start_time'] ?? '09:00') ?>" aria-label="<?= e($dayName) ?> window start">
                        <span aria-hidden="true">to</span>
                        <label class="visually-hidden" for="day_<?= $day ?>_end">End time <?= e($dayName) ?></label><input id="day_<?= $day ?>_end" name="day_<?= $day ?>_end" type="time" value="<?= e($dayWindow['end_time'] ?? '17:00') ?>" aria-label="<?= e($dayName) ?> window end">
                    </div>
                <?php endforeach; ?>
            </fieldset>
            <label class="checkbox-field"><input type="checkbox" name="enabled" value="1" <?= $editing === null || !empty($editing['enabled']) ? 'checked' : '' ?>><span>Enable this rule</span></label>
            <div class="button-row"><button class="button button-primary" type="submit"><?= $editing !== null ? 'Save rule' : 'Create rule' ?></button><?php if ($editing !== null): ?><a class="button button-secondary" href="<?= e(app_url('/app/outbound?view=automation#auto-replies')) ?>">Cancel edit</a><?php endif; ?></div>
        </form>
    <?php endif; ?>

    <?php if ($replyRules === []): ?>
        <p class="inbox-empty">No automatic reply rules have been created.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Rule</th><th>Triggers</th><th>Schedule</th><th>Priority · cooldown</th><th>Status · actions</th></tr></thead><tbody>
            <?php foreach ($replyRules as $rule): ?>
                <tr>
                    <td data-label="Rule"><strong><?= e($rule['name']) ?></strong><span class="table-subtext"><?= e($formatPhoneNumber($rule['sms_number'] ?? '')) ?> · <?= e($rule['timezone']) ?></span></td>
                    <td data-label="Triggers"><?= e(implode(', ', $rule['triggers'])) ?></td>
                    <td data-label="Schedule"><?= e($formatRuleSchedule($rule)) ?></td>
                    <td data-label="Priority / cooldown"><?= e($rule['priority']) ?><span class="table-subtext"><?= e($rule['cooldown_hours']) ?> hour(s)</span></td>
                    <td data-label="Status / actions"><span class="status-text status-<?= !empty($rule['enabled']) ? 'sent' : 'cancelled' ?>"><?= !empty($rule['enabled']) ? 'enabled' : 'disabled' ?></span><div class="button-row"><a class="button button-small button-secondary" href="<?= e(app_url('/app/outbound?view=automation&edit_rule=' . (int) $rule['id'] . '#auto-replies')) ?>">Edit</a><form action="<?= e(app_url('/app/outbound/auto-replies/' . (int) $rule['id'] . '/delete')) ?>" method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><button class="button button-small button-quiet" type="submit">Delete</button></form></div></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($activeView === 'queue'): ?>
<section class="panel outbound-card outbound-table-card" id="scheduled" aria-labelledby="scheduled-heading">
    <div class="panel-heading"><div><div class="eyebrow">06 · Delivery queue</div><h2 id="scheduled-heading">Scheduled messages</h2></div><span class="status-pill status-queued"><?= count($scheduledRows) ?> recent</span></div>
    <?php if ($scheduledRows === []): ?><p class="inbox-empty">No messages are queued yet.</p><?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>To</th><th>Type · message</th><th>Scheduled time</th><th>Status</th><th>Delivery control</th></tr></thead><tbody>
            <?php foreach ($scheduledRows as $scheduled): ?>
                <?php
                $recipients = json_decode((string) $scheduled['recipients_json'], true);
                $recipientSummary = is_array($recipients)
                    ? implode(', ', array_map($formatPhoneNumber, array_map('strval', $recipients)))
                    : $formatPhoneNumber($scheduled['recipient_number'] ?? '');
                ?>
                <tr>
                    <td data-label="To"><?= e($recipientSummary) ?></td>
                    <td data-label="Type / message"><strong><?= e(strtoupper((string) $scheduled['message_type'])) ?></strong><span class="table-subtext"><?= e($scheduled['body']) ?></span></td>
                    <td data-label="Scheduled time"><?= e($scheduled['scheduled_at']) ?><span class="table-subtext"><?= e($scheduled['timezone']) ?></span></td>
                    <td data-label="Status"><span class="status-text status-<?= e($scheduled['status']) ?>"><?= e($scheduled['status']) ?></span><?php if ($scheduled['last_error_code']): ?><span class="table-subtext"><?= e($scheduled['last_error_code']) ?></span><?php endif; ?></td>
                    <td data-label="Delivery control">
                        <?php if ($scheduled['status'] === 'queued'): ?>
                            <form action="<?= e(app_url('/app/outbound/scheduled/' . (int) $scheduled['id'])) ?>" method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><input type="hidden" name="action" value="cancel"><button class="button button-small button-secondary" type="submit">Cancel</button></form>
                        <?php elseif ($scheduled['status'] === 'failed' && $scheduled['last_error_code'] === 'delivery_uncertain'): ?>
                            <form action="<?= e(app_url('/app/outbound/scheduled/' . (int) $scheduled['id'])) ?>" method="post" class="form-stack compact-control-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><input type="hidden" name="action" value="retry_uncertain"><label class="checkbox-field"><input type="checkbox" name="confirm_not_delivered" value="1" required><span>I verified this was not delivered</span></label><button class="button button-small button-secondary" type="submit">Retry once</button></form>
                        <?php else: ?><span class="muted">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>

<section class="panel outbound-card outbound-table-card" id="campaign-controls" aria-labelledby="campaign-controls-heading">
    <div class="panel-heading"><div><div class="eyebrow">07 · Delivery control</div><h2 id="campaign-controls-heading">Your campaigns</h2></div><span class="status-pill"><?= count($campaignRows) ?> recent</span></div>
    <?php if ($campaignRows === []): ?><p class="inbox-empty">No campaigns have been created.</p><?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Campaign</th><th>Progress</th><th>Start</th><th>Status</th><th>Actions</th></tr></thead><tbody>
            <?php foreach ($campaignRows as $campaign): ?>
                <tr>
                    <td data-label="Campaign"><strong><?= e($campaign['name']) ?></strong><span class="table-subtext"><?= e($formatPhoneNumber($campaign['sms_number'] ?? '')) ?> · <?= e($campaign['throttle_per_minute']) ?>/min</span></td>
                    <td data-label="Progress"><?= e($campaign['sent_count'] ?? 0) ?> sent · <?= e($campaign['pending_count'] ?? 0) ?> pending · <?= e($campaign['blocked_count'] ?? 0) ?> blocked</td>
                    <td data-label="Start"><?= e($campaign['scheduled_at']) ?><span class="table-subtext"><?= e($campaign['timezone']) ?></span></td>
                    <td data-label="Status"><span class="status-text status-<?= e($campaign['status']) ?>"><?= e($campaign['status']) ?></span><?php if ((int) ($campaign['uncertain_count'] ?? 0) > 0): ?><span class="table-subtext"><?= e($campaign['uncertain_count']) ?> delivery uncertain</span><?php endif; ?></td>
                    <td class="table-actions" data-label="Actions">
                        <?php if (in_array($campaign['status'], ['queued', 'running'], true)): ?>
                            <form action="<?= e(app_url('/app/outbound/campaigns/' . (int) $campaign['id'])) ?>" method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><input type="hidden" name="action" value="pause"><button class="button button-small button-secondary" type="submit">Pause</button></form>
                            <form action="<?= e(app_url('/app/outbound/campaigns/' . (int) $campaign['id'])) ?>" method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><input type="hidden" name="action" value="cancel"><button class="button button-small button-quiet" type="submit">Cancel</button></form>
                        <?php elseif ($campaign['status'] === 'paused'): ?>
                            <form action="<?= e(app_url('/app/outbound/campaigns/' . (int) $campaign['id'])) ?>" method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><input type="hidden" name="action" value="resume"><button class="button button-small button-secondary" type="submit">Resume</button></form>
                            <?php if ((int) ($campaign['uncertain_count'] ?? 0) > 0): ?><form action="<?= e(app_url('/app/outbound/campaigns/' . (int) $campaign['id'])) ?>" method="post" class="form-stack compact-control-form"><input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>"><input type="hidden" name="action" value="retry_uncertain"><label class="checkbox-field"><input type="checkbox" name="confirm_not_delivered" value="1" required><span>Verify uncertain sends were not delivered</span></label><button class="button button-small button-secondary" type="submit">Retry uncertain</button></form><?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
<?php require __DIR__ . '/partials/timezone-suggestions.php'; ?>
