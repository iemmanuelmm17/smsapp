# Shared sync: evidence before reconciliation

Shared sync and the shared writer remain disconnected from live traffic. This is an investigation checklist, **not** a migration or normalization procedure. Preserve legacy rows and the original provider evidence; do not swap addresses, infer missing values, convert timestamps, or populate the shared archive based on aggregate counts. A few examples cannot establish how all historical records were produced.

## What the current application actually does

`WebhookEventProcessor::applyMessageSnapshot()` is used by both webhook processing and bounded reconciliation. It does not establish the provider meaning of the supplied fields:

- It maps recognized `direction` aliases (`term`/`received` to inbound; `orig`/`sent` to outbound). Otherwise it infers direction by comparing `from-user-id` to the linked identity; with neither, it defaults a new message to inbound. An update with no inferable direction preserves the old direction.
- `from_num` comes from `from-number` / `from_number`, falling back to `from-user-id` if missing. `to_num` comes from the first **scalar** among `terminating-number`, `terminating_number`, `dialed`, `to-number`, or `to_number`; an empty first scalar prevents later aliases being used. For inbound only, a missing destination falls back to the message's `messagesession-sms-number` or `sms-number`. No general outbound destination fallback exists. Values can therefore be non-phone identities or empty; a field name or match is not proof of its role.
- A supplied message timestamp is stored as text without establishing its timezone; a missing timestamp falls back to the locally supplied processing/receipt time. On updates the lexically smaller timestamp is retained. A value in the cache does not identify which path supplied it or establish an instant.
- Status ordering uses the webhook receipt time or reconciliation's local `syncedAt`, not a proven provider event version. Updates retain existing nonempty addresses when the new values are empty. `source` is overwritten on updates, so the current value alone does not establish the original source or every transformation applied.
- Session numbers and remote values are taken from session fields and can be updated independently. A match against a current session row is not proof that it described the original event, particularly after updates, transfers, or partial payloads.

Synthetic fixture tests document these code paths; they are not tests of NetSapiens behavior. The current experimental shared writer deliberately requires normalized endpoints, strict UTC timestamps, and a reliable provider ordering value. Its rejection of legacy updates with unknown provenance must remain in place.

## Evidence needed

Obtain authoritative, version-specific provider documentation or written provider confirmation for each source separately (message-list snapshots, session-list snapshots, webhook creation and webhook status updates). Record the documentation version/date, exact field names and source, and whether each claim is documented, observed only, contradicted, or unknown. In particular establish:

1. Whether `from-number`, `terminating-number`, `dialed`, session remote and session SMS number mean origin, destination, local number, or another routing value for **each** direction and source; when fields are absent, identities rather than telephone numbers, or contain multiple participants. Clarify `term` and `orig` relative to the application identity and whether status-only payloads omit fields.
2. The timezone and precision of each message and session timestamp, whether naive values are UTC, account-, server-, or domain-local, whether this changed historically, and fallback behavior. Determine handling of daylight-saving gaps and overlaps for any local timezone; configuration today is not proof of historical timezone.
3. Whether a stable provider message ID and a monotonic per-message event revision or timestamp exist across creation, status changes, retries, list snapshots and delayed/out-of-order delivery, including equal-second updates. Receipt order and message occurrence time are not substitutes. Establish how provider session IDs and numbers behave on reassignment.
4. Type and status semantics for SMS, MMS and other types, deleted or edited messages, missing fields, and any pagination or replay guarantees. The current writer has no MMS support.

Compare documentation against a **small authorized staging-only** set of independently known inbound and outbound SMS events and, separately, status changes, repeated delivery, reconciliation snapshots, same-second messages and MMS. Use dedicated test numbers and non-sensitive synthetic text. If test messages or provider calls are needed, an operator must explicitly approve them; sending messages may cost money and alter staging data. Tests of delayed or duplicate events must not be injected into production. Check controlled facts against provider payloads and resulting legacy rows locally, accounting for the transformations above. Distinguish a missing field from an empty field, record timestamp shape and offset, and avoid assuming that independent events or sources share a rule.

Never paste raw payloads, phone numbers, message text, domains, identities, provider IDs, authentication headers, tokens, secrets, private media, database copies, or logs into chat, tickets, or source control. Share only an operator-reviewed summary of source, direction, field presence and relationships (local/remote/other/unknown), timestamp format and documented timezone/ordering guarantees. Do not retain or export payloads beyond approved security and retention policy. Do not expose identifiers even if hashed; correlation across observations should stay local and ephemeral.

## Decision gates

- Documented guarantees must cover the actual source and historical period; controlled observations are corroboration, not proof of global behavior. Conflicts and unknowns remain blockers, not reasons to pick the most common pattern.
- An eventual design must preserve originals and provenance, define deterministic handling for missing/contradictory values, timezone gaps/overlaps, same-second ties and unreliable event ordering, and quarantine unresolved records without inventing facts. It needs tests for duplicates, status regressions, partial updates, MMS and transfer/revocation.
- Separately complete dependency and media migration, private access, authorization, queue/notification cutover, concurrent sync, recovery/rollback and staging acceptance before live sharing. A successful preflight or this checklist does not authorize backfill or cutover.

