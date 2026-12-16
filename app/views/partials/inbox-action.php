<form action="<?= e(app_url('/app/inbox/action')) ?>" method="post" class="inbox-action-form inbox-action-<?= e($action) ?>">
    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="session_id" value="<?= e($sessionId) ?>">
    <input type="hidden" name="folder" value="<?= e($filters['folder']) ?>">
    <input type="hidden" name="q" value="<?= e($filters['q']) ?>">
    <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
    <input type="hidden" name="type" value="<?= e($filters['type']) ?>">
    <?php if ($sessionCursor !== ''): ?><input type="hidden" name="cursor" value="<?= e($sessionCursor) ?>"><?php endif; ?>
    <input type="hidden" name="return_session" value="<?= e($returnSession) ?>">
    <?php if ($messageCursor !== ''): ?><input type="hidden" name="message_cursor" value="<?= e($messageCursor) ?>"><?php endif; ?>
    <button class="button button-quiet button-small" type="submit"><?= e($label) ?></button>
</form>
