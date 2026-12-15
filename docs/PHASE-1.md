# Phase 1 implementation notes

## Scope

Phase 1 delivered the DB/auth/security foundation, Super Admin config, NetSapiens adapter auth, and connection tests. This page documents that baseline; Phase 2 now adds the webhook, subscription, and session/message sync behavior described in [PHASE-2.md](PHASE-2.md). The database schema remains forward-evolved through ordered migrations.

## Database and migration strategy

- `app/Database/Connection.php` uses PDO SQLite, prepared statements, WAL mode, foreign keys, `busy_timeout=5000`, and `synchronous=NORMAL`.
- `app/Database/Migrator.php` applies lexically ordered `database/migrations/*.sql` files and stores each applied filename in `schema_migrations` inside a transaction.
- The schema includes users and NetSapiens links/numbers; cached sessions/messages/media; folders and shares; contacts; scheduled messages/campaigns; auto-replies/compliance; notification settings; jobs/webhook events/subscriptions; settings/audit; and FTS5 message/contact indexes.
- FTS5 uses external-content tables and triggers. Messages are indexed by text/from/to; contacts by name/phone/company/notes/tags. Private message rows and FTS indexes live only in the private SQLite database, which is not exposed through the public-only Apache mapping.
- The first-run seeder creates Inbox, Spam, and Deleted for the initial Super Admin. Per-user folder seeding is also used on account creation.

## Authentication and administration

- Local passwords use `PASSWORD_ARGON2ID`. The installer and user manager require 14 or more characters. Successful sign-ins rehash when the runtime Argon2id defaults change.
- Login uses a generic failure response and a 15-minute window with an eight-failure lockout, keyed by a SHA-256 hash of the remote IP and normalized username. `X-Forwarded-For` is deliberately ignored.
- Sessions use strict mode, cookies only, HttpOnly, SameSite=Strict, Secure when the direct request is HTTPS, ID regeneration on sign-in, `auth_version` invalidation, and a configurable idle timeout.
- Every browser POST route passes through CSRF validation, including login, setup, logout, configuration, account actions, and JSON API test buttons. Phase 2 adds one explicit machine-to-machine webhook ingress route that uses a random secret path plus the provider correlation-ID check instead of browser CSRF.
- Only `super_admin` can open provider configuration and user management. Admin and user roles are distinct and enforced server-side. The first-run Super Admin cannot be disabled by the standard user-management UI if it is the last active Super Admin.
- Audit entries record actor, time, field name, and hashed client metadata. They never contain config values, passwords, tokens, or message content.

## Encrypted configuration and token cache

- Installer creates `config/master.key` as a random 32-byte libsodium secretbox key and `config/settings.enc` as authenticated encrypted JSON. Both are outside `public/` and are not reachable through the public-only Apache mapping.
- Empty secret fields on save mean “keep the current secret.” UI shows only a mask with the last four characters. A new value is accepted only from a freshly submitted secret field.
- OAuth token data is encrypted in the private `ns_token_cache` SQLite table. Access tokens and refresh tokens are never stored in plaintext in SQLite or logs.
- The `settings` SQLite table is available for future app-level encrypted setting rows; the Phase 1 Super Admin settings use the encrypted file store as required.

## NetSapiens adapter

`MessagingProviderInterface` isolates the provider. Phase 1 implements these typed operations:

- API key mode: use `Authorization: Bearer <API key>` for authenticated calls. The API-key test calls GET `/apikeys/~` and checks the documented `key-id` field.
- OAuth mode: POST `/tokens` with the documented `grant_type=password`, `client_id`, `client_secret`, `username`, and `password` fields. Refresh uses `grant_type=refresh_token`, `client_id`, `client_secret`, and `refresh_token`.
- Connection test: authenticated GET `/version`; validates the documented `apiversion` and `hostname` response fields internally. The page does not expose the provider hostname or version.
- OAuth 401 recovery: refresh once and replay the authenticated request. A refresh failure falls back to the configured service-credential grant.
- Timeouts are configurable. The adapter retries connection failures, 429, and 5xx responses at most three times with exponential backoff/jitter, honoring `Retry-After` up to 30 seconds. Requests are paced through a SQLite-backed global limiter.
- TLS certificate and hostname validation are enabled by default. Redirect following is disabled.
- `NetSapiensException` has a stable internal error code/status; end users see generic text and a reference ID. Provider response bodies are never logged or returned to the browser.

At the Phase 1 baseline, only the methods above were implemented. Phase 2 extends the provider boundary with event-subscription CRUD and scoped message-session/message reads; see [PHASE-2.md](PHASE-2.md). Contacts, media download, outbound sending, and worker operations remain future phases.

## Security files

- The root and `public/.htaccess` rules route application paths to the front controller, deny sensitive extensions, and disable directory listing. The subdirectory Apache snippet maps only `public/` and uses mount-prefixed generic Apache error documents.
- `.htaccess` files in private runtime directories deny all web access as defense in depth.
- A dedicated deployment vhost roots at `public/`; an existing site can instead Alias `/smsapp/` to that directory without changing its `DocumentRoot`.
- PHP exception details are never rendered. Application logs contain a random reference ID and minimal exception class/status metadata in private runtime storage.
- Apache `ServerTokens Prod` and `ServerSignature Off`, PHP `expose_php=Off`, and X-Powered-By removal are provided in the hardening snippets.

## Known Phase 1 operational limits

- Apache/PHP may not be locally installed in the Agent Mode workspace; run the included PHP test harness in the target XAMPP installation.
- The connection test requires an operator-provided NetSapiens server and valid API key or OAuth service credentials. It does not send a test SMS.
- Public webhook URL configuration, subscriptions, inbound message/session synchronization, and manual reconciliation are implemented in Phase 2. Background workers, media downloads, outbound MMS, campaigns, contacts, compliance, and reports remain in later phases.
