# Test checklist

## Automated checks

Run from the repository root in the target XAMPP PHP CLI:

```bat
C:\xampp\php\php.exe tests\run.php
```

The no-framework harness verifies:

- [ ] all seven SQLite migrations apply on a fresh database, FTS5 triggers work, and an existing Phase-1/3 database upgrades by applying pending Phase 2–5 migrations;
- [ ] libsodium encryption round-trips, tampered ciphertext is rejected, and cached access/refresh tokens remain encrypted in SQLite;
- [ ] settings validation accepts a valid HTTPS callback base URL/timezone, rejects an insecure public callback URL, and blank secret inputs preserve saved secrets;
- [ ] SQLite request pacing reserves a shared outbound API slot, the router captures named path parameters, and `/smsapp` URL generation/request-path normalization works;
- [ ] Argon2id hashes verify and do not verify for a different password;
- [ ] the login throttle locks after repeated failures and can be cleared;
- [ ] API-key checks call GET `/version` and GET `/apikeys/~` with bearer auth; OAuth password and refresh payloads follow the v44.4 schema;
- [ ] the adapter calls subscription list/create/read/update/delete and the documented per-user session/message read endpoints;
- [ ] only the explicit webhook route bypasses CSRF; browser POST routes remain CSRF-protected;
- [ ] secret-path ingress requires the matching `X-Correlation-ID`, stores the event payload encrypted, deduplicates exact retries, and does not create duplicate message rows;
- [ ] message status changes update an existing message, session read/unread changes persist, and remote session deletion is tracked without erasing cached history;
- [ ] subscriptions are created with exact user/domain scope, verified against the provider callback, updated, and deleted;
- [ ] manual reconciliation fetches provider sessions/messages and repairs a cache entry missing from webhook delivery;
- [ ] Phase 3 inbox queries keyset-page stable latest-session rows, apply tenant-scoped FTS/read/type filters, move/restore folder mappings, paginate complete cached threads, and reject malformed cursors or cross-owner actions;
- [ ] the v44.4 adapter uses the documented new-session, existing-session, SMS, group-SMS, and MMS POST operations, and never automatically replays ambiguous send POSTs;
- [ ] sender-number assignment, consent evidence, opt-out precedence, group-recipient all-or-nothing gates, schedule bounds, and overnight quiet-hour conversion are enforced;
- [ ] inbound STOP/START/HELP handling is idempotent per owner/message, updates consent before queueing a response, isolates sender/owner rules, rolls back message/consent changes if reply enqueueing fails, and never calls the provider in the webhook; auto-reply priority, date-range edges, weekly/overnight windows, timezones, cooldowns, and send-time opt-out blocking are covered;
- [ ] outbound queue claims are idempotent across worker cycles, safe HTTP 429 responses are bounded-retried, ambiguous outcomes are marked uncertain, campaigns throttle/pause/resume, and recipient consent is rechecked before each send;
- [ ] outbound sender assignments and Inbox reply sessions stay owner/domain-scoped, full participant sets cannot be altered, timezone preferences reject non-IANA values, and larger recipient/body form fields are not silently truncated;
- [ ] private JPEG/PNG/WebP uploads are verified and re-encoded, previews are owner-scoped, attached media survives cleanup while referenced, and MMS payload bytes, MIME type, base64 data, and size match the private compressed file.

Native PHP execution is required for final acceptance. Static syntax parsing, PHP-WASM runs (which may need non-production compatibility shims), and SQLite migration application are useful checks but do not validate native sodium/Argon2id behavior or replace running `tests/run.php` in the target XAMPP PHP runtime.

## Phase 1 manual XAMPP checks

