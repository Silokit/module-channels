# Channels: architecture

Source: [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.1.
Rulings that bind this module: [D31](https://github.com/Silokit/docs/blob/main/decisions.md#d31),
[D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33),
[D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37).
Catalogue entry: [module-catalogue.md](https://github.com/Silokit/docs/blob/main/architecture/module-catalogue.md).

## Place in the platform

```
app ──► SiloKit facade (module-core) ──► Registry ──► module-channels
                    │                                   │
                    └── Policy, Audit, Silo context ◄───┘  (every call)
module-channels ──build-time──► module-core-contracts ──pinned──► Silokit/contracts
```

## Boundaries

**Owns:** Channel connections, inbound webhook endpoints and their verification state, normalized inbound messages until they are handed on.

**Does not own:**

- Outbound communication orchestration (`module-communications`, D31 C10)
- Client UIs (`module-frontend`, D31 C10)
- Application business decisions
- Granting access to a Silo from a channel identifier alone: a phone number is never an identity on its own
- Conversation memory or agent reasoning

## Design notes

None yet. Record each design decision as an ADR in [decisions/](decisions/).
