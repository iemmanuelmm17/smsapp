<form action="<?= e(app_url('/app/inbox/action')) ?>" method="post" class="inbox-action-form inbox-action-<?= e($action) ?>">
    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="session_id" value="<?= e($sessionId) ?>">
    <input type="hidden" name="folder" value="<?= e($filters['folder']) ?>">
    <input type="hidden" name="q" value="<?= e($filters['q']) ?>">
    <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
    <input type="hidden" name="type" value="<?= e($filters['type']) ?>">
    <input type="hidden" name="number" value="<?= e((string) ($filters['number'] ?? '')) ?>">
    <?php if ($sessionCursor !== ''): ?><input type="hidden" name="cursor" value="<?= e($sessionCursor) ?>"><?php endif; ?>
    <input type="hidden" name="return_session" value="<?= e($returnSession) ?>">
    <?php if ($messageCursor !== ''): ?><input type="hidden" name="message_cursor" value="<?= e($messageCursor) ?>"><?php endif; ?>
    <button class="button button-quiet button-small<?= $iconOnly ? ' inbox-action-icon' : '' ?>" type="submit"<?= $iconOnly ? ' aria-label="' . e($label) . '" title="' . e($label) . '"' : '' ?>>
        <?php if ($iconOnly): ?>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <?php if ($action === 'read'): ?><path d="M3 8l9 6 9-6M5 6h14a2 2 0 0 1 2 2v10H3V8a2 2 0 0 1 2-2Z"/><path d="m16 17 1.5 1.5L21 15"/>
                <?php elseif ($action === 'unread'): ?><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/><circle cx="19" cy="5" r="2" fill="currentColor" stroke="none"/>
                <?php elseif ($action === 'spam'): ?><path d="M12 3 21 8v8l-9 5-9-5V8l9-5Z"/><path d="M12 8v5M12 16.5h.01"/>
                <?php elseif ($action === 'delete'): ?><path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"/>
                <?php elseif ($action === 'restore'): ?><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/><?php endif; ?>
            </svg>
        <?php else: ?><?= e($label) ?><?php endif; ?>
    </button>
</form>
