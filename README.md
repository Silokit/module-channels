# silokit/module-channels: Channels

> **Status: SCAFFOLD. Interfaces and implementation are not yet complete. Read the architecture and open decisions before contributing.**

| | |
| --- | --- |
| **Module ID** | `channels` (`$kit->extension('channels')`) |
| **Composer** | `silokit/module-channels` |
| **Platform** | Application Platform |
| **Scheduled** | Gate 4 ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)) |
| **Status** | SCAFFOLDED, 0.1.0-dev, not released |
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
| `channels.extension` | `SiloKit\Contracts\Module\Extension` (Registry entry: `ChannelsExtension`) | Implemented (placeholder) |
| The responsibilities in §2 | To be drafted in `Silokit/contracts`, then `module-core-contracts` | Proposed |

## 8. Events

Proposed: `channel.message_received`, `channel.delivery_receipt`. To be drafted in the contracts event catalogue. Every event is versioned, carries Silo and correlation context, goes through the
Outbox and never carries secrets (SK-ARCH-13 §13).

## 9. Security and isolation

Every inbound webhook is verified before it is recorded. A channel identity maps to a PERSONA only through Hub resolution and Policy. Message content is private by default.

Deny by default: every action passes Core Policy and is audited. Never Raw: no raw database, HTTP,
shell or environment access outside approved adapters; Sniffer Dog's install scan enforces this.
The manifest grants **no** database, network, secret or Policy-action permissions yet; widen it only
together with the code and tests that need it.

## 10. Persistence and lifecycle

Channel connections and inbound records live in the Silo database with `silo_id`. Raw provider payloads are not kept beyond what verification and audit need. Migrations only add; Core runs them (D31 C5). Every business table carries
`silo_id` and is protected with `silokit_protect_table()`.

## 11. Testing and conformance

Forged and replayed webhooks are refused; a channel id alone never grants Silo access; duplicate deliveries are ingested once.

Each module needs unit, integration (PostgreSQL), contract/conformance, failure-mode and
Silo-isolation tests (SK-ARCH-13 §22.2). Adapters must pass the canonical conformance suite (§22.6).

## 12. Development status

- **Exists:** the Registry entry (`src/Channels/ChannelsExtension.php`), a least-privilege manifest
  (`silokit-module.json`), a unit test that the extension and manifest names match, a conformance
  test that validates the manifest against contracts 0.2.0, and CI.
- **Missing:** everything in §2. Nothing in §2 is built.
- **Verified:** `composer test` passes; Core's Registry accepts the module.

## 13. Where to start

1. Read this README, `docs/architecture.md` and SK-ARCH-13 §8.1.
2. Draft the normalized inbound message and channel-connection schemas in `Silokit/contracts`
3. Add the PHP interfaces in `module-core-contracts`
4. Build a test adapter and the webhook verification path, with replay and forgery tests
5. Add Silo-isolation and Policy tests before any feature code.
6. Open an ADR in `docs/decisions/` before changing a boundary above.

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

## 14. Open decisions

- Which channels ship at Gate 4 (WhatsApp and SMS first?)
- Where channel sessions end and conversation threads begin
- Every interface below is proposed until it is approved in `Silokit/contracts`.
