<section class="page-heading">
    <div><div class="eyebrow">Super Admin</div><h1>User management</h1><p class="muted">Create and disable accounts, reset passwords, and link each account to a NetSapiens user and domain.</p></div>
    <a class="button button-secondary" href="<?= e(app_url('/admin/config')) ?>">Service configuration</a>
</section>

<?php if (!empty($userErrors)): ?>
    <div class="notice notice-error" role="alert"><strong>Action was not completed</strong><ul><?php foreach ($userErrors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<section class="panel">
    <div class="panel-heading"><div><div class="eyebrow">Accounts</div><h2>Current users</h2></div><span class="status-pill"><?= count($users) ?> total</span></div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Account</th><th>Role / status</th><th>NetSapiens identity</th><th>Account actions</th></tr></thead>
            <tbody>
            <?php foreach ($users as $managedUser): ?>
                <tr>
                    <td>
                        <strong><?= e($managedUser['username']) ?></strong>
                        <span class="table-subtext"><?= e($managedUser['email']) ?></span>
                        <span class="table-subtext">App timezone: <?= e($managedUser['timezone']) ?></span>
                    </td>
                    <td>
                        <span class="status-text status-<?= e($managedUser['status']) ?>"><?= e($managedUser['status']) ?></span>
                        <form action="<?= e(app_url('/admin/users/' . (int) $managedUser['id'] . '/role')) ?>" method="post" class="compact-actions">
                            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                            <label class="visually-hidden" for="role_<?= e((int) $managedUser['id']) ?>">Set role for <?= e($managedUser['username']) ?></label>
                            <select id="role_<?= e((int) $managedUser['id']) ?>" name="role">
                                <option value="super_admin" <?= $managedUser['role'] === 'super_admin' ? 'selected' : '' ?>>Super Admin</option>
                                <option value="admin" <?= $managedUser['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                                <option value="user" <?= $managedUser['role'] === 'user' ? 'selected' : '' ?>>User</option>
                            </select>
                            <button class="button button-small button-secondary" type="submit">Update role</button>
                        </form>
                    </td>
                    <td>
                        <form action="<?= e(app_url('/admin/users/' . (int) $managedUser['id'] . '/netsapiens')) ?>" method="post" class="compact-form">
                            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                            <label class="visually-hidden" for="ns_user_<?= e((int) $managedUser['id']) ?>">NetSapiens username</label>
                            <input id="ns_user_<?= e((int) $managedUser['id']) ?>" name="ns_user" maxlength="255" placeholder="NetSapiens user" value="<?= e($managedUser['ns_user'] ?? '') ?>">
                            <label class="visually-hidden" for="ns_domain_<?= e((int) $managedUser['id']) ?>">NetSapiens domain</label>
                            <input id="ns_domain_<?= e((int) $managedUser['id']) ?>" name="ns_domain" maxlength="255" placeholder="domain.example" value="<?= e($managedUser['ns_domain'] ?? '') ?>">
                            <label class="visually-hidden" for="ns_timezone_<?= e((int) $managedUser['id']) ?>">NetSapiens timezone</label>
                            <input id="ns_timezone_<?= e((int) $managedUser['id']) ?>" name="timezone" maxlength="64" placeholder="IANA timezone" value="<?= e($managedUser['ns_timezone'] ?? $managedUser['timezone']) ?>">
                            <button class="button button-small button-secondary" type="submit">Save link</button>
                        </form>
                    </td>
                    <td>
                        <form action="<?= e(app_url('/admin/users/' . (int) $managedUser['id'] . '/status')) ?>" method="post" class="compact-actions">
                            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                            <select name="status" aria-label="Set status for <?= e($managedUser['username']) ?>">
                                <option value="active" <?= $managedUser['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                <option value="disabled" <?= $managedUser['status'] === 'disabled' ? 'selected' : '' ?>>Disabled</option>
                            </select>
                            <button class="button button-small button-secondary" type="submit">Update</button>
                        </form>
                        <details class="reset-details">
                            <summary>Reset password</summary>
                            <form action="<?= e(app_url('/admin/users/' . (int) $managedUser['id'] . '/password')) ?>" method="post" class="compact-form">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <label for="pw_<?= e((int) $managedUser['id']) ?>">New password</label>
                                <input id="pw_<?= e((int) $managedUser['id']) ?>" name="password" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required>
                                <label for="pw2_<?= e((int) $managedUser['id']) ?>">Confirm password</label>
                                <input id="pw2_<?= e((int) $managedUser['id']) ?>" name="password_confirmation" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required>
                                <button class="button button-small button-secondary" type="submit">Reset</button>
                            </form>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <div class="panel-heading"><div><div class="eyebrow">Outbound access</div><h2>Sender numbers</h2></div></div>
    <p class="muted">Register only numbers provisioned for the selected NetSapiens user and domain. SMSApp does not discover or provision provider numbers. Only matching active assignments are available to senders.</p>
    <?php if ($smsNumbers === []): ?>
        <p class="inbox-empty">No sender numbers have been registered.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Number</th><th>NetSapiens identity</th><th>Assigned local accounts</th><th>Status</th><th>Action</th></tr></thead>
            <tbody><?php foreach ($smsNumbers as $smsNumber): ?>
                <tr>
                    <td><strong><?= e($smsNumber['label'] !== '' ? $smsNumber['label'] : $smsNumber['ns_number']) ?></strong><span class="table-subtext"><?= e($smsNumber['ns_number']) ?></span></td>
                    <td><?= e($smsNumber['owner_ns_user']) ?>@<?= e($smsNumber['ns_domain']) ?></td>
                    <td><?= e($smsNumber['assigned_users'] ?: 'None') ?></td>
                    <td><span class="status-text status-<?= (int) $smsNumber['active'] === 1 ? 'active' : 'disabled' ?>"><?= (int) $smsNumber['active'] === 1 ? 'active' : 'inactive' ?></span></td>
                    <td><?php if ((int) $smsNumber['active'] === 1): ?>
                        <form action="<?= e(app_url('/admin/sms-numbers/' . (int) $smsNumber['id'] . '/deactivate')) ?>" method="post" class="inline-form">
                            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                            <button class="button button-small button-secondary" type="submit">Deactivate</button>
                        </form>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
    <form action="<?= e(app_url('/admin/sms-numbers')) ?>" method="post" class="form-stack compact-number-form">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <?php if ($linkedUsers === []): ?>
            <p class="field-help">Create or link an account to NetSapiens first.</p>
        <?php else: ?>
            <div class="field-grid">
                <div class="field"><label for="sms_number_user">Linked local account</label><select id="sms_number_user" name="user_id" required>
                    <?php foreach ($linkedUsers as $linkedUser): ?><option value="<?= (int) $linkedUser['id'] ?>"><?= e($linkedUser['username']) ?> · <?= e($linkedUser['ns_user']) ?>@<?= e($linkedUser['ns_domain']) ?></option><?php endforeach; ?>
                </select></div>
                <div class="field"><label for="sms_number_value">SMS sender number</label><input id="sms_number_value" name="ns_number" type="tel" maxlength="24" placeholder="15551234567" required><span class="field-help">Enter the provider-authorized number as 7 to 15 digits.</span></div>
                <div class="field"><label for="sms_number_label">Label (optional)</label><input id="sms_number_label" name="label" maxlength="80" placeholder="Support line"></div>
            </div>
            <div class="button-row"><button class="button button-primary" type="submit">Register and assign</button></div>
        <?php endif; ?>
    </form>
</section>

<section class="panel">
    <div class="panel-heading"><div><div class="eyebrow">New account</div><h2>Create a user</h2></div></div>
    <form action="<?= e(app_url('/admin/users')) ?>" method="post" class="form-stack">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <div class="field-grid">
            <div class="field"><label for="new_username">Username</label><input id="new_username" name="username" minlength="3" maxlength="64" pattern="[A-Za-z0-9._-]+" required value="<?= e($userFormValues['username']) ?>"></div>
            <div class="field"><label for="new_email">Email</label><input id="new_email" name="email" type="email" maxlength="254" required value="<?= e($userFormValues['email']) ?>"></div>
            <div class="field"><label for="new_role">Role</label><select id="new_role" name="role"><option value="user" <?= $userFormValues['role'] === 'user' ? 'selected' : '' ?>>User</option><option value="admin" <?= $userFormValues['role'] === 'admin' ? 'selected' : '' ?>>Admin</option><option value="super_admin" <?= $userFormValues['role'] === 'super_admin' ? 'selected' : '' ?>>Super Admin</option></select></div>
            <div class="field"><label for="new_timezone">Timezone</label><input id="new_timezone" name="timezone" maxlength="64" value="<?= e($userFormValues['timezone']) ?>" required><span class="field-help">IANA timezone, such as Asia/Manila.</span></div>
            <div class="field"><label for="new_ns_user">NetSapiens username (optional)</label><input id="new_ns_user" name="ns_user" maxlength="255" value="<?= e($userFormValues['ns_user']) ?>"></div>
            <div class="field"><label for="new_ns_domain">NetSapiens domain (optional)</label><input id="new_ns_domain" name="ns_domain" maxlength="255" value="<?= e($userFormValues['ns_domain']) ?>"></div>
            <div class="field"><label for="new_password">Password</label><input id="new_password" name="password" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required></div>
            <div class="field"><label for="new_password_confirmation">Confirm password</label><input id="new_password_confirmation" name="password_confirmation" type="password" minlength="14" maxlength="1024" autocomplete="new-password" required></div>
        </div>
        <div class="button-row"><button class="button button-primary" type="submit">Create account</button></div>
    </form>
</section>
