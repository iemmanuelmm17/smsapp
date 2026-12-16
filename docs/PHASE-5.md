# Phase 5 · Inbound compliance and automatic replies

> **Acceptance status:** The implementation and automated regression coverage are integrated. Phase 5 is not production-ready until the native XAMPP suite and staging/manual checks in [the test checklist](TESTING.md) pass. Phase 4 remains subject to its own acceptance checks.

Phase 5 applies inbound SMS STOP/START/HELP commands and user-configured automatic reply rules. The webhook transaction persists the inbound message, updates sender/recipient consent when required, records one automation event per owner/message, and enqueues any response in `scheduled_messages`. It does **not** make provider send requests. Delivery is handled by the existing bounded CLI worker.

## Inbound keyword processing

Commands are case-insensitive and recognized as the first text token, so punctuation such as `STOP!` is accepted. STOP variants are `STOP`, `STOPALL`, `UNSUBSCRIBE`, `CANCEL`, `END`, and `QUIT`; START variants are `START` and `UNSTOP`; HELP variants are `HELP` and `INFO`. A phrase such as “please stop” is not treated as a command.

- **STOP:** record an inbound opt-out in `consent_log` and `opt_outs` for the exact local owner, sender number, and remote number. Cancel queued one-off messages, automatic replies, and campaign recipients for that same pair. Queue one transactional confirmation: “You have been unsubscribed and will receive no further messages. Reply START to resubscribe.”
- **START:** record a new inbound opt-in for that exact pair and queue: “You are subscribed again. Reply STOP to unsubscribe.” A delayed/out-of-order START cannot override a newer STOP; a later START can.
- **HELP:** use the highest-priority active matching HELP rule when one exists and the recipient has current recorded opt-in; otherwise queue the generic support response: “For assistance, contact the message sender. Reply STOP to unsubscribe.” HELP is treated as a direct, user-initiated support response, even for an opted-out recipient. Review local legal requirements and configure the provider-approved support wording before use.

The compliance confirmations are queued as immediate SMS work and bypass quiet hours. STOP/START state transitions are committed before the scheduled reply is written. If the sender is no longer assigned, the opt-out/opt-in state still updates, but the reply is suppressed. Existing queued and campaign work is also rechecked immediately before each provider write; a worker claim already in progress cannot be made exactly-once against the provider, whose API has no documented idempotency key.

## Rule editor and matching

Signed-in users manage their own rules on **Compose → Automatic reply rules**. Each rule is tied to an active sender number assigned to that user's linked NetSapiens identity. Keyword triggers are one per line; matching is case-insensitive substring matching against the inbound message body. STOP/START/HELP command classification takes precedence over custom rules.

Higher numeric `priority` runs first; ties use ascending rule ID. The first matching rule whose schedule is active is selected. An inactive higher-priority rule does not prevent a lower-priority active rule from matching. Custom replies (other than a direct HELP response) require a current opt-in and are suppressed for an opted-out recipient.

Rules support:

- **Date range:** local calendar dates in the rule's IANA timezone. The start date is inclusive and a date-only end date includes that entire local day. At least one boundary is required.
- **Weekly windows:** one daily interval per weekday in this editor, using Sunday = 0 in `auto_reply_windows`. Start is inclusive and end is exclusive. If end is earlier than start, the window crosses midnight into the next local day. Equal start/end represents a full day on that weekday. Optional local date bounds can further restrict a weekly rule.
- **Cooldown:** `cooldown_hours` is scoped by owner, sender, recipient, and rule. A queued, sent, definitely failed, or uncertain prior response consumes the cooldown; cancellation does not. A value of zero disables it.

Rule CRUD, windows, and pending-reply cancellation are owner-scoped. Deleting or disabling a rule cancels its queued replies. Rules and reply snapshots remain isolated if another owner uses the same trigger text.

## Idempotency and worker delivery

`auto_reply_events` has a unique `(owner_user_id, message_id)` key. Webhook payload deduplication remains in place, and the message-level key also protects against a repeated provider status snapshot that is not byte-identical to the original event. Compliance state, the event record, and a scheduled reply are written in the same database transaction. Reconciliation snapshots do not trigger new replies, which prevents historical imports from sending unsolicited messages.

Before a scheduled reply is delivered, `OutboundWorker` verifies the owner-scoped source message/event, that an ordinary auto-reply rule is still enabled for the sender, the currently assigned sender, current consent/opt-out state for ordinary rules, and the current compliance state for STOP/START confirmations. Checks run again immediately before the provider POST. Ordinary scheduled replies still obey quiet hours. All responses use the existing bounded worker, provider retry policy, and uncertain-delivery handling described in [Phase 4](PHASE-4.md); an ambiguous provider POST is not automatically replayed.

Run one bounded delivery cycle from the project root:

```bat
C:\xampp\php\php.exe cli\worker.php --once --max=50
```

The webhook handler does local persistence and queueing only. It never calls `sendMessage()` directly.

## Acceptance

Apply `007_phase5_compliance_autoreplies.sql`, run the automated harness in the target XAMPP CLI, and follow [Phase 5 manual acceptance](TESTING.md#phase-5-manual-xampp-and-staging-checks) using a staging provider account and approved test recipients. Do not treat synthetic consent records or this implementation as a substitute for legal review or provider compliance requirements.
