# Shared-number implementation and test gates

Status: **not enabled**. Target: many-to-many NetSapiens identities and app users, with a unified Inbox clearly identifying the local SMS number; access is granted per number, not by identity alone. Existing one-user provider-identity restrictions and owner-scoped inboxes remain in force. Do not use this branch as a shared inbox until all phases below are implemented and validated together. Never relax an ownership constraint before every access path is protected.

## Phase 1 — Permission foundation (in progress)

Add and test a central per-user number permission check for a matching provider user/domain, active user, explicit assignment and, for sending, an active number. The isolated automated fixture models two app users on the same provider identity, but does not alter production schema or enable this model. Existing account, inbox and delivery behavior remains unchanged.

Test: run the application test suite and confirm existing single-user inbox, sends and account isolation still work. The isolated permission test checks shared assignments, inactive numbers, cross-identity denial and revocation. Real duplicate identity links must still be rejected at this phase.

## Phase 2 — Shared identity and number assignments (foundation in progress)

Migration 014 creates dormant provider-identity and membership tables and mirrors existing links; migration 016 prepares memberships for many-to-many relationships while leaving the legacy restrictions intact. Do not manually add memberships before the remaining access paths and diagnostics are updated; the original one-to-one constraint remains enforced. A non-routed, fixture-only `SharedIdentityMembershipGrant` checks the active super-admin role and target status, refuses a new membership if existing assignments for that identity would become effective, and audits the change atomically. It does not verify provider authority or authenticate callers; it is not integrated and must not be used on production data. A separate non-routed, fixture-only `SharedIdentityMembershipRevocation` requires the active super-admin role, refuses to remove a membership mirrored from a legacy link or one with remaining number assignments (even inactive ones), and audits a successful removal atomically. Both membership-change prototypes require foreign keys for changes and refuse unresolved orphan number assignments; they do not establish overall database integrity. Revocation does not authenticate callers, unlink legacy accounts, cancel queued work or change live authorization. Neither prototype may be used on production data. These tables are not yet authoritative and shared access remains disabled. Sender registration and CSV import use transactional legacy-link assignment validation with existing audit records; duplicate provider links remain blocked. A separate non-routed, fixture-only `SharedNumberGrant` experiments with granting an active number to an active user who has the exact provider membership, after checking the actor's current active super-admin role and rejecting ambiguous normalized numbers; it audits the assignment atomically. It is not integrated with registration or CSV, does not authenticate callers or establish provider authority, and must not be run on production data. A non-routed, fixture-tested `SharedNumberRevocation` removes one assignment and writes a pair-specific audit record in the same transaction after checking the actor's current active super-admin role; it can remove stale assignments without an identity match. It is not caller authentication or a live route, does not enforce a minimum-assignment policy or cancel queued work, and does not make legacy owner-scoped history routes enforce revocation. Revocation remains unwired to the UI: inbox-wide authorization, queued-work handling, route-level authentication, production audit integration and duplicate-link changes remain necessary. Disabled users may retain assignments but cannot sign in. Migrate provider identity ownership and existing links safely, with a reversible backup/upgrade plan and assignment-specific permission enforcement. Preserve explicitly confirmed transfer semantics for different provider identities. Address sender administration and CSV import/export, authorization on every read/write, user deactivation, unlink and revocation. Do not enable shared access if other phases are incomplete.

Before enabling shared access, run `C:\xampp\php\php.exe cli\shared-identity-check.php` from the application directory. It reports aggregate counts only and does not modify the database. Nonzero inconsistency counts require investigation; mismatched or unlinked assignments may be stale and must not be automatically deleted. A zero result is not proof that shared access is safe. The separate read-only `cli/shared-membership-check.php` compares exact legacy identity pairs, reports secondary membership assignment/orphan blockers and unresolved references in aggregate, and does not enumerate grant candidates. Counts overlap; secondary memberships and disabled users are not automatically errors. It neither authorizes changes nor establishes provider ownership, full database integrity or readiness.

The non-routed multi-identity sender check now requires an active user, a membership in the number’s exact provider identity, and an explicit number assignment; inactive numbers remain view-only. The shared-conversation check accepts an actor’s second identity while the current legacy conversation owner link still anchors stored history. Neither is enabled for production traffic; legacy links and existing routes remain authoritative.

Test with two app users on one provider identity, two numbers (only one shared), and an unrelated identity. Verify assignment, unassignment, mismatch rejection, disabled users, inactive senders, cross-identity transfer confirmation and migration integrity. Verify no access to the second number for an unassigned user.

## Phase 3 — Shared conversations and shared state

