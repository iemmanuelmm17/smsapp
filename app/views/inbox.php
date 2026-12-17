<?php
$baseParameters = ['folder' => $filters['folder']];
if ($filters['q'] !== '') {
    $baseParameters['q'] = $filters['q'];
}
if ($filters['status'] !== 'all') {
    $baseParameters['status'] = $filters['status'];
}
if ($filters['type'] !== 'all') {
    $baseParameters['type'] = $filters['type'];
}
$pageCursor = $sessionCursor !== '' ? ['cursor' => $sessionCursor] : [];
$inboxUrl = static function (array $extra = []) use ($baseParameters, $pageCursor): string {
    return app_url('/app/inbox?' . http_build_query(array_merge($baseParameters, $pageCursor, $extra), '', '&', PHP_QUERY_RFC3986));
};
$folderLabels = ['inbox' => 'Inbox', 'spam' => 'Spam', 'deleted' => 'Deleted'];
$currentFolderLabel = $folderLabels[$filters['folder']] ?? 'Inbox';
$currentFolderCount = 0;
foreach ($folders as $folder) {
    if (($folder['folder_key'] ?? '') === $filters['folder']) {
        $currentFolderCount = (int) ($folder['session_count'] ?? 0);
        break;
    }
}
$renderAction = static function (string $action, string $label, string $sessionId, string $returnSession = '') use ($csrfToken, $filters, $messageCursor, $sessionCursor): void {
    require __DIR__ . '/partials/inbox-action.php';
};
$selectedSessionId = is_array($selectedSession) ? (string) $selectedSession['session_id'] : '';
$threadReplyUrl = $selectedSessionId !== ''
    ? app_url('/app/outbound?' . http_build_query(['session' => $selectedSessionId], '', '&', PHP_QUERY_RFC3986))
    : app_url('/app/outbound');
