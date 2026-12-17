<?php
$configValues = is_array($configValues ?? null) ? $configValues : [];
$configErrors = is_array($configErrors ?? null) ? $configErrors : [];
$auditEntries = is_array($auditEntries ?? null) ? $auditEntries : [];
$insecureHttpWarning = !empty($insecureHttpWarning);
$configValue = static fn (string $key): string => (string) ($configValues[$key] ?? '');
?>
<div class="admin-config-page">
    <section class="admin-config-hero" aria-labelledby="admin-config-title">
        <div class="admin-config-hero-copy">
            <div class="eyebrow"><span class="admin-config-hero-dot" aria-hidden="true"></span>Super Admin · Platform settings</div>
            <h1 id="admin-config-title">Service configuration.</h1>
            <p class="muted">Manage application defaults, email delivery, and NetSapiens access from one secure settings workspace.</p>
            <div class="admin-config-hero-actions">
                <a class="button button-primary" href="#general-settings">Review configuration</a>
                <a class="button button-quiet" href="<?= e(app_url('/admin/users')) ?>">Manage users</a>
            </div>
        </div>
        <aside class="admin-config-security-card" aria-label="Credential protection information">
            <span class="admin-config-security-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg></span>
            <div class="admin-config-security-copy"><span>Credential protection</span><strong>Secrets stay server-side</strong><p>Provider credentials are encrypted in private configuration storage and never returned to the browser.</p></div>
            <div class="admin-config-security-foot"><span class="admin-config-security-dot" aria-hidden="true"></span>Blank secret fields keep the saved value</div>
        </aside>
    </section>

    <?php if ($configErrors !== []): ?>
        <div class="notice notice-error admin-config-errors" role="alert" aria-labelledby="admin-config-error-heading">
            <strong id="admin-config-error-heading">Configuration was not saved</strong>
            <p>Review the items below, then save your changes again.</p>
            <ul><?php foreach ($configErrors as $error): ?><li><?= e((string) $error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <?php if ($insecureHttpWarning): ?>
        <div class="notice notice-warning admin-config-http-warning" role="alert"><strong>HTTP is not encrypted.</strong><span>Use HTTPS for production NetSapiens API connections. TLS certificate verification remains controlled in the provider security settings below.</span></div>
    <?php endif; ?>

    <div class="admin-config-workspace">
        <nav class="admin-config-nav" aria-label="Configuration sections">
            <span class="admin-config-nav-title">Settings</span>
            <a href="#general-settings"><span class="admin-config-nav-index">01</span><span>Application</span></a>
            <a href="#smtp-settings"><span class="admin-config-nav-index">02</span><span>Email delivery</span></a>
            <a href="#provider-settings"><span class="admin-config-nav-index">03</span><span>NetSapiens API</span></a>
            <a href="#audit-events"><span class="admin-config-nav-index">04</span><span>Audit events</span></a>
            <div class="admin-config-nav-note"><strong>Changes are audited</strong><span>Secret values are never written to the audit log.</span></div>
        </nav>

        <form action="<?= e(app_url('/admin/config')) ?>" method="post" class="form-stack admin-config-form" autocomplete="off">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

            <section class="panel admin-config-panel" id="general-settings" aria-labelledby="general-settings-heading">
                <div class="admin-config-panel-heading"><span class="admin-config-section-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h16M4 12h16M4 18h16"/><circle cx="8" cy="6" r="1.5" fill="currentColor"/><circle cx="15" cy="12" r="1.5" fill="currentColor"/><circle cx="10" cy="18" r="1.5" fill="currentColor"/></svg></span><div><div class="eyebrow">01 · Application</div><h2 id="general-settings-heading">General settings</h2><p>Set the app identity, default time zone, and canonical public address.</p></div></div>
                <div class="field-grid admin-config-field-grid">
                    <div class="field"><label for="app_name">Application name</label><input id="app_name" name="app_name" maxlength="60" required value="<?= e($configValue('app_name')) ?>"></div>
                    <div class="field"><label for="timezone">Default timezone</label><input id="timezone" name="timezone" maxlength="64" list="timezone-suggestions" autocomplete="off" required value="<?= e($configValue('timezone')) ?>" aria-describedby="timezone-help"><span class="field-help" id="timezone-help">Start typing to search IANA timezones, for example Asia/Manila.</span></div>
                    <div class="field field-wide"><label for="public_url">Canonical public app URL</label><input id="public_url" name="public_url" type="url" maxlength="500" placeholder="https://sms.example.com/smsapp" value="<?= e($configValue('public_url')) ?>" aria-describedby="public-url-help"><span class="field-help" id="public-url-help">Required for event subscriptions. Include the app mount (for example /smsapp), without credentials, query, or fragment. HTTP is allowed for development, but exposes webhook secrets and message data; use HTTPS for production. Email notifications require HTTPS.</span></div>
                </div>
            </section>

            <section class="panel admin-config-panel" id="smtp-settings" aria-labelledby="smtp-settings-heading">
                <div class="admin-config-panel-heading"><span class="admin-config-section-icon is-teal" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg></span><div><div class="eyebrow">02 · Email delivery</div><h2 id="smtp-settings-heading">SMTP notifications</h2><p>Configure secure delivery for account notification emails.</p></div><span class="admin-config-section-tag">Opt-in delivery</span></div>
                <p class="admin-config-section-intro">SMTP credentials are stored inside the encrypted settings file. The queue sends only to an account’s saved email address after that user opts in. Set a canonical HTTPS app URL above so email links stay authenticated and secure.</p>
                <div class="admin-config-subsection">
                    <div class="admin-config-subsection-heading"><h3>Server and sender</h3><span>Connection details</span></div>
                    <div class="field-grid admin-config-field-grid">
                        <div class="field"><label for="smtp_enabled">Email notifications</label><select id="smtp_enabled" name="smtp_enabled"><option value="0" <?= $configValue('smtp_enabled') === '0' ? 'selected' : '' ?>>Disabled</option><option value="1" <?= $configValue('smtp_enabled') === '1' ? 'selected' : '' ?>>Enabled</option></select></div>
                        <div class="field"><label for="smtp_host">SMTP host</label><input id="smtp_host" name="smtp_host" maxlength="255" autocomplete="off" value="<?= e($configValue('smtp_host')) ?>" placeholder="smtp.example.com"></div>
                        <div class="field"><label for="smtp_port">SMTP port</label><input id="smtp_port" name="smtp_port" type="number" min="1" max="65535" required value="<?= e($configValue('smtp_port')) ?>"></div>
                        <div class="field"><label for="smtp_encryption">Transport encryption</label><select id="smtp_encryption" name="smtp_encryption"><option value="starttls" <?= $configValue('smtp_encryption') === 'starttls' ? 'selected' : '' ?>>STARTTLS (usually port 587)</option><option value="ssl" <?= $configValue('smtp_encryption') === 'ssl' ? 'selected' : '' ?>>Implicit TLS (usually port 465)</option></select></div>
                        <div class="field"><label for="smtp_username">SMTP username <span class="admin-config-optional">Optional</span></label><input id="smtp_username" name="smtp_username" maxlength="255" autocomplete="off" value="<?= e($configValue('smtp_username')) ?>"></div>
                        <div class="field"><label for="smtp_from_email">Sender email</label><input id="smtp_from_email" name="smtp_from_email" type="email" maxlength="254" value="<?= e($configValue('smtp_from_email')) ?>"></div>
                        <div class="field"><label for="smtp_from_name">Sender name</label><input id="smtp_from_name" name="smtp_from_name" maxlength="120" required value="<?= e($configValue('smtp_from_name')) ?>"></div>
                        <div class="field"><label for="smtp_timeout">SMTP timeout <span class="admin-config-unit">seconds</span></label><input id="smtp_timeout" name="smtp_timeout" type="number" min="3" max="60" required value="<?= e($configValue('smtp_timeout')) ?>"></div>
                    </div>
                </div>
                <div class="admin-config-secret-card">
                    <span class="admin-config-secret-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg></span>
                    <div class="admin-config-secret-copy"><strong>SMTP password</strong><span>Enter a new value only when replacing the saved credential.</span></div>
                    <div class="field admin-config-secret-field"><label class="visually-hidden" for="smtp_password">SMTP password</label><input id="smtp_password" name="smtp_password" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValue('smtp_password_mask')) ?>" aria-describedby="smtp-password-help"><span class="field-help" id="smtp-password-help">Current value: <?= e($configValue('smtp_password_mask')) ?>. Leave blank to keep it.</span></div>
                </div>
            </section>

            <section class="panel admin-config-panel" id="provider-settings" aria-labelledby="provider-settings-heading">
                <div class="admin-config-panel-heading"><span class="admin-config-section-icon is-indigo" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 6v5c0 5-3.4 8.2-8 10-4.6-1.8-8-5-8-10V6l8-3Z"/><path d="M9 12h6M12 9v6"/></svg></span><div><div class="eyebrow">03 · Messaging provider</div><h2 id="provider-settings-heading">NetSapiens API</h2><p>Manage the endpoint, authentication, and request safety controls.</p></div><span class="admin-config-section-tag">API v2</span></div>

                <div class="admin-config-subsection">
                    <div class="admin-config-subsection-heading"><h3>API endpoint</h3><span>Server address and version</span></div>
                    <div class="field-grid admin-config-field-grid">
                        <div class="field field-wide"><label for="base_url">Server base URL</label><input id="base_url" name="base_url" type="url" maxlength="255" placeholder="https://pbx.example.com" value="<?= e($configValue('base_url')) ?>" aria-describedby="base-url-help"><span class="field-help" id="base-url-help">Enter the server origin (optionally with a reverse-proxy base path), without credentials, query, or fragment.</span></div>
                        <div class="field field-wide"><label for="media_hosts">Additional provider media hostnames</label><textarea id="media_hosts" name="media_hosts" rows="3" maxlength="2048" spellcheck="false" aria-describedby="media-hosts-help"><?= e($configValue('media_hosts')) ?></textarea><span class="field-help" id="media-hosts-help">Optional exact HTTPS hostnames returned by NetSapiens for media downloads, one per line. No scheme, port, or path. External media hosts must be allow-listed here; the API Authorization header is not sent to them.</span></div>
                        <div class="field"><label for="api_version_path">API version path</label><input id="api_version_path" name="api_version_path" maxlength="100" required value="<?= e($configValue('api_version_path')) ?>"><span class="field-help">Default: /ns-api/v2</span></div>
                        <div class="field"><label for="auth_mode">Authentication mode</label><select id="auth_mode" name="auth_mode"><option value="api_key" <?= $configValue('auth_mode') === 'api_key' ? 'selected' : '' ?>>API key (machine-to-machine)</option><option value="oauth" <?= $configValue('auth_mode') === 'oauth' ? 'selected' : '' ?>>OAuth service account</option></select></div>
                    </div>
                </div>

                <div class="admin-config-subsection">
                    <div class="admin-config-subsection-heading"><h3>Authentication credentials</h3><span>Secrets are masked</span></div>
                    <div class="field-grid admin-config-field-grid">
                        <div class="field"><label for="api_key">API key</label><input id="api_key" name="api_key" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValue('api_key_mask')) ?>" aria-describedby="api-key-help"><span class="field-help" id="api-key-help">Current value: <?= e($configValue('api_key_mask')) ?>. Leave blank to keep it.</span></div>
                        <div class="field"><label for="client_id">OAuth client ID</label><input id="client_id" name="client_id" maxlength="255" value="<?= e($configValue('client_id')) ?>"></div>
                        <div class="field"><label for="client_secret">OAuth client secret</label><input id="client_secret" name="client_secret" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValue('client_secret_mask')) ?>" aria-describedby="client-secret-help"><span class="field-help" id="client-secret-help">Current value: <?= e($configValue('client_secret_mask')) ?>. Leave blank to keep it.</span></div>
                    </div>
                </div>

                <div class="admin-config-subsection">
                    <div class="admin-config-subsection-heading"><h3>Service account</h3><span>Provider identity</span></div>
                    <div class="field-grid admin-config-field-grid">
                        <div class="field"><label for="username">Service username</label><input id="username" name="username" maxlength="255" autocomplete="off" value="<?= e($configValue('username')) ?>"></div>
                        <div class="field"><label for="default_domain">Default domain</label><input id="default_domain" name="default_domain" maxlength="255" value="<?= e($configValue('default_domain')) ?>"></div>
                        <div class="field"><label for="reseller">Reseller</label><input id="reseller" name="reseller" maxlength="255" value="<?= e($configValue('reseller')) ?>"></div>
                        <div class="admin-config-secret-card admin-config-provider-password">
                            <span class="admin-config-secret-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg></span>
                            <div class="admin-config-secret-copy"><strong>Service password</strong><span>Leave blank to retain the encrypted value.</span></div>
                            <div class="field admin-config-secret-field"><label class="visually-hidden" for="password">Service password</label><input id="password" name="password" type="password" maxlength="4096" autocomplete="new-password" placeholder="<?= e($configValue('password_mask')) ?>" aria-describedby="service-password-help"><span class="field-help" id="service-password-help">Current value: <?= e($configValue('password_mask')) ?>. Leave blank to keep it.</span></div>
                        </div>
                    </div>
                </div>

                <div class="admin-config-subsection">
                    <div class="admin-config-subsection-heading"><h3>Transport and request limits</h3><span>Security and reliability</span></div>
                    <div class="field-grid admin-config-field-grid">
                        <div class="field"><label for="verify_tls">Verify TLS certificates</label><select id="verify_tls" name="verify_tls"><option value="1" <?= $configValue('verify_tls') === '1' ? 'selected' : '' ?>>Enabled (recommended)</option><option value="0" <?= $configValue('verify_tls') === '0' ? 'selected' : '' ?>>Disabled (development only)</option></select></div>
                        <div class="field"><label for="connect_timeout">Connect timeout <span class="admin-config-unit">seconds</span></label><input id="connect_timeout" name="connect_timeout" type="number" min="2" max="30" required value="<?= e($configValue('connect_timeout')) ?>"></div>
                        <div class="field"><label for="request_timeout">Request timeout <span class="admin-config-unit">seconds</span></label><input id="request_timeout" name="request_timeout" type="number" min="5" max="120" required value="<?= e($configValue('request_timeout')) ?>"></div>
                        <div class="field"><label for="rate_limit_per_minute">Maximum API requests per minute</label><input id="rate_limit_per_minute" name="rate_limit_per_minute" type="number" min="1" max="600" required value="<?= e($configValue('rate_limit_per_minute')) ?>"></div>
                    </div>
                </div>
            </section>

            <div class="admin-config-save-bar">
                <div class="admin-config-save-copy"><strong>Save before testing</strong><span>Provider checks use the last saved configuration.</span></div>
                <div class="admin-config-save-actions">
                    <button class="button button-primary" type="submit">Save configuration</button>
                    <button class="button button-secondary" type="button" data-api-action="<?= e(app_url('/admin/api/netsapiens/test-connection')) ?>" data-output="connection-result">Test API connection</button>
                    <button class="button button-secondary" type="button" data-api-action="<?= e(app_url('/admin/api/netsapiens/test-token')) ?>" data-output="token-result">Test token</button>
                </div>
                <div class="result-stack admin-config-results" aria-live="polite">
                    <p id="connection-result" class="api-result" role="status"></p>
                    <p id="token-result" class="api-result" role="status"></p>
                </div>
                <p class="admin-config-test-note">In API-key mode, the token check validates key access. In OAuth mode, it requests or refreshes a service access token.</p>
            </div>
        </form>
    </div>

    <section class="panel admin-config-audit" id="audit-events" aria-labelledby="audit-events-heading">
        <div class="admin-config-audit-intro"><div class="eyebrow">04 · Change tracking</div><h2 id="audit-events-heading">Recent audit events</h2><p>Only actor, time, action, and field name are shown. Secret values and message content are never written to the audit log.</p><span class="admin-config-audit-limit">Latest <?= count($auditEntries) ?> of up to 30 events</span></div>
        <?php if ($auditEntries === []): ?>
            <div class="admin-config-empty" role="status"><strong>No audit events have been recorded yet.</strong><span>Configuration changes will appear here with their actor, timestamp, and field name.</span></div>
        <?php else: ?>
            <div class="table-wrap admin-config-audit-table-wrap"><table class="data-table report-data-table admin-config-audit-table">
                <thead><tr><th scope="col">When (UTC)</th><th scope="col">Actor</th><th scope="col">Action</th><th scope="col">Field</th></tr></thead>
                <tbody><?php foreach ($auditEntries as $entry): ?>
                    <tr><td data-label="When (UTC)"><?= e((string) ($entry['created_at'] ?? '')) ?></td><td data-label="Actor"><?= e((string) ($entry['actor_username'] ?? 'system')) ?></td><td data-label="Action"><?= e((string) ($entry['action'] ?? '')) ?></td><td data-label="Field"><?= e((string) ($entry['field_name'] ?? '—')) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/partials/timezone-suggestions.php'; ?>
