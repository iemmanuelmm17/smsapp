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
$selectedName = is_array($selectedSession)
    ? (string) ($selectedSession['session_name'] ?: ($selectedSession['remote'] ?: $selectedSession['smsani']))
    : '';
$selectedInitialMatches = [];
$selectedInitial = $selectedName !== '' && preg_match('/^./u', $selectedName, $selectedInitialMatches) === 1
    ? strtoupper($selectedInitialMatches[0])
    : '#';
$threadReplyUrl = $selectedSessionId !== ''
    ? app_url('/app/outbound?' . http_build_query(['session' => $selectedSessionId], '', '&', PHP_QUERY_RFC3986))
    : app_url('/app/outbound');
$backToListUrl = $inboxUrl();
?>
<section class="page-heading inbox-page-heading">
    <div>
        <div class="eyebrow">Conversations</div>
        <h1>Inbox</h1>
        <p class="muted">Find a conversation, review its cached history, and keep your workspace organized.</p>
    </div>
    <div class="inbox-heading-actions">
        <span class="inbox-heading-count"><strong><?= count($sessions) ?></strong> shown</span>
        <a class="button button-secondary" href="<?= e(app_url('/app/messages')) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 9a7 7 0 0 1 11.8-2L20 12M4 12l2.1 5a7 7 0 0 0 11.8-2"/></svg>
            <span>Sync settings</span>
        </a>
    </div>
