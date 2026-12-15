# SMSApp — Phase 1 foundation

A plain-PHP, XAMPP-oriented SMS/MMS application foundation using SQLite (PDO) and a provider boundary for NetSapiens. This repository currently implements **Phase 1 only**: database/migrations, first-run installation, authentication and roles, encrypted Super Admin configuration, account linking, and NetSapiens auth/connection checks. The work is intentionally paused for confirmation before Phase 2, as requested.

The UI and server require PHP 8.5 as the target deployment version. No PHP framework or Composer packages are used. Phase 1 uses the NetSapiens v44.4 API reference for the implemented adapter calls; see [Phase 1 details](docs/PHASE-1.md).

## Phase 1 includes

- First-run installer that creates the initial `super_admin`, Argon2id password hash, private SQLite database, encrypted settings store, system folders, and installer lock.
- Login/logout, idle timeout, strict/HttpOnly/SameSite cookies, session ID regeneration, CSRF validation on every POST, login throttling, server-side roles, user creation/disable/password reset, and NetSapiens user/domain links.
- SQLite WAL, foreign keys, busy timeout, prepared queries, indexes, full initial schema, and FTS5 message/contact indexes.
- libsodium `secretbox` encryption for settings and cached OAuth service tokens. The encryption key is generated on first install and stays in `config/master.key`, outside the public document root.
- NetSapiens provider interface and typed client. It supports API-key bearer auth; OAuth password and refresh-token grants; API version testing; API-key verification; bounded timeout, retry/backoff, 429 handling, OAuth refresh after 401, TLS verification, encrypted token caching, and SQLite-backed request pacing.
- Safe generic error pages and reference IDs, response security headers, private logs, public-only Apache routing rules, and XAMPP hardening examples.
- No app secrets, database, logs, media, or runtime token data are committed.

## Folder tree and purposes

```text
app/
  Application.php                    Front controller route registration and safe error mapping
  bootstrap.php                      Small autoloader, runtime directory and session startup
  Config/                             Encrypted settings repository and validation
  Database/                           PDO connection, migration runner, seed, audit, token cache, rate limiter
  Http/                               Request, response, router, view, and controllers
  NetSapiens/                         Provider interface, API adapter, DTOs, HTTP transport and exceptions
  Security/                            Argon2id, CSRF, session, login throttle, auth and installer services
  Support/                             Paths, libsodium wrapper, private logger, flash and HTML helpers
  views/                               Escaped server-rendered pages
public/
  index.php                           Single web front controller
  error.php                           Apache error document with private reference logging
  .htaccess                           Deny rules, rewrites, security headers and generic error handling
  assets/css/app.css                  Responsive accessible light/dark styling
  assets/js/app.js                    Theme toggle and async provider test buttons
app/views/
  installer.php, login.php            First-run and sign-in pages
  admin-config.php, admin-users.php   Super Admin configuration and account management
  home.php, error.php, layout.php     Account overview, safe error page and shared layout
config/                               Runtime-only master.key, settings.enc and install.lock (not committed)
data/                                 Runtime-only app.sqlite plus SQLite WAL files (not committed)
logs/                                 Runtime-only private application/PHP/Apache logs
storage/                              Private media/backups area for later phases
database/migrations/                  Ordered, tracked SQLite schema migrations
database/seed/                        Seed behavior documentation; seeder creates user system folders
tests/                                Dependency-free test harness and fake API transport
apache/                               XAMPP vhost and server hardening snippets
php.ini.example                       PHP hardening settings to merge into XAMPP's php.ini
```

The schema currently covers the whole planned data model in preparation for later phases. The app code that consumes sessions, messages, webhooks, campaigns, compliance, contacts, notifications, downloads, dashboards, and reports is **not part of Phase 1**. See the [complete Phase 1 file index](docs/FILE-INDEX.md) for per-file purposes.

## XAMPP setup (Windows)

