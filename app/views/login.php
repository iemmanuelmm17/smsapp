<div class="auth-stage">
    <aside class="auth-story" aria-labelledby="auth-story-heading">
        <div>
            <div class="eyebrow">Business messaging, made clear</div>
            <h2 id="auth-story-heading">Every conversation, in one connected place.</h2>
            <p class="auth-story-copy">Keep customer messages, replies, contacts, and delivery updates together in a secure team workspace.</p>
        </div>
        <div class="auth-story-art" aria-hidden="true">
            <div class="auth-art-orbit"></div>
            <div class="auth-art-message auth-art-message-in">Can you confirm our appointment?<small>Incoming · SMS</small></div>
            <div class="auth-art-message auth-art-message-out">Confirmed for 4:30. See you then.<small>Your reply · SMS</small></div>
        </div>
        <p class="auth-story-footnote">One-to-one conversations and permission-based campaigns, in the same workspace.</p>
    </aside>

    <section class="auth-card auth-card-narrow" aria-labelledby="login-heading">
        <div class="auth-card-heading">
            <div class="eyebrow">Account access</div>
            <h1 id="login-heading">Welcome back</h1>
            <p>Sign in to your Dynalink messaging workspace.</p>
        </div>

        <?php if (isset($loginError) && is_string($loginError) && $loginError !== ''): ?>
            <div class="notice notice-error" role="alert" aria-live="assertive"><?= e($loginError) ?></div>
        <?php endif; ?>

        <form action="<?= e(app_url('/login')) ?>" method="post" class="form-stack auth-form" autocomplete="on">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <div class="field">
                <label for="username">Username</label>
                <input id="username" name="username" type="text" maxlength="64" autocomplete="username" required autofocus>
            </div>
            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" maxlength="1024" autocomplete="current-password" required>
            </div>
            <button class="button button-primary button-wide" type="submit">Sign in</button>
        </form>

        <p class="auth-security-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 19 6v5c0 4.8-3 8.1-7 10-4-1.9-7-5.2-7-10V6l7-3Z"/><path d="m9 12 2 2 4-4"/></svg><span>Sign-in attempts are rate-limited. If you need access, contact your Super Admin.</span></p>
    </section>
</div>