A non-routed unified conversation directory now combines identity-scoped owner records, checks the actor’s number assignment per session, and paginates with an owner-aware cursor. Duplicate owner records for the same identity/session, absent local numbers and ambiguous normalized numbers are hidden rather than guessed. It currently caps each scan at 1,000 candidates and fails closed at the cap; indexing/performance, text search, current Inbox filter parity and owner-aware UI links remain necessary before routing it.

A non-routed shared conversation service now checks number assignment and identity inside a transaction before reading a thread or changing its shared read/folder state. It is exercised only with a test-only duplicate-link schema; it does not enable shared access, and it currently rejects conversations without an explicit, unambiguous local number. Non-routed checks now cover conversation snapshots and linked media; all media and export routes still need integration. A separate non-routed archive reader (`SharedArchiveReader`) checks active user status, identity membership and unambiguous number assignment against `shared_conversations`, paginates `shared_messages` across tied timestamps by stored timestamp + row ID without claiming provider chronology, and checks staged compressed image bytes against both the manifest and the archive database digest before listing, previewing or downloading. Because thumbnail digests have no trusted database binding, preview currently returns the verified compressed image instead of the thumbnail; this may use more bandwidth. It assumes the archive database is trusted and does not establish production filesystem safety or independently validate image contents. Message cursors preserve malformed timestamp bytes and fail closed if a page boundary exceeds 256 bytes. New cursors detect accidental reuse across actors, conversations or filters; previous unscoped UTF-8 and binary cursor formats remain accepted. Cursors are unsigned and are not authorization. None of this establishes timestamp validity or guarantees that other consumers can serialize malformed message data. Its fixture-only local read-status and system-folder actions recheck the same access in a transaction; the deleted folder is local state and does not delete provider data. They are not routed or integrated with live sync or audit. Fixture-only `SharedArchiveBulkActions` applies read/folder changes to at most 100 selected IDs, rechecking access for each and rolling back the batch on failure; duplicates are applied once. A savepoint protects an existing caller transaction when possible, but a caller must discard its transaction if savepoint rollback fails. The actions are not routed and never call the provider. Its fixture-only conversation snapshot rechecks access in the same transaction, excludes deleted messages and enforces 5,000 messages and 5 MiB of selected text fields before fetching bodies. It includes media metadata only, not attachments or links, and preserves stored timestamps without claiming their provenance. A non-routed, fixture-only `SharedArchiveExport` renders that bounded snapshot to text or CSV in memory, limits output size, mitigates common spreadsheet formula injection, and omits attachment links and bytes. CSV rejects invalid UTF-8; text replaces invalid sequences. Authorization is checked when the snapshot is taken, not continuously after data leaves the database. Production export integration, attachment links and routes remain unfinished. Non-routed legacy and archive reply resolvers select the identity owning the conversation’s assigned active number, including a user's second identity. The archive resolver uses current conversation access and does not apply folder-based sending policy, validate recipients or consent, queue, send or synchronize messages. A successful lookup is not send authorization; all delivery and revocation checks remain to be designed and integrated. A separate fixture-only `SharedArchiveDirectory` lists authorized archive conversations with folder, read-status and number filters and stored timestamp/row-ID page boundaries (not proof of provider chronology). Its preview text and media metadata come only from the first nondeleted message in that deterministic ordering, not the cached conversation preview; when no message is visible, they are empty. That selection does not prove which message was latest at the provider. It rechecks number access for every candidate in a transaction and fails closed after scanning 1,000 candidates; concurrent changes can shift pagination. Directory cursors preserve up to 256 timestamp bytes and detect accidental reuse across actors or normalized filters; old prototype directory cursors are invalidated. The cursor is unsigned, is not authorization and does not guarantee other consumers can serialize malformed timestamps. A fixture-only literal substring filter searches remote, name, participants and nondeleted message text (not cached previews), with ASCII-only case folding; it is not full-text or Unicode case-insensitive search. The candidate cap does not bound SQLite's underlying message scan, so indexing, performance and UI parity need review before integration. No route uses it. The read-only `cli/shared-archive-check.php` reports aggregate counts for currently visible archive rows against selected cursor, folder, notification-preview and snapshot limits. Any oversized timestamp is counted even if it would not become a page boundary; counts can overlap, and SQLite timestamp parsing does not establish validity, timezone or ordering. Hidden conversations and deleted messages are excluded from visible limits. An empty archive makes the results vacuous; files, permissions, encoding, export output size, query performance and cutover safety are not checked. It changes no application rows and exits 1 when the selected size/folder limits are exceeded. Listing integration, routes, sync, sending, notifications and migration still need a coordinated integration.