- [ ] Open `/smsapp/install` on the subdirectory deployment (or `/install` at a dedicated site root). Create a Super Admin; confirm `config/install.lock` is created and the installer cannot create a second admin.
- [ ] Inspect only the private directory on the server: `config/settings.enc` is ciphertext, `config/master.key` is exactly 32 random bytes, `data/app.sqlite` is outside `public/` and inaccessible through the configured URL mapping, and runtime files are not committed.
- [ ] Try missing/wrong/disabled-user credentials. Confirm the browser gets the same generic failure, login attempts are rate limited, and no credential appears in `logs/app.log`.
- [ ] Confirm successful login regenerates the session ID; inspect cookie flags (HttpOnly, SameSite=Strict, Secure under HTTPS); idle timeout and logout invalidate the session.
- [ ] Submit each browser POST form without a CSRF token and with an invalid token. Confirm every request is rejected and no setting/user change occurs.
- [ ] Sign in as `user` and `admin`; confirm `/admin/config` and `/admin/users` return a generic 403. Sign in as `super_admin`; confirm both pages work.
- [ ] Create an account, link it to a NetSapiens user/domain identity, disable it, reset its password, and verify old sessions are invalidated. Confirm the last active Super Admin cannot be disabled.
- [ ] Save provider settings with an API key and with OAuth credentials. Reload the page: secret inputs are blank, the mask is visible, and no secret is returned in the HTML.
- [ ] Inspect `audit_log`: field names/actor/timestamp exist for changes; secrets and submitted values do not.
- [ ] Request `/config/master.key`, `/data/app.sqlite`, `/logs/app.log`, `/storage/`, and a `.sqlite`, `.ini`, `.log`, or `.bat` path. Confirm a generic 403/404 reference page, with no file contents or server signature.
- [ ] Check response headers for CSP, `nosniff`, frame protections, Referrer-Policy, Permissions-Policy, and absence of X-Powered-By.
- [ ] With a valid API key, run **Test token** and **Test API connection**. Verify the API key test uses GET `/apikeys/~`, the connection test uses GET `/version`, TLS verification is on, and the UI reveals neither the API hostname nor credentials.
- [ ] With OAuth, run both tests and confirm POST `/tokens` password grant and refresh grant are accepted. Force one 401, one 429, and one transient 5xx in a test environment; verify a single refresh and bounded retries/backoff.
- [ ] Configure an unreachable host and confirm the user sees generic text plus a reference ID; no stack trace, URL credentials, upstream response body, PHP version, OS, or paths are returned.

## Phase 2 manual XAMPP checks

Use a test NetSapiens account and an HTTPS callback reachable from the provider cluster. Do not use production messaging numbers for synthetic events.

- [ ] Set **Canonical public app URL** to the complete HTTPS install URL, including `/smsapp` for the subdirectory deployment. Try `http://`, a URL with credentials, and query/fragment values; confirm they are rejected.
- [ ] Confirm the deployed app applies `004_phase2_webhooks.sql` before handling requests and preserves the Phase 1 data. Back up the private database, `config/settings.enc`, and `config/master.key` first.
- [ ] Link a test local user to one provider user/domain. Create both **Message events** and **Session events** subscriptions. In NetSapiens, verify the post URL contains the `/smsapp/webhooks/` path, filters match only the linked user/domain, and the returned subscription ID appears in the UI.
- [ ] Use **Verify** and confirm model, scope, callback match, remote status, post/error counters, and last-verified time update. Change the preferred server and update; then delete a subscription and confirm it is removed remotely and locally.
- [ ] Send representative inbound SMS and MMS event arrays. Confirm one cached message per provider message ID, message text/status and media type/size are recorded, and a repeated event does not duplicate the message. Send a later status update for the same ID and confirm the existing row changes without losing text/media metadata.
- [ ] Send session events with read, unread, and remove/delete state. Confirm `last_status` changes, a remote removal is hidden from the recent-session list without erasing cached messages, and a later provider snapshot can restore it.
- [ ] POST with a wrong path secret, missing `X-Correlation-ID`, or a mismatched subscription ID. Confirm generic rejection. Confirm valid JSON-array delivery gets a 202 response; invalid content type/JSON, more than 100 events, or a body over 1 MiB is rejected.
- [ ] Confirm normal browser POSTs still fail without CSRF. Confirm webhook requests are accepted only when both the random path secret and matching provider correlation ID are correct.
- [ ] Run **Reconcile recent messages** after intentionally missing a test webhook. Confirm recent provider sessions/messages appear, repeated reconcile is safe, per-session provider failures are counted generically, and work is bounded to 25 sessions/100 messages each.
- [ ] Review permissions and retention for Apache access logs: full request paths may include the callback secret. Restrict log access, shorten retention, and exclude or mask webhook path logging where feasible. Confirm application logs never contain the path secret, callback URL, or message payload.
- [ ] Repeat the check with a second local account. Confirm it cannot view or manage another account's subscriptions, sessions, or messages.

## Phase 3 manual XAMPP checks

Perform these checks using at least two linked test users and a staging NetSapiens account. Back up the private database and encrypted config before applying updates. For the `/smsapp` mount, keep the install URL and provider callback on the configured canonical HTTPS origin.

