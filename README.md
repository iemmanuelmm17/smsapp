# SMSApp — Phases 1–8

A plain-PHP, XAMPP-oriented SMS/MMS application using SQLite (PDO) and a provider boundary for NetSapiens. Phases 1–3 cover secure setup, scoped provider synchronization, and a keyset-paginated inbox. Phase 4 adds opt-out-aware outbound messaging, Phase 5 adds inbound STOP/START/HELP processing and scheduled automatic replies, Phase 6 adds tenant-scoped contacts/sharing, Phase 7 adds opt-in SMTP notifications and private conversation downloads, and Phase 8 adds dashboards, scoped delivery/usage reports, webhook-health summaries, retention maintenance, encrypted backups, and final hardening. Phases 1–8 are integrated; native XAMPP and applicable staging acceptance remain required.

The UI/server target PHP 8.5. No PHP framework or Composer packages are used. NetSapiens writes were checked against v44.4 references before implementation. See [Phase 1 details](docs/PHASE-1.md), [Phase 2 details](docs/PHASE-2.md), [Phase 3 details](docs/PHASE-3.md), [Phase 4 outbound behavior and worker instructions](docs/PHASE-4.md), [Phase 5 inbound automation](docs/PHASE-5.md), [Phase 6 contacts/sharing](docs/PHASE-6.md), [Phase 7 notifications/downloads](docs/PHASE-7.md), and [Phase 8 operations and recovery](docs/PHASE-8.md).

## Phase 1 includes

- First-run installer that creates the initial `super_admin`, Argon2id password hash, private SQLite database, encrypted settings store, system folders, and installer lock.
- Login/logout, idle timeout, strict/HttpOnly/SameSite cookies, session ID regeneration, CSRF validation on every browser POST, login throttling, server-side roles, user creation/disable/password reset, and NetSapiens user/domain links.
- SQLite WAL, foreign keys, busy timeout, prepared queries, indexes, full initial schema, and FTS5 message/contact indexes.
- libsodium `secretbox` encryption for settings and cached OAuth service tokens. The encryption key is generated on first install and stays in private `config/master.key`, which is not exposed by the public-only Apache mapping.
- NetSapiens provider interface and typed client. It supports API-key bearer auth; OAuth password and refresh-token grants; API version testing; API-key verification; bounded timeout, retry/backoff, 429 handling, OAuth refresh after 401, TLS verification, encrypted token caching, and SQLite-backed request pacing.
- Safe generic error pages and reference IDs, response security headers, private logs, public-only Apache routing rules, and XAMPP hardening examples.
- No app secrets, database, logs, media, or runtime token data are committed.

## Phase 2 includes

- NetSapiens v2 event-subscription list/create/read/update/delete operations and user/domain-scoped `message` and `messagesession` subscriptions.
- HTTPS callback URLs built from the configured canonical app URL. Each subscription uses a random 256-bit path secret, an encrypted stored callback, a hashed lookup key, and the provider `X-Correlation-ID` subscription check.
- JSON-array webhook ingestion with body/event limits, encrypted event queue storage, idempotent event handling, message ID uniqueness, message status refresh, inbound SMS/MMS metadata, session read/unread changes, and remote session deletion tracking.
- Per-user session/message cache synchronization and a manual reconciliation that pulls up to 25 recent sessions by default (up to 100 selected in Inbox) and 100 messages per session to repair missed events; browse the cache in the Phase 3 Inbox.
- Existing browser POSTs remain CSRF-protected; only the explicit machine webhook route bypasses CSRF. Existing installations apply pending SQL migrations from the installed application before serving routes.

## Phase 3 includes

