<?php
$contacts = is_array($contacts ?? null) ? $contacts : [];
$groups = is_array($groups ?? null) ? $groups : [];
$duplicates = is_array($duplicates ?? null) ? $duplicates : [];
$shareUsers = is_array($shareUsers ?? null) ? $shareUsers : [];
$identity = is_array($identity ?? null) ? $identity : null;
$search = is_string($search ?? null) ? $search : '';
$contactCount = count($contacts);
$hasProviderLink = $identity !== null && ($identity['ns_domain'] ?? '') !== '';
$exportParameters = $search !== '' ? ['q' => $search] : [];
$exportUrl = app_url('/app/contacts/export' . ($exportParameters === [] ? '' : '?' . http_build_query($exportParameters, '', '&', PHP_QUERY_RFC3986)));
$appOnlyCount = count(array_filter($contacts, static fn (array $contact): bool => (string) ($contact['scope'] ?? '') === 'app_shared'));
$providerContactCount = count(array_filter($contacts, static fn (array $contact): bool => in_array((string) ($contact['scope'] ?? ''), ['personal', 'shared'], true)));
$sharedWithMeCount = count(array_filter($contacts, static fn (array $contact): bool => (string) ($contact['scope'] ?? '') !== 'shared' && empty($contact['is_owner'])));
?>
<div class="contacts-page">
<section class="contacts-hero" aria-labelledby="contacts-page-title">
    <div class="contacts-hero-copy">
        <div class="eyebrow"><span class="contacts-hero-indicator" aria-hidden="true"></span>People directory · Contacts</div>
        <h1 id="contacts-page-title">Keep your people in reach.</h1>
        <p class="muted">Manage personal and domain contacts, private app-only records, and tenant-scoped groups from one address book.</p>
        <?php if ($hasProviderLink): ?>
            <p class="contacts-identity-note"><span class="contacts-connection-dot" aria-hidden="true"></span><strong><?= e((string) ($identity['ns_user'] ?? '')) ?></strong><span>Linked NetSapiens identity</span><span aria-hidden="true">·</span><span><?= e((string) ($identity['ns_domain'] ?? '')) ?></span></p>
        <?php else: ?>
            <p class="contacts-identity-note"><span class="contacts-connection-dot contacts-connection-dot-local" aria-hidden="true"></span><strong>App-only workspace</strong><span>Manage app-only contacts, groups, and CSV tools here. App sharing requires a linked NetSapiens domain.</span></p>
        <?php endif; ?>
        <div class="contacts-hero-actions">
            <?php if ($hasProviderLink): ?>
                <form action="<?= e(app_url('/app/contacts/sync')) ?>" method="post" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button class="button button-primary" type="submit">Sync NetSapiens</button>
                </form>
            <?php endif; ?>
            <a class="button button-secondary" href="<?= e($exportUrl) ?>">Export CSV</a>
            <a class="button button-quiet" href="#contact-create">Add a contact</a>
        </div>
    </div>
    <dl class="contacts-summary" aria-label="Contact counts in the current results">
        <div><dt>Shown</dt><dd><?= $contactCount ?><span>Current search results</span></dd></div>
        <div><dt>App-only</dt><dd><?= $appOnlyCount ?><span>App-only records</span></dd></div>
        <div><dt>NetSapiens</dt><dd><?= $providerContactCount ?><span>Personal or domain</span></dd></div>
        <div><dt>Shared with me</dt><dd><?= $sharedWithMeCount ?><span>App-level access</span></dd></div>
    </dl>
</section>

<nav class="contacts-section-nav" aria-label="Contacts workspace sections">
    <a href="#contacts-directory">Directory</a>
    <a href="#contact-create">Add contact</a>
    <a href="#contact-import">CSV tools</a>
    <a href="#contact-groups">My groups</a>
    <?php if ($duplicates !== []): ?><a href="#contact-duplicates">Possible duplicates</a><?php endif; ?>
</nav>