A read-only, non-routed canonical-history resolver now anchors an existing session to its legacy owner, provider identity and unambiguous local number. It rejects duplicate owners and missing membership; it is not an authorization check, performs no migration and is not used by sync. A test-only prototype copies synthetic session/message snapshots and folder state into fixture tables that do not reference an app-user owner, rejects changes on repeat, and tests survival after deleting the source user. It is not production storage, copies fixture media metadata and direct/link associations but not private files, and snapshots existing notification status against the correct recipient and message in an inert test-only table, while rejecting scheduled/campaign job references. The snapshot is not connected to any SMTP worker or delivery flow. It does not implement sync. The read-only `cli/shared-media-check.php` reports aggregate referenced-media ownership, path, file-size and compressed-hash problems without displaying paths or content; it does not copy files or prove readiness, and files can change during the scan. A non-routed file stager has fixture-only tests for copying bounded private assets, verifying hashes and retrying a partial bundle; it does not coordinate with database commits, garbage-collect abandoned temporary files, guarantee power-loss durability, or provide access control. Do not use it on production data. Migration 021 adds an empty, inert attachment-metadata/link archive. A non-routed fixture-only coordinator validates legacy/shared message mapping, stages files, rechecks database state, then archives metadata and links transactionally; an interrupted commit can leave inert files, with no cleanup or live serving. The fixture-only backfill can optionally coordinate attachment staging with a database transaction; rollback may leave inert files and the default path still refuses media. Neither path must be run on production. Scheduled snapshots duplicate message bodies and recipient data and are not a live queue; retention, secure handling and coordinated worker cutover must be designed before any real backfill. File migration, private storage access, retention and every other dependent record remain unimplemented. Migration 018 adds empty owner-independent `shared_conversations` and `shared_messages` tables, with provider identity/number checks and global provider-message uniqueness matching the legacy schema. No live path reads or writes them, and no legacy history is copied. They do not yet include media, search, notification or job relationships; migration 020 prevents identity/number changes or deletion when shared conversations exist and rejects an upgrade with inconsistent preexisting shared ownership. This is not a transfer workflow: safe transfer, attribution and explicit history disposition remain unfinished. A non-routed one-conversation backfill experiment copies supported legacy session/message rows transactionally, preserves system folder/read/delete state, archives existing notification records into the inert migration-019 snapshot table (not a sending queue), refuses media by default, snapshots media-import attempts and automation events without scheduled jobs in inert migration-022 tables, and archives scheduled-job snapshots and conversation/message/automation links in inert migration-023 tables while rejecting campaign references and conflicting or changed target rows, and leaves source data intact. It is fixture-tested only: do not call it against production or populate the tables until complete dependency discovery, private media, transfer guards, authorization, sync, retention, rollback and cutover are implemented and validated. Migration 017 adds an initially empty, non-authoritative candidate catalog. A non-routed transactional staging prototype can populate it only if every current session resolves; conflicts roll back. It is tested in fixtures only, has no production command or route, and must not be populated in production. Candidates can go stale and cascade away with legacy records; they do not provide owner-independent storage, authorize access, migrate messages or sync. A non-routed dry-run summarizes a resolved conversation’s local read/delete/folder state and selected legacy message, media, queue and job references within a consistent transaction. It copies nothing, omits content, and is not a complete or executable migration plan; other dependencies, file integrity, concurrency and rollback still require design. The read-only `cli/shared-history-compare.php` compares aggregate legacy/copy database state and known unsupported dependencies; it does not verify staged files, access controls, queue delivery or live sync, and a zero result does not authorize cutover. On a currently unpopulated shared archive it will report the legacy history as missing by design. The read-only `cli/canonical-history-check.php` reports aggregate legacy session classification and state counts; it changes no data and returns 1 when session rows cannot be resolved. Rows, not distinct provider conversations, are counted; conflicting owners therefore count separately. The scan may take time on large databases and should be run during a quiet period. A zero count does not establish migration readiness. The read-only `cli/shared-sync-check.php` compares legacy history with the experimental writer’s format, address, size and same-second ordering constraints, returning aggregate counts only; timestamp presence does not prove provider provenance or ordering (legacy webhook status timestamps use receipt time), shape buckets do not validate timestamps or establish timezones, address buckets and direction/number comparisons do not establish identity, valid naive wall-clock ties are separately counted within each legacy owner/session without inferring timezone or chronology, counts may overlap, and valid ties are counted across every message in a session (not only the latest). It makes no changes and cannot authorize cutover. A non-routed sync guard can resolve an existing canonical conversation and reject mismatched identity/number or colliding provider message IDs inside a caller transaction. A separate non-routed fixture-only SMS writer uses it to insert or update fully normalized snapshots for existing conversations, conservatively checks ordering and collisions, and avoids marking duplicate or older messages unread. It refuses updates to backfilled legacy messages because their status timestamp provenance is not established, refuses a new message tied with the conversation timestamp, will not refresh a preview when cached latest messages tie, and rejects changes to normalized message addresses. Timestamp ties and imported timestamp formats still require a production reconciliation policy. See [shared sync evidence and decision gates](SHARED-SYNC-EVIDENCE.md) for current legacy transformation behavior, provider questions and privacy-preserving staging checks. It requires a stable provider ordering timestamp, does not create sessions, import MMS, authorize users, fan out notifications, run automation or connect to webhook/reconciliation; provider event deduplication and ordering guarantees remain unverified. Canonical storage, legacy-history migration, owner-independent retention and identity-scoped webhook and reconciliation remain unfinished.

