-- WhatsApp in (D60; contracts channels 0.1.0, lifecycle inbound-message, rules channels.*).
-- A connection is one provider number owned by this Silo; its secrets are vault references only.
-- An inbound message's sender and content exist only sealed (XChaCha20-Poly1305, nonce || ciphertext,
-- rule channels.sealing) and only while the message is open. One row per connection and provider
-- message id (rule channels.intake). Migrations only add.

CREATE TABLE channel_connections (
    silo_id             text        NOT NULL DEFAULT silokit_current_silo(),
    connection_id       text        PRIMARY KEY CHECK (connection_id ~ '^chn_[0-9A-HJKMNP-TV-Z]{26}$'),
    provider            text        NOT NULL CHECK (provider IN ('meta', 'twilio')),
    provider_number_ref text        NOT NULL CHECK (char_length(provider_number_ref) BETWEEN 1 AND 32),
    number_masked       text        NOT NULL CHECK (char_length(number_masked) BETWEEN 1 AND 64),
    mode                text        NOT NULL CHECK (mode IN ('test', 'live')),
    status              text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused')),
    graph_api_version   text        NULL CHECK (graph_api_version ~ '^v[0-9]{1,3}\.[0-9]$'),
    webhook_url         text        NOT NULL CHECK (webhook_url ~ '^https://' AND char_length(webhook_url) <= 2048),
    secret_refs         jsonb       NOT NULL,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, connection_id),
    UNIQUE (silo_id, provider, provider_number_ref),
    CHECK ((provider = 'meta') = (graph_api_version IS NOT NULL))
);
SELECT silokit_protect_table('channel_connections');

CREATE FUNCTION channel_connections_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.silo_id, NEW.connection_id, NEW.provider, NEW.provider_number_ref, NEW.number_masked, NEW.mode, NEW.graph_api_version,
        NEW.webhook_url, NEW.secret_refs, NEW.created_at)
       IS DISTINCT FROM (OLD.silo_id, OLD.connection_id, OLD.provider, OLD.provider_number_ref, OLD.number_masked, OLD.mode,
        OLD.graph_api_version, OLD.webhook_url, OLD.secret_refs, OLD.created_at) THEN
        RAISE EXCEPTION 'a connection keeps its identity; only its status changes' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER channel_connections_guard BEFORE UPDATE ON channel_connections FOR EACH ROW EXECUTE FUNCTION channel_connections_guard();

-- Templates the provider approved, registered per connection (rule communications.whatsapp-template).
CREATE TABLE channel_templates (
    silo_id               text        NOT NULL DEFAULT silokit_current_silo(),
    connection_id         text        NOT NULL,
    name                  text        NOT NULL CHECK (name ~ '^[a-z0-9_]+$' AND char_length(name) <= 512),
    language              text        NOT NULL CHECK (language ~ '^[a-z]{2,3}(_[A-Z]{2})?$'),
    category              text        NOT NULL CHECK (category IN ('utility', 'authentication')),
    parameter_count       integer     NOT NULL CHECK (parameter_count BETWEEN 0 AND 20),
    provider_template_ref text        NULL CHECK (char_length(provider_template_ref) BETWEEN 1 AND 200),
    reason                text        NOT NULL CHECK (char_length(reason) BETWEEN 1 AND 500),
    updated_at            timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, connection_id, name, language),
    FOREIGN KEY (silo_id, connection_id) REFERENCES channel_connections (silo_id, connection_id)
);
SELECT silokit_protect_table('channel_templates');

-- Inbound types are a lookup table, not a CHECK (D69, the D49/D57/D61 pattern): a type the contracts add is one
-- INSERT in a later migration; none is changed or removed. Global, the same in every Silo, and readable only.
CREATE TABLE channel_inbound_types (
    type text PRIMARY KEY CHECK (type ~ '^[a-z][a-z0-9_]{1,31}$')
);
INSERT INTO channel_inbound_types (type) VALUES ('text'), ('reply'), ('location'), ('unsupported');
SELECT silokit_append_only('channel_inbound_types');