- [ ] Confirm `005_phase3_inbox.sql` is applied without disturbing Phase 1/2 data, then sign in as each user and confirm the Inbox, Spam, and Deleted system folders exist for that account. Sessions without a folder mapping appear in Inbox; a mapping for one user does not change the other user's view.
- [ ] Populate more than 50 cached sessions, including tied timestamps. Verify each conversation appears once, one row represents the session's latest cached message only, **Older conversations** does not duplicate or skip rows, and the sort remains latest timestamp then stable session ID.
- [ ] Search for words in message text and sender/recipient numbers. Confirm all entered terms must match one message, search is restricted to the signed-in owner's sessions, and search combines correctly with read-state and SMS/MMS filters. Try punctuation-only input and clear filters.
- [ ] Move a test conversation to **Spam**, then restore it; move another to **Deleted**, then restore it. Confirm these are folder-map changes (not provider deletion), the cached thread remains intact, and other local users cannot act on the session.
- [ ] Open a thread with more than 50 cached messages. Confirm the newest page is ordered oldest-to-newest, **Older messages** loads the next keyset page without duplicates, and **Latest messages** returns to the newest page. Reconciliation currently fetches at most 100 messages per session, so use seeded cache rows to test a thread beyond that provider-sync bound.
- [ ] Mark a conversation read and unread; verify its indicator, filters, and session row update. Confirm incoming `messagesession` read/unread events and reconciliation snapshots update the cached provider status. The v44.4 reference exposes read/unread status in session reads/events but no confirmed remote read-state write operation: app-side buttons update the local cache only, and a later provider snapshot may replace that local choice.
- [ ] Navigate without a mouse: press `/` to focus search, use `j`/`k` or the arrow keys to focus conversations, and press Enter to open one. Confirm these shortcuts do not intercept typing in inputs/selects or activation buttons.
- [ ] Check at desktop, tablet, and a 360–390 px mobile viewport. Confirm the folder links wrap, filters and actions remain usable, thread content wraps, focus indicators are visible, and there is no horizontal page overflow.
- [ ] Repeat cross-user checks: a second account must not discover, search, read, move, or restore another owner's session/thread even when a session ID is supplied directly.

## Phase 4 manual XAMPP checks

Use only a staging NetSapiens account and provider-approved test destinations. Get permission for every test recipient; never use production customer numbers or live campaign lists. Back up `data/app.sqlite`, `config/settings.enc`, and `config/master.key` before deployment.

- [ ] Apply migration `006_phase4_outbound.sql` through the app/CLI migration runner and confirm earlier users, subscriptions, inbox rows, and FTS indexes remain intact. Enable PHP GD in both Apache and CLI for image uploads.
- [ ] As Super Admin, link a test account, register a provider-authorized number for its exact NetSapiens user/domain, and assign it. Sign in as that user and confirm only the assigned active number is selectable. Try another user's sender number, a deactivated number, and a number with mismatched domain/owner; confirm every send is blocked.
- [ ] Record opt-in evidence for two staging recipients under the selected sender. Try to queue a message with no consent record, a revoked recipient, and an opted-out recipient; verify it is rejected. Record an opt-out after queueing but before worker execution and confirm the worker blocks it without a provider call. Record later opt-in evidence and verify it re-enables only that sender/recipient pair.
- [ ] Send a single SMS, a single MMS, a group SMS, and a group MMS to provider-approved staging handsets with current consent. Reply from an Inbox thread; confirm the cached session is owner-scoped and its complete participant set cannot be changed. Verify provider sends use the documented start-session or messagesession endpoint and that accepted messages appear on provider/webhook sync.
- [ ] Upload JPEG, PNG, and WebP test images with and without transparency. Confirm browser preview/client downscaling, server JPEG re-encoding, MMS type/base64/mime/byte-size, and the 10 MiB / pixel / compressed-size bounds. Confirm `/app/media/{id}/preview` requires authentication and owner scope, while direct `storage/media` access is denied. Try renamed non-image, oversized, malformed, and multi-attachment requests; each invalid request should be rejected, no file should become web-accessible, and a malformed multi-file field must not silently queue a text-only message.
- [ ] Schedule one message during daytime and another during a quiet window spanning midnight in `Asia/Manila`. Run `C:\xampp\php\php.exe cli\worker.php --once`; verify the daytime message sends, the quiet-hours message is deferred until the next local allowed time, and a changed quiet-hours preference is rechecked for queued work.
- [ ] Create a campaign with current consent for each recipient and the permission confirmation. Verify one recipient is processed per throttle interval, progress is visible, and pause stops subsequent sends. Resume and cancel; confirm cancelled recipients are not sent. Revoke/opt out one recipient while a campaign is queued and confirm only that recipient is blocked.
- [ ] In a provider test environment, return HTTP 429 and confirm bounded retry/backoff. Simulate a timeout, malformed success, process termination, or 5xx; verify the row is `failed` with `last_error_code=delivery_uncertain`, no automatic resend occurs, and the UI requires explicit confirmation before retry. Inspect provider records before selecting retry.
- [ ] Confirm a failed definite 4xx does not retry, the worker cycle respects `--max`, repeats are safe, and `sent` means provider accepted (not carrier-delivered). Ensure neither application logs nor CLI output include message bodies, consent notes, full phone lists, image bytes, credentials, or provider response bodies.
- [ ] Configure Windows Task Scheduler using [Phase 4 worker instructions](PHASE-4.md). Use a one-minute trigger, the tracked `scripts\run-outbound-worker.bat`, a least-privilege task identity, and **Do not start a new instance**. Confirm task history and private logs show successful empty and non-empty cycles.
- [ ] Repeat sender, consent, campaign, media-preview, schedule, and outbox checks with two local accounts. Neither account may see, change, preview, cancel, or retry the other's messages/campaigns/media.