1. Install XAMPP with Apache and PHP 8.5, then place this project in a path such as `C:\xampp\htdocs\smsapp`. Keep `public` as the only web document root. Do **not** point `DocumentRoot` at the repository root.
2. Enable PDO SQLite, Sodium, and cURL in XAMPP's PHP configuration. SQLite must include FTS5. The installer fails closed if PDO SQLite, Sodium, or Argon2id is not available; the client reports a generic connection error if cURL is unavailable.
3. Merge the safe directives in [`php.ini.example`](php.ini.example) into `C:\xampp\php\php.ini`. Create the private log directory first, configure Apache/PHP to write logs there, and restart Apache. Do not enable `display_errors`.
4. Apply [`apache/httpd-security.conf`](apache/httpd-security.conf) at global scope and configure [`apache/xampp-vhost.conf`](apache/xampp-vhost.conf) in `httpd-vhosts.conf`. The example vhost uses `C:/xampp/htdocs/smsapp/public`. Enable `mod_rewrite` and `mod_headers`, set `AllowOverride All`, and make sure the vhost contains no `Alias` exposing the private folders.
5. Add the chosen development hostname (for example `127.0.0.1 smsapp.local`) to the Windows hosts file. For production, use a valid HTTPS certificate; `ServerTokens Prod`, `ServerSignature Off`, and `TraceEnable Off` are configured in the Apache snippet.
6. Give the Apache service identity the minimum required modify permissions on the project `config`, `data`, `logs`, and `storage` folders. Do not grant broad write permissions to the public directory. The default private folders are siblings of `public` and are not web-routable when the vhost is configured correctly.
7. Start Apache and open `http://smsapp.local/install` for local development (or the HTTPS URL in production). Create the first Super Admin. The installer creates `config/master.key`, encrypted `config/settings.enc`, `data/app.sqlite`, the system folders, and `config/install.lock`. The installer cannot run again after the lock is written.
8. Sign in, open **Configuration**, and enter the NetSapiens server base URL, API path (`/ns-api/v2` by default), auth mode, and credentials. Save, then use **Test API connection** and **Test token**. Keep TLS verification enabled.

`SMSAPP_HOME` can override the application root if the complete code tree is deployed elsewhere; it must point to the directory that contains `app`, `public`, `config`, and `data`. It is not a separate private-data-only directory.

Back up the database, `config/settings.enc`, and `config/master.key` together using a protected, encrypted backup. Loss of `master.key` makes encrypted settings and cached tokens unrecoverable. Never copy the key into the public directory or a web-accessible backup.

## API reference used in Phase 1

The adapter was checked against the v44.4 docs before implementation:

- [Get Access Token From User/Pass](https://docs.ns-api.com/v44.4/reference/post_tokens.md) — POST `/tokens`, JSON `grant_type=password`, `client_id`, `client_secret`, `username`, and `password`.
- [Get Access Token From Refresh](https://docs.ns-api.com/v44.4/reference/post_tokens-1.md) — POST `/tokens`, JSON `grant_type=refresh_token`, `client_id`, `client_secret`, and `refresh_token`.
- [Read API Version](https://docs.ns-api.com/v44.4/reference/get_version.md) — GET `/version`, response `apiversion` and `hostname`.
- [Read API Key info on your API Key](https://docs.ns-api.com/v44.4/reference/readmyapikey.md) — GET `/apikeys/~`; used by the API-key authentication check.

The adapter intentionally does not log request/response bodies, full provider errors, credentials, access tokens, refresh tokens, or message content. Browser responses contain generic errors and a reference ID.

## Migrations and tests

Migrations run in filename order and are recorded in `schema_migrations`. `001_core.sql` creates accounts and audit/config tables; `002_messaging.sql` defines the planned messaging tables; `003_search.sql` creates FTS5 indexes and triggers. First-run seeding creates the system `Inbox`, `Spam`, and `Deleted` folders for the initial Super Admin.

Run the dependency-free checks from the project root:

```bat
C:\xampp\php\php.exe tests\run.php
```

The checks cover SQLite migrations and FTS5, libsodium encryption, configuration validation, Argon2id, login throttling, documented API-key paths, and OAuth password/refresh payloads using a fake transport. See [the test checklist](docs/TESTING.md).

## Phase boundaries

The subsequent planned increments remain: Phase 2 webhooks/subscriptions/session-message sync; Phase 3 inbox/folders/thread/search; Phase 4 sending/MMS/scheduling/campaign workers and `.bat` tasks; Phase 5 compliance/auto-reply; Phase 6 contacts/sharing; Phase 7 notifications/downloads; Phase 8 dashboard/reports/final hardening. They are not presented as working features in this Phase 1 build. Confirm Phase 1 before proceeding to Phase 2.
