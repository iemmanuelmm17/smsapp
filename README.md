# SMSApp — Phase 1 foundation

A plain-PHP, XAMPP-oriented SMS/MMS application foundation using SQLite (PDO) and a provider boundary for NetSapiens. This repository currently implements **Phase 1 only**: database/migrations, first-run installation, authentication and roles, encrypted Super Admin configuration, account linking, and NetSapiens auth/connection checks. The work is intentionally paused for confirmation before Phase 2, as requested.

The UI and server require PHP 8.5 as the target deployment version. No PHP framework or Composer packages are used. Phase 1 uses the NetSapiens v44.4 API reference for the implemented adapter calls; see [Phase 1 details](docs/PHASE-1.md).

## Phase 1 includes

- First-run installer that creates the initial `super_admin`, Argon2id password hash, private SQLite database, encrypted settings store, system folders, and installer lock.
- Login/logout, idle timeout, strict/HttpOnly/SameSite cookies, session ID regeneration, CSRF validation on every POST, login throttling, server-side roles, user creation/disable/password reset, and NetSapiens user/domain links.
- SQLite WAL, foreign keys, busy timeout, prepared queries, indexes, full initial schema, and FTS5 message/contact indexes.
- libsodium `secretbox` encryption for settings and cached OAuth service tokens. The encryption key is generated on first install and stays in private `config/master.key`, which is not exposed by the public-only Apache mapping.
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
  .htaccess                           Deny rules, front-controller rewrites, and response security headers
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
apache/                               XAMPP vhost, subdirectory Alias, and hardening snippets
php.ini.example                       PHP hardening settings to merge into XAMPP's php.ini
```

The schema currently covers the whole planned data model in preparation for later phases. The app code that consumes sessions, messages, webhooks, campaigns, compliance, contacts, notifications, downloads, dashboards, and reports is **not part of Phase 1**. See the [complete Phase 1 file index](docs/FILE-INDEX.md) for per-file purposes.

## XAMPP setup (Windows)

This deployment keeps the project at `D:/www/smsapp` and mounts only `public/` at the existing `/smsapp/` URL. It does not require changing the other sites' document root or adding a hosts-file entry.

1. Place the complete repository at `D:/www/smsapp` (so `D:/www/smsapp/public` exists). In the existing Apache virtual host that serves the other sites, add [`apache/xampp-subdirectory.conf`](apache/xampp-subdirectory.conf). It maps `/smsapp/` to `D:/www/smsapp/public/`, sets the app's URL base path, and leaves the existing `DocumentRoot` unchanged. Do not add aliases for `app`, `config`, `data`, `database`, `logs`, or `storage`. If `/smsapp/` is already mapped to the project directory, the tracked root `.htaccess` also forwards requests through `public/` and blocks direct project-file access; the explicit public-only Alias is preferred.
2. Enable Apache's `mod_alias`, `mod_rewrite`, and `mod_headers` (and `mod_env` for the explicit base-path setting). Ensure `AllowOverride All` is effective for `D:/www/smsapp/public`. Enable PDO SQLite, Sodium, and cURL in XAMPP's PHP configuration. SQLite must include FTS5. The installer fails closed if PDO SQLite, Sodium, or Argon2id is unavailable.
3. Merge the safe directives in [`php.ini.example`](php.ini.example) into the active XAMPP `php.ini`. Configure Apache/PHP error logs in a private location, restart Apache, and do not enable `display_errors`.
4. Give the Apache service identity the minimum required modify permissions on `D:/www/smsapp/config`, `data`, `logs`, and `storage`. Do not grant broad write permissions to `public/`.
5. Restart Apache and open **`http://112.198.136.174/smsapp/install`**. The app prefixes forms, assets, API calls, and redirects with `/smsapp`, so installation and later sign-in remain under the existing subpath. Create the first Super Admin; the installer creates `config/master.key`, encrypted `config/settings.enc`, `data/app.sqlite`, system folders, and `config/install.lock`. It cannot run again after the lock is written.
6. Sign in, open **Configuration**, and enter the NetSapiens server base URL, API path (`/ns-api/v2` by default), auth mode, and credentials. Save, then use **Test API connection** and **Test token**. Keep TLS verification enabled.

Use HTTPS for real users because the installer and sign-in credentials must not traverse a public connection in clear text. The HTTP URL above is the requested existing IP/subpath; these steps need no local hostname or hosts-file setup. `SMSAPP_HOME` can override the application root only when the complete code tree is deployed elsewhere; it must contain `app`, `public`, `config`, and `data`.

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

The checks cover SQLite migrations and FTS5, libsodium encryption, configuration validation, Argon2id, login throttling, `/smsapp` URL/path normalization, documented API-key paths, and OAuth password/refresh payloads using a fake transport. See [the test checklist](docs/TESTING.md).

## Phase boundaries

The subsequent planned increments remain: Phase 2 webhooks/subscriptions/session-message sync; Phase 3 inbox/folders/thread/search; Phase 4 sending/MMS/scheduling/campaign workers and `.bat` tasks; Phase 5 compliance/auto-reply; Phase 6 contacts/sharing; Phase 7 notifications/downloads; Phase 8 dashboard/reports/final hardening. They are not presented as working features in this Phase 1 build. Confirm Phase 1 before proceeding to Phase 2.
