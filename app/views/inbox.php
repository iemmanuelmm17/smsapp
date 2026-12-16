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
$renderAction = static function (string $action, string $label, string $sessionId, string $returnSession = '') use ($csrfToken, $filters, $messageCursor, $sessionCursor): void {
    require __DIR__ . '/partials/inbox-action.php';
};
$selectedSessionId = is_array($selectedSession) ? (string) $selectedSession['session_id'] : '';
?>
<section class="page-heading inbox-heading">
    <div>
        <div class="eyebrow">Phase 3 · Inbox</div>
        <h1>Inbox</h1>
        <p class="muted">Browse one latest-message row per conversation, search cached message text and numbers, and organize your own folders and read state.</p>
    </div>
    <a class="button button-secondary" href="<?= e(app_url('/app/messages')) ?>">Synchronization settings</a>
</section>

<div class="inbox-layout" data-inbox>
    <nav class="inbox-folder-nav" aria-label="Message folders">
        <h2>Folders</h2>
        <ul>
            <?php foreach ($folders as $folder): ?>
                <?php $folderKey = (string) $folder['folder_key']; ?>
                <li>
                    <a href="<?= e(app_url('/app/inbox?' . http_build_query(['folder' => $folderKey], '', '&', PHP_QUERY_RFC3986))) ?>"<?= $folderKey === $filters['folder'] ? ' aria-current="page"' : '' ?>>
                        <span><?= e($folderLabels[$folderKey] ?? $folder['name']) ?></span>
                        <span class="folder-count"><?= e((string) $folder['session_count']) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="field-help">Deleting moves a conversation to Deleted; its cached history is retained.</p>
    </nav>

    <section class="inbox-main" aria-labelledby="inbox-folder-heading">
        <div class="inbox-main-heading">
            <div>
                <div class="eyebrow">Current folder</div>
                <h2 id="inbox-folder-heading"><?= e($currentFolderLabel) ?></h2>
            </div>
            <span class="status-pill"><?= count($sessions) ?> shown</span>
        </div>

        <form action="<?= e(app_url('/app/inbox')) ?>" method="get" class="inbox-filter-form" role="search">
            <input type="hidden" name="folder" value="<?= e($filters['folder']) ?>">
            <div class="inbox-search-field">
                <label for="inbox-search">Search messages and phone numbers</label>
                <input id="inbox-search" name="q" type="search" maxlength="128" value="<?= e($filters['q']) ?>" placeholder="Search cached message text or numbers" aria-describedby="inbox-search-help">
                <span class="field-help" id="inbox-search-help">All entered words must match one cached message. Search supports up to eight terms.</span>
            </div>
            <div class="inbox-filter-field">
                <label for="inbox-status-filter">Read state</label>
                <select id="inbox-status-filter" name="status">
                    <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All</option>
                    <option value="unread" <?= $filters['status'] === 'unread' ? 'selected' : '' ?>>Unread</option>
                    <option value="read" <?= $filters['status'] === 'read' ? 'selected' : '' ?>>Read or not marked unread</option>
                </select>
            </div>
            <div class="inbox-filter-field">
                <label for="inbox-type-filter">Message type</label>
                <select id="inbox-type-filter" name="type">
                    <option value="all" <?= $filters['type'] === 'all' ? 'selected' : '' ?>>All</option>
                    <option value="sms" <?= $filters['type'] === 'sms' ? 'selected' : '' ?>>SMS</option>
                    <option value="mms" <?= $filters['type'] === 'mms' ? 'selected' : '' ?>>MMS</option>
                </select>
            </div>
            <div class="inbox-filter-actions">
                <button class="button button-primary" type="submit">Search</button>
                <a class="button button-quiet button-small" href="<?= e(app_url('/app/inbox?' . http_build_query(['folder' => $filters['folder']], '', '&', PHP_QUERY_RFC3986))) ?>">Clear filters</a>
            </div>
        </form>

        <?php if ($sessions === []): ?>
            <div class="inbox-empty" role="status">
                <h3>No conversations found</h3>
                <p><?= $filters['q'] !== '' ? 'Try fewer or different words, or clear the current filters.' : 'Conversations appear here as message events arrive or reconciliation synchronizes them.' ?></p>
            </div>
        <?php else: ?>
            <p class="inbox-key-help" id="inbox-key-help">Keyboard: use <kbd>j</kbd>/<kbd>k</kbd> or <kbd>↓</kbd>/<kbd>↑</kbd> to focus a conversation; press <kbd>/</kbd> to focus search. Enter opens the focused conversation.</p>
            <form id="bulk-export-form" action="<?= e(app_url('/app/conversations/export/zip')) ?>" method="post" class="bulk-export-toolbar">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <label for="bulk-export-format">Bulk download format</label>
                <select id="bulk-export-format" name="format">
                    <option value="text">Text</option>
                    <option value="csv">CSV</option>
                    <option value="pdf">PDF</option>
                </select>
                <button class="button button-secondary button-small" type="submit">Download selected as ZIP</button>
                <span class="field-help">Select up to 20 conversations from this page.</span>
            </form>
            <div class="inbox-list" aria-label="Conversations in <?= e($currentFolderLabel) ?>">
                <?php foreach ($sessions as $session): ?>
                    <?php
                    $sessionId = (string) $session['session_id'];
                    $isSelected = $selectedSessionId !== '' && $selectedSessionId === $sessionId;
                    $displayName = (string) ($session['session_name'] !== '' ? $session['session_name'] : ($session['remote'] !== '' ? $session['remote'] : $session['smsani']));
                    $preview = (string) $session['last_mesg'];
                    if ($preview === '' && $session['last_mesg_media_type'] !== '') {
                        $preview = '[Media: ' . (string) $session['last_mesg_media_type'] . ']';
                    } elseif ($preview === '') {
                        $preview = 'No message preview';
                    }
                    $threadUrl = $inboxUrl(['session' => $sessionId]);
                    ?>
                    <article class="inbox-row<?= $isSelected ? ' is-selected' : '' ?>">
                        <label class="bulk-session-select"><input type="checkbox" name="session_ids[]" value="<?= e($sessionId) ?>" form="bulk-export-form"><span class="sr-only">Select <?= e($displayName !== '' ? $displayName : 'conversation') ?> for ZIP download</span></label>
                        <a class="inbox-thread-link" data-inbox-thread href="<?= e($threadUrl) ?>" aria-current="<?= $isSelected ? 'true' : 'false' ?>">
                            <span class="inbox-thread-main">
                                <span class="inbox-thread-title">
                                    <strong><?= e($displayName !== '' ? $displayName : 'Unknown conversation') ?></strong>
                                    <?php if (strtolower((string) $session['current_status']) === 'unread'): ?><span class="unread-indicator" aria-label="Unread"></span><?php endif; ?>
                                </span>
                                <span class="inbox-thread-preview"><?= e($preview) ?></span>
                                <span class="inbox-thread-detail"><?= e($session['last_sender'] !== '' ? $session['last_sender'] : $session['smsani']) ?> · <?= e($session['last_mesg_type']) ?><?php if ($session['last_mesg_media_type'] !== ''): ?> · <?= e($session['last_mesg_media_type']) ?><?php endif; ?></span>
                            </span>
                            <span class="inbox-thread-meta">
                                <span><?= e($session['last_timestamp'] ?? 'Time unavailable') ?></span>
                                <span class="inbox-folder-tag"><?= e($folderLabels[$session['current_folder_key']] ?? $session['current_folder_key']) ?></span>
                            </span>
                        </a>
                        <div class="inbox-row-actions" aria-label="Conversation actions">
                            <?php if ($filters['folder'] === 'deleted' || $filters['folder'] === 'spam'): ?>
                                <?php $renderAction('restore', 'Restore', $sessionId); ?>
                            <?php else: ?>
                                <?php $renderAction('spam', 'Spam', $sessionId); ?>
                                <?php $renderAction('delete', 'Delete', $sessionId); ?>
                            <?php endif; ?>
                            <?php if (strtolower((string) $session['current_status']) === 'unread'): ?>
                                <?php $renderAction('read', 'Mark read', $sessionId); ?>
                            <?php else: ?>
                                <?php $renderAction('unread', 'Mark unread', $sessionId); ?>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($hasMoreSessions && is_string($nextSessionCursor)): ?>
                <div class="inbox-pagination">
                    <span>Showing the latest <?= count($sessions) ?> conversations in this result set.</span>
                    <a class="button button-secondary" rel="next" href="<?= e($inboxUrl(['cursor' => $nextSessionCursor])) ?>">Older conversations</a>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<?php if (is_array($selectedSession)): ?>
