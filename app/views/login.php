<section class="auth-card auth-card-narrow">
    <div class="eyebrow">Welcome back</div>
    <h1>Sign in</h1>
    <p class="muted">Use your SMSApp account to continue.</p>

    <?php if (isset($loginError) && is_string($loginError) && $loginError !== ''): ?>
        <div class="notice notice-error" role="alert" aria-live="assertive"><?= e($loginError) ?></div>
    <?php endif; ?>

    <form action="<?= e(app_url('/login')) ?>" method="post" class="form-stack" autocomplete="on">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <label for="username">Username</label>
        <input id="username" name="username" type="text" maxlength="64" autocomplete="username" required autofocus>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" maxlength="1024" autocomplete="current-password" required>
        <button class="button button-primary button-wide" type="submit">Sign in</button>
    </form>
    <p class="field-help">Sign-in attempts are rate-limited. If you cannot sign in, contact your Super Admin.</p>
</section>