Use one authoritative conversation/message history for an identity and number, avoiding provider-event duplication. Authorize all inbox, history, export, attachment, search, action, sync and reply paths by current assignment. Read/unread, spam and delete are shared local inbox state. Preserve and migrate existing data without silently exposing unrelated numbers. Review consent, automation, reporting and outgoing job behavior for shared use.

Test both users see the same history and state changes, can send, and cannot access unassigned conversations or media through direct URLs. Test existing history, pagination, retries, event deduplication, conflicting syncs, cross-owner IDs, account removal, and transfer. Spam/delete remain local; they must not delete provider data.

### Pending project — sender attribution

Deferred at the user's request. The provider send POST returns 202 Accepted without a message ID, so timestamp/text matching would risk a false attribution. Existing queue snapshots and the limited exact-ID label remain in place but are not a complete feature. A later project must establish reliable provider correlation, persist the result on cached messages, and handle older, external, automated and ambiguous messages without guessing.

## Phase 4 — Per-user notification delivery

A non-routed eligibility check identifies active assigned users with enabled email preferences and valid addresses, and fails closed on ambiguous conversation ownership. A separate fixture-only `SharedArchiveNotificationEligibility` checks archived inbound messages against active recipients, current membership and assignment, email preference, valid address and archive access; it supports a point-in-time single-recipient recheck and refuses lists over 1,000 candidates. It applies view access even to inactive numbers and currently does not filter by folder or mute state; those delivery policies are undecided. A separate fixture-only `SharedArchiveNotificationPreview` rechecks one recipient and reads only the triggering message under one transaction, with an 8 KiB limit on selected text fields; it does not infer earlier message order, produce links or render HTML. Recipient IDs are not caller authentication, stored text and timestamps are unvalidated, and access may change after the read. A non-routed `SharedArchiveNotificationQueuePrototype` exercises per-message/per-recipient insertion and point-in-time recipient rechecks only against a test-created `fixture_shared_notification_queue` table; no migration creates that table. Duplicate events do not create a second fixture row or resurrect a cancelled one. Separate fixture-only operations can terminally cancel an ineligible pending row or claim a pending row with a random token, recheck the claimed recipient, release a matching claim, or manually cancel a matching claim after an ineligibility check. Claimed rows are not automatically cancelled after revocation; rechecks are only point-in-time and cannot prevent subsequent revocation or stop SMTP already in progress. The fixture can commit an attempt-start marker after rechecking eligibility and refuses to release that row automatically once started; it does not perform any transport operation. A synthetic accepted/unknown outcome marks a matching attempt sent/uncertain; acceptance is only a caller assertion, not proof of delivery, and failed outcome persistence leaves the row stuck in the fixture. It can also mark a matching claim uncertain and will not automatically requeue it; a separate explicit confirmation plus current eligibility permits a fixture requeue despite possible duplicate delivery. The confirmation flag is not user authorization, has no retry limit and is not a production policy. A caller owning the transaction must roll back after errors. This is not a delivery queue: it cannot prove an event is new, send, automatically cancel revoked items, perform production retries, expire claims, recover after crashes or guarantee exactly-once delivery. A two-connection WAL fixture exercises one competing-claim interleaving: the stale writer receives SQLite busy and must roll back, and an existing read snapshot can still see eligibility after a later revocation. This is not a cross-process stress test or proof of safe delivery; concurrency and production policies remain unverified, and it is not connected to SMTP, routes or workers. Existing owner-scoped SMTP queue triggers, snapshots, delivery/retry checks and per-user deduplication still require coordinated changes before sharing can be enabled.

Queue one notification per eligible active assigned app user with email notifications enabled. Preserve uniqueness and recheck assignment, identity, preference and user status before delivery and on retry. Prevent duplicate emails from repeated webhooks and protect message previews and related links after access is revoked.

