<?php
$installerErrors = is_array($installerErrors ?? null) ? $installerErrors : [];
$installerInput = is_array($installerInput ?? null) ? $installerInput : [];
$timezones = is_array($timezones ?? null) ? $timezones : [];
$installerAppName = isset($installerInput['app_name']) && is_string($installerInput['app_name']) ? $installerInput['app_name'] : 'SMSApp';
$installerUsername = isset($installerInput['username']) && is_string($installerInput['username']) ? $installerInput['username'] : '';
$installerEmail = isset($installerInput['email']) && is_string($installerInput['email']) ? $installerInput['email'] : '';
$installerTimezone = isset($installerInput['timezone']) && is_string($installerInput['timezone']) ? $installerInput['timezone'] : 'UTC';
?>
<div class="installer-stage">
    <aside class="installer-overview" aria-labelledby="installer-overview-heading">
        <div class="installer-overview-intro">
            <div class="eyebrow"><span class="installer-live-dot" aria-hidden="true"></span>First-run setup · One time</div>
            <h1 id="installer-overview-heading">Give your messaging workspace a secure start.</h1>
            <p>Create the first administrator account and establish your app defaults. Setup also creates the encrypted settings store, private SQLite database, and protected system folders.</p>
        </div>

        <div class="installer-checklist" aria-label="Setup overview">
            <div class="installer-check-item"><span class="installer-check-index">01</span><div><strong>Name the workspace</strong><span>Set the app name and default timezone.</span></div></div>
            <div class="installer-check-item"><span class="installer-check-index">02</span><div><strong>Create the first Super Admin</strong><span>Choose the sign-in identity and a strong password.</span></div></div>
            <div class="installer-check-item"><span class="installer-check-index">03</span><div><strong>Lock first-run setup</strong><span>Successful installation creates the private app stores.</span></div></div>
        </div>

        <div class="installer-storage-card">
            <span class="installer-storage-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg></span>
            <div><strong>Private by design</strong><p>Passwords are hashed using Argon2id. Private data and configuration stay outside the public web root.</p></div>
        </div>
        <p class="installer-overview-footnote">This one-time screen is available only before the app is installed.</p>
    </aside>

    <section class="auth-card installer-form-card" aria-labelledby="installer-form-heading">
        <header class="installer-form-heading">
            <div class="installer-form-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 20v-1.4a5.5 5.5 0 0 1 11 0V20ZM16 11a3.2 3.2 0 1 0 0-6.4M17 14.5a5.5 5.5 0 0 1 3.5 5.2"/></svg></div>
            <div class="eyebrow">Initial administrator</div>
            <h2 id="installer-form-heading">Set up the first Super Admin</h2>
            <p>These credentials will manage users, provider settings, and workspace access.</p>
        </header>

        <?php if ($installerErrors !== []): ?>
            <div class="notice notice-error installer-errors" role="alert" aria-live="assertive" aria-labelledby="installer-errors-heading">
                <strong id="installer-errors-heading">Setup needs attention</strong>
                <ul><?php foreach ($installerErrors as $error): ?><li><?= e((string) $error) ?></li><?php endforeach; ?></ul>
                <?php if (!empty($installerReferenceId)): ?><p>Reference: <?= e((string) $installerReferenceId) ?></p><?php endif; ?>
            </div>
        <?php endif; ?>

        <form action="<?= e(app_url('/install')) ?>" method="post" class="form-stack installer-form" autocomplete="on">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

            <fieldset class="installer-fieldset">
                <legend><span class="installer-fieldset-number">01</span>Workspace details</legend>
                <div class="field-grid installer-field-grid">
                    <div class="field"><label for="app_name">App name</label><input id="app_name" name="app_name" type="text" maxlength="60" required value="<?= e($installerAppName) ?>"></div>
                    <div class="field"><label for="timezone">Default timezone</label><select id="timezone" name="timezone">
                        <?php foreach ($timezones as $timezone): ?>
                            <option value="<?= e((string) $timezone) ?>" <?= $installerTimezone === $timezone ? 'selected' : '' ?>><?= e((string) $timezone) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                </div>
            </fieldset>

            <fieldset class="installer-fieldset">
                <legend><span class="installer-fieldset-number">02</span>Super Admin account</legend>
                <div class="field-grid installer-field-grid">
                    <div class="field"><label for="username">Username</label><input id="username" name="username" type="text" minlength="3" maxlength="64" pattern="[A-Za-z0-9._-]+" autocomplete="username" required value="<?= e($installerUsername) ?>"><span class="field-help">3 to 64 letters, numbers, dots, underscores, or hyphens.</span></div>
                    <div class="field"><label for="email">Email address</label><input id="email" name="email" type="email" maxlength="254" autocomplete="email" required value="<?= e($installerEmail) ?>"></div>
                    <div class="field installer-password-field"><label for="password">Password</label><input id="password" name="password" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required aria-describedby="installer-password-help"><span class="field-help" id="installer-password-help">Use at least 14 characters. Passwords are hashed using Argon2id.</span></div>
                    <div class="field installer-password-field"><label for="password_confirmation">Confirm password</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required></div>
                </div>
            </fieldset>

            <button class="button button-primary button-wide installer-submit" type="submit"><span>Install and lock setup</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            <p class="installer-submit-note">After installation, sign in with this account to continue configuration.</p>
        </form>
    </section>

    <aside class="installer-deployment-note" aria-label="Deployment security requirement">
        <span class="installer-deployment-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 21 20H3L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span>
        <div><strong>Before exposing the site</strong><p>Configure Apache to serve only the <code>public</code> directory (as a document root or a subdirectory Alias). Do not expose the project root or its private <code>config</code>, <code>data</code>, <code>logs</code>, and <code>storage</code> folders.</p></div>
    </aside>
</div>