<aside class="contacts-safety-strip" aria-label="Contact privacy and provider notes">
    <span class="contacts-safety-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 6v5c0 5-3.4 8.3-8 10-4.6-1.7-8-5-8-10V6l8-3Z"/><path d="m8.5 12 2.2 2.2 4.8-5"/></svg></span>
    <div><strong>Private by default</strong><p>App notes, groups, and access grants stay local. NetSapiens provider tags are read-only and domain-sharing follows provider permissions.</p></div>
    <a href="#contact-import">Open CSV tools <span aria-hidden="true">→</span></a>
</aside>

<div class="contacts-grid">
    <section class="panel contacts-main" id="contacts-directory" aria-labelledby="contacts-list-heading">
        <div class="panel-heading contacts-list-heading">
            <div>
                <div class="eyebrow">Address book</div>
                <h2 id="contacts-list-heading">Your contacts</h2>
            </div>
            <span class="status-pill"><?= e((string) $contactCount) ?> shown</span>
        </div>

        <form action="<?= e(app_url('/app/contacts')) ?>" method="get" class="contact-search-form" role="search">
            <label for="contacts-search">Search contacts</label>
            <div class="contact-search-controls">
                <input id="contacts-search" name="q" type="search" maxlength="128" value="<?= e($search) ?>" placeholder="Name, number, company, email, note, or tag">
                <button class="button button-primary" type="submit">Search</button>
                <?php if ($search !== ''): ?><a class="button button-quiet" href="<?= e(app_url('/app/contacts')) ?>">Clear</a><?php endif; ?>
            </div>
        </form>

        <?php if ($contacts === []): ?>
            <div class="contacts-empty" role="status">
                <h3><?= $search !== '' ? 'No contacts match this search' : 'No contacts yet' ?></h3>
                <p><?= $search !== '' ? 'Try a shorter search, or clear the filter.' : 'Add an app-only contact or synchronize your NetSapiens address books.' ?></p>
            </div>
        <?php else: ?>
            <div class="contact-list">
                <?php foreach ($contacts as $contact): ?>
                    <?php require __DIR__ . '/partials/contact-card.php'; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <aside class="contacts-sidebar" aria-label="Contact tools">
        <section class="panel contacts-tool-card contacts-add-card" id="contact-create" aria-labelledby="contact-create-heading">
            <div class="eyebrow">New record</div>
            <h2 id="contact-create-heading">Add a contact</h2>
            <form action="<?= e(app_url('/app/contacts')) ?>" method="post" class="contact-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <div class="field">
                    <label for="new-contact-scope">Save to</label>
                    <select id="new-contact-scope" name="scope" data-contact-scope>
                        <option value="app_shared">App-only · private to me</option>
                        <?php if ($hasProviderLink): ?>
                            <option value="personal">NetSapiens · personal</option>
                            <option value="shared">NetSapiens · domain shared</option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="field-grid contact-name-fields">
                    <div class="field"><label for="new-first-name">First name</label><input id="new-first-name" name="first_name" maxlength="128" autocomplete="given-name"></div>
                    <div class="field"><label for="new-middle-name">Middle name</label><input id="new-middle-name" name="middle_name" maxlength="128" autocomplete="additional-name"></div>
                    <div class="field"><label for="new-last-name">Last name</label><input id="new-last-name" name="last_name" maxlength="128" autocomplete="family-name"></div>
                </div>
                <div class="field"><label for="new-email">Email</label><input id="new-email" name="email" type="email" maxlength="254" autocomplete="email"></div>
                <div class="field"><label for="new-company">Company</label><input id="new-company" name="company" maxlength="200" autocomplete="organization"></div>
                <div class="field-grid contact-phone-fields">
                    <div class="field"><label for="new-work-phone">Work phone</label><input id="new-work-phone" name="work_phone" maxlength="64" autocomplete="tel-work"></div>
                    <div class="field"><label for="new-cell-phone">Mobile</label><input id="new-cell-phone" name="cell_phone" maxlength="64" autocomplete="tel"></div>
                    <div class="field"><label for="new-home-phone">Home phone</label><input id="new-home-phone" name="home_phone" maxlength="64"></div>
                    <div class="field"><label for="new-fax-phone">Fax</label><input id="new-fax-phone" name="fax_phone" maxlength="64"></div>
                </div>
                <div class="field"><label for="new-contact-notes">App note</label><textarea id="new-contact-notes" name="notes" maxlength="2000" rows="3"></textarea><span class="field-help">Notes stay in this app and are visible to people who can access this contact here.</span></div>
                <div class="field" data-contact-tags-field><label for="new-contact-tags">Tags</label><input id="new-contact-tags" name="tags" maxlength="500"><span class="field-help">Tags can be edited for app-only contacts. NetSapiens v44.4 exposes provider tags as read data but does not document them as writable.</span></div>
                <button class="button button-primary" type="submit">Save contact</button>
            </form>
        </section>

        <section class="panel contacts-tool-card" id="contact-import" aria-labelledby="contact-import-heading">
            <div class="eyebrow">CSV tools</div>
            <h2 id="contact-import-heading">Import contacts</h2>
            <form action="<?= e(app_url('/app/contacts/import')) ?>" method="post" enctype="multipart/form-data" class="contact-form">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <div class="field">
                    <label for="contacts-csv">CSV file</label>
                    <input id="contacts-csv" name="contacts_csv" type="file" accept=".csv,text/csv" required>
                    <span class="field-help">Maximum 1 MB and 1000 rows. Headers: first_name, middle_name, last_name, email, company, work_phone, cell_phone, fax_phone, home_phone, notes, tags.</span>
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
                <button class="button button-secondary" type="submit">Import CSV</button>
            </form>
        </section>

        <section class="panel contacts-tool-card" id="contact-groups" aria-labelledby="contact-groups-heading">
            <div class="eyebrow">Private organization</div>
            <h2 id="contact-groups-heading">My groups</h2>
            <?php if ($groups === []): ?>
                <p class="field-help">Groups are private to your account. They do not create or edit NetSapiens tags.</p>
            <?php else: ?>
                <ul class="contact-group-list">
                    <?php foreach ($groups as $group): ?>
                        <li>
                            <span><strong><?= e($group['name']) ?></strong><small><?= e((string) $group['member_count']) ?> members</small></span>
                            <form action="<?= e(app_url('/app/contacts/groups/' . (int) $group['id'] . '/delete')) ?>" method="post" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <button class="button button-quiet button-small" type="submit" aria-label="Delete group <?= e($group['name']) ?>">Delete</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <form action="<?= e(app_url('/app/contacts/groups')) ?>" method="post" class="contact-group-create">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <label for="new-group-name">Create a group</label>
                <div class="contact-search-controls"><input id="new-group-name" name="name" maxlength="80" required><button class="button button-secondary" type="submit">Add</button></div>
            </form>
        </section>
    </aside>