<section class="panel thread-panel" aria-labelledby="thread-heading">
    <div class="panel-heading inbox-thread-header">
        <div>
            <div class="eyebrow">Conversation · <?= e($selectedSession['ns_domain']) ?></div>
            <h2 id="thread-heading"><?= e($selectedSession['session_name'] ?: ($selectedSession['remote'] ?: $selectedSession['smsani'])) ?></h2>
            <p class="field-help">Cached thread history is displayed oldest-to-newest. Export files are private to your account; secure media links require you to sign in and are included only for media stored with the conversation.</p>
        </div>
        <div class="inbox-thread-actions">
            <a class="button button-secondary" href="<?= e(app_url('/app/outbound?' . http_build_query(['session' => $selectedSessionId], '', '&', PHP_QUERY_RFC3986))) ?>">Reply / send</a>
            <a class="button button-quiet button-small" href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'text'], '', '&', PHP_QUERY_RFC3986))) ?>">Text</a>
            <a class="button button-quiet button-small" href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'csv'], '', '&', PHP_QUERY_RFC3986))) ?>">CSV</a>
            <a class="button button-quiet button-small" href="<?= e(app_url('/app/conversations/export?' . http_build_query(['session_id' => $selectedSessionId, 'format' => 'pdf'], '', '&', PHP_QUERY_RFC3986))) ?>">PDF</a>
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
    </div>
    <?php if ($threadMessages === []): ?>
        <p class="muted">No cached messages are available for this conversation.</p>
    <?php else: ?>
        <ol class="message-list" aria-label="Messages in conversation">
            <?php foreach ($threadMessages as $message): ?>
                <li class="message-item message-<?= e($message['direction']) ?>">
                    <div class="message-bubble">
                        <div class="message-meta"><strong><?= e($message['direction']) ?> · <?= e($message['type']) ?></strong><span><?= e($message['occurred_at']) ?></span></div>
                        <p><?= e($message['text'] !== '' ? $message['text'] : ($message['media_type'] !== '' ? '[Media: ' . $message['media_type'] . ']' : '[No text content]')) ?></p>
                        <div class="message-meta"><span><?= e($message['status'] !== '' ? $message['status'] : 'unknown') ?></span>
                            <span><?= e($message['from_num']) ?><?php if ($message['to_num'] !== ''): ?> → <?= e($message['to_num']) ?><?php endif; ?></span>
                            <?php if ($message['media_type'] !== ''): ?><span><?= e($message['media_type']) ?> · <?= e((string) $message['media_size']) ?> bytes</span><?php endif; ?>
                        </div>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
    <div class="inbox-pagination thread-pagination">
        <?php if ($hasOlderMessages && is_string($olderMessageCursor)): ?>
            <a class="button button-secondary" rel="prev" href="<?= e($inboxUrl(['session' => $selectedSessionId, 'message_cursor' => $olderMessageCursor])) ?>">Older messages</a>
        <?php endif; ?>
        <?php if (!$isLatestMessagePage): ?>
            <a class="button button-quiet" href="<?= e($inboxUrl(['session' => $selectedSessionId])) ?>">Latest messages</a>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<p class="security-note">Folders and read/unread controls are private to your account. Incoming provider events and reconciliation refresh the cached status; app-side read changes are stored locally because this API integration has no confirmed remote read-state write operation.</p>
