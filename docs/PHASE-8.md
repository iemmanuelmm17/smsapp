# Phase 8 — Operations, reporting, retention, and recovery

Phase 8 implementation is integrated; native XAMPP and applicable staging/manual acceptance are still required. The PHP-WASM compatibility result below is not native XAMPP, cryptographic, or staging acceptance.

## Dashboard and reports

- `/app` shows counts scoped to the authenticated owner: active conversations, local unread count, cached inbound/outbound messages over a rolling 30 days, pending scheduled/campaign sends, active/paused campaigns, personal/app-owned contacts, and queued email notifications.
- `/app/reports` provides UTC 7-, 30-, and 90-day message, delivery-queue, and usage totals. The queue-state counts link to paginated, owner-scoped current-item details filtered by the same status and creation window, including recipient numbers, attempts, and error codes, but not message bodies. Detail timestamps and the window boundaries display in the user’s configured timezone using a 12-hour clock (UTC if the profile timezone is invalid); the window and daily groupings still use UTC calendar days, and the end boundary is exclusive. These are current queue records, not a historical record of every status transition. `/app/reports.csv` exports message groups, queue-state totals, and usage counts. It contains aggregate data only; it does not include message bodies, phone numbers, email addresses, attachment paths, or filenames. Current cached provider message status is not proof of carrier delivery and is not provider billing data.
- `/admin/operations` and `/admin/reports.csv` require `super_admin`. They show global operational counts, webhook queue/terminal health, oldest queued/processing timestamps, safe subscription status/counters/expiry, uncertain outbound totals, tenant totals (up to 200 accounts), and daily aggregate message rows. The global CSV also includes delivery-state and usage aggregates plus tenant-usage rows. Payloads, callback URLs/secrets, provider/SMTP credentials, message text, recipient numbers, and media paths are deliberately excluded.
- CSV formula-leading cells are prefixed to remain inert in spreadsheet clients. The global report includes usernames and tenant aggregate counts, so treat the export as Super Admin data.

## Webhook health

Migration `010_phase8_operations.sql` adds `webhook_events.payload_purged_at` and a retention index. Health summaries count event states and subscription verification/reconciliation state; they never read or decrypt webhook payload content.

## Access control and response headers

Report pages use the current authenticated owner ID for every owner query/export. Global dashboard and export methods call `Auth::requireRole('super_admin')`; the report IDs cannot be selected from query parameters. Browser report routes are GET-only. Application headers are centralized in `app/Http/SecurityHeaders.php`, while `public/.htaccess` applies equivalent Apache headers for static/error responses. HSTS is emitted only on HTTPS; configure a valid certificate before enabling public HTTPS/HSTS deployment.

## Retention and maintenance

`cli/maintenance.php` is a **dry-run by default**. Review the counts before running `--apply`:

```bat
C:\xampp\php\php.exe cli\maintenance.php
C:\xampp\php\php.exe cli\maintenance.php --apply
```

The bounded transaction:

- clears ciphertext only from terminal (`processed`, `failed`, `ignored`) webhook events older than 90 days and marks `payload_purged_at`; event IDs, status, timestamps, and deduplication hashes remain;
- deletes consent rows only after their own `retained_until` timestamp (the current outbound policy records a five-year retention window);
- deletes login-throttle and API-rate-limit artifacts older than 90 days.

It does not purge messages, media, subscription state, delivery history, audit logs, or non-terminal webhook payloads. The apply CLI checkpoints/truncates SQLite WAL after a successful transaction and logs counts only. `Connection::open()` enables `PRAGMA secure_delete = ON`; actual storage-device erasure remains dependent on SQLite/WAL/filesystem/storage behavior and existing backups. Review local legal, contractual, and provider retention requirements before scheduling deletion.

## Encrypted backup and recovery

Backups are written as authenticated `.sbak` files under private `storage/backups/`. The CLI does not apply pending migrations before taking the snapshot, which allows a pre-upgrade snapshot. The package contains a consistent SQLite `VACUUM INTO` snapshot, encrypted application settings, and the app master key; the complete package is encrypted with a separate random 32-byte key created by the CLI key generator. The backup key must be stored outside the app/document root and separately from the encrypted backup. Keep an access-controlled/offline recovery copy.

Create the external key once (parent directory must already exist), then set `SMSAPP_BACKUP_KEY_FILE` for the XAMPP CLI/Task Scheduler identity:

```bat
C:\xampp\php\php.exe cli\backup-keygen.php --output=D:\smsapp-private\backup.key
set SMSAPP_BACKUP_KEY_FILE=D:\smsapp-private\backup.key
C:\xampp\php\php.exe cli\backup.php
C:\xampp\php\php.exe cli\backup.php --verify=smsapp-backup-<timestamp>-<id>.sbak
```

Verification authenticates each encrypted chunk, validates bundle membership/checksums, decrypts and validates settings, checks SQLite integrity and foreign keys, and reports the migration count. Tampering, a wrong key, truncation, unexpected entries, invalid settings, and corrupt SQLite fail closed. The file is a private SMSApp format—not a ZIP or raw SQLite file. Transient plaintext database/package files are created with restrictive permissions in private storage and removed after the operation; preserve adequate free space and restrict ACLs on all private directories.

A restore does not overwrite the live application. It extracts a verified set into a new private directory outside the app root; the output includes `app.sqlite`, `settings.enc`, `master.key`, and `manifest.json`:

```bat
C:\xampp\php\php.exe cli\backup.php --restore=smsapp-backup-<timestamp>-<id>.sbak --output-dir=D:\smsapp-restore\recovery-test
```

For an actual recovery, stop Apache and all worker/scheduled tasks, preserve the current files, copy the three files from the *same* restore set to `data/app.sqlite`, `config/settings.enc`, and `config/master.key`, restore restrictive NTFS ACLs, then restart and verify sign-in/provider configuration before resuming tasks. The restored directory must never be served by Apache. Practice this procedure on a staging copy and keep backups/offline keys outside the web host.

Scheduled launcher scripts:

- `scripts/run-backup.bat` runs encrypted backup creation and requires `SMSAPP_BACKUP_KEY_FILE`.
- `scripts/run-maintenance-apply.bat` runs explicit destructive cleanup; use the dry-run CLI first and review counts/policy.

Use a least-privilege task identity, no overlapping instances, private logs, a known backup cadence, tested off-host copies, and a documented retention schedule. The batch wrappers return a nonzero exit when the configured PHP executable is missing, but do not replace NTFS ACLs or key-custody controls.

## Automated compatibility coverage and acceptance boundary

After the expanded owner/admin CSV and outbound MMS association assertions, PHP-WASM 8.5.13 completed `tests/run.php` on 2026-12-15 with **49 passed, 0 failed**. The run used temporary OpenSSL-backed substitutes for libsodium secretbox and a bcrypt fallback for the Argon2id constant, plus a test-only bootstrap-gate bypass; the bootstrap was restored and the shim removed. This exercised reporting/ownership, owner and Super Admin delivery/usage/tenant CSV rows, access checks, owner-scoped scheduled/campaign/webhook media correlation, retention boundaries/rollback, SQLite settings, encrypted backup verification/tamper rejection, and restore extraction in the compatibility runtime. It is not validation of native Sodium, Argon2id, XAMPP permissions, SMTP/TLS, or production security.

Native XAMPP `tests/run.php`, real SMTP/TLS checks, staging/manual acceptance, and a real restore drill remain pending; record those separately from PHP-WASM compatibility results. See [`docs/TESTING.md`](TESTING.md#phase-8-manual-xampp-backup-and-staging-acceptance-checks).
