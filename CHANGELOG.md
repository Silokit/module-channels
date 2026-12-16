# Changelog

## Unreleased (0.1.0-dev)

- A PostgreSQL test on a clock with microseconds (the rules refused fractional times; fixed in module-core-contracts).
- `composer.json` names the provider (`extra.silokit.provider`), so Core's Boot finds the module; a unit test checks it.
  Found by Rankini's handler.
- A create request's `webhook_url` may contain `{connection_id}` once; `createConnection` fills in the new id before
  storing it (contracts `95f55b3`), so a Twilio connection can be given its real, signed URL. Found by Rankini's handler.
- WhatsApp inbound under D60 (contracts c17eba3, channels 0.1.0): `ChannelService` (Channels and Conversations), `ChannelsModule` replacing `ChannelsExtension`, migration `0001_channels.sql`, sealed inbound content, Meta and Twilio verification, sender order, flood cap, retries, purge; PostgreSQL integration tests.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.
