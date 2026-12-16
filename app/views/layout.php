<?php
use SmsApp\Support\Html;
$pageTitle = isset($title) && is_string($title) ? $title : 'SMSApp';
$brandName = isset($appName) && is_string($appName) && $appName !== '' ? $appName : 'SMSApp';
$current = isset($currentUser) && is_array($currentUser) ? $currentUser : null;
$flashMessage = isset($flash) && is_array($flash) ? $flash : null;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrfToken ?? '') ?>">
    <meta name="color-scheme" content="light dark">
    <title><?= e($pageTitle) ?> · <?= e($brandName) ?></title>
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/app.css')) ?>">
    <script src="<?= e(app_url('/assets/js/app.js')) ?>" defer></script>
</head>
<body>
<header class="site-header">
    <a class="brand" href="<?= e(app_url($current ? '/' : '/login')) ?>" aria-label="<?= e($brandName) ?> home"><?= e($brandName) ?></a>
    <div class="header-tools">
        <?php if ($current !== null): ?>
            <span class="account-chip"><?= e($current['username'] ?? '') ?> <span class="role-label"><?= e(str_replace('_', ' ', (string) ($current['role'] ?? 'user'))) ?></span></span>
            <a class="nav-link" href="<?= e(app_url('/app/inbox')) ?>">Inbox</a>
            <a class="nav-link" href="<?= e(app_url('/app/contacts')) ?>">Contacts</a>
            <a class="nav-link" href="<?= e(app_url('/app/outbound')) ?>">Compose</a>
            <a class="nav-link" href="<?= e(app_url('/app/notifications')) ?>">Notifications</a>
            <a class="nav-link" href="<?= e(app_url('/app/reports')) ?>">Reports</a>
            <a class="nav-link" href="<?= e(app_url('/app/messages')) ?>">Sync</a>
            <?php if (($current['role'] ?? '') === 'super_admin'): ?>
                <a class="nav-link" href="<?= e(app_url('/admin/operations')) ?>">Operations</a>
                <a class="nav-link" href="<?= e(app_url('/admin/config')) ?>">Configuration</a>
                <a class="nav-link" href="<?= e(app_url('/admin/users')) ?>">Users</a>
            <?php endif; ?>
            <form action="<?= e(app_url('/logout')) ?>" method="post" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
                <button class="button button-quiet" type="submit">Sign out</button>
            </form>
        <?php endif; ?>
        <button class="icon-button" type="button" data-theme-toggle aria-label="Toggle light or dark theme" title="Toggle theme">◐</button>
    </div>
</header>
<main class="page-shell">
    <?php if ($flashMessage !== null): ?>
        <div class="toast toast-<?= e($flashMessage['type'] ?? 'info') ?>" role="status" aria-live="polite"><?= e($flashMessage['message'] ?? '') ?></div>
    <?php endif; ?>
    <?= $content ?>
</main>
<footer class="site-footer"><span>Secure messaging workspace</span><span>All times are stored in UTC and displayed in your configured timezone.</span></footer>
</body>
</html>
