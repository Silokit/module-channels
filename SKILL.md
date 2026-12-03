---
name: silokit-module-channels
description: Use when an app needs: Inbound channel connections, webhooks and normalization. Not yet built (skeleton).
---

1. Reach this module only through Core: `$kit->extension('channels')`. Never import its classes.
2. It is a skeleton. Don't call anything beyond the Registry entry until its contracts exist.
3. It does not own: Outbound delivery; access decisions from a channel id.
