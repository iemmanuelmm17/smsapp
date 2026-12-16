<section class="page-heading">
    <div>
        <div class="eyebrow">Super Admin</div>
        <h1>Service configuration</h1>
        <p class="muted">Provider credentials are encrypted in private configuration storage and are never returned to the browser. Secret values are masked and only replaced when a new value is entered.</p>
    </div>
    <a class="button button-secondary" href="<?= e(app_url('/admin/users')) ?>">Manage users</a>
</section>

<?php if (!empty($configErrors)): ?>
    <div class="notice notice-error" role="alert">
        <strong>Configuration was not saved</strong>
        <ul><?php foreach ($configErrors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if (!empty($insecureHttpWarning)): ?>
    <div class="notice notice-warning" role="alert"><strong>HTTP is not encrypted.</strong> Use HTTPS for production NetSapiens API connections. TLS certificate verification remains controlled below.</div>
<?php endif; ?>

<form action="<?= e(app_url('/admin/config')) ?>" method="post" class="form-stack config-form" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
    <section class="panel">
        <div class="panel-heading"><div><div class="eyebrow">Application</div><h2>General settings</h2></div></div>
        <div class="field-grid">
            <div class="field">
                <label for="app_name">Application name</label>
                <input id="app_name" name="app_name" maxlength="60" required value="<?= e($configValues['app_name']) ?>">
            </div>
            <div class="field">
                <label for="timezone">Default timezone</label>
                <input id="timezone" name="timezone" maxlength="64" required value="<?= e($configValues['timezone']) ?>" aria-describedby="timezone-help">
                <span class="field-help" id="timezone-help">Use an IANA timezone, for example Asia/Manila.</span>
            </div>
            <div class="field field-wide">
                <label for="public_url">Canonical public app URL</label>
                <input id="public_url" name="public_url" type="url" maxlength="500" placeholder="https://sms.example.com/smsapp" value="<?= e($configValues['public_url']) ?>" aria-describedby="public-url-help">
                <span class="field-help" id="public-url-help">Required before creating event subscriptions. Use HTTPS and include the app mount (for example /smsapp), without a trailing slash, query, or fragment.</span>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-heading"><div><div class="eyebrow">Email delivery</div><h2>SMTP notifications</h2></div></div>
        <p class="field-help">SMTP credentials are stored inside the encrypted settings file. The queue sends only to an account's saved email address after that user opts in. Enable a canonical HTTPS app URL above so email links stay authenticated and secure.</p>
        <div class="field-grid">
            <div class="field">
                <label for="smtp_enabled">Email notifications</label>
                <select id="smtp_enabled" name="smtp_enabled">
                    <option value="0" <?= $configValues['smtp_enabled'] === '0' ? 'selected' : '' ?>>Disabled</option>
                    <option value="1" <?= $configValues['smtp_enabled'] === '1' ? 'selected' : '' ?>>Enabled</option>
                </select>
            </div>
            <div class="field">
                <label for="smtp_host">SMTP host</label>
                <input id="smtp_host" name="smtp_host" maxlength="255" autocomplete="off" value="<?= e($configValues['smtp_host']) ?>" placeholder="smtp.example.com">
            </div>
            <div class="field">
                <label for="smtp_port">SMTP port</label>
                <input id="smtp_port" name="smtp_port" type="number" min="1" max="65535" required value="<?= e($configValues['smtp_port']) ?>">
            </div>
            <div class="field">
                <label for="smtp_encryption">Transport encryption</label>
                <select id="smtp_encryption" name="smtp_encryption">
                    <option value="starttls" <?= $configValues['smtp_encryption'] === 'starttls' ? 'selected' : '' ?>>STARTTLS (usually port 587)</option>
                    <option value="ssl" <?= $configValues['smtp_encryption'] === 'ssl' ? 'selected' : '' ?>>Implicit TLS (usually port 465)</option>
                </select>
            </div>
            <div class="field">
                <label for="smtp_username">SMTP username (optional)</label>
                <input id="smtp_username" name="smtp_username" maxlength="255" autocomplete="off" value="<?= e($configValues['smtp_username']) ?>">
            </div>
            <div class="field">
                <label for="smtp_password">SMTP password</label>
                <input id="smtp_password" name="smtp_password" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValues['smtp_password_mask']) ?>" aria-describedby="smtp-password-help">
                <span class="field-help" id="smtp-password-help">Current value: <?= e($configValues['smtp_password_mask']) ?>. Leave blank to keep it.</span>
            </div>
            <div class="field">
                <label for="smtp_from_email">Sender email</label>
                <input id="smtp_from_email" name="smtp_from_email" type="email" maxlength="254" value="<?= e($configValues['smtp_from_email']) ?>">
            </div>
            <div class="field">
                <label for="smtp_from_name">Sender name</label>
                <input id="smtp_from_name" name="smtp_from_name" maxlength="120" required value="<?= e($configValues['smtp_from_name']) ?>">
            </div>
            <div class="field">
                <label for="smtp_timeout">SMTP timeout (seconds)</label>
                <input id="smtp_timeout" name="smtp_timeout" type="number" min="3" max="60" required value="<?= e($configValues['smtp_timeout']) ?>">
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-heading"><div><div class="eyebrow">Messaging provider</div><h2>NetSapiens API</h2></div><span class="status-pill">API v2</span></div>
        <div class="field-grid">
            <div class="field field-wide">
                <label for="base_url">Server base URL</label>
                <input id="base_url" name="base_url" type="url" maxlength="255" placeholder="https://pbx.example.com" value="<?= e($configValues['base_url']) ?>" aria-describedby="base-url-help">
                <span class="field-help" id="base-url-help">Enter the server origin (optionally with a reverse-proxy base path), without credentials, query, or fragment.</span>
            </div>
            <div class="field">
                <label for="api_version_path">API version path</label>
                <input id="api_version_path" name="api_version_path" maxlength="100" required value="<?= e($configValues['api_version_path']) ?>">
                <span class="field-help">Default: /ns-api/v2</span>
            </div>
            <div class="field">
                <label for="auth_mode">Authentication mode</label>
                <select id="auth_mode" name="auth_mode">
                    <option value="api_key" <?= $configValues['auth_mode'] === 'api_key' ? 'selected' : '' ?>>API key (machine-to-machine)</option>
                    <option value="oauth" <?= $configValues['auth_mode'] === 'oauth' ? 'selected' : '' ?>>OAuth service account</option>
                </select>
            </div>
            <div class="field">
                <label for="api_key">API key</label>
                <input id="api_key" name="api_key" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValues['api_key_mask']) ?>" aria-describedby="api-key-help">
                <span class="field-help" id="api-key-help">Current value: <?= e($configValues['api_key_mask']) ?>. Leave blank to keep it.</span>
            </div>
            <div class="field">
                <label for="client_id">OAuth client ID</label>
                <input id="client_id" name="client_id" maxlength="255" value="<?= e($configValues['client_id']) ?>">
            </div>
            <div class="field">
                <label for="client_secret">OAuth client secret</label>
                <input id="client_secret" name="client_secret" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValues['client_secret_mask']) ?>" aria-describedby="client-secret-help">
                <span class="field-help" id="client-secret-help">Current value: <?= e($configValues['client_secret_mask']) ?>. Leave blank to keep it.</span>
            </div>
            <div class="field">
                <label for="username">Service username</label>
                <input id="username" name="username" maxlength="255" autocomplete="off" value="<?= e($configValues['username']) ?>">
            </div>
            <div class="field">
                <label for="password">Service password</label>
                <input id="password" name="password" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValues['password_mask']) ?>" aria-describedby="service-password-help">
                <span class="field-help" id="service-password-help">Current value: <?= e($configValues['password_mask']) ?>. Leave blank to keep it.</span>
            </div>
            <div class="field">
                <label for="default_domain">Default domain</label>
                <input id="default_domain" name="default_domain" maxlength="255" value="<?= e($configValues['default_domain']) ?>">
            </div>
            <div class="field">
                <label for="reseller">Reseller</label>
                <input id="reseller" name="reseller" maxlength="255" value="<?= e($configValues['reseller']) ?>">
            </div>
            <div class="field">
                <label for="verify_tls">Verify TLS certificates</label>
                <select id="verify_tls" name="verify_tls">
                    <option value="1" <?= $configValues['verify_tls'] === '1' ? 'selected' : '' ?>>Enabled (recommended)</option>
                    <option value="0" <?= $configValues['verify_tls'] === '0' ? 'selected' : '' ?>>Disabled (development only)</option>
                </select>
            </div>
            <div class="field">
                <label for="connect_timeout">Connect timeout (seconds)</label>
                <input id="connect_timeout" name="connect_timeout" type="number" min="2" max="30" required value="<?= e($configValues['connect_timeout']) ?>">
            </div>
            <div class="field">
                <label for="request_timeout">Request timeout (seconds)</label>
                <input id="request_timeout" name="request_timeout" type="number" min="5" max="120" required value="<?= e($configValues['request_timeout']) ?>">
            </div>
            <div class="field">
                <label for="rate_limit_per_minute">Maximum API requests per minute</label>
                <input id="rate_limit_per_minute" name="rate_limit_per_minute" type="number" min="1" max="600" required value="<?= e($configValues['rate_limit_per_minute']) ?>">
            </div>
        </div>
        <p class="field-help">Provider checks run against the last saved values. Save changes before testing them.</p>
        <div class="button-row">
            <button class="button button-primary" type="submit">Save configuration</button>
            <button class="button button-secondary" type="button" data-api-action="<?= e(app_url('/admin/api/netsapiens/test-connection')) ?>" data-output="connection-result">Test API connection</button>
            <button class="button button-secondary" type="button" data-api-action="<?= e(app_url('/admin/api/netsapiens/test-token')) ?>" data-output="token-result">Test token</button>
        </div>
        <p class="field-help">In API-key mode this checks key access; in OAuth mode it requests or refreshes a service access token.</p>
        <div class="result-stack" aria-live="polite">
            <p id="connection-result" class="api-result" role="status"></p>
            <p id="token-result" class="api-result" role="status"></p>
        </div>
    </section>
</form>

<section class="panel audit-panel">
    <div><div class="eyebrow">Change tracking</div><h2>Recent audit events</h2><p class="muted">Only actor, time, action, and field name are shown. Secret values and message content are never written to the audit log.</p></div>
    <?php if (empty($auditEntries)): ?>
        <p class="muted">No audit events have been recorded yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>When (UTC)</th><th>Actor</th><th>Action</th><th>Field</th></tr></thead>
                <tbody>
                <?php foreach ($auditEntries as $entry): ?>
                    <tr><td><?= e($entry['created_at']) ?></td><td><?= e($entry['actor_username'] ?? 'system') ?></td><td><?= e($entry['action']) ?></td><td><?= e($entry['field_name'] ?? '—') ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
