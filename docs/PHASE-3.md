# Phase 3 — Inbox, folders, search, and thread browsing

## Delivered scope

Phase 3 adds a tenant-scoped inbox on top of the existing `sessions_cache`, `messages`, `folders`, `session_folder`, and FTS5 schema. Its only migration adds local read-state metadata; it does not duplicate message or folder tables.

- `GET /app/inbox` renders a stable keyset-paginated inbox with one row per cached session. Sessions are ordered by latest timestamp, then session ID; pagination requests one extra row to determine whether another page exists.
- Inbox filters combine folder, FTS5 message search, read state, SMS/MMS type, and an optional assigned local sender number. Number filtering uses the cached session SMS number, or, if that is absent, the local endpoint of a cached inbound or outbound message. North American numbers match with or without the leading country code; the remote participant is not used as a local-number fallback. Inactive numbers remain filterable while assigned to the linked identity, and removed or mismatched assignments cannot be used as filters. Search tokens are quoted before building an FTS query, capped at eight terms, and must match the same cached message. Message search uses the existing `message_search` index over message text and sender/recipient numbers.
- Folder actions use the existing per-owner `session_folder` mapping. Delete moves a session into the local Deleted folder; Spam moves it into Spam; restore maps it back to Inbox. These actions do not delete the provider session or cached message history.
- Thread browsing shows cached messages chronologically and uses a timestamp/message-ID keyset for older pages. Each page has a local cap of 100 messages (50 by default); the user can return directly to the latest page.
- Mark read/unread stores an owner-scoped `sessions_cache.local_read_status` override, drives the unread indicator and filters, and leaves the provider's `last_status` intact. The next accepted provider session-status update clears the local override and becomes the displayed status.
- Keyboard shortcuts focus inbox conversations (`j`/`k` or up/down), focus search (`/`), and use the anchor's native Enter activation. Inputs, selects, and buttons are excluded from shortcut handling. Responsive folder navigation, filters, rows, and thread actions support narrow viewports.

`InboxService` owns the prepared, owner-scoped query/action logic. `InboxController` validates request inputs, requires an authenticated user, and issues redirects after POST actions. All inbox mutation routes remain behind the router's regular CSRF validation.

## Read/unread interoperability limit

The NetSapiens v44.4 Messages reference returns `messagesession-last-status` on session reads and documents `messagesession` events when a session changes or is marked read. Its listed session update operations cover participants and session name; the Messages endpoint catalog does not list a remote read/unread write. The UI therefore makes its local read/unread controls explicit: they override the displayed state without mutating the provider snapshot. The next accepted session-status event or reconciliation snapshot clears the override and refreshes provider status. No unsupported provider write is attempted.

## Thread-history limit

The inbox and thread view paginate every message row currently present in the local cache; there is no fixed 100-message *view* limit. Phase 2 reconciliation intentionally fetches at most 100 messages for each of up to 25 recent sessions by default (or 100 when selected in Inbox), so it does not guarantee a full historical import from NetSapiens. Events received after subscription continue to add/update cached rows. Historical backfill beyond that synchronization bound remains a future improvement.

## Schema change

`005_phase3_inbox.sql` adds `local_read_status` to `sessions_cache`. The provider `last_status` remains the authoritative synchronized snapshot; the local override persists until a newer accepted provider status snapshot is applied.

## Validation

The no-framework test suite now creates an isolated SQLite database and covers tied-timestamp session pagination, latest-session rows, FTS text/number queries and same-message term matching, combined folder/read/type filters, older-thread pagination and chronological output, local read/unread changes, folder move/restore, malformed cursors, and cross-owner action rejection.

Run from the repository root with the target XAMPP PHP runtime:

```bat
C:\xampp\php\php.exe tests\run.php
```

Follow the manual Phase 3 viewport, keyboard, folder, provider-status, and second-user checks in [TESTING.md](TESTING.md). Native PHP/XAMPP and live NetSapiens validation are still required before production use.