- Authenticated `/app/inbox` with stable keyset pagination, one latest cached message row per session, and folder, FTS text/number, read-state, and SMS/MMS filters.
- Per-user Inbox, Spam, and Deleted mappings. Delete/spam/restore actions move the mapping without erasing local message history or issuing provider deletion.
- Chronological cached thread history with older-message keyset pages; all cached messages are browsable rather than capped by the old 100-message view. Selected threads open at the newest messages and scroll to the bottom.
- Bounded, 25-message provider-history pages can be fetched into the owner-scoped cache, so messages beyond the initial sync window remain reachable. Replies are composed inline with emoji and private image attachments while retaining sender assignment, active opt-out, quiet-hour, and CSRF checks.
- Conversation previews prefer the newest cached message, and thread delivery states reconcile provider statuses with completed scheduled/campaign sends. Private cached images have preview/download controls with an unavailable-preview fallback.
- Explicit local read/unread overrides, provider status refresh from events/reconciliation, `j`/`k`, arrow-key and `/` shortcuts, and responsive inbox/thread layouts.
- Additive migration `005_phase3_inbox.sql` stores local read-state overrides separately from the provider's `last_status`; inbox/folder/search/thread behavior still builds on existing tables. The v44.4 API reference does not document a remote read/unread write endpoint; see [Phase 3 notes](docs/PHASE-3.md).

## Phase 4 includes

- Authenticated SMS/MMS/group compose and Inbox reply links, with Super Admin-managed sender assignments scoped to the linked NetSapiens identity.
- Optional consent records per sender/recipient, a separate campaign authorization confirmation, and per-recipient opt-out checks at enqueue and immediately before send. Missing recorded opt-in does not block one-offs, replies, campaigns, or automatic replies; active STOP/opt-out blocks remain enforced, including all-or-nothing group sends.
- Unscheduled one-off SMS, Inbox replies, and attached MMS send synchronously when due, without requiring a worker cycle. Future-dated messages remain scheduled; quiet hours can defer an otherwise immediate send.
- When text and an image are submitted together, the app sends an image-only MMS first and the typed text as a separate SMS—never in the same provider request. Campaign sends use the same MMS-then-SMS split.
- Local-time scheduling, overnight quiet-hour deferral, per-recipient campaign throttle, safe 429 retry/backoff, and campaign pause/resume/cancel controls.
- Client preview/downscaling and server image validation/re-encoding to private JPEG storage; provider-hosted MMS images are copied through bounded HTTPS fetches from the configured server origin or an exact Super Admin allow-listed media hostname and exposed through owner-authenticated Inbox previews. Provider URLs are not stored as message/media metadata or rendered in the browser; if present in a webhook, they remain only within the existing encrypted webhook-payload retention path. Image processing requires PHP GD.
- `cli/worker.php` and `scripts/run-outbound-worker.bat` handle future-dated sends, campaigns, and automatic replies in bounded Task Scheduler cycles. Provider POSTs are never automatically replayed after an ambiguous response; because the documented API has no idempotency key, `delivery_uncertain` needs human verification before retry. `sent` means provider accepted, not carrier delivered.
- See [Phase 4 notes](docs/PHASE-4.md) for provider references, delivery semantics, Windows Task Scheduler setup, and manual test steps.

## Phase 5 includes

