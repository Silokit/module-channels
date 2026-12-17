# silokit/module-channels: Channels

> **Status: 0.1.0-dev. WhatsApp inbound (Meta Cloud API and Twilio) is built and PostgreSQL-tested under [D60](https://github.com/Silokit/docs/blob/main/decisions.md#d60) (amendment v12.1.27). Other channels are not built.**

| | |
| --- | --- |
| **Module ID** | `channels` (`$kit->extension('channels')`) |
| **Composer** | `silokit/module-channels` |
| **Platform** | Application Platform |
| **Scheduled** | Gate 4 ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)) |
| **Status** | 0.1.0-dev, WhatsApp inbound built, not released |
| **Owner** | TBD (`silokit-channels`) |
| **Architecture** | [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.1; this module approved by the BDFL on 3 Dec 2026 ([D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37)) |

## 1. Purpose

Receive and normalize inbound interactions (WhatsApp, SMS, web chat, webhooks and other supported channels) so that the rest of the platform deals with one inbound message shape, whatever channel it came from. Rankini and the marketplace example are WhatsApp/SMS-first, so this is how most of their users arrive.

## 2. What this module must achieve

- Channel connection lifecycle and inbound webhooks
- Inbound message normalization
- Channel identity and session association
- Transport-specific verification and signature validation
- Inbound attachments and metadata handling
- Channel delivery receipts where applicable
- Mapping inbound events into conversation or workflow contracts

## 3. Scope and ownership

Channel connections, inbound webhook endpoints and their verification state, normalized inbound messages until they are handed on.

## 4. Non-responsibilities

- Outbound communication orchestration (`module-communications`, D31 C10)
- Client UIs (`module-frontend`, D31 C10)
- Application business decisions
- Granting access to a Silo from a channel identifier alone: a phone number is never an identity on its own
- Conversation memory or agent reasoning

## 5. Consumers

`module-conversation`, `module-workflow`, `module-agent`; apps such as the marketplace example and Rankini. Applications never import this module's classes: they reach it through Core
(`$kit->extension('channels')`), and `silokit module install channels` adds it to their `composer.json`.

## 6. Dependencies

- `silokit/module-core-contracts` (the only build-time dependency, D27)
- Core webhook path: Hub→Silo routing reference, vault secret, signature, replay check, idempotency (architecture §3.2)
- Channel provider adapters (provider SDKs stay in adapters)

Dependencies between modules go through declared contracts, never another module's classes or
tables (SK-ARCH-13 §20). The manifest declares no module dependencies yet.

## 7. Public contracts and capabilities

| Capability | Contract | Status |
| --- | --- | --- |
| `channels.channels` | `SiloKit\Contracts\Channels\Channels` (`ChannelService`): connections, pause/resume, templates, settings, `receive`, `handOnDue`, `purgeClosed` | Built (WhatsApp) |
| `channels.conversations` | `SiloKit\Contracts\Channels\Conversations`: the 24-hour window, templates and sending connection that `module-communications` checks before a WhatsApp send | Built |

The app routes `/webhooks/channels/{connection_id}` and calls `receive` with the Silo's service context; it registers an `InboundHandler` and runs `handOnDue` from its scheduler.

## 8. Events

`InboundMessageReceived.v1`, through the Outbox, without content. Every event is versioned, carries Silo and correlation context and never carries secrets (SK-ARCH-13 §13).

## 9. Security and isolation

Every inbound webhook is verified before it is recorded. A channel identity maps to a PERSONA only through Hub resolution and Policy. Message content is private by default.

Deny by default: every action passes Core Policy and is audited. Never Raw: no raw database, HTTP,
shell or environment access outside approved adapters; Sniffer Dog's install scan enforces this.
The manifest grants database access through Core repositories, the `vault://channels` secrets and the actions CONFIGURE, HAND_ON, PURGE, READ and RECEIVE_WEBHOOK; it declares no network access, because the module never calls a provider.

## 10. Persistence and lifecycle

Channel connections and inbound records live in the Silo database with `silo_id`. Raw provider payloads are not kept beyond what verification and audit need. Migrations only add; Core runs them (D31 C5). Every business table carries
`silo_id` and is protected with `silokit_protect_table()`.

## 11. Testing and conformance

Forged and replayed webhooks are refused; a channel id alone never grants Silo access; duplicate deliveries are ingested once.

Each module needs unit, integration (PostgreSQL), contract/conformance, failure-mode and
Silo-isolation tests (SK-ARCH-13 §22.2). Adapters must pass the canonical conformance suite (§22.6).

## 12. Development status

- **Built (D60):** Meta `X-Hub-Signature-256` and Twilio `X-Twilio-Signature` verification; Meta's subscribe handshake; intake once per (connection, provider message id); content sealed per Silo (XChaCha20-Poly1305) and erased when closed; one sender at a time in the provider's send order; flood cap (default 30 a minute); handler retries 30·2^(n−1) s, five attempts; the 24-hour window; delivery failures handed to `module-communications`; test connections refused where live money is on (`production` until a signed live-money record exists). A forged or wrong-number webhook is answered 400 and reported to Sniffer Dog.
- **Built (D67):** JPEG, PNG and WebP images in, with their caption; `fetchMedia` for the handler while it holds the message, from the providers' media hosts only, checked and unchanged; Twilio's copy deleted after the message closes. The hosts, Meta's media lookup and Twilio's media list and delete calls follow the providers' documented APIs as understood when built; not yet tried against a real provider.
- **Tests:** unit, manifest conformance, and 15 PostgreSQL integration tests (9 for D60, 6 for D67 images against a local stand-in for the media hosts) (`SILOKIT_TEST_PG_DSN`), covering forgery, replay, isolation, order, retries, flood cap, purge, the database guards, the `{connection_id}` placeholder and a clock with microseconds. Run with communications, module-auth and the bundle in Rankini's kernel (`47c276f`).
- **Missing:** SMS, web chat, attachments other than images (recorded as `unsupported`), Meta's own number in production.

## 13. Where to start

1. Read this README, `docs/architecture.md`, SK-ARCH-13 §8.1 and the v12.1.27 amendment in `Silokit/contracts`.
2. `src/Channels/ChannelService.php` is the whole service; `Postgres/PgChannelRecords.php` its SQL; `database/migrations/silo/0001_channels.sql` its tables.
3. The rules (signatures, normalising, order, retries) are in `module-core-contracts` `ChannelRules`, checked against the contracts' vectors.
4. Open an ADR in `docs/decisions/` before changing a boundary above.

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

## 14. Open decisions

- Which channels follow WhatsApp (SMS next?)
- Where channel sessions end and conversation threads begin
- Every interface below is proposed until it is approved in `Silokit/contracts`.
