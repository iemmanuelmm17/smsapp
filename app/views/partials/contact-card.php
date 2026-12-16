<?php
$contactData = is_array($contact['data'] ?? null) ? $contact['data'] : [];
$scope = (string) ($contact['scope'] ?? '');
$scopeLabels = ['personal' => 'NetSapiens · personal', 'shared' => 'NetSapiens · domain shared', 'app_shared' => 'App-only'];
$scopeLabel = $scopeLabels[$scope] ?? 'Contact';
$canEdit = (string) ($contact['permission'] ?? 'read') === 'edit';
$isOwner = (bool) ($contact['is_owner'] ?? false);
$canDelete = $isOwner || $scope === 'shared';
$groupIds = is_array($contact['group_ids'] ?? null) ? $contact['group_ids'] : [];
?>
<article class="contact-card">
    <div class="contact-card-heading">
        <div class="contact-identity">
            <span class="contact-avatar" aria-hidden="true"><?= e(strtoupper(substr((string) ($contact['full_name'] ?? '?'), 0, 1))) ?></span>
            <div>
                <h3><?= e((string) ($contact['full_name'] !== '' ? $contact['full_name'] : 'Unnamed contact')) ?></h3>
                <span class="contact-scope-pill"><?= e($scopeLabel) ?></span>
                <?php if (!$isOwner && $scope !== 'shared'): ?><span class="contact-permission-pill"><?= e($contact['permission'] === 'edit' ? 'Shared · edit' : 'Shared · read only') ?></span><?php endif; ?>
            </div>
        </div>
        <?php if ($contactData['company'] !== ''): ?><span class="contact-company"><?= e($contactData['company']) ?></span><?php endif; ?>
    </div>

    <dl class="contact-details">
        <?php if ($contactData['email'] !== ''): ?><div><dt>Email</dt><dd><a href="mailto:<?= e($contactData['email']) ?>"><?= e($contactData['email']) ?></a></dd></div><?php endif; ?>
        <?php foreach (['work_phone' => 'Work', 'cell_phone' => 'Mobile', 'home_phone' => 'Home', 'fax_phone' => 'Fax'] as $field => $label): ?>
            <?php if ($contactData[$field] !== ''): ?><div><dt><?= e($label) ?></dt><dd><a href="tel:<?= e($contactData[$field]) ?>"><?= e($contactData[$field]) ?></a></dd></div><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($contactData['notes'] !== ''): ?><div class="contact-note"><dt>App note</dt><dd><?= nl2br(e($contactData['notes'])) ?></dd></div><?php endif; ?>
        <?php if ($contactData['tags'] !== ''): ?><div><dt><?= $scope === 'app_shared' ? 'Tags' : 'Provider tags' ?></dt><dd><?= e($contactData['tags']) ?></dd></div><?php endif; ?>
        <?php if ($contact['group_names'] !== []): ?><div><dt>My groups</dt><dd class="contact-group-pills"><?php foreach ($contact['group_names'] as $groupName): ?><span><?= e($groupName) ?></span><?php endforeach; ?></dd></div><?php endif; ?>
    </dl>

    <?php if ($canEdit): ?>
        <details class="contact-edit-details">
            <summary>Edit contact</summary>
            <form action="<?= e(app_url('/app/contacts/' . (int) $contact['id'] . '/update')) ?>" method="post" class="contact-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <div class="field-grid contact-name-fields">
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-first">First name</label><input id="contact-<?= e((string) $contact['id']) ?>-first" name="first_name" maxlength="128" value="<?= e($contactData['first_name']) ?>"></div>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-middle">Middle name</label><input id="contact-<?= e((string) $contact['id']) ?>-middle" name="middle_name" maxlength="128" value="<?= e($contactData['middle_name']) ?>"></div>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-last">Last name</label><input id="contact-<?= e((string) $contact['id']) ?>-last" name="last_name" maxlength="128" value="<?= e($contactData['last_name']) ?>"></div>
                </div>
                <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-email">Email</label><input id="contact-<?= e((string) $contact['id']) ?>-email" name="email" type="email" maxlength="254" value="<?= e($contactData['email']) ?>"></div>
                <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-company">Company</label><input id="contact-<?= e((string) $contact['id']) ?>-company" name="company" maxlength="200" value="<?= e($contactData['company']) ?>"></div>
                <div class="field-grid contact-phone-fields">
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-work">Work phone</label><input id="contact-<?= e((string) $contact['id']) ?>-work" name="work_phone" maxlength="64" value="<?= e($contactData['work_phone']) ?>"></div>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-cell">Mobile</label><input id="contact-<?= e((string) $contact['id']) ?>-cell" name="cell_phone" maxlength="64" value="<?= e($contactData['cell_phone']) ?>"></div>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-home">Home phone</label><input id="contact-<?= e((string) $contact['id']) ?>-home" name="home_phone" maxlength="64" value="<?= e($contactData['home_phone']) ?>"></div>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-fax">Fax</label><input id="contact-<?= e((string) $contact['id']) ?>-fax" name="fax_phone" maxlength="64" value="<?= e($contactData['fax_phone']) ?>"></div>
                </div>
                <?php if ($scope !== 'shared'): ?>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-notes">App note</label><textarea id="contact-<?= e((string) $contact['id']) ?>-notes" name="notes" maxlength="2000" rows="3"><?= e($contactData['notes']) ?></textarea><span class="field-help">Stored only in this app.</span></div>
                <?php endif; ?>
                <?php if ($scope === 'app_shared'): ?>
                    <div class="field"><label for="contact-<?= e((string) $contact['id']) ?>-tags">Tags</label><input id="contact-<?= e((string) $contact['id']) ?>-tags" name="tags" maxlength="500" value="<?= e($contactData['tags']) ?>"></div>
                <?php endif; ?>
                <button class="button button-secondary" type="submit">Save changes</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($groups !== []): ?>
        <details class="contact-local-actions">
            <summary>Group membership</summary>
            <div class="contact-group-actions">
                <?php foreach ($groups as $group): ?>
                    <?php $isMember = in_array((int) $group['id'], $groupIds, true); ?>
                    <form action="<?= e(app_url('/app/contacts/groups/' . (int) $group['id'] . '/members')) ?>" method="post" class="inline-form">
                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="contact_id" value="<?= e((string) $contact['id']) ?>">
                        <input type="hidden" name="action" value="<?= $isMember ? 'remove' : 'add' ?>">
                        <button class="button <?= $isMember ? 'button-quiet' : 'button-secondary' ?> button-small" type="submit"><?= $isMember ? 'Remove from' : 'Add to' ?> <?= e($group['name']) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>

    <?php if ($isOwner && in_array($scope, ['personal', 'app_shared'], true)): ?>
        <details class="contact-local-actions">
            <summary>App sharing</summary>
            <?php if ($contact['shares'] !== []): ?>
                <ul class="contact-share-list">
                    <?php foreach ($contact['shares'] as $share): ?>
                        <li><span><?= e($share['username']) ?> · <?= e($share['permission']) ?></span>
                            <form action="<?= e(app_url('/app/contacts/' . (int) $contact['id'] . '/share')) ?>" method="post" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="target_user_id" value="<?= e((string) $share['id']) ?>">
                                <input type="hidden" name="permission" value="none">
                                <button class="button button-quiet button-small" type="submit">Remove access</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="field-help">No one else can see this contact.</p>
            <?php endif; ?>
            <?php if ($shareUsers !== []): ?>
                <form action="<?= e(app_url('/app/contacts/' . (int) $contact['id'] . '/share')) ?>" method="post" class="contact-share-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <div class="field"><label for="share-<?= e((string) $contact['id']) ?>-user">User in your domain</label><select id="share-<?= e((string) $contact['id']) ?>-user" name="target_user_id" required><option value="">Choose a user</option><?php foreach ($shareUsers as $shareUser): ?><option value="<?= e((string) $shareUser['id']) ?>"><?= e($shareUser['username']) ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label for="share-<?= e((string) $contact['id']) ?>-permission">Access</label><select id="share-<?= e((string) $contact['id']) ?>-permission" name="permission"><option value="read">Read only</option><option value="edit">Edit</option></select></div>
                    <button class="button button-secondary button-small" type="submit">Save access</button>
                </form>
            <?php else: ?>
                <p class="field-help">Sharing requires another active account linked to the same NetSapiens domain.</p>
            <?php endif; ?>
        </details>
    <?php endif; ?>

    <?php if ($canDelete): ?>
        <form action="<?= e(app_url('/app/contacts/' . (int) $contact['id'] . '/delete')) ?>" method="post" class="contact-delete-form">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <button class="button button-danger button-small" type="submit">Delete</button>
        </form>
    <?php endif; ?>
</article>