Test two enabled users, one disabled preference, duplicate events, failure/retry and revocation while queued. Verify individual email addresses and links, and ensure no notification leaks to unassigned or disabled users. A non-routed `SharedArchiveUnreadCounts` fixture counts accessible unread conversations in each system folder, not individual messages or email notifications. It reuses the directory checks in one read transaction and fails closed above 1,000 accessible unread conversations or on directory scan errors; it may perform many queries and is not production-scalable. In-app notification counts still need coordinated integration and validation.

## Phase 5 — End-to-end staging acceptance

With a non-production NetSapiens identity, two numbers, two assigned app users, a third isolated user, webhook and SMTP test addresses, verify real inbound/outbound messages, shared actions, per-user notifications, revoked access, retry and duplicate event behavior. Test upgrade from a backup and rollback, desktop/mobile UI, and native PHP/XAMPP in addition to compatibility tests. Provider access and SMTP credentials remain in the app's secure configuration, never in chat.

### Legacy owner access impact diagnostic

Before considering live authorization changes, run `php cli/shared-access-impact.php`
against a staging copy. It takes a read-only snapshot and reports aggregate counts
of non-deleted legacy sessions and their non-deleted messages that the dormant
`SharedConversationAccess` check would allow or block for the existing owner.
Spam and archived folders are included; sessions or messages already marked
deleted are excluded. Inactive or missing owners are separately counted. The
check makes no changes and returns no session, user, number, or message details.
It performs a per-session authorization query and holds a read transaction while
running, so schedule it appropriately on large databases.

This is an impact estimate, not a proposed cutover or an authorization audit:
it does not assess other users, every live endpoint, active-number status, provider
semantics, history completeness, or delivery. A zero blocked count does not
make sharing safe. Production remains owner-scoped and shared access disabled.

### Cross-phase fixture lifecycle

The native suite includes a synthetic integration scenario that chains audited
membership and number grants, copying two legacy conversations on separate
numbers, archive reads and exports, shared unread state, reply-sender lookup,
and fixture notification deduplication. It checks an unassigned user and an
unassigned second number, rolls back a revocation and its audit record, then
commits revocation and verifies the archived access, sender lookup, export and
pending notification recheck deny access. It also checks terminal fixture
cancellation after regrant and that a repeat copy refuses changed archive
state. This is an in-memory test only: the queue is test-created, no provider
or SMTP call occurs, and point-in-time checks do not settle delivery races.
It does not complete any phase or authorize a staging cutover.

### Consent and opt-out migration investigation

Existing consent and opt-out records are owner-scoped, and the live outbound,
worker and automation paths still check the acting owner's exact sender/recipient
strings. Before designing shared sending, `php cli/shared-consent-inventory.php`
can report aggregate candidate overlaps. It reads all owners, including inactive
ones and owners with no current membership; formatting and 10/11-digit NANP
numbers are folded only to identify candidates. It compares legacy block state
per exact spelling, using the same latest-consent ordering and SQLite opt-out
comparison as the existing owner check. A nonblock includes unknown history and
is **not** an opt-in or authorization. Variants for one owner are counted
separately; cross-owner disagreement is diagnostic and cannot establish that
numbers, identities, timezones, consent scope or historical ownership are the
same. Invalid numbers are counted but excluded from candidate pairs. Owners
with no records do not appear. The command outputs aggregate counts only, makes
no writes and holds its candidate index in memory for the read transaction;
run on a staging copy during a quiet period with appropriate resources.

These observations must not be used to merge records, clear opt-outs, infer
consent, send messages, or activate shared access. A future policy must address
historical number transfer, provenance, conflicting records and timestamps,
retention, legal consent scope, concurrent changes and worker rechecks before
integrating with manual sends, campaigns and automation. No policy or production
behavior is changed by this inventory.

### Atomic provisioning fixture

The non-routed `SharedAccessProvisioning` composes the existing fixture-only
membership and number grant primitives in one transaction, or an isolated
savepoint within a caller transaction. It validates a bounded number selection
against the requested identity, requires active super-admin status and enabled
SQLite foreign keys, then uses the existing membership and assignment checks
and their separate audit records. Duplicate number IDs are deduplicated; if any
assignment or audit insert fails, the complete operation is rolled back. A
caller can still roll back a successful operation. Tests cover mismatched and
inactive numbers, disabled targets, rollback of partial work and audits,
idempotence, caller transactions and FK-disabled refusal.

This fixture is not a route, does not authenticate the caller or verify provider
authority, and must not be used on production data. It does not protect legacy
inbox paths, handle queued work, remove access, implement a user interface or
make shared access safe to enable. A coordinated live authorization and
administrative design is still required.

### Atomic withdrawal fixture