CREATE TABLE channel_inbound (
    silo_id              text        NOT NULL DEFAULT silokit_current_silo(),
    inbound_id           text        PRIMARY KEY CHECK (inbound_id ~ '^inb_[0-9A-HJKMNP-TV-Z]{26}$'),
    connection_id        text        NOT NULL,
    provider             text        NOT NULL CHECK (provider IN ('meta', 'twilio')),
    provider_message_ref text        NOT NULL CHECK (char_length(provider_message_ref) BETWEEN 1 AND 200),
    sender_masked        text        NOT NULL CHECK (char_length(sender_masked) BETWEEN 1 AND 64),
    sender_fingerprint   text        NOT NULL CHECK (sender_fingerprint ~ '^(hmac-sha256:[0-9a-f]{64}|erased)$'),
    type                 text        NOT NULL REFERENCES channel_inbound_types (type),
    status               text        NOT NULL DEFAULT 'received'
                         CHECK (status IN ('received', 'handed_on', 'retrying', 'handled', 'capped', 'failed')),
    attempts             integer     NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 20),
    key_id               text        NOT NULL CHECK (key_id ~ '^[a-z0-9][a-z0-9_-]{0,31}$'),
    sealed               bytea       NULL,
    provider_sent_at     timestamptz NOT NULL,
    received_at          timestamptz NOT NULL DEFAULT now(),
    claimed_at           timestamptz NULL,
    next_attempt_at      timestamptz NULL,
    closed_at            timestamptz NULL,
    UNIQUE (silo_id, connection_id, provider_message_ref),
    FOREIGN KEY (silo_id, connection_id) REFERENCES channel_connections (silo_id, connection_id),
    CHECK ((status IN ('handled', 'capped', 'failed')) = (closed_at IS NOT NULL)),
    CHECK ((closed_at IS NULL) = (sealed IS NOT NULL)),
    CHECK (status <> 'retrying' OR next_attempt_at IS NOT NULL),
    CHECK (status <> 'handed_on' OR claimed_at IS NOT NULL),
    CHECK (closed_at IS NULL OR next_attempt_at IS NULL),
    CHECK ((sender_fingerprint = 'erased') = (sender_masked = 'erased'))
);
CREATE INDEX channel_inbound_open ON channel_inbound (silo_id, connection_id, sender_fingerprint, provider_sent_at, received_at, inbound_id)
    WHERE status IN ('received', 'handed_on', 'retrying');
CREATE INDEX channel_inbound_flood ON channel_inbound (silo_id, connection_id, sender_fingerprint, received_at);
CREATE INDEX channel_inbound_closed ON channel_inbound (silo_id, closed_at) WHERE closed_at IS NOT NULL;
SELECT silokit_protect_table('channel_inbound');

CREATE FUNCTION channel_inbound_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.silo_id, NEW.inbound_id, NEW.connection_id, NEW.provider, NEW.provider_message_ref, NEW.type, NEW.key_id,
        NEW.provider_sent_at, NEW.received_at)
       IS DISTINCT FROM (OLD.silo_id, OLD.inbound_id, OLD.connection_id, OLD.provider, OLD.provider_message_ref, OLD.type, OLD.key_id,
        OLD.provider_sent_at, OLD.received_at) THEN
        RAISE EXCEPTION 'an inbound message keeps its identity' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.sender_fingerprint IS DISTINCT FROM OLD.sender_fingerprint AND NEW.sender_fingerprint <> 'erased' THEN
        RAISE EXCEPTION 'a sender is only ever erased' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.sealed IS DISTINCT FROM OLD.sealed AND NEW.sealed IS NOT NULL THEN
        RAISE EXCEPTION 'a sealed part is written once' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.attempts < OLD.attempts THEN
        RAISE EXCEPTION 'attempts only grow' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('received', 'capped'), ('received', 'handed_on'), ('handed_on', 'handled'), ('handed_on', 'retrying'),
        ('handed_on', 'failed'), ('retrying', 'handed_on')) THEN
        RAISE EXCEPTION 'inbound message % cannot move from % to %', OLD.inbound_id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER channel_inbound_guard BEFORE UPDATE ON channel_inbound FOR EACH ROW EXECUTE FUNCTION channel_inbound_guard();

-- The 24-hour window (rule communications.whatsapp-window): only the time of the last inbound message.
CREATE TABLE channel_windows (
    silo_id            text        NOT NULL DEFAULT silokit_current_silo(),
    connection_id      text        NOT NULL,
    sender_fingerprint text        NOT NULL CHECK (sender_fingerprint ~ '^hmac-sha256:[0-9a-f]{64}$'),
    last_inbound_at    timestamptz NOT NULL,
    PRIMARY KEY (silo_id, connection_id, sender_fingerprint),
    FOREIGN KEY (silo_id, connection_id) REFERENCES channel_connections (silo_id, connection_id)
);
SELECT silokit_protect_table('channel_windows');

-- A Silo's flood cap and retention (rules channels.flood-cap, D60 W9). No row: the defaults (30, 90 days).
CREATE TABLE channel_settings (
    silo_id              text        PRIMARY KEY DEFAULT silokit_current_silo(),
    flood_cap_per_minute integer     NOT NULL CHECK (flood_cap_per_minute BETWEEN 1 AND 600),
    retention_days       integer     NOT NULL CHECK (retention_days BETWEEN 1 AND 3650),
    reason               text        NOT NULL CHECK (char_length(reason) BETWEEN 1 AND 500),
    updated_at           timestamptz NOT NULL DEFAULT now()
);
SELECT silokit_protect_table('channel_settings');

CREATE TABLE channel_requests (
    silo_id      text        NOT NULL DEFAULT silokit_current_silo(),
    principal_id text        NOT NULL,
    operation    text        NOT NULL CHECK (operation IN ('createConnection', 'pauseConnection', 'resumeConnection',
                                                           'registerWhatsAppTemplate', 'setChannelSettings')),
    key_hash     text        NOT NULL CHECK (key_hash ~ '^sha256:[0-9a-f]{64}$'),
    request_hash text        NOT NULL CHECK (request_hash ~ '^sha256:[0-9a-f]{64}$'),
    result       json        NOT NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, principal_id, operation, key_hash)
);
SELECT silokit_protect_table('channel_requests');