## Operator-reported observations (2026-12)

The operator reports NetSapiens timestamps are UTC; one message-list timestamp
without an offset matched a known Eastern Standard Time observation. This is
useful corroboration, not version-specific proof that every session, webhook,
update and historical source uses UTC. The operator expects both origin and
destination fields to be present; this does not establish their exact meaning
for every source, direction, status-only event or legacy transformed row. Invalid
and missing historical values remain unresolved. A stable per-message update
revision or timestamp is still unknown.

The operator also reports that sending a reply with a different selected number
uses that number and the message appears in a different provider session
associated with it. Whether the provider creates or reuses a session, and how
this behaves across versions and unusual cases, remains unverified. The existing
worker sends the selected number with the original session ID; a fake-provider
test records that request but cannot prove provider routing. Reply UI warnings
are informational; they do not alter routing or authorize sending. Do not infer
provider message chronology from the cached timestamp or these observations.

## Retained webhook metadata inventory

An operator may run `php cli/shared-webhook-evidence.php` locally on an approved
staging copy with its existing application key. It opens the database read-only,
decrypts up to the 10,000 most recent retained `message` events into memory, and
reports only aggregate counts for fixed field aliases and a small fixed list of
candidate revision/update-time key names (`revision`, `version`,
`message-revision`, `message_revision`, `updated-at`, `updated_at`,
`update-timestamp`, `update_timestamp`, `event-timestamp`, `event_timestamp`).
It does not contact NetSapiens, print
values or IDs, export payloads, log secrets, modify records, or process events.
Oversized and undecipherable records are excluded and separately counted; an
older-events flag indicates the bounded scan was incomplete. Message-session
webhooks, unretained events, message-list snapshots and actual field values are
not examined. Retention, deduplication and processing status may bias results.

A nonempty field is not necessarily a valid number or a reliable provider value.
Candidate-key presence (even if empty) does not establish meaning, ordering,
timezone, uniqueness or event completeness; absence of these particular keys does
not rule out other ordering fields. Counts are evidence for investigation only,
not provider guarantees, migration instructions or permission to enable sharing.
Run only in an authorized private environment: plaintext exists in process memory
while scanning. Do not paste raw payloads or credentials into chat.

### Sender fallback and alias precedence

The same inventory also counts presence of `from-user-id`/`from_user_id`,
whether the current parser's chosen `from-number` is empty, and whether its
`from-user-id` fallback looks phone-like according to the application's 7–15
digit normalizer. A phone-like value is not proof of a telephone number, origin
or direction; extensions and identities can be numeric. These are aggregate
counts only. Destination source counts report the first scalar destination
alias, before the inbound session-number fallback. Direction counts use explicit
recognized values only, not the app's inferred direction.

The processor selects the first scalar alias even when its value is empty. The
inventory separately counts events where an empty first scalar masks a later
nonempty scalar for origin, destination, timestamp or status. Alias-presence
counts in the first section use *any* nonempty alias and therefore can differ
from the parser's effective choice. No diagnostic changes the parser, resolves
historical data or proves provider field semantics.

### Dialed versus cached session fields

The inventory compares a selected `dialed` value to the retained session's
`smsani` (local) and `remote`, split by explicitly recognized webhook direction.
It uses the webhook's owner and the message parser's session-ID aliases, never
another owner's session. Each eligible event is classified once: missing owner
or session ID; session not found; invalid `dialed`; invalid cached number(s);
or a normalized match to local only, remote only, both, or neither. Both cache
numbers must pass the application's phone normalizer for a match comparison;
multivalued or otherwise invalid cache values are excluded. Non-dialed events
and unknown directions are not included in these comparisons. All counts are
per retained event, not per distinct message or conversation.

These are observations of the **current cache**, which can be stale, incomplete,
transformed, or populated by the same webhook: the comparisons are not
independent proof of provider semantics or of an event's historical routing.
They do not justify filling missing sender values, changing parser behavior,
backfilling data, or enabling shared sync. A controlled provider-side experiment
and authoritative semantics remain necessary.

The operator's December 2026 sample contained 14 retained message webhooks: all
selected `dialed`, none contained the checked `from-number` or `from-user-id`
aliases, and seven each explicitly indicated inbound and outbound. None had a
checked candidate revision/update-time key. This small retained sample is not
representative of all sources or historical periods.

In the operator's subsequent 14-event sample, `dialed` matched the same-owner
cached local number in six inbound and six outbound events, and matched the
cached remote number in one inbound and one outbound event. Neither direction
had a match to both or neither, invalid values, or an unavailable session in
that sample. These event counts may not represent distinct messages, and the
cache can be stale or derived from webhook input. The mixed result does not
establish whether `dialed` means local or remote, or justify reconstructing
missing sender fields.

The dormant SMS writer now refuses any snapshot for a shared message already
marked deleted, including stale and duplicate snapshots. This preserves the
existing tombstone and hidden message fields until deletion provenance,
provider events and restoration semantics are defined. The check is limited to
the experimental writer; it is not a deletion sync implementation and does
not alter legacy webhooks, infer a provider deletion, clean up media or enable
shared sync.
