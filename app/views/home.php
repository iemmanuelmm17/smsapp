<?php
$currentUser = is_array($currentUser ?? null) ? $currentUser : [];
$dashboard = is_array($dashboard ?? null) ? $dashboard : [];
$nsLink = is_array($nsLink ?? null) ? $nsLink : null;
$username = trim((string) ($currentUser['username'] ?? ''));
$greetingName = $username !== '' ? $username : 'there';
$roleLabel = ucfirst(str_replace('_', ' ', (string) ($currentUser['role'] ?? 'user')));
$activeCampaignCount = (int) ($dashboard['active_campaigns'] ?? 0);
?>
<div class="overview-page">
    <section class="overview-hero" aria-labelledby="overview-title">
        <div class="overview-hero-copy">
            <div class="eyebrow"><span class="overview-live-indicator" aria-hidden="true"></span>Workspace · Account overview</div>
            <h1 id="overview-title">Welcome back, <?= e($greetingName) ?>.</h1>
            <p class="muted">Your messages, contacts, and account activity—together in one place.</p>
            <div class="overview-hero-actions">
                <a class="button button-primary" href="<?= e(app_url('/app/inbox')) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 5.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2Z"/><path d="M3.5 14h4l1.8 2.2h5.4l1.8-2.2h4"/></svg>
                    <span>Open Inbox</span>
                </a>
                <a class="button button-quiet" href="<?= e(app_url('/app/outbound')) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg>
                    <span>Compose or manage campaigns</span>
                </a>
            </div>
        </div>

        <aside class="overview-account-card" aria-label="Signed-in account details">
            <div class="overview-account-topline">
                <span class="overview-account-kicker">Account snapshot</span>
                <span class="overview-link-state <?= $nsLink !== null ? 'is-linked' : 'is-unlinked' ?>"><span aria-hidden="true"></span><?= $nsLink !== null ? 'Identity linked' : 'App-only' ?></span>
            </div>
            <div class="overview-profile">
                <span class="overview-profile-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="3.2"/><path d="M5 20v-1.3a7 7 0 0 1 14 0V20"/></svg></span>
                <div class="overview-profile-copy"><strong><?= e($greetingName) ?></strong><span><?= e((string) ($currentUser['email'] ?? '')) ?></span></div>
            </div>
            <dl class="overview-account-details">
                <div><dt>Access role</dt><dd><?= e($roleLabel) ?></dd></div>
                <?php if ($nsLink !== null): ?>
                    <div class="overview-account-domain"><dt>NetSapiens identity</dt><dd><?= e((string) ($nsLink['ns_user'] ?? '')) ?>@<?= e((string) ($nsLink['ns_domain'] ?? '')) ?></dd></div>
                    <div><dt>Timezone</dt><dd><?= e((string) ($nsLink['timezone'] ?? '')) ?></dd></div>
                <?php else: ?>
                    <div class="overview-account-domain"><dt>NetSapiens identity</dt><dd>Not linked</dd></div>
                <?php endif; ?>
            </dl>
            <?php if ($nsLink === null): ?>
                <p class="overview-account-hint">Ask a Super Admin to configure your provider identity. App-only contacts, groups, and CSV workflows remain available.</p>
            <?php else: ?>
                <p class="overview-account-hint">Account and role access are checked on the server.</p>
            <?php endif; ?>
        </aside>
    </section>

    <section class="overview-metrics" aria-label="Your current usage">
        <article class="metric-card overview-metric">
            <div class="overview-metric-heading"><span class="overview-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2Z"/><path d="M3.5 14h4l1.8 2.2h5.4l1.8-2.2h4"/></svg></span><span class="metric-label">Active conversations</span></div>
            <strong class="overview-metric-value"><?= (int) ($dashboard['conversations'] ?? 0) ?></strong>
            <span class="metric-footnote"><b><?= (int) ($dashboard['unread'] ?? 0) ?></b> unread in Inbox</span>
        </article>
        <article class="metric-card overview-metric">
            <div class="overview-metric-heading"><span class="overview-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5h16v11H9l-5 4V5Z"/><path d="M8 9h8M8 12.5h5"/></svg></span><span class="metric-label">Messages · 30 days</span></div>
            <strong class="overview-metric-value"><?= (int) ($dashboard['messages_30d'] ?? 0) ?></strong>
            <span class="metric-footnote"><?= (int) ($dashboard['inbound_30d'] ?? 0) ?> inbound · <?= (int) ($dashboard['outbound_30d'] ?? 0) ?> outbound</span>
        </article>
        <article class="metric-card overview-metric">
            <div class="overview-metric-heading"><span class="overview-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M6 4v6M18 4v6M5 12h6v6H5zM14 13h5M14 17h5"/></svg></span><span class="metric-label">Pending sends</span></div>
            <strong class="overview-metric-value"><?= (int) ($dashboard['pending_sends'] ?? 0) ?></strong>
            <span class="metric-footnote"><?= $activeCampaignCount ?> <?= $activeCampaignCount === 1 ? 'campaign' : 'campaigns' ?> queued, running, or paused</span>
        </article>
        <article class="metric-card overview-metric">
            <div class="overview-metric-heading"><span class="overview-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19v-1.4a5.5 5.5 0 0 1 11 0V19M16 5.3a3.2 3.2 0 0 1 0 6.1M17 14.4a5.5 5.5 0 0 1 3.5 5.1"/></svg></span><span class="metric-label">Your contacts</span></div>
            <strong class="overview-metric-value"><?= (int) ($dashboard['contacts'] ?? 0) ?></strong>
            <span class="metric-footnote">Personal and app-only records</span>
        </article>
        <article class="metric-card overview-metric">
            <div class="overview-metric-heading"><span class="overview-metric-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg></span><span class="metric-label">Email notifications</span></div>
            <strong class="overview-metric-value"><?= (int) ($dashboard['notifications_queued'] ?? 0) ?></strong>
            <span class="metric-footnote">Queued or currently being sent</span>
        </article>
    </section>

    <section class="overview-shortcuts" aria-labelledby="overview-shortcuts-title">
        <div class="overview-section-heading">
            <div><div class="eyebrow">Your workspace</div><h2 id="overview-shortcuts-title">Pick up where you left off</h2></div>
            <p class="muted">Quick access to the tools you use every day.</p>
        </div>
        <div class="overview-shortcut-grid">
            <a class="overview-shortcut" href="<?= e(app_url('/app/inbox')) ?>">
                <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2Z"/><path d="M3.5 14h4l1.8 2.2h5.4l1.8-2.2h4"/><path d="m8 9 2.4 2 5.6-3"/></svg></span>
                <span class="overview-shortcut-copy"><span class="overview-shortcut-kicker">Conversations</span><strong>Open Inbox</strong><span>Read, reply, and organize your message threads.</span></span>
                <span class="overview-shortcut-arrow" aria-hidden="true">→</span>
            </a>
            <a class="overview-shortcut" href="<?= e(app_url('/app/outbound')) ?>">
                <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg></span>
                <span class="overview-shortcut-copy"><span class="overview-shortcut-kicker">Outbound messaging</span><strong>Compose &amp; campaigns</strong><span>Write SMS or MMS, schedule sends, manage campaigns, and maintain recipient preferences.</span></span>
                <span class="overview-shortcut-arrow" aria-hidden="true">→</span>
            </a>
            <a class="overview-shortcut" href="<?= e(app_url('/app/contacts')) ?>">
                <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19v-1.4a5.5 5.5 0 0 1 11 0V19M16 5.3a3.2 3.2 0 0 1 0 6.1M17 14.4a5.5 5.5 0 0 1 3.5 5.1"/></svg></span>
                <span class="overview-shortcut-copy"><span class="overview-shortcut-kicker">Address book</span><strong>Manage contacts</strong><span>Organize records, groups, CSV imports, and app-level sharing.</span></span>
                <span class="overview-shortcut-arrow" aria-hidden="true">→</span>
            </a>
            <a class="overview-shortcut" href="<?= e(app_url('/app/reports')) ?>">
                <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5h16M7 16v-5M12 16V5M17 16v-7"/><path d="m5.5 8 5.8-4 5.6 3 2.1-1.2"/></svg></span>
                <span class="overview-shortcut-copy"><span class="overview-shortcut-kicker">Account insights</span><strong>View reports</strong><span>Review 7-, 30-, and 90-day account-scoped summaries. CSV exports contain aggregate counts only—no message bodies, recipient numbers, email addresses, or attachment data.</span></span>
                <span class="overview-shortcut-arrow" aria-hidden="true">→</span>
            </a>
            <a class="overview-shortcut" href="<?= e(app_url('/app/messages')) ?>">
                <span class="overview-shortcut-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 9a7 7 0 0 1 11.8-2L20 12M4 12l2.1 5a7 7 0 0 0 11.8-2"/></svg></span>
                <span class="overview-shortcut-copy"><span class="overview-shortcut-kicker">Provider sync</span><strong>Review synchronization</strong><span>Manage user-scoped webhook subscriptions, inspect the local session/message cache, and run bounded reconciliation after missed events.</span></span>
                <span class="overview-shortcut-arrow" aria-hidden="true">→</span>
            </a>
        </div>
    </section>

    <aside class="overview-safety-strip" aria-label="Messaging safeguards">
        <span class="overview-safety-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 6v5c0 5-3.4 8.3-8 10-4.6-1.7-8-5-8-10V6l8-3Z"/><path d="m8.5 12 2.2 2.2 4.8-5"/></svg></span>
        <div><strong>Messaging safeguards stay in the application and worker</strong><p>Recipient consent, opt-outs, sender assignment, and quiet-hours enforcement remain server/worker responsibilities. Provider writes run through the idempotent Windows worker.</p></div>
    </aside>
</div>