The non-routed `SharedAccessWithdrawal` composes audited number-assignment
revocations and optional identity-membership revocation in one transaction or
caller savepoint. It checks the active super-admin role, enabled foreign keys,
a bounded selection and the selected identity for every number; inactive
numbers can be removed. Remaining assignments, legacy-linked membership,
or an audit failure prevent membership removal and roll back the entire batch.
Tests cover other users' access, caller rollback, idempotence, assignment-only
and membership-only operations, and point-in-time fixture notification rechecks.

This does not authenticate callers, change or secure production routes, cancel
queued work automatically, stop in-flight delivery, unlink legacy accounts, or
handle missing/orphaned number records as a remediation tool. The notification
fixture remains pending until explicitly cancelled; a recheck cannot eliminate a
race after the check. It is not safe to use this fixture on production data or
as a substitute for a coordinated live revocation workflow.

### Archive access snapshot hardening

A standalone `SharedArchiveReader::resolveAccess` now uses one SQLite read
transaction for both assignment and normalized-number collision checks. When
called inside another transaction it preserves the caller's snapshot and does
not commit or roll it back. Owned transactions are cleaned up on errors. This
prevents the two checks in a standalone call from observing different database
snapshots; it does not lock access after the method returns.

A two-connection WAL fixture now tests withdrawal against an already-open
archive read, export, notification eligibility and local-state write. The old
snapshot can still read previously authorized content after revocation, while
an attempted stale write receives SQLite busy and requires rollback; a fresh
snapshot denies access. This is one interleaving, not a delivery or concurrency
proof. No current live route uses the shared archive reader, and no production
notification queue, email delivery, or provider call is covered by this test.

### Reply sender investigation

The live queue creation path checks that a session belongs to the owner, shares
its sender's domain and has the same recipients, but it does not compare the
sender with the cached session's `smsani`. The worker rechecks sender assignment
and compliance but does not revalidate the session number. This could matter
for a multi-number identity. Do not infer the provider's behavior or impose a
new rule solely from these field names: session numbers can be missing or
changed, and queued compliance/automation replies and existing jobs must be
considered together before changing production sending.

`php cli/reply-sender-impact.php` reads a consistent snapshot and compares
scheduled jobs with the **current** owner-scoped session number. Counts include
all job statuses; queued and claimed jobs are separately reported. Matching
folds formatting and NANP 10/11-digit equivalents. Rows with no session are
excluded from session comparisons; missing sessions and invalid numbers have
separate counts. No recipients, message bodies, identifiers or numbers are
printed. Current session state is not evidence of the original provider event,
and the results do not prove whether a reply will be accepted, which number
will be used, or whether a future enforcement policy is correct. The command
makes no changes and sends nothing.

### Reply sender UI safeguard

The existing owner-scoped Inbox reply and full composer now suggest a sender
only if the cached conversation number matches exactly one currently assigned
sender after formatting/NANP normalization. If there is no unique match, the
required selector starts empty and asks the user to choose. Ordinary new-message
composition keeps its existing default. Both reply pages label this as a cached
suggestion and ask the user to verify it.

This is a usability safeguard, not server-side enforcement, provider evidence,
or permission to send. The sender can still be changed; forged requests and
existing queued work do not depend on browser validation. Server and worker
checks remain as described above. Shared access remains disabled.

The full reply composer displays the normalized cached conversation number when
it is a valid bounded phone value, or “Unavailable” otherwise, so the user can
compare it with the selected sender. This remains cached data and is not proof
of provider routing. The focused [provider question worksheet](NETSAPIENS-SHARED-QUESTIONS.md)
collects the documentation needed to resolve the remaining sync and routing gates.

Both reply composers warn that selecting a different sender may place a reply in
another conversation, based on the operator's reported NetSapiens behavior.
The worker continues to submit the selected sender and original session ID; a
fake-provider regression checks the outgoing request only, not real delivery or
session selection. The warning neither blocks sending nor changes provider or
shared-inbox behavior.

### Super-admin shared access review

The existing user-management page has a super-admin-only **Shared access review**
tab. It displays stored identity membership and number-assignment records in a
read-only snapshot, including disabled accounts, inactive numbers, and missing
references. A legacy-linked membership is identified separately from additional
membership records; assignment rows show whether an exact matching membership
record exists. Each list is independently paginated in batches of up to 200
records, with next/first navigation. Each page uses a consistent read snapshot,
but changes between requests can alter the results; cursors are positions, not
authorization tokens. No grants, revocations, exports or shared access are enabled by this
tab. A membership match is not proof of provider authority, actual access,
number equivalence or cutover readiness. Existing owner-scoped routes and legacy
constraints remain unchanged.

