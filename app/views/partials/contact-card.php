<?php
$contactData = is_array($contact['data'] ?? null) ? $contact['data'] : [];
$scope = (string) ($contact['scope'] ?? '');
$scopeLabels = ['personal' => 'NetSapiens · personal', 'shared' => 'NetSapiens · shared', 'app_shared' => 'App-only'];
$scopeLabel = $scopeLabels[$scope] ?? 'Contact';
$canEdit = (string) ($contact['permission'] ?? 'read') === 'edit';
$isOwner = (bool) ($contact['is_owner'] ?? false);
$canDelete = $isOwner || $scope === 'shared';
$displayName = trim((string) ($contact['full_name'] ?? ''));
$company = trim((string) ($contactData['company'] ?? ''));
$displayName = $displayName !== '' ? $displayName : ($company !== '' ? $company : 'Unnamed contact');
$groupIds = is_array($contact['group_ids'] ?? null) ? $contact['group_ids'] : [];
$groupNames = is_array($contact['group_names'] ?? null) ? $contact['group_names'] : [];
$contactShares = is_array($contact['shares'] ?? null) ? $contact['shares'] : [];
$tagValues = $formatContactTags($contactData['tags'] ?? '');
if ($scope === 'shared') {
    $tagValues = array_values(array_filter($tagValues, static fn (string $tag): bool => strcasecmp($tag, 'shared_domain') !== 0));
}
$editableTags = implode(', ', $tagValues);
$phoneItems = [];
foreach (['cell_phone' => 'Mobile', 'work_phone' => 'Work', 'home_phone' => 'Home', 'fax_phone' => 'Fax'] as $field => $label) {
    $number = trim((string) ($contactData[$field] ?? ''));
    if ($number !== '') {
        $phoneItems[] = ['label' => $label, 'number' => $number];
    }
}
$primaryPhone = $phoneItems[0] ?? null;
$additionalPhones = array_slice($phoneItems, 1);
$messagePhone = null;
foreach ($phoneItems as $phoneItem) {
    if ($isMessageableNumber($phoneItem['number'])) {
        $messagePhone = $phoneItem;
        break;
    }
}
$email = trim((string) ($contactData['email'] ?? ''));
$messageUrl = is_array($messagePhone)
    ? app_url('/app/outbound?' . http_build_query(['view' => 'compose', 'to' => $messagePhone['number']], '', '&', PHP_QUERY_RFC3986))
    : '';
