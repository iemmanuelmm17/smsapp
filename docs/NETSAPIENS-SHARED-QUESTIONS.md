# Provider questions for shared-number inbox

Use the provider's version-specific documentation or ask NetSapiens support.
This worksheet is for answers, not a command to call the API. Do not send test
messages, change subscriptions or replay webhooks without separate operator
approval. A few observations cannot prove historical provider behavior.

**Do not paste credentials, authorization headers, domains, phone numbers,
usernames, session/message IDs, message bodies, media, raw payloads or logs into
chat or source control.** A public documentation link or a sanitized written
answer is enough. Record whether each answer is documented, observed only,
contradicted or unknown, and note the API version/documentation date.

## 1. Timestamps and ordering (highest priority)

For session-list, message-list, new-message webhook and status-update webhook
separately:

- What is each timestamp field's timezone and precision? For values without an
  offset, is the timezone guaranteed, and does the guarantee cover older data?
- Is there a stable event revision or monotonic update timestamp for **each
  message** across retries, duplicate and out-of-order webhooks and list
  snapshots? How are updates within the same second distinguished?
- If there is no ordering field, how does the provider recommend resolving
  conflicting or delayed status updates? Is a status-only payload partial?

## 2. Number and direction fields

For inbound and outbound messages, list snapshots and webhooks separately:

- What do `from-number`, `terminating-number`, `dialed`,
  `messagesession-sms-number`, session remote and `from-user-id` mean? Which
  can be absent, non-phone identities or group lists? How do `term` and `orig`
  map to direction?
- Does a message session always belong to exactly one local SMS number? Can the
  number or session ID change on reassignment, transfer or merge?
- When posting to an existing session with a different sender number in the
  payload, is the request rejected, and which number is actually used?

## 3. IDs, types and replay

- Are message IDs globally unique or scoped to a domain/user/session, and are
  they stable across webhooks, list snapshots and status updates?
- Are webhook events uniquely identifiable? What duplication, retry, ordering,
  deletion and pagination guarantees apply?
- Which fields, types and statuses are expected for SMS, MMS and unsupported
  message types, and when can media access links expire?

## How to report the answer

For each question, share: **source/version**, **documented answer or unknown**,
and any **sanitized observation** separately. For example: “message list:
naive timestamps, timezone not documented; observed offset absent.” Do not
invent a timezone or generalize one observation to other endpoints. See
[SHARED-SYNC-EVIDENCE.md](SHARED-SYNC-EVIDENCE.md) for current transformation
behavior, additional decision gates and staging-data handling.