The review supports literal username/provider-identity search in both lists and
number/label search in assignments. It uses ASCII case folding, not phone-number
normalization or full Unicode case folding; clear the search to review missing
references. Filtered pagination cursors are tied to the search text, not to
permissions, and cannot establish a stable snapshot across requests. Searches
appear in the page URL/browser history and may scan the underlying tables. This
remains a super-admin read-only tool, not a grant/revoke or readiness check.

The optional local `cli/shared-webhook-evidence.php` inventories aggregate field
presence in retained encrypted message events without writing or printing their
contents. It does not validate field semantics or event ordering. See the
[webhook evidence limits](SHARED-SYNC-EVIDENCE.md#retained-webhook-metadata-inventory)
before running it; this is not a cutover or sync-readiness test.

The webhook evidence inventory can compare selected `dialed` values with
same-owner cached local and remote session numbers by explicit direction. This
is a bounded observational comparison, not an independent source of routing
truth; cached values may themselves come from the event. See the evidence notes
before interpreting or acting on the counts.

A cross-phase fixture exercises two shared users, two assigned numbers and an
isolated third user through provisioning, backfill, read/preview isolation,
per-recipient fixture notification claims and a single-number withdrawal. It
checks that revocation blocks a new fixture attempt for that number while the
other number and other user remain eligible, and records an uncertain synthetic
outcome without contacting SMTP. This is sequential in-memory coverage, not a
production route, cross-process revocation guarantee, provider sync, actual
email delivery, or staging acceptance. In particular, revocation after a real
transport starts still needs an explicit policy and cannot recall a sent email.

### Queued work and assignment inventory

`php cli/shared-queued-work-inventory.php` reports aggregate stored queued and
claimed scheduled-message rows and queued/sending campaign recipient rows,
split by parent campaign status, from one read-only database snapshot. Each
work row is counted once. For each category it counts rows with an exact-string
sender assignment and those with a currently active user, active number and
matching prepared identity membership; the two sets overlap. It does not print
identifiers or contents. It intentionally does not normalize sender strings,
and reports current state, not historical assignment or a prospective removal.
Campaign recipients without a parent campaign are excluded from the parent-based
categories and reported separately by queued/sending status. Missing owner
counts for queued/claimed scheduled rows and queued/sending campaign recipients
overlap the other counts. These limited indicators do not replace a full
foreign-key integrity check. Draft/terminal parent statuses are counted
separately, not assumed safe.

This is not the legacy worker's authorization decision (legacy link, domain,
compliance and many other checks are not modeled), a prediction of delivery, a
revocation plan, or an operational queue drain. Claimed/sending status does not
prove a transport request is or is not already in flight, and counts can change
immediately after the snapshot. No jobs are cancelled or requeued. Live shared
access still requires coordinated revocation, in-flight handling, notification,
consent and rollback policies, plus staging acceptance.

The fixture notification queue also has an explicit-ID, maximum-100 batch
reconciliation experiment. It rechecks eligibility in a transaction and cancels
only ineligible pending or claimed fixture rows; it clears claim tokens but does
not touch sending, uncertain or terminal work. Eligible rows and other users'
rows remain unchanged, and cancelled rows are not resurrected by a later grant.
This is deliberately not routed or attached to withdrawal: the IDs confer no
authority, the fixture table is not created by migrations, and the method has
no production audit, complete queue discovery, paging, retry, SMTP cancellation,
or concurrency guarantee. A caller owning the transaction must roll back on an
error. Real delivery and revocation races, including work already in flight,
require an independently designed and tested production policy.

A December 2026 staging snapshot of `shared-queued-work-inventory.php` reported
zero queued/claimed scheduled rows and zero queued/sending campaign recipients
in all reported parent-status categories. That describes only that instant and
the inventory's stated scope; it does not establish a durable drain or cutover
readiness.

`FixtureSharedWithdrawalReconciliation` composes fixture withdrawal and explicit
notification reconciliation in one transaction (or a caller savepoint). It
checks each selected fixture row belongs to the target account and identity,
and, for number-only withdrawals, to a selected number. A failure rolls back
assignment removal, its audit entry and fixture changes together. Removing the
whole membership permits selected rows for that identity; sending/uncertain work
still remains untouched. Tests cover scope rejection, injected failures,
caller rollback and isolation of another user and number.

This remains an isolated test experiment, **not** a production revocation path:
no route calls it, no migration creates its fixture queue, explicit IDs do not
establish complete discovery, and it cannot cancel SMTP or other real queued
work. It does not authenticate a caller, establish provider authority or solve
revocation versus in-flight transport. Do not use it on production data.