</section>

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
        <p class="inbox-folder-note">Folders and read state are private to your account. Deleted conversations keep their cached history.</p>
        <a class="inbox-folder-settings" href="<?= e(app_url('/app/messages')) ?>">Manage synchronization <span aria-hidden="true">→</span></a>
    </aside>

    <section class="inbox-list-pane" aria-labelledby="inbox-folder-heading">
        <header class="inbox-list-header">
            <div>
                <div class="eyebrow">Current folder</div>
                <h2 id="inbox-folder-heading"><?= e($currentFolderLabel) ?></h2>
            </div>
            <span class="inbox-result-count" title="<?= e((string) $currentFolderCount) ?> total conversations in this folder"><?= e((string) $currentFolderCount) ?></span>
        </header>

        <form action="<?= e(app_url('/app/inbox')) ?>" method="get" class="inbox-filter-form" role="search" aria-label="Filter conversations">
            <input type="hidden" name="folder" value="<?= e($filters['folder']) ?>">
            <div class="inbox-search-field">
                <label for="inbox-search">Search conversations</label>
                <div class="inbox-search-control">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.3"/><path d="m16 16 4.3 4.3"/></svg>
                    <input id="inbox-search" name="q" type="search" maxlength="128" value="<?= e($filters['q']) ?>" placeholder="Number or message text" aria-describedby="inbox-search-help">
                    <kbd aria-hidden="true">/</kbd>
                </div>
                <span class="field-help" id="inbox-search-help">Search cached message text and phone numbers. Up to eight terms; all must match one message.</span>
            </div>
            <div class="inbox-filter-row">
                <div class="inbox-filter-field">
                    <label for="inbox-status-filter">Read state</label>
                    <select id="inbox-status-filter" name="status">
                        <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All states</option>
                        <option value="unread" <?= $filters['status'] === 'unread' ? 'selected' : '' ?>>Unread</option>
                        <option value="read" <?= $filters['status'] === 'read' ? 'selected' : '' ?>>Read / not unread</option>
                    </select>
                </div>
                <div class="inbox-filter-field">
                    <label for="inbox-type-filter">Type</label>
                    <select id="inbox-type-filter" name="type">
                        <option value="all" <?= $filters['type'] === 'all' ? 'selected' : '' ?>>All types</option>
                        <option value="sms" <?= $filters['type'] === 'sms' ? 'selected' : '' ?>>SMS</option>
                        <option value="mms" <?= $filters['type'] === 'mms' ? 'selected' : '' ?>>MMS</option>
                    </select>
                </div>
            </div>
            <div class="inbox-filter-actions">
                <button class="button button-primary" type="submit">Apply filters</button>
                <a class="button button-quiet button-small" href="<?= e(app_url('/app/inbox?' . http_build_query(['folder' => $filters['folder']], '', '&', PHP_QUERY_RFC3986))) ?>">Reset</a>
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
                        $displayName = (string) ($session['session_name'] !== '' ? $session['session_name'] : ($session['remote'] !== '' ? $session['remote'] : $session['smsani']));
                        $initialMatches = [];
                        $initial = $displayName !== '' && preg_match('/^./u', $displayName, $initialMatches) === 1
                            ? strtoupper($initialMatches[0])
                            : '#';
                        $preview = (string) $session['last_mesg'];
                        if ($preview === '' && $session['last_mesg_media_type'] !== '') {
                            $preview = 'Media attachment · ' . (string) $session['last_mesg_media_type'];
                        } elseif ($preview === '') {
                            $preview = 'No message preview';
                        }
                        $threadUrl = $inboxUrl(['session' => $sessionId]);
                        $messageType = strtoupper((string) ($session['last_mesg_type'] ?: 'SMS'));
                        $lastSender = (string) ($session['last_sender'] !== '' ? $session['last_sender'] : $session['smsani']);
                        ?>
                        <li>
                            <article class="conversation-row<?= $isSelected ? ' is-selected' : '' ?><?= $isUnread ? ' is-unread' : '' ?>">
                                <label class="conversation-select"><input type="checkbox" name="session_ids[]" value="<?= e($sessionId) ?>" form="bulk-export-form"><span class="sr-only">Select <?= e($displayName !== '' ? $displayName : 'conversation') ?> for export</span></label>
                                <a class="conversation-link" data-inbox-thread href="<?= e($threadUrl) ?>" aria-describedby="inbox-key-help"<?= $isSelected ? ' aria-current="page"' : '' ?>>
                                    <span class="conversation-avatar" aria-hidden="true"><?= e($initial) ?></span>
                                    <span class="conversation-copy">
                                        <span class="conversation-row-heading"><strong><?= e($displayName !== '' ? $displayName : 'Unknown conversation') ?></strong><span class="conversation-time"><?= e($session['last_timestamp'] ?? 'Time unavailable') ?></span></span>
                                        <span class="conversation-preview"><?= e($preview) ?></span>
                                        <span class="conversation-details"><span><?= e($lastSender) ?></span><span class="message-type-tag"><?= e($messageType) ?></span><?php if ($session['last_mesg_media_type'] !== ''): ?><span class="media-type-tag"><?= e($session['last_mesg_media_type']) ?></span><?php endif; ?><?php if ($isUnread): ?><span class="unread-label"><span class="unread-indicator" aria-hidden="true"></span>Unread</span><?php endif; ?></span>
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
            $selectedRemote = (string) ($selectedSession['remote'] !== '' ? $selectedSession['remote'] : $selectedSession['smsani']);
            $selectedSender = (string) ($selectedSession['smsani'] ?? '');
            ?>
            <header class="thread-header">
                <a class="thread-back-button" href="<?= e($backToListUrl) ?>" aria-label="Back to conversations">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/><path d="M9 12h11"/></svg><span>Inbox</span>
                </a>
                <div class="thread-contact">
                    <span class="thread-contact-avatar" aria-hidden="true"><?= e($selectedInitial) ?></span>
                    <div class="thread-contact-copy">
                        <div class="eyebrow">Conversation</div>
                        <h2 id="thread-heading"><?= e($selectedName !== '' ? $selectedName : 'Unknown conversation') ?></h2>
                        <p><?= e($selectedRemote) ?><?php if ($selectedSender !== ''): ?> <span aria-hidden="true">·</span> From <?= e($selectedSender) ?><?php endif; ?></p>
                    </div>
                </div>
                <a class="button button-primary thread-reply-button" href="<?= e($replyAvailable ? '#inbox-reply' : $threadReplyUrl) ?>"<?= $replyAvailable ? ' data-focus-reply' : '' ?> aria-label="Reply to this conversation">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg><span>Reply</span>
                </a>
            </header>
            <div class="thread-meta-bar">
                <span class="thread-cache-label"><span class="thread-cache-dot" aria-hidden="true"></span>Cached history · <?= e($selectedSession['ns_domain']) ?></span>
                <details class="thread-tools">
                    <summary><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg><span>Actions</span></summary>
                    <div class="thread-tools-menu">
                        <span class="thread-tools-label">Export conversation</span>
                        <a href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'text'], '', '&', PHP_QUERY_RFC3986))) ?>">Download text</a>
                        <a href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'csv'], '', '&', PHP_QUERY_RFC3986))) ?>">Download CSV</a>
                        <a href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'pdf'], '', '&', PHP_QUERY_RFC3986))) ?>">Download PDF</a>
                        <span class="thread-tools-divider" aria-hidden="true"></span>
                        <?php if (strtolower((string) $selectedSession['current_status']) === 'unread'): ?>
                            <?php $renderAction('read', 'Mark read', $selectedSessionId, $selectedSessionId); ?>
                        <?php else: ?>
                            <?php $renderAction('unread', 'Mark unread', $selectedSessionId, $selectedSessionId); ?>
                        <?php endif; ?>
                        <?php if ($selectedSession['current_folder_key'] === 'deleted' || $selectedSession['current_folder_key'] === 'spam'): ?>
                            <?php $renderAction('restore', 'Restore to Inbox', $selectedSessionId, $selectedSessionId); ?>
                        <?php else: ?>
                            <?php $renderAction('spam', 'Move to Spam', $selectedSessionId, $selectedSessionId); ?>
                            <?php $renderAction('delete', 'Move to Deleted', $selectedSessionId, $selectedSessionId); ?>
                        <?php endif; ?>
                    </div>
                </details>
            </div>

            <ol class="message-list" id="thread-messages" aria-label="Messages in <?= e($selectedName !== '' ? $selectedName : 'conversation') ?>" data-message-list data-message-list-latest="<?= $isLatestMessagePage ? 'true' : 'false' ?>" data-session-id="<?= e($selectedSessionId) ?>">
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
                        $direction = (string) ($message['direction'] ?? 'inbound');
                        $messageText = (string) ($message['text'] ?? '');
                        $mediaType = (string) ($message['media_type'] ?? '');
                        $mediaSize = max(0, (int) ($message['media_size'] ?? 0));
                        $hasMediaMetadata = strtolower((string) ($message['type'] ?? '')) === 'mms' || $mediaType !== '' || $mediaSize > 0;
                        $mediaFiles = is_array($message['media_files'] ?? null) ? $message['media_files'] : [];
                        $messageStatus = strtolower(trim((string) ($message['inbox_status'] ?? $message['status'] ?? 'unknown')));
                        $messageStatusLabel = match ($messageStatus) {
                            'queued' => 'Queued',
                            'sending' => 'Sending',
                            'sent' => 'Sent',
                            'delivered', 'complete', 'completed', 'success' => 'Delivered',
                            'read', 'seen' => 'Read',
                            'received' => 'Received',
                            'failed', 'failure', 'undelivered', 'un-delivered', 'rejected', 'delivery-failed', 'delivery_failed' => 'Failed',
                            'cancelled', 'canceled' => 'Cancelled',
                            'unknown', '' => $direction === 'inbound' ? 'Received' : 'Awaiting provider status',
                            default => ucfirst(str_replace(['_', '-'], ' ', $messageStatus)),
                        };
                        $messageStatusClass = preg_replace('/[^a-z0-9_-]/', '', $messageStatus) ?: 'unknown';
                        $messageId = max(0, (int) ($message['id'] ?? 0));
                        $fromNumber = (string) ($message['from_num'] ?? '');
                        $toNumber = (string) ($message['to_num'] ?? '');
                        if ($messageText === '') {
                            $messageText = $hasMediaMetadata ? '[Media attachment]' : '[No text content]';
                        }
                        ?>
                        <li class="message-item message-<?= e($direction) ?>" data-message-id="<?= $messageId ?>">
                            <article class="message-bubble">
                                <header class="message-bubble-header">
                                    <span class="message-direction-label"><?= e(ucfirst($direction)) ?></span>
                                    <span class="message-type-label"><?= e(strtoupper((string) ($message['type'] ?? 'SMS'))) ?></span>
                                    <time class="message-time"><?= e($message['occurred_at'] ?? 'Time unavailable') ?></time>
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
                                            ?>
                                            <figure class="message-attachment-card">
                                                <a class="message-attachment-preview" href="<?= e(app_url('/app/media/' . (int) $mediaId . '/preview')) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open preview of <?= e($mediaName) ?>">
                                                    <img src="<?= e(app_url('/app/media/' . (int) $mediaId . '/preview')) ?>" alt="Preview of <?= e($mediaName) ?>" loading="lazy" decoding="async" data-message-preview>
                                                </a>
                                                <figcaption>
                                                    <span><strong><?= e($mediaName) ?></strong><small><?= e((string) ($mediaFile['mime_type'] ?? 'image/jpeg')) ?><?php if ((int) ($mediaFile['size'] ?? 0) > 0): ?> · <?= e((string) (int) $mediaFile['size']) ?> bytes<?php endif; ?></small></span>
                                                    <a class="button button-small button-secondary" href="<?= e(app_url('/app/media/' . (int) $mediaId . '/download')) ?>">Download</a>
                                                </figcaption>
                                            </figure>
                                        <?php endforeach; ?>
                                    </div>
                                <?php elseif ($hasMediaMetadata): ?>
                                    <div class="message-attachment message-attachment-metadata">
                                        <span class="message-attachment-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="4" width="17" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.3"/><path d="m4 17 5-5 3 3 2-2 6 5"/></svg></span>
                                        <span><strong>Media metadata only</strong><small><?= e($mediaType !== '' ? $mediaType : 'MMS event') ?><?php if ($mediaSize > 0): ?> · <?= e((string) $mediaSize) ?> bytes<?php endif; ?> · No private image file is available for this provider event.</small></span>
                                    </div>
                                <?php endif; ?>
                                <footer class="message-bubble-footer">
                                    <span class="message-delivery-status status-<?= e($messageStatusClass) ?>"><?= e($messageStatusLabel) ?></span>
                                    <span class="message-route"><?php if ($fromNumber !== ''): ?><?= e($fromNumber) ?><?php endif; ?><?php if ($fromNumber !== '' && $toNumber !== ''): ?> <span aria-hidden="true">→</span> <?php endif; ?><?php if ($toNumber !== ''): ?><?= e($toNumber) ?><?php endif; ?></span>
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
            <p class="thread-note">History is cached oldest-to-newest. Scroll to the top to load older cached messages or provider history. Privately stored images remain available through preview and download controls.</p>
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
                    <textarea id="inbox-reply-body" name="body" rows="2" maxlength="5000" required placeholder="Write a reply…" data-reply-body></textarea>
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
                        <button class="button button-primary inbox-reply-send" type="submit">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg><span>Send reply</span>
                        </button>
                    </div>
                    <p class="inbox-reply-hint">Queued for immediate delivery. Sender assignment, recipient consent, and quiet-hour checks still apply.</p>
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

<p class="security-note inbox-security-note">Folders and read/unread controls are private to your account. Provider events and reconciliation refresh cached status; app-side read changes are stored locally.</p>
