<?php
$contacts = is_array($contacts ?? null) ? $contacts : [];
$groups = is_array($groups ?? null) ? $groups : [];
$duplicates = is_array($duplicates ?? null) ? $duplicates : [];
$shareUsers = is_array($shareUsers ?? null) ? $shareUsers : [];
$identity = is_array($identity ?? null) ? $identity : null;
$search = is_string($search ?? null) ? $search : '';
$activeView = is_string($activeView ?? null) && in_array($activeView, ['directory', 'groups', 'import'], true) ? $activeView : 'directory';
$openContactId = is_int($openContactId ?? null) ? $openContactId : null;
$openAddContact = (bool) ($openAddContact ?? false);
$contactCount = count($contacts);
$hasProviderLink = $identity !== null && ($identity['ns_domain'] ?? '') !== '';
$appOnlyCount = count(array_filter($contacts, static fn (array $contact): bool => (string) ($contact['scope'] ?? '') === 'app_shared'));
$providerContactCount = count(array_filter($contacts, static fn (array $contact): bool => in_array((string) ($contact['scope'] ?? ''), ['personal', 'shared'], true)));
$sharedWithMeCount = count(array_filter($contacts, static fn (array $contact): bool => (string) ($contact['scope'] ?? '') !== 'shared' && empty($contact['is_owner'])));
$exportParameters = $search !== '' ? ['q' => $search] : [];
$exportUrl = app_url('/app/contacts/export' . ($exportParameters === [] ? '' : '?' . http_build_query($exportParameters, '', '&', PHP_QUERY_RFC3986)));
$contactViews = ['directory' => 'Directory', 'groups' => 'Groups', 'import' => 'Import / export'];
$formatPhoneNumber = static function (mixed $value): string {
    $raw = trim((string) $value);
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($digits) === 10) {
        return '+1 (' . substr($digits, 0, 3) . ') ' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        return '+1 (' . substr($digits, 1, 3) . ') ' . substr($digits, 4, 3) . '-' . substr($digits, 7, 4);
    }
    return str_starts_with($raw, '+') ? '+' . $digits : $raw;
};
$phoneHref = static function (mixed $value): string {
    $raw = trim((string) $value);
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if ($digits === '') {
        return '';
    }
    if (strlen($digits) === 10) {
        return 'tel:+1' . $digits;
    }
    return 'tel:' . (str_starts_with($raw, '+') ? '+' : '') . $digits;
};
$isMessageableNumber = static function (mixed $value): bool {
    $raw = trim((string) $value);
    if ($raw === '' || preg_match('/[A-Za-z]/', $raw) === 1) {
        return false;
    }
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    return preg_match('/^\d{7,15}$/D', $digits) === 1 && preg_match('/[1-9]/', $digits) === 1;
};
$formatContactTags = static function (mixed $value): array {
    $parts = preg_split('/\s*[,;|]+\s*/u', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $tags = [];
    $seen = [];
    foreach ($parts as $part) {
        $tag = trim($part);
        if ($tag === '') {
            continue;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($tag, 'UTF-8') : strtolower($tag);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $tags[] = $tag;
    }
    return $tags;
};
$contactInitials = static function (string $name): string {
    $words = preg_split('/[^\p{L}\p{N}]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $letters = [];
    foreach (array_slice($words, 0, 2) as $word) {
        if (preg_match('/^\X/u', $word, $match) === 1) {
            $letters[] = function_exists('mb_strtoupper') ? mb_strtoupper($match[0], 'UTF-8') : strtoupper($match[0]);
        }
    }
    return $letters === [] ? '•' : implode('', $letters);
};
?>
<div class="contacts-page" data-contacts-workspace>
    <header class="contacts-header" aria-labelledby="contacts-page-title">
        <div class="contacts-header-copy">
            <div class="eyebrow"><span class="contacts-hero-indicator" aria-hidden="true"></span>Contacts workspace · People</div>
            <h1 id="contacts-page-title">Contacts</h1>
            <p class="muted">Search your address book, organize private groups, and manage contact files.</p>
            <div class="contacts-header-actions"><a class="button button-quiet" href="<?= e(app_url('/app/inbox')) ?>">Back to Inbox</a></div>
        </div>
        <dl class="contacts-summary" aria-label="Contact counts in the current results">
            <div><dt>Shown</dt><dd><?= $contactCount ?></dd></div>
            <div><dt>App-only</dt><dd><?= $appOnlyCount ?></dd></div>
            <div><dt>NetSapiens</dt><dd><?= $providerContactCount ?></dd></div>
            <div><dt>Shared with me</dt><dd><?= $sharedWithMeCount ?></dd></div>
        </dl>
    </header>

    <div class="contacts-toolbar">
        <div class="contacts-identity-note">
            <?php if ($hasProviderLink): ?>
                <span class="contacts-connection-dot" aria-hidden="true"></span>
                <strong><?= e((string) ($identity['ns_user'] ?? '')) ?></strong>
                <span>·</span>
                <span><?= e((string) ($identity['ns_domain'] ?? '')) ?></span>
            <?php else: ?>
                <span class="contacts-connection-dot contacts-connection-dot-local" aria-hidden="true"></span>
                <strong>App-only workspace</strong>
                <span>·</span>
                <span>Provider sync is not linked</span>
            <?php endif; ?>
        </div>
        <div class="contacts-toolbar-actions">
            <?php if ($hasProviderLink): ?>
                <form action="<?= e(app_url('/app/contacts/sync')) ?>" method="post" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button class="button button-secondary button-small" type="submit" aria-label="Sync contacts from NetSapiens">Sync NetSapiens</button>
                </form>
            <?php endif; ?>
            <details class="contacts-privacy-popover">
                <summary aria-label="Privacy information" title="Privacy information">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                    <span>Privacy</span>
                </summary>
                <div class="contacts-privacy-content" role="note"><strong>Private by default</strong><p>App notes, groups, and access grants stay local to this workspace. NetSapiens contacts follow provider permissions; provider tags are read-only.</p></div>
            </details>
            <button class="button button-primary" type="button" data-contact-open-add>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                <span>Add contact</span>
            </button>
        </div>
    </div>

    <nav class="contacts-section-nav" aria-label="Contacts workspace views">
        <?php foreach ($contactViews as $viewKey => $viewLabel): ?>
            <?php $viewParameters = ['view' => $viewKey] + ($search !== '' ? ['q' => $search] : []); ?>
            <a href="<?= e(app_url('/app/contacts?' . http_build_query($viewParameters, '', '&', PHP_QUERY_RFC3986))) ?>"<?= $activeView === $viewKey ? ' aria-current="page"' : '' ?>><?= e($viewLabel) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($activeView === 'directory'): ?>
        <section class="panel contacts-directory" id="contacts-directory" aria-labelledby="contacts-list-heading">
            <div class="panel-heading contacts-list-heading">
                <div>
                    <div class="eyebrow">Address book</div>
                    <h2 id="contacts-list-heading">Your contacts</h2>
                </div>
                <span class="contacts-result-count" role="status"><?= $contactCount ?> shown</span>
            </div>

            <form action="<?= e(app_url('/app/contacts')) ?>" method="get" class="contact-search-form" role="search">
                <input type="hidden" name="view" value="directory">
                <label class="sr-only" for="contacts-search">Search contacts</label>
                <div class="contact-search-controls">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.5 4.5"/></svg>
                    <input id="contacts-search" name="q" type="search" maxlength="128" value="<?= e($search) ?>" placeholder="Search name, number, company, email, note, or tag">
                    <button class="button button-primary button-small" type="submit">Search</button>
                    <?php if ($search !== ''): ?><a class="button button-quiet button-small" href="<?= e(app_url('/app/contacts?view=directory')) ?>">Clear</a><?php endif; ?>
                </div>
            </form>

            <?php if ($contacts === []): ?>
                <div class="contacts-empty" role="status">
                    <span class="contacts-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19v-1.4a5.5 5.5 0 0 1 11 0V19M16 5.3a3.2 3.2 0 0 1 0 6.1M17 14.4a5.5 5.5 0 0 1 3.5 5.1"/></svg></span>
                    <h3><?= $search !== '' ? 'No contacts match this search' : 'Your directory is ready' ?></h3>
                    <p><?= $search !== '' ? 'Try a shorter search or clear the filter.' : 'Use Add contact above or sync your NetSapiens address books to get started.' ?></p>
                </div>
            <?php else: ?>
                <div class="contacts-table-wrap">
                    <table class="contacts-table">
                        <thead>
                            <tr>
                                <th scope="col" class="contacts-name-column">Name / company</th>
                                <th scope="col" class="contacts-source-column">Source</th>
                                <th scope="col" class="contacts-phone-column">Phone</th>
                                <th scope="col" class="contacts-email-column">Email</th>
                                <th scope="col" class="contacts-tags-column">Tags</th>
                                <th scope="col" class="contacts-actions-column"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($contacts as $contact): ?>
                                <?php require __DIR__ . '/partials/contact-card.php'; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($duplicates !== []): ?>
            <details class="panel contact-duplicates">
                <summary><span><strong>Possible duplicates</strong><small><?= count($duplicates) ?> match<?= count($duplicates) === 1 ? '' : 'es' ?> to review</small></span><span class="contact-details-chevron" aria-hidden="true">⌄</span></summary>
                <p class="field-help">Matches share an email or phone number. Merge keeps the first contact, fills its blank fields from the second, and moves private group/share links. Provider-tag conflicts cannot be merged automatically because NetSapiens tags are read-only.</p>
                <div class="duplicate-list">
                    <?php foreach ($duplicates as $pair): ?>
                        <article class="duplicate-row">
                            <div><span class="duplicate-label">Keep</span><strong><?= e((string) ($pair['keep']['full_name'] ?? 'Unnamed contact')) ?></strong></div>
                            <span class="duplicate-arrow" aria-hidden="true">←</span>
                            <div><span class="duplicate-label">Merge into the first</span><strong><?= e((string) ($pair['merge']['full_name'] ?? 'Unnamed contact')) ?></strong></div>
                            <form action="<?= e(app_url('/app/contacts/merge')) ?>" method="post" class="inline-form" data-contact-confirm="Merge these contacts? The second contact will be removed.">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="keep_id" value="<?= e((string) ($pair['keep']['id'] ?? '')) ?>">
                                <input type="hidden" name="merge_id" value="<?= e((string) ($pair['merge']['id'] ?? '')) ?>">
                                <button class="button button-secondary button-small" type="submit">Merge duplicate</button>
                            </form>
                        </article>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>

    <?php elseif ($activeView === 'groups'): ?>
        <section class="panel contacts-groups-view" aria-labelledby="contacts-groups-heading">
            <div class="panel-heading contacts-list-heading">
                <div><div class="eyebrow">Private organization</div><h2 id="contacts-groups-heading">My groups</h2></div>
                <span class="contacts-result-count"><?= count($groups) ?> group<?= count($groups) === 1 ? '' : 's' ?></span>
            </div>
            <p class="contacts-view-intro">Create private lists to organize your address book. Group membership is only visible to you and does not add or change NetSapiens tags.</p>
            <form action="<?= e(app_url('/app/contacts/groups')) ?>" method="post" class="contact-group-create-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <div class="field"><label for="new-group-name">Create a group</label><input id="new-group-name" name="name" maxlength="80" required placeholder="e.g. Project team"></div>
                <button class="button button-primary" type="submit">Create group</button>
            </form>
            <?php if ($groups === []): ?>
                <div class="contacts-empty contacts-groups-empty" role="status"><h3>No groups yet</h3><p>Create a private group, then add or remove members from a contact’s More menu in the Directory.</p></div>
            <?php else: ?>
                <ul class="contact-group-list">
                    <?php foreach ($groups as $group): ?>
                        <li class="contact-group-row">
                            <span class="contact-group-avatar" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="4" width="17" height="16" rx="3"/><path d="M8 9h8M8 13h5"/></svg></span>
                            <span class="contact-group-copy"><strong><?= e((string) $group['name']) ?></strong><small><?= e((string) $group['member_count']) ?> member<?= (int) $group['member_count'] === 1 ? '' : 's' ?></small></span>
                            <form action="<?= e(app_url('/app/contacts/groups/' . (int) $group['id'] . '/delete')) ?>" method="post" class="inline-form" data-contact-confirm="Delete this group? Contacts in it will not be deleted.">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <button class="button button-quiet button-small" type="submit">Delete group</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

    <?php else: ?>
        <section class="contacts-import-export" aria-label="Import and export contacts">
            <article class="panel contacts-import-panel" aria-labelledby="contacts-import-heading">
                <div class="eyebrow">Bring your list</div>
                <h2 id="contacts-import-heading">Import contacts</h2>
                <p class="contacts-view-intro">Upload a CSV with <code>first_name</code> and <code>last_name</code> columns. Other supported columns are optional.</p>
                <form action="<?= e(app_url('/app/contacts/import')) ?>" method="post" enctype="multipart/form-data" class="contact-import-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <div class="field">
                        <label class="sr-only" for="contacts-csv">Choose a CSV file</label>
                        <div class="contact-csv-dropzone" data-contact-csv-dropzone tabindex="0" role="group" aria-describedby="contacts-csv-status">
                            <input class="contact-csv-input" id="contacts-csv" name="contacts_csv" type="file" accept=".csv,text/csv" required data-contact-csv-input aria-describedby="contacts-csv-status">
                            <span class="contact-csv-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5"/><path d="M5 14v5a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-5"/></svg></span>
                            <strong>Drop a CSV file here</strong>
                            <span class="contact-csv-dropzone-hint">or browse from your device</span>
                            <button class="button button-secondary button-small" type="button" data-contact-csv-browse>Browse files</button>
                            <span class="contact-csv-file-status" data-contact-csv-status id="contacts-csv-status" role="status" aria-live="polite">CSV only · Up to 1 MB · Maximum 1,000 rows</span>
                        </div>
                    </div>
                    <div class="field">
                        <label for="contact-import-scope">Import into</label>
                        <select id="contact-import-scope" name="scope">
                            <option value="app_shared">App-only · private to me</option>
                            <?php if ($hasProviderLink): ?>
                                <option value="personal">NetSapiens · personal</option>
                                <option value="shared">NetSapiens · domain shared</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="contact-import-actions">
                        <button class="button button-primary" type="submit">Import CSV</button>
                        <a class="contact-template-link" href="<?= e(app_url('/assets/contacts-template.csv')) ?>" download>Download CSV template <span aria-hidden="true">↓</span></a>
                    </div>
                    <p class="field-help">Optional supported columns: <code>middle_name</code>, <code>email</code>, <code>company</code>, <code>work_phone</code>, <code>cell_phone</code>, <code>fax_phone</code>, <code>home_phone</code>, <code>notes</code>, and <code>tags</code>. Provider tags cannot be imported because they are read-only.</p>
                </form>
            </article>
            <article class="panel contacts-export-panel" aria-labelledby="contacts-export-heading">
                <div class="eyebrow">Take your data with you</div>
                <h2 id="contacts-export-heading">Export contacts</h2>
                <p class="contacts-view-intro">Download the contacts you can access as a spreadsheet-friendly CSV. App notes and groups stay separate from the provider address book.</p>
                <div class="contact-export-preview" aria-hidden="true"><span class="contact-export-file-icon">CSV</span><span><strong>contacts.csv</strong><small>Names, numbers, email, notes, tags, and source</small></span></div>
                <a class="button button-secondary" href="<?= e($exportUrl) ?>">Download contacts CSV</a>
                <?php if ($search !== ''): ?><p class="field-help">The current directory search is applied to this export: <strong><?= e($search) ?></strong>.</p><?php endif; ?>
            </article>
        </section>
    <?php endif; ?>

    <p class="security-note contacts-security-note">Personal and app-only contacts belong to their owner. App-level sharing is limited to active users linked to the same NetSapiens domain. Domain-shared contacts follow provider permissions.</p>

    <dialog class="contact-drawer" data-contact-drawer data-auto-open="<?= $openAddContact ? 'add' : '' ?>" data-auto-edit="<?= e((string) ($openContactId ?? '')) ?>" aria-labelledby="contact-drawer-title">
        <div class="contact-drawer-panel">
            <header class="contact-drawer-header">
                <div><div class="eyebrow">Address book</div><h2 id="contact-drawer-title" data-contact-drawer-title>Add a contact</h2></div>
                <button class="icon-button contact-drawer-close" type="button" data-contact-drawer-close aria-label="Close contact form"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
            </header>
            <div class="contact-drawer-content" data-contact-drawer-content></div>
        </div>
    </dialog>

    <template data-contact-add-template>
        <form action="<?= e(app_url('/app/contacts')) ?>" method="post" class="contact-form contact-create-form" data-contact-form data-contact-scope-fixed="app_shared">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <p class="field-help contact-form-intro">Start with the essentials. You can add more details later.</p>
            <div class="field-grid contact-essential-name-fields">
                <div class="field"><label for="new-first-name">First name</label><input id="new-first-name" name="first_name" maxlength="128" autocomplete="given-name" data-contact-first-name></div>
                <div class="field"><label for="new-last-name">Last name</label><input id="new-last-name" name="last_name" maxlength="128" autocomplete="family-name" data-contact-last-name></div>
            </div>
            <div class="field"><label for="new-cell-phone">Mobile</label><input id="new-cell-phone" name="cell_phone" maxlength="64" autocomplete="tel" inputmode="tel" placeholder="+1 (212) 352-7376"></div>
            <div class="field-grid contact-essential-meta-fields">
                <div class="field"><label for="new-email">Email</label><input id="new-email" name="email" type="email" maxlength="254" autocomplete="email"></div>
                <div class="field"><label for="new-company">Company</label><input id="new-company" name="company" maxlength="200" autocomplete="organization"></div>
            </div>
            <div class="field"><label for="new-contact-scope">Save to</label><select id="new-contact-scope" name="scope" data-contact-scope>
                <option value="app_shared">App-only · private to me</option>
                <?php if ($hasProviderLink): ?>
                    <option value="personal">NetSapiens · personal</option>
                    <option value="shared">NetSapiens · domain shared</option>
                <?php endif; ?>
            </select><span class="field-help">App-only records can include private notes, tags, and groups.</span></div>
            <details class="contact-more-fields" data-contact-more-fields>
                <summary><span>Show more fields</span><span aria-hidden="true">＋</span></summary>
                <div class="contact-more-fields-content">
                    <div class="field"><label for="new-middle-name">Middle name</label><input id="new-middle-name" name="middle_name" maxlength="128" autocomplete="additional-name"></div>
                    <div class="field"><label for="new-work-phone">Work phone</label><input id="new-work-phone" name="work_phone" maxlength="64" autocomplete="tel-work" inputmode="tel"></div>
                    <div class="field-grid contact-more-phone-fields">
                        <div class="field"><label for="new-home-phone">Home phone</label><input id="new-home-phone" name="home_phone" maxlength="64" inputmode="tel"></div>
                        <div class="field"><label for="new-fax-phone">Fax</label><input id="new-fax-phone" name="fax_phone" maxlength="64" inputmode="tel"></div>
                    </div>
                    <div class="field"><label for="new-contact-notes">App note</label><textarea id="new-contact-notes" name="notes" maxlength="2000" rows="3"></textarea><span class="field-help">Notes stay in this app and follow its contact-sharing permissions.</span></div>
                    <div class="field" data-contact-tags-field><label for="new-contact-tags">Tags</label><input id="new-contact-tags" name="tags" maxlength="500" placeholder="e.g. customer, project"><span class="field-help">Separate tags with commas. NetSapiens tags are read-only.</span></div>
                </div>
            </details>
            <div class="contact-drawer-actions">
                <button class="button button-quiet" type="button" data-contact-drawer-close>Cancel</button>
                <button class="button button-primary" type="submit">Save contact</button>
            </div>
        </form>
    </template>
</div>
