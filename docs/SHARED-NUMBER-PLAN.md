# Shared-number implementation and test gates

Status: **not enabled**. Target: many-to-many NetSapiens identities and app users, with a unified Inbox clearly identifying the local SMS number; access is granted per number, not by identity alone. Existing one-user provider-identity restrictions and owner-scoped inboxes remain in force. Do not use this branch as a shared inbox until all phases below are implemented and validated together. Never relax an ownership constraint before every access path is protected.

## Phase 1 — Permission foundation (in progress)

Add and test a central per-user number permission check for a matching provider user/domain, active user, explicit assignment and, for sending, an active number. The isolated automated fixture models two app users on the same provider identity, but does not alter production schema or enable this model. Existing account, inbox and delivery behavior remains unchanged.

Test: run the application test suite and confirm existing single-user inbox, sends and account isolation still work. The isolated permission test checks shared assignments, inactive numbers, cross-identity denial and revocation. Real duplicate identity links must still be rejected at this phase.

## Phase 2 — Shared identity and number assignments (foundation in progress)

Migration 014 creates dormant provider-identity and membership tables and mirrors existing links; migration 016 prepares memberships for many-to-many relationships while leaving the legacy restrictions intact. Do not manually add memberships before the remaining access paths and diagnostics are updated; the original one-to-one constraint remains enforced. These tables are not yet authoritative and shared access remains disabled. Sender registration and CSV import use transactional assignment validation with existing audit records; duplicate provider links remain blocked. Revocation is not wired to the UI: inbox-wide authorization, audit integration for revocation and duplicate-link changes remain necessary. Disabled users may retain assignments but cannot sign in. Migrate provider identity ownership and existing links safely, with a reversible backup/upgrade plan and assignment-specific permission enforcement. Preserve explicitly confirmed transfer semantics for different provider identities. Address sender administration and CSV import/export, authorization on every read/write, user deactivation, unlink and revocation. Do not enable shared access if other phases are incomplete.

Before enabling shared access, run `C:\xampp\php\php.exe cli\shared-identity-check.php` from the application directory. It reports aggregate counts only and does not modify the database. Nonzero inconsistency counts require investigation; mismatched or unlinked assignments may be stale and must not be automatically deleted. A zero result is not proof that shared access is safe.

The non-routed multi-identity sender check now requires an active user, a membership in the number’s exact provider identity, and an explicit number assignment; inactive numbers remain view-only. The shared-conversation check accepts an actor’s second identity while the current legacy conversation owner link still anchors stored history. Neither is enabled for production traffic; legacy links and existing routes remain authoritative.

Test with two app users on one provider identity, two numbers (only one shared), and an unrelated identity. Verify assignment, unassignment, mismatch rejection, disabled users, inactive senders, cross-identity transfer confirmation and migration integrity. Verify no access to the second number for an unassigned user.

## Phase 3 — Shared conversations and shared state

A non-routed unified conversation directory now combines identity-scoped owner records, checks the actor’s number assignment per session, and paginates with an owner-aware cursor. Duplicate owner records for the same identity/session, absent local numbers and ambiguous normalized numbers are hidden rather than guessed. It currently caps each scan at 1,000 candidates and fails closed at the cap; indexing/performance, text search, current Inbox filter parity and owner-aware UI links remain necessary before routing it.

A non-routed shared conversation service now checks number assignment and identity inside a transaction before reading a thread or changing its shared read/folder state. It is exercised only with a test-only duplicate-link schema; it does not enable shared access, and it currently rejects conversations without an explicit, unambiguous local number. Non-routed checks now cover conversation snapshots and linked media; all media and export routes still need integration. A non-routed reply resolver selects the identity owning the conversation’s assigned active number, but does not send or synchronize messages. Listing, routes, sync, sending, notifications and migration still need a coordinated integration.

A read-only, non-routed canonical-history resolver now anchors an existing session to its legacy owner, provider identity and unambiguous local number. It rejects duplicate owners and missing membership; it is not an authorization check, performs no migration and is not used by sync. A non-routed dry-run summarizes a resolved conversation’s local read/delete/folder state and selected legacy message, media, queue and job references within a consistent transaction. It copies nothing, omits content, and is not a complete or executable migration plan; other dependencies, file integrity, concurrency and rollback still require design. The read-only `cli/canonical-history-check.php` reports aggregate legacy session classification and state counts; it changes no data and returns 1 when session rows cannot be resolved. Rows, not distinct provider conversations, are counted; conflicting owners therefore count separately. The scan may take time on large databases and should be run during a quiet period. A zero count does not establish migration readiness. Canonical storage, legacy-history migration, owner-independent retention and identity-scoped webhook and reconciliation remain unfinished.

Use one authoritative conversation/message history for an identity and number, avoiding provider-event duplication. Authorize all inbox, history, export, attachment, search, action, sync and reply paths by current assignment. Read/unread, spam and delete are shared local inbox state. Preserve and migrate existing data without silently exposing unrelated numbers. Review consent, automation, reporting and outgoing job behavior for shared use.

Test both users see the same history and state changes, can send, and cannot access unassigned conversations or media through direct URLs. Test existing history, pagination, retries, event deduplication, conflicting syncs, cross-owner IDs, account removal, and transfer. Spam/delete remain local; they must not delete provider data.

### Pending project — sender attribution

Deferred at the user's request. The provider send POST returns 202 Accepted without a message ID, so timestamp/text matching would risk a false attribution. Existing queue snapshots and the limited exact-ID label remain in place but are not a complete feature. A later project must establish reliable provider correlation, persist the result on cached messages, and handle older, external, automated and ambiguous messages without guessing.

## Phase 4 — Per-user notification delivery

A non-routed eligibility check identifies active assigned users with enabled email preferences and valid addresses, and fails closed on ambiguous conversation ownership. It does not queue or send email. Existing owner-scoped SMTP queue triggers, snapshots, delivery/retry checks and per-user deduplication still require coordinated changes before sharing can be enabled.

Queue one notification per eligible active assigned app user with email notifications enabled. Preserve uniqueness and recheck assignment, identity, preference and user status before delivery and on retry. Prevent duplicate emails from repeated webhooks and protect message previews and related links after access is revoked.

Test two enabled users, one disabled preference, duplicate events, failure/retry and revocation while queued. Verify individual email addresses and links, and ensure no notification leaks to unassigned or disabled users. In-app notification counts should follow the same access model.

## Phase 5 — End-to-end staging acceptance

With a non-production NetSapiens identity, two numbers, two assigned app users, a third isolated user, webhook and SMTP test addresses, verify real inbound/outbound messages, shared actions, per-user notifications, revoked access, retry and duplicate event behavior. Test upgrade from a backup and rollback, desktop/mobile UI, and native PHP/XAMPP in addition to compatibility tests. Provider access and SMTP credentials remain in the app's secure configuration, never in chat.