The same fixture composition can instead discover pending/claimed rows for the
specified recipient, identity and affected number(s), within the withdrawal
transaction. It refuses more than 100 discovered rows rather than partially
withdrawing, and refuses unresolved fixture references for that recipient. It
reports scoped sending and uncertain fixture rows without modifying them.
This is bounded fixture-row discovery, not a production queue inventory: no
schema, job runner or real delivery path uses it. Results are a transaction
snapshot; SQLite busy/concurrency failures require rollback and a fresh attempt.
It cannot prevent or recall actual transport already in progress. Fixture tests
cover the 100/101 boundary, other recipients and numbers, membership removal,
invalid references, injected failure and caller rollback; they do not establish
multi-process delivery safety or readiness for live shared access.

A two-connection WAL fixture now exercises both stale-snapshot interleavings for
notification discovery: an enqueue committed after the withdrawal snapshot
forces the stale withdrawal write to fail, and an eligible enqueue snapshot
predating committed withdrawal fails on its stale write. Rolling back and
retrying from a fresh snapshot respectively reconciles both discovered rows and
refuses new ineligible rows. This is one deterministic SQLite interleaving per
case, not an SMTP test, cross-process stress test, retry implementation or a
guarantee that in-flight deliveries can be stopped. Caller-owned transactions
must be rolled back after busy/snapshot errors.

The super-admin read-only shared-access review offers an optional “Records to
review” filter. Memberships are included for missing account/identity, disabled
account or no exact legacy link; assignments for missing account/number,
disabled account, inactive number or missing matching membership. These are
stored-record conditions, not necessarily errors; some are intentional, and
other problems are not detected. Search and filter combine and may hide rows.
Both lists retain independent keyset pagination with filter-scoped cursors;
changing filters resets pagination and existing unfiltered cursors remain
compatible. This is not a complete integrity or access audit and does not
change permissions, activate sharing, or verify provider authorization.

Each displayed membership and assignment now lists the stored-record conditions
behind the review filter, including overlapping conditions. The list and filter
use the same predicates. “None of the listed conditions” means only that these
specific checks did not match; it is not an authorization, health or readiness
verdict. Missing identities are shown as unavailable rather than described as a
known additional membership. This remains a read-only super-admin review.

The live **legacy-link** outbound paths now use one exact-number sender resolver
for scheduled/campaign creation, consent recording and worker preflight. It
requires an active account, active number, assignment and matching legacy
provider link; creation rechecks inside its write transaction, and scheduled
replies refuse a sender identity change between validation and insertion.
Worker checks remain point-in-time and cannot recall an already-started
provider request. This strengthens existing owner-scoped behavior only: it does
not switch to many-to-many membership, secure inbox/media/export routes, revoke
already delivered messages, or implement shared consent and queued-work policy.
Full per-number authorization and shared administration remain unfinished.

Live owner-scoped conversation downloads (including each item in a ZIP) now
require the existing legacy conversation access check: active account, exact
legacy identity/membership, explicit number assignment and an unambiguous
normalized cached local number. An inactive but assigned number remains
viewable. Authorization, session and messages are read from one transaction
snapshot; ZIP entries share the same snapshot and fail as a whole if any
conversation is unavailable. Missing, mismatched, unassigned or ambiguous local
numbers now return the same not-found result as an inaccessible conversation,
so some legacy downloads can become unavailable until their records are
investigated. The prior staging impact scan found no blocked current-owner
sessions, but that was only a past snapshot.

This does not add shared-user downloads: the actor must still be the legacy
owner. Notification snapshots and delivery, inbox/list/search/actions,
provider history and direct media routes do not use this new download check and
remain separate unfinished work. A transaction snapshot may outlive a subsequent
revocation; bytes already returned cannot be recalled. It is not a cutover or
proof that all content paths enforce assignment.

Live owner-only media preview/download now rechecks every **currently known**
direct and `message_media` link against a visible message/session and the legacy
owner's number assignment, in the same database snapshot as the file lookup.
It fails closed for missing/inconsistent references, deleted messages or
sessions, ambiguous/unassigned numbers and more than 100 link rows. Inactive
assigned numbers remain viewable. One inaccessible link denies a reused asset,
even if another link is accessible. These checks can make existing URLs return
404 where older data lacks a usable local number. Bytes already read cannot be
recalled, and the filesystem is not part of the SQLite transaction.

**Important remaining gap:** unlinked media retains the existing owner-only
preview/download behavior so composers can preview uploads. Existing storage
cannot prove whether an unlinked item is a fresh draft or historical media
whose links were removed. Therefore this change alone does not guarantee that
revoked conversation media is inaccessible. Trusted media provenance and
retention/link-removal handling are required before sharing or claiming complete
revocation. `attachmentForSend`, provider imports, inbox/search, notifications
and shared-user media routes are separate paths and are not authorized by this
change. No many-to-many access is enabled.
