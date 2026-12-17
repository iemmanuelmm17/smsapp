# Phase 2 — Webhooks, subscriptions, and session/message synchronization

## Delivered scope

Phase 2 turns on the existing session, message, webhook-event, and subscription schema. It adds provider operations for subscription CRUD and user-scoped session/message reads, a high-entropy secret-path webhook ingress, a subscription manager, and a manual reconciliation action. The synchronized cache is now browsed through the Phase 3 inbox.

This is not the full inbox or outbound messenger. It does not send SMS/MMS, download media bytes, implement folders/search, or run an independent queue worker; those remain later phases.

## Subscription setup

1. In **Configuration**, save the canonical public app URL using HTTPS. For a subdirectory install include the mount path, such as `https://sms.example.com/smsapp`; omit a trailing slash, query, and fragment.
2. Sign in as a linked user and open **Messages**. Create one `message` subscription for inbound/outbound SMS/MMS message/status events and one `messagesession` subscription for session state/read/unread/delete changes.
3. The app sends the provider an exact `domain` and `user` filter from that account's `user_ns_links` record. Wildcard subscriptions are not created.
4. Use **Verify** to fetch the remote record and compare its callback URL and scope with the locally stored values. The UI also shows provider status/counters. **Update subscription** updates the preferred server and refreshes the callback if the canonical public URL changed. **Delete subscription** deletes the remote subscription and local secret.

For OAuth-backed subscriptions, the app requests a one-year subscription expiry instead of allowing NetSapiens to tie it to the short-lived access token. There is no automatic renewal yet; monitor the displayed expiration and verify/update the subscription before it expires.

The event API checks its model tables periodically; delivery may lag a change by several seconds. A successful create is not proof of delivery—verify it and perform the XAMPP checks below.

## Webhook ingress and processing

- Callback URLs use `/webhooks/{64-hex-character-random-secret}` and are built from the configured public URL. The raw secret is never rendered in the UI or stored in plaintext: its lookup hash and encrypted secret/callback URL are stored in `ns_subscriptions`.
- The handler also requires `X-Correlation-ID` to match the remote subscription ID. It accepts a JSON array with at most 100 objects and a 1 MiB request-body limit.
- Only the dedicated `Router::postWebhook()` route bypasses CSRF. All browser POST routes continue to require CSRF.
- Webhook payloads are encrypted before insertion into `webhook_events`; identical event payloads are ignored, and each provider message ID maps to one local message row. The event is processed inline after it is persisted. A failed event is retained with a generic internal error code; reconciliation is the recovery path.
- Events are checked against the subscription owner and the owner's current NetSapiens user/domain link. Invalid or out-of-scope events do not update another user's cache.
- Message rows capture SMS/MMS text, type, sender/recipient metadata, status, and media type/size. The raw webhook is encrypted, while searchable message-cache data and FTS indexes remain in the private SQLite database. Media bytes/links are not downloaded in this phase.
- Session read/unread state is stored in `sessions_cache.last_status`. A provider delete/remove event sets `remote_deleted_at` without erasing the user's cached history. A later provider snapshot can restore the session.

The secret is part of the callback URL path, so a web-server access log that records full request paths can contain it. Restrict access to Apache/PHP logs, use short retention, and consider excluding the webhook path from request-target logging. Do not expose access logs or callback URLs to users.

## Reconciliation limits

**Reconcile recent messages** first processes queued events and then pulls up to 25 recent sessions by default (or 100 when selected in Inbox) and 100 messages per session using the linked provider identity. It upserts into the same tenant-scoped cache and is safe to repeat. Provider-media imports are separately capped at three image attempts per reconciliation/history batch; a message outside those fetched pages or after that cap keeps a null import-attempt row until a later provider history page includes it. Reconciliation is deliberately bounded and is not a complete history import; Phase 3 adds keyset pagination over cached inbox/thread rows, but it does not expand the provider backfill limit. Automatic scheduled reconciliation and reporting remain future work. The NetSapiens API rate limiter still applies.

## Data and deployment notes

- `004_phase2_webhooks.sql` adds subscription ownership, callback credential storage, provider health counters, event ownership/processing metadata, remote session deletion time, and message status-update time.
- Installed apps apply unapplied migrations before dispatching routes. Back up the private database and encrypted configuration together before deployment.
- Keep `config/master.key`, `config/settings.enc`, `data/app.sqlite`, and logs outside the public URL mapping. The callback endpoint is intentionally public but protected by its random path secret and matching correlation header.
- The feature needs an externally reachable HTTPS URL with a certificate trusted by the provider. A local-only XAMPP URL or plain HTTP callback is not sufficient for production subscriptions.

## Validation

Automated coverage is in `tests/run.php`: fresh and Phase-1-upgrade migration paths, API routes, CSRF/webhook route separation, correlation checks, payload encryption, duplicate event handling, message status updates, session read/unread/delete events, subscription create/verify/update/delete, and reconciliation.

Run the suite from the repository root in the target XAMPP PHP CLI:

```bat
C:\xampp\php\php.exe tests\run.php
```

Then follow the Phase 2 manual checks in [TESTING.md](TESTING.md). A live NetSapiens tenant and Apache/PHP deployment are required to validate end-to-end provider delivery; no live provider traffic is generated by the automated tests.
