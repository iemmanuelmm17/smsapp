# Phase 4 · Outbound messaging

> **Acceptance status:** Implementation is integrated, but Phase 4 is not complete or production-ready. The native XAMPP test run, browser/worker acceptance, and staging-provider checks in [the test checklist](TESTING.md) are still required.

Phase 4 adds a protected compose/campaign page, scheduled outbox, consent records, per-account quiet hours, private image processing, and a CLI delivery worker. Unscheduled one-off SMS, Inbox replies, and attached MMS are claimed and sent synchronously during the browser request when their resolved send time is due; they do not depend on Task Scheduler. Future-dated sends, campaigns, and automatic replies remain queued for the CLI worker. Both paths retain sender ownership, active opt-out, quiet-hours, and claim safeguards.

## Provider API contract

Outbound writes were checked against the official NetSapiens v44.4 references before adding provider methods:

- [Start a new Message Session](https://docs.ns-api.com/v44.4/reference/startsession.md) — POST `/domains/{domain}/users/{user}/messages` with a message body starts a session and sends its first SMS/MMS.
- [Send a message (SMS)](https://docs.ns-api.com/v44.4/reference/sendmessagesms.md) — POST `/domains/{domain}/users/{user}/messagesessions/{messagesession}/messages`.
- [Send a message (Group SMS)](https://docs.ns-api.com/v44.4/reference/sendmessagegroupsms.md) — the documented `destination` can be an array of phone numbers.
- [Send a message (MMS)](https://docs.ns-api.com/v44.4/reference/sendmessagemms.md) — MMS uses `type`, `data` (base64), `mime-type`, and byte `size` fields. SMSApp omits the text `message` field from media-only MMS requests; text typed with an image is a separate, ordered SMS request.

The adapter uses only those documented writes. It does not create a fake provider session, invent an idempotency header, or log request/response bodies. A session-ID send is restricted to a cached conversation owned by the current user, and submitted recipients must match that session's cached participants. Provider send failures are logged as `message_send_failed` with a reference ID, HTTP status, generic adapter error code, and `media_kind`; the provider response body, payload, recipient, and image bytes are not logged. Correlate a controlled staging MMS rejection by reference ID before changing the request contract.

## Sender access, opt-out state, and quiet hours

- A Super Admin manually registers a provider-authorized sender number and assigns it to a linked NetSapiens user/domain. The number is usable only when its owner, domain, assignment, and signed-in user's link still match. SMSApp does not discover or provision provider numbers. A Super Admin can explicitly transfer a registered number to another linked identity after verifying provider authorization. The transfer removes previous local assignments and invalidates their queued sends at the sender check; already in-flight sends may still complete. The provider-side number must be moved separately.
- Consent evidence can be recorded per sender/recipient but is not required to queue one-off messages, Inbox replies, campaigns, or automatic replies. Campaign creation retains a separate authorization confirmation. Every campaign recipient is checked again immediately before its individual send; an active opt-out or revocation blocks that recipient.
- A group message is rejected as a whole if any listed recipient has an active opt-out. Recipients without a recorded opt-in are not blocked; the application does not silently send a partial group to a different audience.
- Consent and opt-out history is retained in `consent_log` and `opt_outs`; send eligibility checks the active opt-out state rather than requiring an opt-in record. A later opt-in record with fresh evidence clears a prior opt-out. Inbound STOP/START/HELP processing and scheduled automatic replies are implemented in [Phase 5](PHASE-5.md); both phases still require the native and staging acceptance checks in the test checklist.
- Quiet hours use an IANA timezone and support windows that cross midnight. Scheduled messages and campaigns are moved to the next allowed local end time at enqueue and rechecked by the worker, so changing a preference also affects already queued work.

## Images and message types

The browser displays an image preview and attempts client-side JPEG downscaling. The server independently verifies the file, accepts only JPEG/PNG/WebP, limits source uploads to 10 MiB and 16 million pixels, re-encodes to a JPEG no larger than 5 MB, and makes a private 320-pixel preview. Original, compressed, and preview files live beneath `storage/media/{owner-id}/`; the image preview route checks the signed-in owner. Enable PHP's GD extension for image upload/compression. One image is supported per message. An image-only submission sends one media-only MMS; if text is also entered, SMSApp sends the MMS first and the typed text as a separate SMS. A stored job dependency prevents a worker from claiming the SMS until the MMS has a terminal result. If MMS delivery is uncertain, the SMS remains queued for human review and is not sent out of order; a canceled MMS also cancels its dependent SMS. Partial or uncertain results are reported for review and provider POSTs are not automatically replayed. For qualifying inbound or outbound MMS messages from webhooks, provider history, or reconciliation, the image is best-effort copied from the configured HTTPS provider origin or an exact additional media hostname allow-listed in Super Admin settings, then exposed through the authenticated Inbox preview route. TLS verification stays enabled, redirects are disabled, and the provider Authorization header is never sent to an allow-listed cross-origin host; the provider-issued media URL is used as-is and must be directly accessible without app credentials. The provider URL is not stored as message/media metadata or rendered in the browser; a URL included in a webhook remains in the existing encrypted webhook-payload retention path. External-origin URLs, non-image responses, oversized payloads, and invalid image bytes are rejected. If no safe provider image is available, metadata alone never fabricates a preview. For outbound sends, the provider event is still correlated to the locally stored image when possible.

Compose supports SMS, MMS, group SMS, and group MMS. Campaigns send individual SMS/MMS requests rather than a provider group send so that each recipient has an independent opt-out check, throttle slot, and delivery outcome. Campaigns with both image and text also send separate MMS then SMS requests.

## Worker safety and delivery semantics

Run a bounded cycle using `cli/worker.php --once --max=50` for future-dated messages, campaigns, and automatic replies; it claims one row at a time in a SQLite transaction and writes a random claim token before making the provider call. Due-now one-off messages use the same guarded send path synchronously in the request instead of waiting for this cycle. For image-plus-text submissions, the separate SMS row is not claimable until its MMS dependency is terminal; an uncertain MMS therefore holds the SMS for manual review rather than allowing out-of-order delivery. Re-running a cycle does not re-send completed rows. Claims left behind for more than ten minutes become `failed` with `delivery_uncertain` and are never retried automatically. Each successful cycle prints and privately logs aggregate counts only; no phone numbers, message bodies, image data, or provider response bodies are included.

The NetSapiens send API documents no idempotency key. As a result, a network timeout, malformed success response, 5xx, or process interruption after a provider may have accepted the send cannot be made exactly-once by SMSApp. The worker sends a POST only once and records ambiguous outcomes as `failed` with `last_error_code=delivery_uncertain`; the UI requires a human to verify non-delivery before an explicit retry. It automatically retries explicit HTTP 429 rejections with bounded exponential delay (up to five attempts). Other definite 4xx responses are recorded as provider rejections. A `sent` status means the provider accepted the request, not that the carrier delivered it.

Campaign throttle is 1–60 recipients per minute, with at least one second between sends per campaign. Users can pause, resume, cancel, and inspect per-recipient results; resume is blocked while a send claim is still in flight. Scheduled one-off messages expire after their configured 24-hour lateness window. No recurring schedule rule is exposed in this phase.

## Windows Task Scheduler

1. Confirm `C:\xampp\php\php.exe` is the PHP CLI that has `pdo_sqlite`, `sodium`, `curl`, and `gd` enabled. The CLI and Apache must use the same PHP configuration and private application directory.
2. Update the tracked launcher if XAMPP PHP is installed elsewhere: `scripts\run-outbound-worker.bat` currently targets `C:\xampp\php\php.exe` and this project path is resolved relative to the script.
3. In **Task Scheduler**, create a task with a one-minute schedule trigger. Set **Start a program** to the full path `D:\www\smsapp\scripts\run-outbound-worker.bat` (adjust the deployment path) and **Start in** to the project root, e.g. `D:\www\smsapp`.
4. Configure **If the task is already running** → **Do not start a new instance**. Use a dedicated Windows identity with read/execute access to the code and modify access only to `config`, `data`, `logs`, and `storage`; do not grant write access to `public`.
5. Select **Run whether user is logged on or not** only if the task identity's permissions and stored credentials comply with local policy. Do not put provider secrets on the command line or in the `.bat` file.
6. Run the task manually and inspect the summary output plus the private application log. Confirm an empty queue exits successfully. Do not test sends to production/real recipients; use provider-approved staging numbers.

The PHP CLI equivalent from the project root is:

```bat
C:\xampp\php\php.exe cli\worker.php --once --max=50
```

The cycle is bounded and exits after at most 250 queued items. Task Scheduler invokes another cycle on the next trigger. If a task crashes while sending, the stale claim is marked uncertain instead of being resent; inspect the provider and recipient outcome before using the explicit retry control.
