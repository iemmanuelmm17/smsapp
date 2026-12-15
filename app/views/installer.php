<section class="auth-card">
    <div class="eyebrow">First-run setup</div>
    <h1>Secure your SMSApp installation</h1>
    <p class="muted">Create the first Super Admin account. This one-time setup creates the encrypted settings store, private SQLite database, and protected system folders.</p>

    <?php if (!empty($installerErrors)): ?>
        <div class="notice notice-error" role="alert">
            <strong>Setup needs attention</strong>
            <ul>
                <?php foreach ($installerErrors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?>
            </ul>
            <?php if (!empty($installerReferenceId)): ?><p>Reference: <?= e($installerReferenceId) ?></p><?php endif; ?>
        </div>
    <?php endif; ?>

    <form action="<?= e(app_url('/install')) ?>" method="post" class="form-stack" autocomplete="on">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <fieldset>
            <legend>Application</legend>
            <label for="app_name">App name</label>
            <input id="app_name" name="app_name" type="text" maxlength="60" required value="<?= e($installerInput['app_name'] ?? 'SMSApp') ?>">
            <label for="timezone">Default timezone</label>
            <select id="timezone" name="timezone">
                <?php foreach ($timezones as $timezone): ?>
                    <option value="<?= e($timezone) ?>" <?= ($installerInput['timezone'] ?? 'UTC') === $timezone ? 'selected' : '' ?>><?= e($timezone) ?></option>
                <?php endforeach; ?>
            </select>
        </fieldset>
        <fieldset>
            <legend>Super Admin account</legend>
            <label for="username">Username</label>
            <input id="username" name="username" type="text" minlength="3" maxlength="64" pattern="[A-Za-z0-9._-]+" autocomplete="username" required value="<?= e($installerInput['username'] ?? '') ?>">
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" maxlength="254" autocomplete="email" required value="<?= e($installerInput['email'] ?? '') ?>">
            <label for="password">Password</label>
            <input id="password" name="password" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required>
            <p class="field-help">Use at least 14 characters. Passwords are hashed using Argon2id.</p>
            <label for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required>
        </fieldset>
        <button class="button button-primary button-wide" type="submit">Install and lock setup</button>
    </form>
    <p class="security-note"><strong>Before exposing the site:</strong> configure Apache to serve only the <code>public</code> directory (as a document root or a subdirectory Alias). Do not expose the project root or its private <code>config</code>, <code>data</code>, <code>logs</code>, and <code>storage</code> folders.</p>
</section>