$contactId = (int) ($contact['id'] ?? 0);
?>
<tr class="contact-row" id="contact-row-<?= $contactId ?>" data-contact-row>
    <td class="contact-name-cell" data-label="Name / company">
        <div class="contact-person">
            <span class="contact-avatar" aria-hidden="true"><?= e($contactInitials($displayName)) ?></span>
            <span class="contact-person-copy">
                <strong class="contact-person-name"><?= e($displayName) ?></strong>
                <?php if ($company !== '' && $company !== $displayName): ?><span class="contact-person-company"><?= e($company) ?></span><?php endif; ?>
            </span>
        </div>
    </td>
    <td class="contact-source-cell" data-label="Source">
        <span class="contact-scope-pill is-<?= e($scope !== '' ? $scope : 'unknown') ?>"><?= e($scopeLabel) ?></span>
        <?php if (!$isOwner && $scope !== 'shared'): ?><span class="contact-permission-pill"><?= e((string) ($contact['permission'] ?? 'read') === 'edit' ? 'Shared · edit' : 'Shared with me') ?></span><?php endif; ?>
    </td>
    <td class="contact-phone-cell" data-label="Phone">
        <?php if (is_array($primaryPhone)): ?>
            <span class="contact-phone-primary">
                <span class="contact-phone-kind"><?= e($primaryPhone['label']) ?></span>
                <?php $phoneLink = $phoneHref($primaryPhone['number']); ?>
                <?php if ($phoneLink !== ''): ?><a href="<?= e($phoneLink) ?>" dir="ltr"><?= e($formatPhoneNumber($primaryPhone['number'])) ?></a><?php else: ?><span dir="ltr"><?= e($formatPhoneNumber($primaryPhone['number'])) ?></span><?php endif; ?>
            </span>
            <?php if ($additionalPhones !== []): ?>
                <details class="contact-phone-more">
                    <summary>+<?= count($additionalPhones) ?> more</summary>
                    <div class="contact-phone-popover">
                        <?php foreach ($additionalPhones as $phone): ?>
                            <?php $phoneLink = $phoneHref($phone['number']); ?>
                            <span><small><?= e($phone['label']) ?></small><?php if ($phoneLink !== ''): ?><a href="<?= e($phoneLink) ?>" dir="ltr"><?= e($formatPhoneNumber($phone['number'])) ?></a><?php else: ?><span dir="ltr"><?= e($formatPhoneNumber($phone['number'])) ?></span><?php endif; ?></span>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php else: ?><span class="contact-empty-value">—</span><?php endif; ?>
    </td>
    <td class="contact-email-cell" data-label="Email">
        <?php if ($email !== ''): ?><a href="mailto:<?= e($email) ?>" title="<?= e($email) ?>"><?= e($email) ?></a><?php else: ?><span class="contact-empty-value">—</span><?php endif; ?>
    </td>
    <td class="contact-tags-cell" data-label="Tags">
        <?php if ($tagValues !== []): ?>
            <div class="contact-tag-list" aria-label="Contact tags">
                <?php foreach ($tagValues as $tag): ?><span class="contact-tag"><?= e($tag) ?></span><?php endforeach; ?>
            </div>
        <?php else: ?><span class="contact-empty-value">—</span><?php endif; ?>
    </td>
    <td class="contact-actions-cell" data-label="Actions">
        <div class="contact-row-actions">
            <?php if ($messageUrl !== ''): ?>
                <a class="contact-action contact-message-action" href="<?= e($messageUrl) ?>" aria-label="Message <?= e($displayName) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 3 10.8 13.2"/><path d="m21 3-6.5 18-3.7-7.8L3 9.5 21 3Z"/></svg><span>Message</span>
                </a>
            <?php endif; ?>
            <?php if ($canEdit): ?>
                <button class="contact-action" type="button" data-contact-edit-trigger aria-label="Edit <?= e($displayName) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14 5 5 5M4 20l4.5-1 10.8-10.8a2.1 2.1 0 0 0-3-3L5.5 16 4 20Z"/></svg><span>Edit</span>
                </button>
            <?php endif; ?>
            <details class="contact-actions-menu" data-contact-actions-menu>
                <summary aria-label="More actions for <?= e($displayName) ?>"><span aria-hidden="true">···</span><span class="sr-only">More</span></summary>
                <div class="contact-actions-popover">
                    <strong class="contact-actions-heading">More actions</strong>
                    <?php if ($groups !== []): ?>
                        <details class="contact-overflow-section">
                            <summary>Group membership<?= $groupNames !== [] ? ' · ' . count($groupNames) : '' ?></summary>
                            <div class="contact-overflow-content">
                                <?php foreach ($groups as $group): ?>
                                    <?php $isMember = in_array((int) $group['id'], $groupIds, true); ?>
                                    <form action="<?= e(app_url('/app/contacts/groups/' . (int) $group['id'] . '/members')) ?>" method="post" class="contact-overflow-form">
                                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="contact_id" value="<?= $contactId ?>">
                                        <input type="hidden" name="action" value="<?= $isMember ? 'remove' : 'add' ?>">
                                        <span><?= e((string) $group['name']) ?></span>
                                        <button class="button button-quiet button-small" type="submit"><?= $isMember ? 'Remove' : 'Add' ?></button>
                                    </form>
                                <?php endforeach; ?>
                                <?php if ($groupNames !== []): ?><small class="contact-group-summary">In <?= e(implode(', ', $groupNames)) ?></small><?php endif; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($isOwner && in_array($scope, ['personal', 'app_shared'], true)): ?>
                        <details class="contact-overflow-section">
                            <summary>App sharing</summary>
                            <div class="contact-overflow-content">
                                <?php if ($contactShares !== []): ?>
                                    <?php foreach ($contactShares as $share): ?>
                                        <div class="contact-overflow-form">
                                            <span><?= e((string) $share['username']) ?> · <?= e((string) $share['permission']) ?></span>
                                            <form action="<?= e(app_url('/app/contacts/' . $contactId . '/share')) ?>" method="post" class="inline-form">
                                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="target_user_id" value="<?= e((string) $share['id']) ?>">
                                                <input type="hidden" name="permission" value="none">
                                                <button class="button button-quiet button-small" type="submit">Remove</button>
                                            </form>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="field-help">No one else can see this contact.</p>
                                <?php endif; ?>
                                <?php if ($shareUsers !== []): ?>
                                    <form action="<?= e(app_url('/app/contacts/' . $contactId . '/share')) ?>" method="post" class="contact-share-form">
                                        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                        <div class="field"><label for="share-<?= $contactId ?>-user">User in your domain</label><select id="share-<?= $contactId ?>-user" name="target_user_id" required><option value="">Choose a user</option><?php foreach ($shareUsers as $shareUser): ?><option value="<?= e((string) $shareUser['id']) ?>"><?= e((string) $shareUser['username']) ?></option><?php endforeach; ?></select></div>
                                        <div class="field"><label for="share-<?= $contactId ?>-permission">Access</label><select id="share-<?= $contactId ?>-permission" name="permission"><option value="read">Read only</option><option value="edit">Edit</option></select></div>
                                        <button class="button button-secondary button-small" type="submit">Save access</button>
                                    </form>
                                <?php else: ?>
                                    <p class="field-help">Sharing requires an active account in the same NetSapiens domain.</p>
                                <?php endif; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if (!$canEdit && !$canDelete && $groups === []): ?><span class="contact-menu-note">No additional actions</span><?php endif; ?>
                    <?php if ($canDelete): ?>
                        <form action="<?= e(app_url('/app/contacts/' . $contactId . '/delete')) ?>" method="post" class="contact-delete-form" data-contact-confirm="Delete <?= e($displayName) ?>? This cannot be undone.">
                            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                            <button class="contact-delete-action" type="submit">Delete contact</button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
        </div>
        <?php if ($canEdit): ?>
            <template data-contact-edit-template="<?= $contactId ?>">
                <form action="<?= e(app_url('/app/contacts/' . $contactId . '/update')) ?>" method="post" class="contact-form contact-edit-form" data-contact-form data-contact-scope-fixed="<?= e($scope) ?>">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <div class="contact-edit-scope"><span class="contact-scope-pill is-<?= e($scope !== '' ? $scope : 'unknown') ?>"><?= e($scopeLabel) ?></span><span class="field-help">Contact source cannot be changed when editing.</span></div>
                    <div class="field-grid contact-essential-name-fields">
                        <div class="field"><label for="edit-<?= $contactId ?>-first">First name</label><input id="edit-<?= $contactId ?>-first" name="first_name" maxlength="128" value="<?= e((string) ($contactData['first_name'] ?? '')) ?>" data-contact-first-name></div>
                        <div class="field"><label for="edit-<?= $contactId ?>-last">Last name</label><input id="edit-<?= $contactId ?>-last" name="last_name" maxlength="128" value="<?= e((string) ($contactData['last_name'] ?? '')) ?>" data-contact-last-name></div>
                    </div>
                    <div class="field"><label for="edit-<?= $contactId ?>-mobile">Mobile</label><input id="edit-<?= $contactId ?>-mobile" name="cell_phone" maxlength="64" value="<?= e((string) ($contactData['cell_phone'] ?? '')) ?>" inputmode="tel"></div>
                    <div class="field-grid contact-essential-meta-fields">
                        <div class="field"><label for="edit-<?= $contactId ?>-email">Email</label><input id="edit-<?= $contactId ?>-email" name="email" type="email" maxlength="254" value="<?= e((string) ($contactData['email'] ?? '')) ?>"></div>
                        <div class="field"><label for="edit-<?= $contactId ?>-company">Company</label><input id="edit-<?= $contactId ?>-company" name="company" maxlength="200" value="<?= e((string) ($contactData['company'] ?? '')) ?>"></div>
                    </div>
                    <details class="contact-more-fields" data-contact-more-fields>
                        <summary><span>Show more fields</span><span aria-hidden="true">＋</span></summary>
                        <div class="contact-more-fields-content">
                            <div class="field"><label for="edit-<?= $contactId ?>-middle">Middle name</label><input id="edit-<?= $contactId ?>-middle" name="middle_name" maxlength="128" value="<?= e((string) ($contactData['middle_name'] ?? '')) ?>"></div>
                            <div class="field"><label for="edit-<?= $contactId ?>-work">Work phone</label><input id="edit-<?= $contactId ?>-work" name="work_phone" maxlength="64" value="<?= e((string) ($contactData['work_phone'] ?? '')) ?>" inputmode="tel"></div>
                            <div class="field-grid contact-more-phone-fields">
                                <div class="field"><label for="edit-<?= $contactId ?>-home">Home phone</label><input id="edit-<?= $contactId ?>-home" name="home_phone" maxlength="64" value="<?= e((string) ($contactData['home_phone'] ?? '')) ?>" inputmode="tel"></div>
                                <div class="field"><label for="edit-<?= $contactId ?>-fax">Fax</label><input id="edit-<?= $contactId ?>-fax" name="fax_phone" maxlength="64" value="<?= e((string) ($contactData['fax_phone'] ?? '')) ?>" inputmode="tel"></div>
                            </div>
                            <?php if ($scope !== 'shared'): ?>
                                <div class="field"><label for="edit-<?= $contactId ?>-notes">App note</label><textarea id="edit-<?= $contactId ?>-notes" name="notes" maxlength="2000" rows="3"><?= e((string) ($contactData['notes'] ?? '')) ?></textarea><span class="field-help">Stored in this app.</span></div>
                            <?php endif; ?>
                            <?php if ($scope === 'app_shared'): ?>
                                <div class="field" data-contact-tags-field><label for="edit-<?= $contactId ?>-tags">Tags</label><input id="edit-<?= $contactId ?>-tags" name="tags" maxlength="500" value="<?= e($editableTags) ?>"></div>
                            <?php elseif ($scope !== 'shared' && $tagValues !== []): ?>
                                <p class="field-help">Provider tags: <?= e(implode(', ', $tagValues)) ?> · read-only</p>
                            <?php endif; ?>
                        </div>
                    </details>
                    <div class="contact-drawer-actions">
                        <button class="button button-quiet" type="button" data-contact-drawer-close>Cancel</button>
                        <button class="button button-primary" type="submit">Save changes</button>
                    </div>
                </form>
            </template>
        <?php endif; ?>
    </td>
</tr>
