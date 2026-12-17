<?php
use SmsApp\Support\Paths;

$pageTitle = isset($title) && is_string($title) ? $title : 'Workspace';
$brandName = 'Dynalink';
$current = isset($currentUser) && is_array($currentUser) ? $currentUser : null;
$flashMessage = isset($flash) && is_array($flash) ? $flash : null;
$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestPath = is_string($requestPath) && $requestPath !== '' ? $requestPath : '/';
$basePath = Paths::basePath();
if ($basePath !== '' && ($requestPath === $basePath || str_starts_with($requestPath, $basePath . '/'))) {
    $requestPath = substr($requestPath, strlen($basePath)) ?: '/';
}
$currentNavPath = static function (string $target) use ($requestPath): bool {
    if ($target === '/app') {
        return $requestPath === $target;
    }
    return $requestPath === $target || str_starts_with($requestPath, $target . '/');
};
$roleLabel = $current !== null ? str_replace('_', ' ', (string) ($current['role'] ?? 'user')) : '';
$navGroups = [
    [
        'label' => 'Workspace',
        'items' => [
            ['label' => 'Overview', 'href' => '/app', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></svg>'],
            ['label' => 'Inbox', 'href' => '/app/inbox', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2Z"/><path d="M3.5 14h4l1.8 2.2h5.4l1.8-2.2h4"/><path d="m8 9 2.4 2 5.6-3"/></svg>'],
            ['label' => 'Contacts', 'href' => '/app/contacts', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19v-1.4a5.5 5.5 0 0 1 11 0V19"/><path d="M16 5.3a3.2 3.2 0 0 1 0 6.1M17 14.4a5.5 5.5 0 0 1 3.5 5.1"/></svg>'],
            ['label' => 'Compose & campaigns', 'href' => '/app/outbound', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg>'],
            ['label' => 'Reports', 'href' => '/app/reports', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5h16"/><path d="M7 16V11M12 16V5M17 16v-7"/><path d="m5.5 8 5.8-4 5.6 3 2.1-1.2"/></svg>'],
        ],
    ],
    [
        'label' => 'Preferences',
        'items' => [
            ['label' => 'Notifications', 'href' => '/app/notifications', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9ZM10 21h4"/></svg>'],
            ['label' => 'Provider sync', 'href' => '/app/messages', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 9a7 7 0 0 1 11.8-2L20 12M4 12l2.1 5a7 7 0 0 0 11.8-2"/></svg>'],
        ],
    ],
];
if ($current !== null && ($current['role'] ?? '') === 'super_admin') {
    $navGroups[] = [
        'label' => 'Administration',
        'items' => [
            ['label' => 'Operations', 'href' => '/admin/operations', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h16M6 16V9M12 16V4M18 16v-5"/><path d="M4 6h3M10 3h4M16 8h4"/></svg>'],
            ['label' => 'Configuration', 'href' => '/admin/config', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 15.3a3.3 3.3 0 1 0 0-6.6 3.3 3.3 0 0 0 0 6.6Z"/><path d="m19.4 15 .1.1a1.8 1.8 0 1 1-2.5 2.5l-.1-.1a1.8 1.8 0 0 0-3.1 1.3v.2a1.8 1.8 0 1 1-3.6 0v-.2A1.8 1.8 0 0 0 7.1 17l-.1.1a1.8 1.8 0 1 1-2.5-2.5l.1-.1a1.8 1.8 0 0 0-1.3-3.1h-.2a1.8 1.8 0 1 1 0-3.6h.2A1.8 1.8 0 0 0 4.6 5.2l-.1-.1A1.8 1.8 0 1 1 7 2.6l.1.1a1.8 1.8 0 0 0 3.1-1.3v-.2a1.8 1.8 0 1 1 3.6 0v.2a1.8 1.8 0 0 0 3.1 1.3l.1-.1a1.8 1.8 0 1 1 2.5 2.5l-.1.1a1.8 1.8 0 0 0 1.3 3.1h.2a1.8 1.8 0 1 1 0 3.6h-.2a1.8 1.8 0 0 0-1.3 3.1Z"/></svg>'],
            ['label' => 'Users', 'href' => '/admin/users', 'icon' => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 20v-1.4a5.5 5.5 0 0 1 11 0V20ZM16 11a3.2 3.2 0 1 0 0-6.4M17 14.5a5.5 5.5 0 0 1 3.5 5.2"/></svg>'],
        ],
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrfToken ?? '') ?>">
    <meta name="color-scheme" content="light dark">
    <title><?= e($pageTitle) ?> · <?= e($brandName) ?></title>
    <link rel="preload" href="<?= e(app_url('/assets/fonts/source-sans-3-latin-wght-normal.woff2')) ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/components.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/app.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/inbox.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/outbound.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/shell.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/contacts.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/dashboard.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/reports.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/messages.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/notifications.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/admin-operations.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/user-admin.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/admin-config.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/installer.css')) ?>">
    <link rel="stylesheet" href="<?= e(app_url('/assets/css/error.css')) ?>">
    <script src="<?= e(app_url('/assets/js/app.js')) ?>" defer></script>
</head>
<body class="<?= $current !== null ? 'workspace-body' : 'auth-body' ?>">
<a class="skip-link" href="#main-content">Skip to main content</a>
<?php if ($current !== null): ?>
    <div class="workspace-shell">
        <aside class="workspace-sidebar" aria-label="Dynalink workspace navigation">
            <div class="sidebar-brand-row">
                <a class="sidebar-brand" href="<?= e(app_url('/app')) ?>" aria-label="Dynalink workspace home">
                    <span class="brand-name">Dynalink</span>
                    <span class="brand-descriptor">SMS &amp; MMS workspace</span>
                </a>
            </div>
            <nav class="workspace-navigation" aria-label="Primary navigation">
                <?php foreach ($navGroups as $group): ?>
                    <section class="nav-group" aria-labelledby="nav-group-<?= e(strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $group['label']) ?? 'workspace')) ?>">
                        <h2 class="nav-group-heading" id="nav-group-<?= e(strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $group['label']) ?? 'workspace')) ?>"><?= e($group['label']) ?></h2>
                        <ul class="nav-list">
                            <?php foreach ($group['items'] as $item): ?>
                                <?php $isCurrent = $currentNavPath($item['href']); ?>
                                <li><a class="nav-item" href="<?= e(app_url($item['href'])) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>><?= $item['icon'] ?><span class="nav-item-label"><?= e($item['label']) ?></span></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
            </nav>
            <div class="sidebar-footer"><span class="sidebar-footer-dot" aria-hidden="true"></span><span>Private workspace</span></div>
        </aside>

        <div class="workspace-main">
            <header class="workspace-topbar">
                <div class="topbar-context"><span class="topbar-context-root">Workspace</span><span class="topbar-context-divider" aria-hidden="true">/</span><strong><?= e($pageTitle) ?></strong></div>
                <div class="topbar-actions">
                    <div class="inbox-live" data-inbox-notifications data-endpoint="<?= e(app_url('/app/inbox/notification-state')) ?>">
                        <a href="<?= e(app_url('/app/inbox')) ?>" class="inbox-live-link" aria-label="Open inbox"><span aria-hidden="true">✉</span> Inbox <span class="inbox-live-count" data-inbox-unread hidden></span></a>
                        <div class="inbox-live-notice" data-inbox-notice role="status" aria-live="polite" hidden><a href="<?= e(app_url('/app/inbox')) ?>">New message received · Open inbox</a><button type="button" data-inbox-notice-dismiss aria-label="Dismiss notification">×</button></div>
                    </div>
                    <a class="button button-primary topbar-new-message" href="<?= e(app_url('/app/outbound?view=compose')) ?>" aria-label="Create a new message">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                        <span>New message</span>
                    </a>
                    <button class="icon-button theme-toggle" type="button" data-theme-toggle aria-label="Toggle light or dark theme" title="Toggle light or dark theme"><span aria-hidden="true">◐</span></button>
                    <div class="topbar-user">
                        <span class="topbar-avatar" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="3.2"/><path d="M5 20v-1.3a7 7 0 0 1 14 0V20"/></svg></span>
                        <span class="topbar-user-copy"><strong><?= e($current['username'] ?? '') ?></strong><span><?= e($roleLabel) ?></span></span>
                    </div>
                    <form action="<?= e(app_url('/logout')) ?>" method="post" class="inline-form topbar-signout">
                        <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
                        <button class="button button-quiet button-small" type="submit">Sign out</button>
                    </form>
                </div>
            </header>
            <main id="main-content" class="page-shell" tabindex="-1">
                <?php if ($flashMessage !== null): ?>
                    <div class="toast toast-<?= e($flashMessage['type'] ?? 'info') ?>" role="status" aria-live="polite"><?= e($flashMessage['message'] ?? '') ?></div>
                <?php endif; ?>
                <?= $content ?>
            </main>
            <footer class="site-footer"><span>Dynalink · Secure messaging workspace</span><span>All times are stored in UTC and displayed in your configured timezone.</span></footer>
        </div>
    </div>
<?php else: ?>
    <div class="auth-shell">
        <header class="auth-header">
            <a class="sidebar-brand" href="<?= e(app_url('/login')) ?>" aria-label="Dynalink sign in">
                <span class="brand-name">Dynalink</span>
                <span class="brand-descriptor">SMS &amp; MMS workspace</span>
            </a>
            <div class="topbar-actions">
                <span class="auth-header-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg><span>Secure workspace</span></span>
                <button class="icon-button theme-toggle" type="button" data-theme-toggle aria-label="Toggle light or dark theme" title="Toggle light or dark theme"><span aria-hidden="true">◐</span></button>
            </div>
        </header>
        <main id="main-content" class="auth-main" tabindex="-1">
            <?php if ($flashMessage !== null): ?>
                <div class="toast toast-<?= e($flashMessage['type'] ?? 'info') ?>" role="status" aria-live="polite"><?= e($flashMessage['message'] ?? '') ?></div>
            <?php endif; ?>
            <?= $content ?>
        </main>
        <footer class="auth-footer"><span>Dynalink · Secure messaging workspace</span><span>Private communication, designed for your team.</span></footer>
    </div>
<?php endif; ?>
</body>
</html>
