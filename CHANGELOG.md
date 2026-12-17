# Changelog

## Unreleased (0.1.0-dev)

- **Images in over WhatsApp (D67, contracts `cf2f283`, channels 0.2.0; manifest 0.2.0).** Meta's `image` and one
  Twilio image are stored as `image` content (claimed type, caption), the provider's reference sealed beside it and
  never handed on. `fetchMedia` for the handler while it holds the message, by the worker's principal (Policy
  `FETCH_MEDIA`): `Media\MediaFetcher` over the internal `Media\MediaHttp` port (`CurlMediaHttp`; no redirect
  followed blindly, each checked against the provider's hosts, at most three, 15 s, the Silo's `max_image_bytes`,
  type sniffed, Meta's hash checked, bytes unchanged in a temporary stream). Twilio's media deleted after the message
  closes and again by `purgeClosed` until confirmed (`media_cleanup`); a record still `pending` is not purged. Fetches
  and deletions audited without bytes, caption or reference. Migration `0001` edited once under D69 (inbound types a
  lookup table, append-only); `0002_images`. The manifest lists the four media hosts and `FETCH_MEDIA`. Six PostgreSQL
  tests against a local stand-in for both providers' media hosts.

- A PostgreSQL test on a clock with microseconds (the rules refused fractional times; fixed in module-core-contracts).
- `composer.json` names the provider (`extra.silokit.provider`), so Core's Boot finds the module; a unit test checks it.
  Found by Rankini's handler.
- A create request's `webhook_url` may contain `{connection_id}` once; `createConnection` fills in the new id before
  storing it (contracts `95f55b3`), so a Twilio connection can be given its real, signed URL. Found by Rankini's handler.
- WhatsApp inbound under D60 (contracts c17eba3, channels 0.1.0): `ChannelService` (Channels and Conversations), `ChannelsModule` replacing `ChannelsExtension`, migration `0001_channels.sql`, sealed inbound content, Meta and Twilio verification, sender order, flood cap, retries, purge; PostgreSQL integration tests.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.
