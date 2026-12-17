-- Images in over WhatsApp (D67; contracts channels 0.2.0, rules channels.media-fetch and channels.media-sniff).
-- An image's provider reference (Meta's media id and SHA-256, Twilio's media URL) is sealed with the content and
-- erased with it when the message closes. Twilio keeps a message's media until it is deleted: `media_cleanup` is
-- `pending` from intake for a Twilio image until SiloKit has asked Twilio to delete it (I7). A Silo's largest
-- image is `max_image_bytes`; no value is the default, 5 MiB. Migrations only add.

INSERT INTO channel_inbound_types (type) VALUES ('image');

ALTER TABLE channel_inbound
    ADD COLUMN media_cleanup text NOT NULL DEFAULT 'none' CHECK (media_cleanup IN ('none', 'pending', 'done')),
    ADD CONSTRAINT channel_inbound_media_cleanup CHECK (media_cleanup = 'none' OR (type = 'image' AND provider = 'twilio'));

CREATE INDEX channel_inbound_media_pending ON channel_inbound (silo_id, closed_at) WHERE media_cleanup = 'pending' AND closed_at IS NOT NULL;

CREATE FUNCTION channel_inbound_media_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.media_cleanup IS DISTINCT FROM OLD.media_cleanup AND NOT (OLD.media_cleanup = 'pending' AND NEW.media_cleanup = 'done') THEN
        RAISE EXCEPTION 'media clean-up only goes from pending to done' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER channel_inbound_media_guard BEFORE UPDATE ON channel_inbound FOR EACH ROW EXECUTE FUNCTION channel_inbound_media_guard();

ALTER TABLE channel_settings
    ADD COLUMN max_image_bytes integer NULL CHECK (max_image_bytes BETWEEN 1024 AND 16777216);