$backToListUrl = $inboxUrl();
$inboxTimezone = new DateTimeZone('UTC');
try {
    $inboxTimezone = new DateTimeZone((string) ($currentUser['timezone'] ?? 'UTC'));
} catch (Throwable) {
    // An invalid profile timezone falls back to UTC for display only.
}
$inboxNow = new DateTimeImmutable('now', $inboxTimezone);
$formatInboxTime = static function (mixed $value) use ($inboxTimezone, $inboxNow): array {
    if (!is_string($value) || trim($value) === '') {
        return ['label' => 'Time unavailable', 'exact' => 'Time unavailable'];
    }
    try {
        $localTime = (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone($inboxTimezone);
    } catch (Throwable) {
        return ['label' => 'Time unavailable', 'exact' => 'Time unavailable'];
    }
    $localDate = $localTime->format('Y-m-d');
    $today = $inboxNow->format('Y-m-d');
    $yesterday = $inboxNow->modify('-1 day')->format('Y-m-d');
    $label = $localDate === $today ? $localTime->format('g:i A')
        : ($localDate === $yesterday ? 'Yesterday' : $localTime->format('M j, Y'));
    return ['label' => $label, 'exact' => $localTime->format('M j, Y g:i:s A T')];
};
$formatPhone = static function (string $value): string {
    if (preg_match('/\p{L}/u', $value) === 1) {
        return $value;
    }
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (strlen($digits) === 10) {
        return substr($digits, 0, 3) . ' ' . substr($digits, 3, 3) . ' ' . substr($digits, 6);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '1') && str_starts_with(trim($value), '+')) {
        return '+1 (' . substr($digits, 1, 3) . ') ' . substr($digits, 4, 3) . '-' . substr($digits, 7);
    }
    return $value;
};
$formatPhoneList = static function (string $value) use ($formatPhone): string {
    $parts = preg_split('/\s*([,;|])\s*/', trim($value), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];
    foreach ($parts as $index => $part) {
        if (in_array($part, [',', ';'], true)) {
            $parts[$index] = $part . ' ';
        } elseif ($part === '|') {
            $parts[$index] = ' | ';
        } elseif ($part !== '') {
            $parts[$index] = $formatPhone($part);
        }
    }
    return trim(implode('', $parts));
};
$avatarLabelFor = static function (string $name): string {
    $letterText = preg_replace('/[^\p{L}]+/u', ' ', trim($name)) ?? '';
    $words = preg_split('/\s+/u', trim($letterText), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $letters = [];
    foreach (array_slice($words, 0, 2) as $word) {
        if (preg_match('/^\p{L}/u', $word, $match) === 1) {
            $letters[] = strtoupper($match[0]);
        }
    }
    if ($letters !== []) {
        return implode('', $letters);
    }
    $digits = preg_replace('/\D+/', '', $name) ?? '';
    return strlen($digits) >= 2 ? substr($digits, -2) : ($digits !== '' ? $digits : '•');
};
$avatarToneFor = static fn (string $identity): int => hexdec(substr(hash('sha256', $identity), 0, 2)) % 6;
$mediaLabelFor = static fn (string $mime): string => str_starts_with(strtolower(trim($mime)), 'image/') ? 'Photo' : 'Attachment';
$formatMediaSize = static function (int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 * 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return number_format($bytes / (1024 * 1024), 1) . ' MB';
};
$selectedName = is_array($selectedSession)
    ? $formatPhoneList((string) ($selectedSession['session_name'] ?: ($selectedSession['remote'] ?: $selectedSession['smsani'])))
    : '';
$selectedInitial = $avatarLabelFor($selectedName);
$selectedAvatarTone = $avatarToneFor($selectedSessionId);
$hasActiveFilters = $filters['status'] !== 'all' || $filters['type'] !== 'all';
?>
<h1 class="sr-only">Inbox</h1>
<div class="inbox-workspace<?= $selectedSessionId !== '' ? ' has-selected' : '' ?>" data-inbox>
    <aside class="inbox-folders" aria-label="Message folders">
        <div class="inbox-folders-heading">
            <div class="eyebrow">Mailbox</div>
            <span class="inbox-private-label"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>Private</span>
        </div>
        <nav aria-label="Folders">
            <ul class="inbox-folder-list">
                <?php foreach ($folders as $folder): ?>
                    <?php
                    $folderKey = (string) $folder['folder_key'];
                    $folderName = (string) ($folderLabels[$folderKey] ?? $folder['name']);
                    $folderUrl = app_url('/app/inbox?' . http_build_query(['folder' => $folderKey], '', '&', PHP_QUERY_RFC3986));
                    ?>
                    <li>
                        <a href="<?= e($folderUrl) ?>"<?= $folderKey === $filters['folder'] ? ' aria-current="page"' : '' ?>>
                            <?php if ($folderKey === 'inbox'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5.5h16v14H4z"/><path d="M4 14h4l1.8 2h4.4l1.8-2h4"/></svg>
                            <?php elseif ($folderKey === 'spam'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 21 8v8l-9 5-9-5V8l9-5Z"/><path d="M12 8v5M12 16.5h.01"/></svg>
                            <?php else: ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"/></svg>
                            <?php endif; ?>
                            <span class="inbox-folder-name"><?= e($folderName) ?></span>
                            <span class="folder-count"><?= e((string) $folder['session_count']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>
        <a class="inbox-folder-settings" href="<?= e(app_url('/app/messages')) ?>" title="Manage message synchronization">Sync settings <span aria-hidden="true">→</span></a>
    </aside>

    <section class="inbox-list-pane" aria-labelledby="inbox-folder-heading">
        <header class="inbox-list-header">
            <h2 id="inbox-folder-heading" class="sr-only"><?= e($currentFolderLabel) ?> conversations</h2>
            <?php if ($canLoadProviderHistory): ?>
                <form action="<?= e(app_url('/app/messages/reconcile')) ?>" method="post" class="inbox-sync-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="return_to" value="inbox">
                    <label for="inbox-sync-limit">Sync recent</label>
                    <select id="inbox-sync-limit" name="session_limit" aria-label="Number of recent conversations to sync">
                        <option value="25">25</option><option value="50">50</option><option value="100">100</option>
                    </select>
                    <button type="submit" class="button button-secondary button-small">Sync</button>
                </form>
            <?php endif; ?>
            <span class="inbox-result-count" title="<?= e((string) $currentFolderCount) ?> total conversations in <?= e($currentFolderLabel) ?>" aria-label="<?= e((string) $currentFolderCount) ?> total conversations in <?= e($currentFolderLabel) ?>"><?= e((string) $currentFolderCount) ?></span>
        </header>

        <form action="<?= e(app_url('/app/inbox')) ?>" method="get" class="inbox-filter-form" role="search" aria-label="Search and filter conversations" data-inbox-filter-form>
            <input type="hidden" name="folder" value="<?= e($filters['folder']) ?>">
            <div class="inbox-search-row">
                <label class="sr-only" for="inbox-search">Search conversations</label>
                <div class="inbox-search-control">
                    <svg class="inbox-search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.3"/><path d="m16 16 4.3 4.3"/></svg>
                    <input id="inbox-search" name="q" type="search" maxlength="128" value="<?= e($filters['q']) ?>" placeholder="Search conversations" aria-describedby="inbox-search-help">
                    <span class="sr-only" id="inbox-search-help">Search cached message text and phone numbers. Up to eight terms; all must match one message.</span>
                    <kbd aria-hidden="true" title="Press slash to focus search">/</kbd>
                    <span class="inbox-search-tooltip" title="Search cached message text and phone numbers. Up to eight terms; all must match one message." aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                    </span>
                </div>
                <details class="inbox-filter-details">
                    <summary title="Filter conversations" aria-label="<?= $hasActiveFilters ? 'Filter conversations; filters applied' : 'Filter conversations' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M7 12h10m-7 6h4"/></svg>
                        <span>Filter</span>
                        <?php if ($hasActiveFilters): ?><span class="inbox-filter-active" aria-hidden="true"></span><span class="sr-only">Filters applied</span><?php endif; ?>
                    </summary>
                    <div class="inbox-filter-panel">
                        <div class="inbox-filter-row">
                            <div class="inbox-filter-field">
                                <label for="inbox-status-filter">Read state</label>
                                <select id="inbox-status-filter" name="status" data-inbox-auto-filter>
                                    <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All states</option>
                                    <option value="unread" <?= $filters['status'] === 'unread' ? 'selected' : '' ?>>Unread</option>
                                    <option value="read" <?= $filters['status'] === 'read' ? 'selected' : '' ?>>Read / not unread</option>
                                </select>
                            </div>
                            <div class="inbox-filter-field">
                                <label for="inbox-type-filter">Type</label>
                                <select id="inbox-type-filter" name="type" data-inbox-auto-filter>
                                    <option value="all" <?= $filters['type'] === 'all' ? 'selected' : '' ?>>All types</option>
                                    <option value="sms" <?= $filters['type'] === 'sms' ? 'selected' : '' ?>>SMS</option>
                                    <option value="mms" <?= $filters['type'] === 'mms' ? 'selected' : '' ?>>MMS</option>
                                </select>
                            </div>
                        </div>
                        <a class="inbox-filter-reset" href="<?= e(app_url('/app/inbox?' . http_build_query(['folder' => $filters['folder']], '', '&', PHP_QUERY_RFC3986))) ?>">Reset filters</a>
                    </div>
                </details>
                <button class="sr-only" type="submit">Search</button>
            </div>
        </form>

        <div class="inbox-list-toolbar">
            <p class="inbox-key-help" id="inbox-key-help">Use <kbd>j</kbd>/<kbd>k</kbd> or arrows to move between conversations.</p>
            <?php if ($sessions !== []): ?>
                <details class="inbox-export-details">
                    <summary aria-label="Export selected conversations">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 17v3h14v-3"/></svg>
                        <span>Export</span>
                    </summary>
                    <form id="bulk-export-form" action="<?= e(app_url('/app/conversations/export/zip')) ?>" method="post" class="inbox-export-form">
                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                        <label for="bulk-export-format">Download selected</label>
                        <select id="bulk-export-format" name="format">
                            <option value="text">Text files</option>
                            <option value="csv">CSV files</option>
                            <option value="pdf">PDF files</option>
                        </select>
                        <button class="button button-secondary button-small" type="submit">Download ZIP</button>
                        <span class="field-help">Select up to 20 conversations from this page.</span>
                    </form>
                </details>
            <?php endif; ?>
        </div>

        <?php if ($sessions === []): ?>
            <div class="inbox-empty" role="status">
                <span class="inbox-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5h16v13H4z"/><path d="m4 7 8 6 8-6"/></svg></span>
                <h3>No conversations found</h3>
                <p><?= $filters['q'] !== '' ? 'Try fewer or different words, or reset the current filters.' : 'New conversations will appear here as message events arrive or synchronization runs.' ?></p>
            </div>
        <?php else: ?>
            <div class="inbox-list-body">
                <ul class="conversation-list" aria-label="Conversations in <?= e($currentFolderLabel) ?>">
                    <?php foreach ($sessions as $session): ?>
                        <?php
                        $sessionId = (string) $session['session_id'];
                        $isSelected = $selectedSessionId !== '' && $selectedSessionId === $sessionId;
                        $isUnread = strtolower((string) $session['current_status']) === 'unread';
                        $rawDisplayName = (string) ($session['session_name'] !== '' ? $session['session_name'] : ($session['remote'] !== '' ? $session['remote'] : $session['smsani']));
                        $displayName = $formatPhoneList($rawDisplayName);
                        $initial = $avatarLabelFor($rawDisplayName);
                        $avatarTone = $avatarToneFor($sessionId);
                        $preview = (string) $session['last_mesg'];
                        $listMediaType = (string) ($session['last_mesg_media_type'] ?? '');
                        $listHasMedia = $listMediaType !== '' || strtolower((string) ($session['last_mesg_type'] ?? '')) === 'mms';
                        if ($preview === '' && $listHasMedia) {
                            $preview = $mediaLabelFor($listMediaType);
                        } elseif ($preview === '') {
                            $preview = 'No message preview';
                        }
                        $threadUrl = $inboxUrl(['session' => $sessionId]);
                        $messageType = strtoupper((string) ($session['last_mesg_type'] ?: 'SMS'));
                        $timeInfo = $formatInboxTime($session['last_timestamp'] ?? null);
                        $timeDateTime = is_string($session['last_timestamp'] ?? null) ? (string) $session['last_timestamp'] : '';
                        ?>
                        <li>
                            <article class="conversation-row<?= $isSelected ? ' is-selected' : '' ?><?= $isUnread ? ' is-unread' : '' ?>">
                                <label class="conversation-select"><input type="checkbox" name="session_ids[]" value="<?= e($sessionId) ?>" form="bulk-export-form"><span class="sr-only">Select <?= e($displayName !== '' ? $displayName : 'conversation') ?> for export</span></label>
                                <a class="conversation-link" data-inbox-thread href="<?= e($threadUrl) ?>" aria-describedby="inbox-key-help"<?= $isSelected ? ' aria-current="page"' : '' ?>>
                                    <span class="conversation-avatar avatar-tone-<?= $avatarTone ?>" aria-hidden="true"><?= e($initial) ?></span>
                                    <span class="conversation-copy">
                                        <span class="conversation-row-heading"><strong><?= e($displayName !== '' ? $displayName : 'Unknown conversation') ?></strong><time class="conversation-time" datetime="<?= e($timeDateTime) ?>" title="<?= e($timeInfo['exact']) ?>"><?= e($timeInfo['label']) ?></time></span>
                                        <span class="conversation-preview" title="<?= e($preview) ?>"><?= e($preview) ?></span>
                                        <span class="conversation-details"><span class="message-type-tag"><?= e($messageType) ?></span><?php if ($listHasMedia): ?><span class="media-type-tag"><?= e($mediaLabelFor($listMediaType)) ?></span><?php endif; ?><?php if ($isUnread): ?><span class="unread-label"><span class="unread-indicator" aria-hidden="true"></span>Unread</span><?php endif; ?></span>
                                    </span>
                                </a>
                                <details class="conversation-actions">
                                    <summary aria-label="More actions for <?= e($displayName !== '' ? $displayName : 'conversation') ?>"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg></summary>
                                    <div class="conversation-action-menu">
                                        <?php if ($filters['folder'] === 'deleted' || $filters['folder'] === 'spam'): ?>
                                            <?php $renderAction('restore', 'Restore to Inbox', $sessionId); ?>
                                        <?php else: ?>
                                            <?php $renderAction('spam', 'Move to Spam', $sessionId); ?>
                                            <?php $renderAction('delete', 'Move to Deleted', $sessionId); ?>
                                        <?php endif; ?>
                                        <?php if ($isUnread): ?>
                                            <?php $renderAction('read', 'Mark read', $sessionId); ?>
                                        <?php else: ?>
                                            <?php $renderAction('unread', 'Mark unread', $sessionId); ?>
                                        <?php endif; ?>
                                    </div>
                                </details>
                            </article>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($hasMoreSessions && is_string($nextSessionCursor)): ?>
                    <div class="inbox-pagination">
                        <span>Showing <?= count($sessions) ?> conversations on this page.</span>
                        <a class="button button-secondary button-small" rel="next" href="<?= e($inboxUrl(['cursor' => $nextSessionCursor])) ?>">Older conversations</a>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="inbox-thread-pane" aria-labelledby="thread-heading">
        <?php if (is_array($selectedSession)): ?>
            <?php
            $selectedRemote = $formatPhoneList((string) ($selectedSession['remote'] !== '' ? $selectedSession['remote'] : $selectedSession['smsani']));
            $selectedSender = $formatPhoneList((string) ($selectedSession['smsani'] ?? ''));
            $selectedFolderKey = (string) ($selectedSession['current_folder_key'] ?? 'inbox');
            ?>
            <header class="thread-header">
                <div class="thread-contact-row">
                    <a class="thread-back-button" href="<?= e($backToListUrl) ?>" aria-label="Back to conversations">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/><path d="M9 12h11"/></svg><span>Back</span>
                    </a>
                    <div class="thread-contact">
                        <span class="thread-contact-avatar avatar-tone-<?= $selectedAvatarTone ?>" aria-hidden="true"><?= e($selectedInitial) ?></span>
                        <div class="thread-contact-copy">
                            <div class="eyebrow">Conversation</div>
                            <h2 id="thread-heading"><?= e($selectedName !== '' ? $selectedName : 'Unknown conversation') ?></h2>
                            <p><span><?= e($selectedRemote) ?></span><?php if ($selectedSender !== ''): ?> <span aria-hidden="true">·</span> <span class="thread-route-sender">From <?= e($selectedSender) ?></span><?php endif; ?></p>
                        </div>
                    </div>
                </div>
                <div class="thread-actions" role="group" aria-label="Conversation actions">
                    <?php if (strtolower((string) $selectedSession['current_status']) === 'unread'): ?>
                        <?php $renderAction('read', 'Mark read', $selectedSessionId, $selectedSessionId); ?>
                    <?php else: ?>
                        <?php $renderAction('unread', 'Mark unread', $selectedSessionId, $selectedSessionId); ?>
                    <?php endif; ?>
                    <?php if (in_array($selectedFolderKey, ['deleted', 'spam'], true)): ?>
                        <?php $renderAction('restore', 'Restore', $selectedSessionId, $selectedSessionId); ?>
                    <?php else: ?>
                        <?php $renderAction('spam', 'Spam', $selectedSessionId, $selectedSessionId); ?>
                        <?php $renderAction('delete', 'Delete', $selectedSessionId, $selectedSessionId); ?>
                    <?php endif; ?>
                    <details class="thread-tools">
                        <summary title="Export conversation" aria-label="Export conversation">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 17v3h14v-3"/></svg><span>Export</span>
                        </summary>
                        <div class="thread-tools-menu">
                            <span class="thread-tools-label">Download conversation</span>
                            <a href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'text'], '', '&', PHP_QUERY_RFC3986))) ?>">Text</a>
                            <a href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'csv'], '', '&', PHP_QUERY_RFC3986))) ?>">CSV</a>
                            <a href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'pdf'], '', '&', PHP_QUERY_RFC3986))) ?>">PDF</a>
                        </div>
                    </details>
                </div>
            </header>
            <div class="thread-meta-bar">
                <span class="thread-cache-label"><span class="thread-cache-dot" aria-hidden="true"></span>Cached history · <?= e($selectedSession['ns_domain']) ?></span>
            </div>

            <ol class="message-list" id="thread-messages" aria-label="Messages in <?= e($selectedName !== '' ? $selectedName : 'conversation') ?>" data-message-list data-message-list-latest="<?= $isLatestMessagePage ? 'true' : 'false' ?>" data-session-id="<?= e($selectedSessionId) ?>">
                <li class="message-history-guidance" role="note">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                    <span>Older cached or provider history loads here.</span>
                </li>
                <?php if ($hasOlderMessages && is_string($olderMessageCursor)): ?>
                    <li class="message-history-loader message-history-loader-cached">
                        <a class="button button-secondary button-small" rel="prev" data-inbox-load-older href="<?= e($inboxUrl(['session' => $selectedSessionId, 'message_cursor' => $olderMessageCursor])) ?>">Load older cached messages</a>
                        <span data-cached-history-status role="status" aria-live="polite"></span>
                    </li>
                <?php endif; ?>
                <?php if ($isLatestMessagePage && $canLoadProviderHistory): ?>
                    <li class="message-history-loader message-history-loader-provider">
                        <button class="button button-quiet button-small" type="button" data-inbox-load-provider-history data-endpoint="<?= e(app_url('/app/inbox/history')) ?>" data-session-id="<?= e($selectedSessionId) ?>" data-start="<?= e((string) max(1, $cachedMessageCount + 1)) ?>">Load older provider history</button>
                        <span data-provider-history-status role="status" aria-live="polite"></span>
                    </li>
                <?php endif; ?>
                <?php if ($threadMessages === []): ?>
                    <li class="thread-empty-item">
                        <span class="thread-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5h16v13H4z"/><path d="m4 7 8 6 8-6"/></svg></span>
                        <h3>No cached messages yet</h3>
                        <p><?= $canLoadProviderHistory ? 'Use the history control above to fetch provider messages into your private cache.' : 'Messages will appear here after synchronization or when provider events arrive.' ?></p>
                    </li>
                <?php else: ?>
                    <?php foreach ($threadMessages as $message): ?>
                        <?php
                        $direction = strtolower((string) ($message['direction'] ?? 'inbound')) === 'outbound' ? 'outbound' : 'inbound';
                        // Prefer an unambiguous match to this conversation's own number for display,
                        // including cached provider records whose direction was incorrectly inferred.
                        $numberKey = static function (mixed $number): string {
                            $number = trim((string) $number);
                            if ($number === '' || preg_match('/[^0-9+().\s-]/', $number) === 1) {
                                return '';
                            }
                            $digits = preg_replace('/\D+/', '', $number) ?? '';
                            if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
                                $digits = substr($digits, 1);
                            }
                            return strlen($digits) >= 7 ? $digits : '';
                        };
                        $ownNumber = $numberKey($selectedSession['smsani'] ?? '');
                        $fromNumber = $numberKey($message['from_num'] ?? '');
                        $toNumber = $numberKey($message['to_num'] ?? '');
                        if ($ownNumber !== '' && (($fromNumber === $ownNumber) xor ($toNumber === $ownNumber))) {
                            $direction = $fromNumber === $ownNumber ? 'outbound' : 'inbound';
                        }
                        $messageText = (string) ($message['text'] ?? '');
                        $mediaType = (string) ($message['media_type'] ?? '');
                        $mediaSize = max(0, (int) ($message['media_size'] ?? 0));
                        $hasMediaMetadata = strtolower((string) ($message['type'] ?? '')) === 'mms' || $mediaType !== '' || $mediaSize > 0;
                        $messageMediaLabel = $mediaLabelFor($mediaType);
                        $mediaFiles = is_array($message['media_files'] ?? null) ? $message['media_files'] : [];
                        $messageStatus = strtolower(trim((string) ($message['inbox_status'] ?? $message['status'] ?? 'unknown')));
                        $messageStatusKey = $direction === 'inbound' ? 'received' : match ($messageStatus) {
                            'queued' => 'queued',
                            'sending' => 'sending',
                            'sent' => 'sent',
                            'delivered', 'complete', 'completed', 'success', 'successful' => 'delivered',
                            'read', 'seen' => 'read',
                            'failed', 'failure', 'undelivered', 'un-delivered', 'rejected', 'delivery-failed', 'delivery_failed' => 'failed',
                            'cancelled', 'canceled' => 'cancelled',
                            default => 'unknown',
                        };
                        $messageStatusLabel = match ($messageStatusKey) {
                            'queued' => 'Queued',
                            'sending' => 'Sending',
                            'sent' => 'Sent',
                            'delivered' => 'Delivered',
                            'read' => 'Read',
                            'received' => 'Received',
                            'failed' => 'Failed',
                            'cancelled' => 'Cancelled',
                            default => 'Status unavailable',
                        };
                        $messageId = max(0, (int) ($message['id'] ?? 0));
                        $messageOccurredAt = is_string($message['occurred_at'] ?? null) ? (string) $message['occurred_at'] : '';
                        $messageTimeInfo = $formatInboxTime($messageOccurredAt);
                        if ($messageText === '') {
                            $messageText = $hasMediaMetadata ? '[' . $messageMediaLabel . ' attachment]' : '[No text content]';
                        }
                        ?>
                        <li class="message-item message-<?= e($direction) ?>" data-message-id="<?= $messageId ?>">
                            <article class="message-bubble">
                                <header class="message-bubble-header">
                                    <span class="message-type-label"><?= e(strtoupper((string) ($message['type'] ?? 'SMS'))) ?></span>
                                    <time class="message-time" datetime="<?= e($messageOccurredAt) ?>" title="<?= e($messageTimeInfo['exact']) ?>"><?= e($messageTimeInfo['label']) ?></time>
                                </header>
                                <p class="message-body"><?= e($messageText) ?></p>
                                <?php if ($mediaFiles !== []): ?>
                                    <div class="message-attachments" role="group" aria-label="Stored message attachments">
                                        <?php foreach ($mediaFiles as $mediaFile): ?>
                                            <?php
                                            $mediaId = filter_var($mediaFile['id'] ?? null, FILTER_VALIDATE_INT);
                                            if ($mediaId === false || $mediaId < 1) {
                                                continue;
                                            }
                                            $mediaName = (string) ($mediaFile['original_name'] ?? 'Image attachment');
                                            $attachmentMime = (string) ($mediaFile['mime_type'] ?? '');
                                            $attachmentLabel = $mediaLabelFor($attachmentMime);
                                            $attachmentSize = max(0, (int) ($mediaFile['size'] ?? 0));
                                            $attachmentSummary = $attachmentLabel . ($attachmentSize > 0 ? ' · ' . $formatMediaSize($attachmentSize) : '');
                                            ?>
                                            <figure class="message-attachment-card">
                                                <a class="message-attachment-preview" href="<?= e(app_url('/app/media/' . (int) $mediaId . '/preview')) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open preview of <?= e($mediaName) ?>">
                                                    <img src="<?= e(app_url('/app/media/' . (int) $mediaId . '/preview')) ?>" alt="Preview of <?= e($mediaName) ?>" loading="lazy" decoding="async" data-message-preview>
                                                </a>
                                                <figcaption>
                                                    <span><strong><?= e($mediaName) ?></strong><small><?= e($attachmentSummary) ?></small></span>
                                                    <a class="button button-small button-secondary" href="<?= e(app_url('/app/media/' . (int) $mediaId . '/download')) ?>">Download</a>
                                                </figcaption>
                                            </figure>
                                        <?php endforeach; ?>
                                    </div>
                                <?php elseif ($hasMediaMetadata): ?>
                                    <div class="message-attachment message-attachment-metadata">
                                        <span class="message-attachment-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="4" width="17" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.3"/><path d="m4 17 5-5 3 3 2-2 6 5"/></svg></span>
                                        <span><strong><?= e($messageMediaLabel) ?></strong><small>Provider attachment metadata only<?php if ($mediaSize > 0): ?> · <?= e($formatMediaSize($mediaSize)) ?><?php endif; ?> · No private media file is available for this event.</small></span>
                                        <?php if ($canLoadProviderHistory && $messageId > 0): ?>
                                            <form action="<?= e(app_url('/app/inbox/media/retry')) ?>" method="post" class="message-media-retry-form">
                                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="message_id" value="<?= $messageId ?>">
                                                <input type="hidden" name="folder" value="<?= e((string) ($filters['folder'] ?? 'inbox')) ?>">
                                                <input type="hidden" name="q" value="<?= e((string) ($filters['q'] ?? '')) ?>">
                                                <input type="hidden" name="status" value="<?= e((string) ($filters['status'] ?? 'all')) ?>">
                                                <input type="hidden" name="type" value="<?= e((string) ($filters['type'] ?? 'all')) ?>">
                                                <input type="hidden" name="cursor" value="<?= e((string) ($sessionCursor ?? '')) ?>">
                                                <input type="hidden" name="return_session" value="<?= e($selectedSessionId) ?>">
                                                <input type="hidden" name="message_cursor" value="<?= e((string) ($messageCursor ?? '')) ?>">
                                                <button class="button button-small button-secondary" type="submit">Retry image import</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <footer class="message-bubble-footer">
                                    <span class="message-delivery-status status-<?= e($messageStatusKey) ?>" role="img" aria-label="Message status: <?= e($messageStatusLabel) ?>" title="<?= e($messageStatusLabel) ?>">
                                        <svg class="message-status-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <?php if (in_array($messageStatusKey, ['queued', 'sending'], true)): ?>
                                                <circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/>
                                            <?php elseif ($messageStatusKey === 'sent'): ?>
                                                <path d="m5 12 4 4L19 6"/>
                                            <?php elseif (in_array($messageStatusKey, ['delivered', 'read'], true)): ?>
                                                <path d="m3.5 12 4 4L17 6"/><path d="m10 16 1.5 1.5L21 8"/>
                                            <?php elseif ($messageStatusKey === 'received'): ?>
                                                <path d="M12 4v11m-4-4 4 4 4-4"/><path d="M5 18v2h14v-2"/>
                                            <?php elseif ($messageStatusKey === 'failed'): ?>
                                                <circle cx="12" cy="12" r="8.5"/><path d="M12 7v6M12 16h.01"/>
                                            <?php elseif ($messageStatusKey === 'cancelled'): ?>
                                                <circle cx="12" cy="12" r="8.5"/><path d="m8.5 8.5 7 7m0-7-7 7"/>
                                            <?php else: ?>
                                                <circle cx="12" cy="12" r="8.5"/><path d="M9.7 9a2.4 2.4 0 1 1 4 1.8c-1 .7-1.7 1.1-1.7 2.7M12 17h.01"/>
                                            <?php endif; ?>
                                        </svg>
                                        <span class="sr-only"><?= e($messageStatusLabel) ?></span>
                                    </span>
                                </footer>
                            </article>
                        </li>
                    <?php endforeach; ?>
                <?php endif; ?>
            </ol>
            <?php if (!$isLatestMessagePage): ?>
                <div class="inbox-pagination thread-pagination">
                    <a class="button button-quiet button-small" href="<?= e($inboxUrl(['session' => $selectedSessionId])) ?>">Latest messages</a>
                </div>
            <?php endif; ?>
            <?php if ($replyAvailable): ?>
                <form id="inbox-reply" action="<?= e(app_url('/app/outbound/message')) ?>" method="post" enctype="multipart/form-data" class="inbox-reply-composer image-upload-field" aria-label="Reply to <?= e($selectedName !== '' ? $selectedName : 'conversation') ?>">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="session_id" value="<?= e($selectedSessionId) ?>">
                    <input type="hidden" name="recipients" value="<?= e($replyRecipients) ?>">
                    <input type="hidden" name="scheduled_local" value="">
                    <input type="hidden" name="return_to_inbox" value="1">
                    <input type="hidden" name="return_session" value="<?= e($selectedSessionId) ?>">
                    <input type="hidden" name="return_folder" value="<?= e($filters['folder']) ?>">
                    <input type="hidden" name="return_q" value="<?= e($filters['q']) ?>">
                    <input type="hidden" name="return_status" value="<?= e($filters['status']) ?>">
                    <input type="hidden" name="return_type" value="<?= e($filters['type']) ?>">
                    <?php if ($sessionCursor !== ''): ?><input type="hidden" name="return_cursor" value="<?= e($sessionCursor) ?>"><?php endif; ?>
                    <label class="sr-only" for="inbox-reply-sender">Send from</label>
                    <select class="inbox-reply-sender" id="inbox-reply-sender" name="sms_number" required>
                        <?php foreach ($replySenders as $sender): ?>
                            <?php $senderNumber = (string) $sender['ns_number']; $senderLabel = (string) ($sender['label'] !== '' ? $sender['label'] : $senderNumber); ?>
                            <option value="<?= e($senderNumber) ?>" <?= $senderNumber === $replySmsNumber ? 'selected' : '' ?>><?= e($senderLabel) ?> · <?= e($senderNumber) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="sr-only" for="inbox-reply-body">Write a reply</label>
                    <textarea id="inbox-reply-body" name="body" rows="2" maxlength="5000" placeholder="Write a reply or attach an image…" data-reply-body></textarea>
                    <div class="image-preview inbox-reply-image-preview" data-image-preview-container hidden>
                        <img id="inbox-reply-image" alt="Selected image attachment preview">
                        <span data-image-preview-status></span>
                    </div>
                    <div class="inbox-reply-toolbar">
                        <div class="inbox-reply-tools">
                            <details class="reply-emoji-picker">
                                <summary aria-label="Insert emoji" title="Insert emoji"><span aria-hidden="true">☺</span></summary>
                                <div class="reply-emoji-menu" aria-label="Choose an emoji">
                                    <?php foreach (['🙂', '😀', '😂', '😍', '❤️', '👍', '🙏', '🎉'] as $emoji): ?>
                                        <button type="button" data-insert-emoji data-target="inbox-reply-body" aria-label="Insert <?= e($emoji) ?>"><?= e($emoji) ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                            <button class="inbox-reply-attach" type="button" data-open-attachment="inbox-reply-attachment" title="Attach an image">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.4 11.1-8.9 8.9a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/></svg><span>Attach</span>
                            </button>
                            <input class="inbox-reply-attachment-input" id="inbox-reply-attachment" name="attachment" type="file" accept="image/jpeg,image/png,image/webp" data-image-compress data-preview-target="inbox-reply-image" hidden>
                            <span class="inbox-reply-counter" data-reply-counter>0 / 5,000</span>
                        </div>
                        <details class="inbox-send-info">
                            <summary aria-label="Delivery and opt-out information" title="Replies send immediately unless quiet hours defer them; active opt-outs are checked before delivery.">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                                <span class="sr-only">Delivery information</span>
                            </summary>
                            <div class="inbox-send-info-popover" role="note">Replies send immediately unless quiet hours defer them. Sender assignment and active recipient opt-outs are checked before delivery. If you attach an image with text, the image-only MMS and text SMS are sent separately.</div>
                        </details>
                        <button class="button button-primary inbox-reply-send" type="submit">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg><span>Send reply</span>
                        </button>
                    </div>
                </form>
            <?php else: ?>
                <div class="inbox-reply-unavailable" role="status">
                    <p>Replies aren’t available for this conversation from the current sender settings. <a href="<?= e($threadReplyUrl) ?>">Open compose</a></p>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="thread-placeholder">
                <span class="thread-placeholder-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5h16v13H4z"/><path d="m4 7 8 6 8-6"/><path d="M8 15h3"/></svg></span>
                <div class="eyebrow">Your conversations</div>
                <h2 id="thread-heading">Select a conversation</h2>
                <p>Choose a message from the list to review its cached history, or start a new message.</p>
                <a class="button button-secondary" href="<?= e(app_url('/app/outbound')) ?>">Compose a message</a>
            </div>
        <?php endif; ?>
    </section>
</div>
