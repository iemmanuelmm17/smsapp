# Test checklist

## Phase 1 automated checks

Run from the repository root in the XAMPP PHP CLI:

```bat
C:\xampp\php\php.exe tests\run.php
```

The no-framework harness verifies:

- [ ] all three SQLite migrations apply, FTS5 tables/triggers work, and a message can be found by full-text phrase;
- [ ] libsodium encryption round-trips, tampered ciphertext is rejected, and cached access/refresh tokens remain encrypted in SQLite;
- [ ] settings validation accepts a valid URL/timezone and blank secret inputs preserve saved secrets;
- [ ] SQLite request pacing reserves a shared outbound API slot, the router captures named path parameters, and `/smsapp` URL generation/request-path normalization works;
- [ ] Argon2id hashes verify and do not verify for a different password;
- [ ] the login throttle locks after repeated failures and can be cleared;
- [ ] API-key tests call GET `/version` and GET `/apikeys/~` with bearer auth;
- [ ] OAuth password and refresh payloads contain only the fields documented in NetSapiens v44.4.

## Phase 1 manual XAMPP checks

- [ ] Open `/smsapp/install` on the subdirectory deployment (or `/install` at a dedicated site root). Create a Super Admin; confirm `config/install.lock` is created and the installer cannot create a second admin.
- [ ] Inspect only the private directory on the server: `config/settings.enc` is ciphertext, `config/master.key` is exactly 32 random bytes, `data/app.sqlite` is outside `public/` and inaccessible through the configured URL mapping, and runtime files are not committed.
- [ ] Try missing/wrong/disabled-user credentials. Confirm the browser gets the same generic failure, login attempts are rate limited, and no credential appears in `logs/app.log`.
- [ ] Confirm successful login regenerates the session ID; inspect cookie flags (HttpOnly, SameSite=Strict, Secure under HTTPS); idle timeout and logout invalidate the session.
- [ ] Submit each POST form without a CSRF token and with an invalid token. Confirm every request is rejected and no setting/user change occurs.
- [ ] Sign in as `user` and `admin`; confirm `/admin/config` and `/admin/users` return a generic 403. Sign in as `super_admin`; confirm both pages work.
- [ ] Create an account, link it to `netsapiens-user@example.invalid`, disable it, reset its password, and verify old sessions are invalidated. Confirm the last active Super Admin cannot be disabled.
- [ ] Save provider settings with an API key and with OAuth credentials. Reload the page: secret inputs are blank, the mask is visible, and no secret is returned in the HTML.
- [ ] Inspect `audit_log`: field names/actor/timestamp exist for changes; secrets and submitted values do not.
- [ ] Request `/config/master.key`, `/data/app.sqlite`, `/logs/app.log`, `/storage/`, and a `.sqlite`, `.ini`, `.log`, or `.bat` path. Confirm a generic 403/404 reference page, with no file contents or server signature.
- [ ] Check response headers for CSP, `nosniff`, frame protections, Referrer-Policy, Permissions-Policy, and absence of X-Powered-By.
- [ ] With a valid API key, run **Test token** and **Test API connection**. Verify the API key test uses GET `/apikeys/~`, the connection test uses GET `/version`, TLS verification is on, and the UI reveals neither the API hostname nor credentials.
- [ ] With OAuth, run both tests and confirm POST `/tokens` password grant and refresh grant are accepted. Force one 401, one 429, and one transient 5xx in a test environment; verify a single refresh and bounded retries/backoff.
- [ ] Configure an unreachable host and confirm the user sees generic text plus a reference ID; no stack trace, URL credentials, upstream response body, PHP version, OS, or paths are returned.

## Cross-phase end-to-end checklist (not runnable in Phase 1)

These are acceptance checks for the later increments; they are deliberately not marked complete in this build.

- [ ] Phase 2: inbound SMS and MMS message webhooks, message status update/dedupe, session-change/read/unread/delete events, subscription create/verify/update/delete, safe secret-path webhook ingress, and missed-webhook reconcile.
- [ ] Phase 3: keyset inbox pagination, latest-message-only rows, folder restore/delete, search filters/FTS, thread view, read/unread sync, and keyboard/mobile behavior.
- [ ] Phase 4: outbound SMS, MMS and group messaging; image preview/compression; schedule and quiet-hour deferral; campaign consent gate, per-recipient opt-out gate, throttling/retry/pause/resume; worker `.bat` and Task Scheduler idempotence.
- [ ] Phase 5: STOP/START/HELP keyword handling, opt-out storage per sender/remote pair, consent retention, local timezone quiet hours, priority auto-reply windows including overnight ranges and cooldown.
- [ ] Phase 6: NetSapiens personal/shared contact CRUD, cache sync, imports/exports, duplicate merge, group membership, and app-level read/edit sharing.
- [ ] Phase 7: queued SMTP notifications with seven chronological messages (new + six previous), group participants, media/secure links, retry, conversation text/CSV/PDF and bulk ZIP downloads.
- [ ] Phase 8: dashboard counts, delivery and usage reports/exports, webhook health, final access-control review, security headers and retention/purge/backup tests.