- Inbound STOP/START/HELP keyword classification with sender/recipient-scoped consent transitions. STOP cancels queued work for that pair; START re-enables only that pair; HELP queues a bounded support response.
- Owner- and assigned-sender-scoped automatic reply rules with numeric priority, case-insensitive keyword matching, IANA timezone date ranges, weekly windows (including overnight ranges), and per-rule/sender/recipient cooldowns.
- Webhook-level transaction processing and unique owner/message automation events, so duplicate and status-update webhooks cannot create duplicate compliance actions or replies. Message, consent, and queue changes roll back together if reply enqueueing fails; reconciliation imports do not send new automatic replies.
- Auto-replies queued in `scheduled_messages`; recorded opt-in is not required, while the CLI worker rechecks opt-out state, event linkage, sender assignment, and (for ordinary auto-replies) quiet hours immediately before provider writes. Direct compliance/support replies bypass quiet hours only.
- See [Phase 5 notes](docs/PHASE-5.md) and the [manual acceptance checklist](docs/TESTING.md#phase-5-manual-xampp-and-staging-checks). Compliance wording and operation must be reviewed against applicable local law and provider requirements.

## Phase 6 includes

- Owner-scoped personal/shared/app-only contacts, private notes, validated provider sync, duplicate merge, contact CSV import/export, private contact groups, and same-domain app-level read/edit shares.
- Provider cache sync and contact writes follow the checked NetSapiens v44.4 personal/shared contact schemas; app-only notes and sharing are local and do not become provider contact tags.
- See [Phase 6 notes](docs/PHASE-6.md) and the [manual acceptance checklist](docs/TESTING.md#phase-6-manual-xampp-and-staging-checks). Native XAMPP and staging acceptance remain pending.

## Phase 7 includes

- Per-account opt-in inbound email notifications, an encrypted-settings SMTP configuration, owner/message-idempotent queue, bounded TLS SMTP worker, automatic retry for definite pre-DATA failures, and explicit confirmation before retrying uncertain delivery.
- Notification emails snapshot the triggering inbound message plus up to six earlier messages in chronological order, group participants, available media metadata, and authenticated links for private media that is actually stored. Queueing is not triggered by reconciliation.
- Authenticated owner-scoped text, CSV, and PDF conversation exports plus bounded bulk ZIP downloads. CSV formula cells are neutralized; private stored media downloads require a signed-in owner session.
- See [Phase 7 notes](docs/PHASE-7.md) and the [manual acceptance checklist](docs/TESTING.md#phase-7-manual-xampp-and-staging-checks). Native XAMPP, real SMTP/TLS, and staging acceptance remain pending.

## Phase 8 includes

- Owner-scoped dashboard counts and 7/30/90-day delivery and usage reports with aggregate-only CSV exports; Super Admin reports include global delivery/usage aggregates, capped tenant-usage rows, operational counts, and provider webhook/subscription health without payloads or credentials.
- Central response-security-header policy (CSP, no-sniff, frame denial, referrer/permissions/cross-origin protections, private no-store caching, and HTTPS-only HSTS) mirrored in the public Apache rules.
- Explicit, transactional maintenance with dry-run by default: purge payload ciphertext only for terminal webhook events after 90 days while preserving event/deduplication metadata; expire consent rows only after their recorded `retained_until`; remove 90-day-old login-throttle and API-rate-limit artifacts. Application logs and conversation history are not purged.
- Authenticated encrypted SQLite snapshots created with `VACUUM INTO`, bundled with encrypted settings and the app master key, then chunk-encrypted/authenticated using a separately stored random 32-byte backup key. Verify checks checksums, settings decryption, SQLite integrity, foreign keys, and migration count; restore extracts a verified set into a new private directory and never overwrites an installation.
- CLI entry points `cli/maintenance.php`, `cli/backup.php`, and `cli/backup-keygen.php`; see [Phase 8 operations and recovery](docs/PHASE-8.md) for key storage, restore steps, and acceptance checks. Native XAMPP execution and staging/manual acceptance remain pending.

## Folder tree and purposes

```text
app/
  Application.php                    Front controller route registration and safe error mapping
  bootstrap.php                      Small autoloader, runtime directory and session startup
  Config/                             Encrypted settings repository and validation
  Database/                           PDO connection, migration runner, seed, audit, token cache, rate limiter
  Http/                               Request, response, router, view, and controllers
  Messaging/                           Inbox, sync, consent, notifications, exports, automation, and bounded workers
  Operations/                          Retention cleanup and encrypted backup/restore workflows
  Reporting/                           Tenant-scoped usage, delivery, and webhook-health reports
  NetSapiens/                         Provider interface, API adapter, DTOs, HTTP transport and exceptions
  Security/                            Argon2id, CSRF, session, login throttle, auth and installer services
  Support/                             Paths, libsodium wrapper, private logger, flash and HTML helpers
  views/                               Escaped server-rendered pages
public/
  index.php                           Single web front controller
  error.php                           Apache error document with private reference logging
  .htaccess                           Deny rules, front-controller rewrites, and response security headers
  assets/css/app.css                  Responsive accessible light/dark styling
  assets/js/app.js                    Theme toggle, inbox shortcuts, provider checks, image previews/compression
app/views/
  installer.php, login.php            First-run and sign-in pages
  admin-config.php, admin-users.php   Super Admin configuration and account management
  inbox.php                            Folders, filters, keyset-paged list, cached thread, reply action
  outbound.php                         Compose, consent evidence, auto-reply rules, quiet hours, outbox, campaigns
  messages.php                         Subscription controls and synchronization status
  reports.php, admin-operations.php    Owner reports and Super Admin operations dashboard
  home.php, error.php, layout.php     Account overview, safe error page and shared layout
config/                               Runtime-only master.key, settings.enc and install.lock (not committed)
data/                                 Runtime-only app.sqlite plus SQLite WAL files (not committed)
logs/                                 Runtime-only private application/PHP/Apache logs
storage/                              Private original/compressed/preview media and backups
cli/                                  CLI-only bounded workers, maintenance, and encrypted backup tools (not web-routable)
scripts/run-outbound-worker.bat       Windows Task Scheduler launcher for the outbound worker
scripts/run-notification-worker.bat   Windows Task Scheduler launcher for SMTP notification cycles
scripts/run-maintenance-apply.bat     Explicit daily retention cleanup launcher for Task Scheduler
scripts/run-backup.bat                Encrypted backup launcher; reads external key path from environment
database/migrations/                  Ordered, tracked SQLite schema migrations
database/seed/                        Seed behavior documentation; seeder creates user system folders
tests/                                Dependency-free test harness and fake API transport
apache/                               XAMPP vhost, subdirectory Alias, and hardening snippets
php.ini.example                       PHP hardening settings to merge into XAMPP's php.ini
```

Phases 2–8 consume session/message, webhook, inbox, contact/sharing, consent, outbound-queue, notification, campaign, auto-reply, media, export, reporting, maintenance, and encrypted backup/recovery flows. See the [complete file index](docs/FILE-INDEX.md) for per-file purposes.

## XAMPP setup (Windows)

This deployment keeps the project at `D:/www/smsapp` and mounts only `public/` at the existing `/smsapp/` URL. It does not require changing the other sites' document root or adding a hosts-file entry.

1. Place the complete repository at `D:/www/smsapp` (so `D:/www/smsapp/public` exists). In the existing Apache virtual host that serves the other sites, add [`apache/xampp-subdirectory.conf`](apache/xampp-subdirectory.conf). It maps `/smsapp/` to `D:/www/smsapp/public/`, sets the app's URL base path, and leaves the existing `DocumentRoot` unchanged. Do not add aliases for `app`, `config`, `data`, `database`, `logs`, or `storage`. If `/smsapp/` is already mapped to the project directory, the tracked root `.htaccess` also forwards requests through `public/` and blocks direct project-file access; the explicit public-only Alias is preferred.
2. Enable Apache's `mod_alias`, `mod_rewrite`, and `mod_headers` (and `mod_env` for the explicit base-path setting). Ensure `AllowOverride All` is effective for `D:/www/smsapp/public`. Enable PDO SQLite, Sodium, cURL, OpenSSL, and GD in both the Apache and CLI PHP configuration. SQLite must include FTS5. The installer fails closed if PDO SQLite, Sodium, or Argon2id is unavailable; GD is required for image upload/compression, and OpenSSL plus a trusted CA bundle are required for authenticated TLS SMTP delivery.
3. Merge the safe directives in [`php.ini.example`](php.ini.example) into the active XAMPP `php.ini`. Configure Apache/PHP error logs in a private location, restart Apache, and do not enable `display_errors`.
4. Give the Apache service identity the minimum required modify permissions on `D:/www/smsapp/config`, `data`, `logs`, and `storage`. Do not grant broad write permissions to `public/`.
5. Restart Apache and open **`http://112.198.136.174/smsapp/install`**. The app prefixes forms, assets, API calls, and redirects with `/smsapp`, so installation and later sign-in remain under the existing subpath. Create the first Super Admin; the installer creates `config/master.key`, encrypted `config/settings.enc`, `data/app.sqlite`, system folders, and `config/install.lock`. It cannot run again after the lock is written.
6. Sign in, open **Configuration**, and enter the NetSapiens server base URL, API path (`/ns-api/v2` by default), auth mode, and credentials. Set the canonical public app URL to the HTTPS installation URL, including `/smsapp` when mounted there (for example `https://sms.example.com/smsapp`). Save, then use **Test API connection** and **Test token**. Keep TLS verification enabled.

Use HTTPS for real users because the installer and sign-in credentials must not traverse a public connection in clear text. The HTTP URL above is the requested existing IP/subpath; these steps need no local hostname or hosts-file setup. `SMSAPP_HOME` can override the application root only when the complete code tree is deployed elsewhere; it must contain `app`, `public`, `config`, and `data`.

Create the first external backup key with `C:\xampp\php\php.exe cli\backup-keygen.php --output=D:\smsapp-key\backup.key` (the parent directory must already exist and must be outside the app root). Set `SMSAPP_BACKUP_KEY_FILE` for the XAMPP CLI/Task Scheduler identity, then run `C:\xampp\php\php.exe cli\backup.php`; encrypted `.sbak` files are written under private `storage/backups/`. Verify with `--verify=<filename.sbak>`. A recovery set can be extracted to a new directory outside the app root with `--restore=<filename.sbak> --output-dir=D:\smsapp-restore\recovery-20261215`; stop Apache before manually copying the three private files (`app.sqlite`, `settings.enc`, `master.key`) into `data/` and `config/`. Store the external backup key separately from the encrypted backup, protect it with NTFS permissions and an offline recovery copy, and never place it in the repository or web root. See [Phase 8 recovery instructions](docs/PHASE-8.md).

## NetSapiens v44.4 API references

The adapter and Phase 2 workflows were checked against the v44.4 docs:

- [Get Access Token From User/Pass](https://docs.ns-api.com/v44.4/reference/post_tokens.md) — POST `/tokens`, JSON `grant_type=password`, `client_id`, `client_secret`, `username`, and `password`.
- [Get Access Token From Refresh](https://docs.ns-api.com/v44.4/reference/post_tokens-1.md) — POST `/tokens`, JSON `grant_type=refresh_token`, `client_id`, `client_secret`, and `refresh_token`.
- [Read API Version](https://docs.ns-api.com/v44.4/reference/get_version.md) — GET `/version`, response `apiversion` and `hostname`.
- [Read API Key info on your API Key](https://docs.ns-api.com/v44.4/reference/readmyapikey.md) — GET `/apikeys/~`; used by the API-key authentication check.
- [Event subscription guide](https://docs.ns-api.com/v44.4/docs/event-subscriptions-1.md) and [subscription endpoints](https://docs.ns-api.com/v44.4/reference/createsubscription.md) — user/domain filters, JSON-array delivery, and `X-Correlation-ID` validation.
- [Get Messagesessions for User](https://docs.ns-api.com/v44.4/reference/getmessagesessionsforuser.md) and [Get Messages for Messagesession](https://docs.ns-api.com/v44.4/reference/getmessagesformessagesession.md) — session and message reads used by synchronization.
- [Start a new Message Session](https://docs.ns-api.com/v44.4/reference/startsession.md), [Send SMS](https://docs.ns-api.com/v44.4/reference/sendmessagesms.md), [Send Group SMS](https://docs.ns-api.com/v44.4/reference/sendmessagegroupsms.md), and [Send MMS](https://docs.ns-api.com/v44.4/reference/sendmessagemms.md) — documented Phase 4 write contracts for new sessions, existing sessions, group destinations, and base64 image payloads.
- [Pagination guide](https://docs.ns-api.com/v44.4/docs/pagination-and-api-data.md) — provider list endpoints support `start` and `limit`; SMSApp uses local keyset cursors for its inbox.
- [Messagesession update (participants)](https://docs.ns-api.com/v44.4/reference/updatemessagesessionparticipants.md) and [session-name update](https://docs.ns-api.com/v44.4/reference/updatemessagesessionsessionname.md) — documented writes do not include a read/unread operation; app-side read state is therefore local.

The adapter intentionally does not log request/response bodies, full provider errors, credentials, access tokens, refresh tokens, or message content. Browser responses contain generic errors and a reference ID.

## Migrations and tests

Migrations run in filename order and are recorded in `schema_migrations`; installed applications apply pending migrations before routing requests. `001_core.sql` creates accounts and audit/config tables; `002_messaging.sql` defines messaging tables; `003_search.sql` creates FTS5 indexes and triggers; `004_phase2_webhooks.sql` adds callback ownership/secrets, event state, remote-delete tracking, and reconciliation metadata; `005_phase3_inbox.sql` separates local read overrides; `006_phase4_outbound.sql` adds quiet-hours preferences, queue claims, idempotency keys, and campaign scheduling state; `007_phase5_compliance_autoreplies.sql` adds inbound automation idempotency and scheduled-reply linkage; `008_phase6_contacts.sql` adds provider contact payload cache and tenant-safe sharing/group triggers; `009_phase7_notifications.sql` adds opt-in notification preferences, owner-scoped SMTP queue rows, and retry state; `010_phase8_operations.sql` adds webhook-payload purge tracking for terminal events; `011_message_media_links.sql` records provider-message correlation and owner-scoped links from outbound conversation messages to private media; `012_outbound_message_dependencies.sql` records MMS-before-SMS dependencies for image-plus-text sends; `013_private_provider_media_import.sql` tracks bounded provider-image import attempts without storing URLs in the import table; `014_shared_identity_foundation.sql` mirrors existing identity links into preparatory tables without enabling shared access; `015_queued_sender_attribution.sql` adds nullable queued-message initiator snapshots; `016_many_identity_membership_foundation.sql` prepares a many-to-many membership table without enabling shared access. First-run seeding creates the system `Inbox`, `Spam`, and `Deleted` folders.

Run the dependency-free checks from the project root:

```bat
C:\xampp\php\php.exe tests\run.php
```

The checks cover fresh and upgraded migrations, FTS5, encrypted settings/token behavior, auth/config validation, provider subscription/session/message/send/contact routes, webhook correlation/deduplication, inbox pagination/owner isolation and previews/status projection, provider-history paging, inline-reply redirects, contact CRUD/cache sync/import/export/merge/sharing, compliance/auto-reply behavior, bounded outbound and SMTP workers, private media, owner-scoped outbound MMS associations, and text/CSV/PDF/ZIP exports. Phase 8 coverage includes tenant-scoped dashboard/report queries, delivery/usage CSV formula neutralization, admin access checks, webhook-health summaries, maintenance dry-run/purge/rollback/retention boundaries, SQLite `secure_delete`, HTTPS-aware response headers, and encrypted backup/verify/restore/tamper rejection. On 2026-12-15, PHP-WASM 8.5.13 completed the expanded compatibility suite with 58 passed, 0 failed, including immediate SMS/Inbox replies, future and quiet-hour deferral, separate image-only MMS plus SMS requests, campaign/legacy splitting, owner-private provider-image imports through webhook and history ingestion, and Inbox image-preview correlation. That run used temporary OpenSSL-backed secretbox substitutes, a bcrypt fallback for the Argon2id constant, and a test-only bootstrap-gate bypass because the WASM build lacks Sodium; the temporary files were removed and tracked bootstrap code was unchanged. This does not validate native Sodium/Argon2id, XAMPP, provider delivery, or visual browser behavior. Native XAMPP `tests/run.php`, real SMTP/TLS, browser review, and staging/manual acceptance remain pending. See [the test checklist](docs/TESTING.md) and [Phase 8 recovery](docs/PHASE-8.md).

## Phase boundaries

Phases 1–9 are implemented in the repository, but are not production-ready until the native XAMPP automated suite and applicable staging/manual checks in [`docs/TESTING.md`](docs/TESTING.md) pass. The PHP-WASM compatibility suite and syntax checks are recorded separately and do not substitute for native XAMPP or staging acceptance. Provider reconciliation still bounds historical reads to 100 messages per session, and app-side read/unread controls are local because the checked v44.4 reference does not document a remote write operation. The send API has no documented idempotency key, so ambiguous SMS delivery is held for manual review rather than automatically replayed; SMTP notification failures after DATA are likewise marked uncertain; see [Phase 3 notes](docs/PHASE-3.md) and [Phase 7 notes](docs/PHASE-7.md).