</div>

<?php if ($duplicates !== []): ?>
<section class="panel contact-duplicates" id="contact-duplicates" aria-labelledby="contact-duplicates-heading">
    <div class="eyebrow">Review before combining</div>
    <h2 id="contact-duplicates-heading">Possible duplicates</h2>
    <p class="field-help">Matches share an email or phone number. Merge keeps the first contact, fills its blank fields from the second, moves private group/share links, and removes the duplicate. NetSapiens tags are not writable in the documented v44.4 contact payload, so provider-tag conflicts are rejected.</p>
    <div class="duplicate-list">
        <?php foreach ($duplicates as $pair): ?>
            <article class="duplicate-row">
                <div><strong><?= e($pair['keep']['full_name']) ?></strong><span>Keep</span></div>
                <span class="duplicate-arrow" aria-hidden="true">←</span>
                <div><strong><?= e($pair['merge']['full_name']) ?></strong><span>Merge into the first</span></div>
                <form action="<?= e(app_url('/app/contacts/merge')) ?>" method="post" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="keep_id" value="<?= e((string) $pair['keep']['id']) ?>">
                    <input type="hidden" name="merge_id" value="<?= e((string) $pair['merge']['id']) ?>">
                    <button class="button button-secondary" type="submit">Merge duplicate</button>
                </form>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<p class="security-note">Personal and app-only contacts belong to their owner. App-level read/edit sharing is limited to active users linked to the same NetSapiens domain. Domain-shared contacts follow provider permissions. NetSapiens writes may be accepted asynchronously; a later synchronization refreshes the provider snapshot.</p>
</div>
