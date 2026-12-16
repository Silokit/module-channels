# Changelog

## Unreleased (0.1.0-dev)

- WhatsApp inbound under D60 (contracts c17eba3, channels 0.1.0): `ChannelService` (Channels and Conversations), `ChannelsModule` replacing `ChannelsExtension`, migration `0001_channels.sql`, sealed inbound content, Meta and Twilio verification, sender order, flood cap, retries, purge; PostgreSQL integration tests.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.