## Phase 5 manual XAMPP and staging checks

Use only a staging NetSapiens account and provider-approved test destinations. Review local legal/compliance requirements before enabling automated messaging. Back up the private SQLite database and encrypted configuration before applying the new migration.

- [ ] Apply `007_phase5_compliance_autoreplies.sql` and confirm prior webhook, inbox, consent, campaign, and scheduled-message data remain intact. Confirm the new per-message idempotency index and foreign keys pass `PRAGMA foreign_key_check`.
- [ ] As two different local owners, create rules for different assigned sender numbers. Confirm a user cannot list, edit, delete, or execute another owner's rule and a trigger configured for one sender never matches traffic for a different sender.
- [ ] Create higher/lower priority rules that both match. Confirm the highest active numeric priority wins; when that rule is outside its date or weekly window, the next active matching rule is selected.
- [ ] In the rule editor, try a date-only range across `Asia/Manila` midnight and verify the start date is inclusive and the end date includes the full local calendar day. Try a non-IANA timezone such as `EST`; it must be rejected.
- [ ] Add a weekly Monday 22:00–02:00 window. Test Monday 21:59, Monday 22:00, Tuesday 01:59, and Tuesday 02:00 in the selected timezone. Confirm the overnight interval uses Monday's configured window, the start is inclusive, and the end is exclusive, including around a DST transition for a timezone that observes DST.
- [ ] Send case-insensitive inbound `STOP`, `STOPALL`, `UNSUBSCRIBE`, `CANCEL`, `END`, or `QUIT`. Confirm the sender/recipient opt-out state and consent log update before any reply is queued, existing queued one-off/campaign sends are blocked, and one STOP confirmation is queued. Repeat the identical provider event and a status update for the same message; no second event or reply may be created.
- [ ] Send inbound `START`/`UNSTOP` after an opt-out. Confirm only that owner/sender/recipient pair is re-enabled, a START acknowledgement is queued, and a later STOP takes precedence. Send `HELP` with no custom HELP rule and with an active custom HELP rule; confirm a single bounded-worker response is queued in each case.
- [ ] Create a matching auto-reply rule, queue a reply, then opt the recipient out before the worker runs. Run `C:\xampp\php\php.exe cli\worker.php --once --max=50`; confirm no provider request occurs and the queue/event records a blocked outcome. Repeat for a campaign recipient and a manually scheduled outbound message.
- [ ] Trigger the same keyword repeatedly for one recipient inside and outside the configured cooldown. Confirm cooldown is isolated per rule, sender, recipient, and owner; a queued, sent, definite-failed, or uncertain earlier reply observes the documented cooldown, while a different recipient or sender does not.
- [ ] Confirm STOP/START/HELP responses bypass quiet hours only as direct compliance/support replies; ordinary custom rule replies still honor quiet hours and current consent. Review worker logs: no message bodies or full phone lists should be written.
- [ ] Re-run owner/sender checks with two local accounts and provider scopes. No cross-owner message or mismatched domain/user event may create an opt-out, consent entry, rule match, or scheduled reply.

Phase 5 code is integrated but is not marked production-ready until the native XAMPP suite and applicable staging/manual checks above pass.

## Later-phase acceptance checks

These are not implemented in this build:

- [ ] Phase 6: NetSapiens personal/shared contact CRUD, cache sync, imports/exports, duplicate merge, group membership, and app-level read/edit sharing.
- [ ] Phase 7: queued SMTP notifications with seven chronological messages (new + six previous), group participants, media/secure links, retry, conversation text/CSV/PDF and bulk ZIP downloads.
- [ ] Phase 8: dashboard counts, delivery and usage reports/exports, webhook health, final access-control review, security headers, retention/purge/backup tests.
