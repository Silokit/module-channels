<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Integration;

use SiloKit\Channels\ChannelService;
use SiloKit\Channels\InboundSealer;
use SiloKit\Channels\Media\MediaFetcher;
use SiloKit\Channels\Postgres\PgChannelRecords;
use SiloKit\Channels\Tests\Doubles\Authorizer;
use SiloKit\Channels\Tests\Doubles\Contexts;
use SiloKit\Channels\Tests\Doubles\Handler;
use SiloKit\Channels\Tests\Doubles\MediaHost;
use SiloKit\Contracts\Channels\ChannelRules;
use SiloKit\Contracts\Channels\InboundHandoff;
use SiloKit\Contracts\Channels\InboundMedia;
use SiloKit\Contracts\Channels\WebhookRequest;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/**
 * D67 against the real Silo database and a local stand-in for each provider's media host: an image comes in with its
 * caption and no reference in the hand-off; the handler fetches the bytes while it holds the message, unchanged and
 * checked; nobody else and nothing later can; Twilio's copy is deleted after the message closes, and again by
 * purgeClosed until Twilio confirms; every fetch is audited without bytes, caption or reference.
 */
final class ChannelsImagesPgTest extends PgTestCase
{
    private const APP_SECRET = 'meta-app-secret-for-tests';
    private const AUTH_TOKEN = 'twilio-auth-token-for-tests';
    // A made-up account SID, built so that no scanner takes it for a real one.
    private const ACCOUNT = 'AC' . '0123456789abcdef' . '0123456789abcdef';
    private const VAULT = ['vault://t/meta/app_secret' => self::APP_SECRET, 'vault://t/meta/verify_token' => 'verify-me',
        'vault://t/meta/access_token' => 'EAAG-test', 'vault://t/twilio/account_sid' => self::ACCOUNT, 'vault://t/twilio/auth_token' => self::AUTH_TOKEN];
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01 the rest of a photo";
    private const PNG = "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR a cash slip";
    private const MEDIA_ID = '1479537139650973';
    private const LOOKASIDE = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1479537139650973&ext=1';

    private ChannelService $channels;
    private Handler $handler;
    private MediaHost $host;

    protected function setUp(): void
    {
        self::$clock->set('2026-12-17T08:00:00Z');
        $this->handler = new Handler();
        $this->host = new MediaHost();
        $this->channels = new ChannelService(self::work(), new Authorizer(), self::$clock, new PgChannelRecords(), new InboundSealer(['k1' => str_repeat('s', 32)], 'k1'),
            str_repeat('f', 32), self::VAULT, false, null, null, new MediaFetcher($this->host));
    }

    protected function tearDown(): void
    {
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows, channel_settings');
    }

    public function testAMetaImageIsHandedOnWithItsCaptionAndFetchedUnchangedByTheHandler(): void
    {
        $silo = Contexts::service('SILO-IMG-A');
        $c = $this->meta($silo, '106540352242940');
        $this->host->routes['https://graph.facebook.com/v21.0/' . self::MEDIA_ID] = ['status' => 200, 'body' => json_encode(['url' => self::LOOKASIDE,
            'mime_type' => 'image/jpeg', 'sha256' => hash('sha256', self::JPEG), 'file_size' => \strlen(self::JPEG), 'id' => self::MEDIA_ID])];
        $this->host->routes[self::LOOKASIDE] = ['status' => 200, 'body' => self::JPEG];
        $image = ['caption' => 'CASH RECEIVED ORD-1001', 'mime_type' => 'image/jpeg', 'sha256' => base64_encode(hash('sha256', self::JPEG, true)), 'id' => self::MEDIA_ID];
        $body = self::metaBody([['from' => '27821234589', 'id' => 'wamid.IMG1', 'timestamp' => '1797408000', 'type' => 'image', 'image' => $image]], '106540352242940');
        self::assertSame(200, $this->channels->receive($silo, $c, self::metaPost($body))->status);

        $sealed = (string) self::$admin->query("SELECT encode(sealed, 'hex') FROM channel_inbound")->fetchColumn();
        self::assertStringNotContainsString(bin2hex(self::MEDIA_ID), $sealed);
        self::assertSame(['image', 'none'], self::$admin->query('SELECT type, media_cleanup FROM channel_inbound')->fetch(\PDO::FETCH_NUM));
        $event = (string) self::$admin->query("SELECT event->'data' FROM silokit_outbox_messages WHERE event->>'event_type' = 'InboundMessageReceived'")->fetchColumn();
        self::assertStringContainsString('"image"', $event);
        self::assertStringNotContainsString(self::MEDIA_ID, $event);
        self::assertStringNotContainsString('CASH', $event);

        $fetched = null;
        $this->handler->during = function (InboundHandoff $h) use ($silo, &$fetched): void {
            $fetched = $this->channels->fetchMedia($silo, $h->inboundId);
        };
        self::assertSame(1, $this->channels->handOnDue($silo, $this->handler));
        $h = $this->handler->handed[0];
        self::assertSame(['type' => 'image', 'content_type' => 'image/jpeg', 'size' => null, 'caption' => 'CASH RECEIVED ORD-1001'], $h->content);
        self::assertStringNotContainsString(self::MEDIA_ID, json_encode($h->content, JSON_THROW_ON_ERROR));
        self::assertInstanceOf(InboundMedia::class, $fetched);
        self::assertSame(self::JPEG, $fetched->contents(), 'unchanged (I5)');
        self::assertSame(['content_type' => 'image/jpeg', 'size' => \strlen(self::JPEG), 'sha256' => hash('sha256', self::JPEG)],
            array_diff_key($fetched->toArray(), ['inbound_id' => 1]));
        self::assertSame('Bearer EAAG-test', $this->host->requests[0]['headers']['Authorization']);
        self::assertSame('Bearer EAAG-test', $this->host->requests[1]['headers']['Authorization']);

        $audit = self::$admin->query("SELECT record::text FROM silokit_audit_records WHERE record->>'action' = 'FETCH_MEDIA'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $audit);
        self::assertStringContainsString(hash('sha256', self::JPEG), $audit[0]);
        foreach ([self::MEDIA_ID, 'lookaside', 'CASH', bin2hex(self::JPEG)] as $never) {
            self::assertStringNotContainsString($never, $audit[0]);
        }

        $id = $h->inboundId;
        $this->assertRefused(ErrorCode::MediaUnavailable, fn () => $this->channels->fetchMedia($silo, $id), 'closed and erased');
    }

    public function testOnlyTheHandlerWhileItHoldsTheMessageAndOnlyChecksThatPass(): void
    {
        $silo = Contexts::service('SILO-IMG-B');
        $c = $this->meta($silo, '106540352242941');
        $lookup = 'https://graph.facebook.com/v21.0/' . self::MEDIA_ID;
        $send = function (string $wamid, array $image) use ($silo, $c): void {
            $this->channels->receive($silo, $c, self::metaPost(self::metaBody([['from' => '27821234589', 'id' => $wamid, 'timestamp' => '1797408000',
                'type' => 'image', 'image' => $image]], '106540352242941')));
        };
        $outcomes = [];
        $this->handler->during = function (InboundHandoff $h) use (&$outcomes): void {
            try {
                $this->channels->fetchMedia(Contexts::service('SILO-IMG-B'), $h->inboundId);
                $outcomes[] = 'fetched by another principal';
            } catch (SiloKitException $e) {
                $outcomes[] = $e->errorCode->value;
            }
        };
        $send('wamid.B1', ['mime_type' => 'image/jpeg', 'id' => self::MEDIA_ID]);
        $this->channels->handOnDue($silo, $this->handler);
        self::assertSame([ErrorCode::PolicyDenied->value], $outcomes, 'not the principal handing it on');

        $this->assertRefused(ErrorCode::MediaUnavailable, fn () => $this->channels->fetchMedia($silo, $this->handler->handed[0]->inboundId), 'not being handed on');

        // The handler's own fetches: each check refuses.
        $cases = [
            'claimed JPEG, bytes PNG' => [['url' => self::LOOKASIDE], self::PNG, ErrorCode::MediaRefused],
            "Meta's hash differs" => [['url' => self::LOOKASIDE, 'sha256' => hash('sha256', 'other')], self::JPEG, ErrorCode::MediaRefused],
            'download URL off the list' => [['url' => 'https://evil.example/x.jpg'], self::JPEG, ErrorCode::MediaRefused],
            'over the cap' => [['url' => self::LOOKASIDE], self::JPEG . str_repeat('x', 2048), ErrorCode::MediaRefused],
            'gone at Meta' => [null, self::JPEG, ErrorCode::MediaUnavailable],
        ];
        $this->channels->setSettings($silo, ['flood_cap_per_minute' => 30, 'retention_days' => 90, 'max_image_bytes' => 1024, 'reason' => 'Small images'], self::key());
        $n = 0;
        foreach ($cases as $name => [$described, $bytes, $code]) {
            $this->host->routes[$lookup] = $described === null ? ['status' => 404] : ['status' => 200, 'body' => json_encode($described + ['mime_type' => 'image/jpeg'])];
            $this->host->routes[self::LOOKASIDE] = ['status' => 200, 'body' => $bytes];
            $outcome = null;
            $this->handler->during = function (InboundHandoff $h) use ($silo, &$outcome): void {
                try {
                    $this->channels->fetchMedia($silo, $h->inboundId);
                    $outcome = 'fetched';
                } catch (SiloKitException $e) {
                    $outcome = $e->errorCode->value;
                }
            };
            $send('wamid.B2' . $n++, ['mime_type' => 'image/jpeg', 'id' => self::MEDIA_ID]);
            self::$clock->set('2026-12-17T08:0' . $n . ':00Z');
            $this->channels->handOnDue($silo, $this->handler);
            self::assertSame($code->value, $outcome, $name);
        }
        self::assertSame(\count($cases), (int) self::$admin->query("SELECT count(*) FROM silokit_audit_records WHERE record->>'action' = 'FETCH_MEDIA' AND record->>'result' = 'failed'")->fetchColumn());
        self::assertNotContains('https://evil.example/x.jpg', $this->host->urls(), 'never requested');
    }

    public function testATwilioImageFollowsTheRedirectWithoutCredentialsAndIsDeletedAfterwards(): void
    {
        $silo = Contexts::service('SILO-IMG-C');
        $c = $this->twilio($silo);
        $sid = 'MM' . str_repeat('a', 32);
        $me = 'ME' . str_repeat('b', 32);
        $mediaUrl = 'https://api.twilio.com/2010-04-01/Accounts/' . self::ACCOUNT . "/Messages/{$sid}/Media/{$me}";
        $cdn = 'https://media.twiliocdn.com/' . self::ACCOUNT . '/abc123';
        $this->host->routes[$mediaUrl] = ['status' => 307, 'location' => $cdn];
        $this->host->routes[$cdn] = ['status' => 200, 'body' => self::PNG];
        $list = "https://api.twilio.com/2010-04-01/Accounts/" . self::ACCOUNT . "/Messages/{$sid}/Media";
        $this->host->routes[$list . '.json'] = ['status' => 200, 'body' => json_encode(['media_list' => [['sid' => $me]]])];
        $this->host->deletes[$list . "/{$me}.json"] = 'timeout';

        $form = ['MessageSid' => $sid, 'AccountSid' => self::ACCOUNT, 'From' => 'whatsapp:+263771234567', 'To' => 'whatsapp:+14155238886', 'Body' => 'PACKED ORD-1001',
            'NumMedia' => '1', 'MediaContentType0' => 'image/png', 'MediaUrl0' => $mediaUrl];
        self::assertSame(200, $this->channels->receive($silo, $c, $this->twilioPost($c, $form))->status);
        self::assertSame('pending', self::$admin->query('SELECT media_cleanup FROM channel_inbound')->fetchColumn());

        $fetched = null;
        $this->handler->during = function (InboundHandoff $h) use ($silo, &$fetched): void {
            $fetched = $this->channels->fetchMedia($silo, $h->inboundId)->contents();
        };
        $this->channels->handOnDue($silo, $this->handler);
        self::assertSame(['type' => 'image', 'content_type' => 'image/png', 'size' => null, 'caption' => 'PACKED ORD-1001'], $this->handler->handed[0]->content);
        self::assertSame(self::PNG, $fetched);
        self::assertSame([$mediaUrl, $cdn], array_slice($this->host->urls(), 0, 2));
        self::assertArrayHasKey('Authorization', $this->host->requests[0]['headers']);
        self::assertSame([], $this->host->requests[1]['headers'], 'no credentials to the media host');
        self::assertSame('pending', self::$admin->query('SELECT media_cleanup FROM channel_inbound')->fetchColumn(), 'Twilio did not answer the delete');

        $this->host->deletes[$list . "/{$me}.json"] = 204;
        self::$clock->set('2027-04-17T08:00:00Z');
        self::assertSame(1, $this->channels->purgeClosed($silo), 'deleted at Twilio, then purged');
        self::assertSame([$list . "/{$me}.json", $list . "/{$me}.json"], $this->host->urls('DELETE'));
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM silokit_audit_records WHERE record->>'action' = 'DELETE_MEDIA'")->fetchColumn());
    }

    public function testATwilioImageStillPendingIsKeptPastRetentionAndOtherMediaIsUnsupported(): void
    {
        $silo = Contexts::service('SILO-IMG-D');
        $c = $this->twilio($silo);
        $sid = 'MM' . str_repeat('c', 32);
        $mediaUrl = 'https://api.twilio.com/2010-04-01/Accounts/' . self::ACCOUNT . "/Messages/{$sid}/Media/ME" . str_repeat('d', 32);
        $this->host->routes['https://api.twilio.com/2010-04-01/Accounts/' . self::ACCOUNT . "/Messages/{$sid}/Media.json"] = 'timeout';
        $base = ['AccountSid' => self::ACCOUNT, 'From' => 'whatsapp:+263771234567', 'To' => 'whatsapp:+14155238886', 'Body' => '', 'NumMedia' => '1'];
        $this->channels->receive($silo, $c, $this->twilioPost($c, ['MessageSid' => $sid, 'MediaContentType0' => 'image/jpeg', 'MediaUrl0' => $mediaUrl] + $base));
        $this->channels->receive($silo, $c, $this->twilioPost($c, ['MessageSid' => 'SM' . str_repeat('e', 32), 'MediaContentType0' => 'application/pdf',
            'MediaUrl0' => $mediaUrl] + $base));
        self::assertSame([['image', 'pending'], ['unsupported', 'none']],
            self::$admin->query('SELECT type, media_cleanup FROM channel_inbound ORDER BY type')->fetchAll(\PDO::FETCH_NUM));
        $this->channels->handOnDue($silo, $this->handler);
        $images = array_values(array_filter($this->handler->handed, static fn (InboundHandoff $h): bool => $h->content['type'] === 'image'));
        self::assertNull($images[0]->content['caption']);

        self::$clock->set('2027-04-17T08:00:00Z');
        self::assertSame(1, $this->channels->purgeClosed($silo), 'the PDF is purged; the image waits for Twilio');
        self::assertSame('image', self::$admin->query('SELECT type FROM channel_inbound')->fetchColumn());
    }

    public function testSettingsAndTheDatabaseGuardTheNewFields(): void
    {
        $silo = Contexts::service('SILO-IMG-E');
        self::assertSame(ChannelRules::DEFAULT_MAX_IMAGE_BYTES,
            $this->channels->setSettings($silo, ['flood_cap_per_minute' => 30, 'retention_days' => 90, 'reason' => 'Defaults'], self::key())['max_image_bytes']);
        $this->assertRefused(ErrorCode::ValidationFailed, fn () => $this->channels->setSettings($silo,
            ['flood_cap_per_minute' => 30, 'retention_days' => 90, 'max_image_bytes' => 512, 'reason' => 'Too small'], self::key()), 'below 1 KiB');

        $c = $this->meta($silo, '106540352242944');
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([['from' => '27821234589', 'id' => 'wamid.E1', 'timestamp' => '1797408000',
            'type' => 'text', 'text' => ['body' => 'hi']]], '106540352242944')));
        foreach (["UPDATE channel_inbound SET media_cleanup = 'pending'" => 'only a Twilio image has media to clean',
            "UPDATE channel_inbound_types SET type = 'video' WHERE type = 'image'" => 'types are append-only',
            "DELETE FROM channel_inbound_types WHERE type = 'image'" => 'types are append-only'] as $sql => $why) {
            try {
                self::in($silo, static fn ($tx) => $tx->connection()->exec($sql));
                self::fail($why);
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testATimeoutIsATransportFailureTheHandlerCanLetThrough(): void
    {
        $silo = Contexts::service('SILO-IMG-F');
        $c = $this->meta($silo, '106540352242945');
        $this->host->routes['https://graph.facebook.com/v21.0/' . self::MEDIA_ID] = 'timeout';
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([['from' => '27821234589', 'id' => 'wamid.F1', 'timestamp' => '1797408000',
            'type' => 'image', 'image' => ['mime_type' => 'image/webp', 'id' => self::MEDIA_ID]]], '106540352242945')));
        $this->handler->during = function (InboundHandoff $h) use ($silo): void {
            $this->channels->fetchMedia($silo, $h->inboundId);
        };
        $this->channels->handOnDue($silo, $this->handler);
        self::assertSame('retrying', self::$admin->query('SELECT status FROM channel_inbound')->fetchColumn());
        self::assertNotNull(self::$admin->query('SELECT sealed FROM channel_inbound')->fetchColumn(), 'kept for the retry');
    }

    private function assertRefused(ErrorCode $code, callable $run, string $why): void
    {
        try {
            $run();
            self::fail($why);
        } catch (SiloKitException $e) {
            self::assertSame($code, $e->errorCode, $why);
        }
    }

    private function meta(SiloContext $silo, string $numberId): Id
    {
        return Id::of(IdType::Connection, $this->channels->createConnection($silo, ['provider' => 'meta', 'provider_number_ref' => $numberId, 'number' => '+27100000000',
            'mode' => 'live', 'graph_api_version' => 'v21.0', 'webhook_url' => 'https://rankini.example/hooks/whatsapp', 'secret_refs' => ['app_secret' => 'vault://t/meta/app_secret',
                'verify_token' => 'vault://t/meta/verify_token', 'access_token' => 'vault://t/meta/access_token'], 'reason' => "Rankini's number"], self::key())['connection_id']);
    }

    private function twilio(SiloContext $silo): Id
    {
        return Id::of(IdType::Connection, $this->channels->createConnection($silo, ['provider' => 'twilio', 'provider_number_ref' => '+14155238886', 'number' => '+14155238886',
            'mode' => 'test', 'graph_api_version' => null, 'webhook_url' => 'https://rankini.example/hooks/whatsapp/{connection_id}',
            'secret_refs' => ['account_sid' => 'vault://t/twilio/account_sid', 'auth_token' => 'vault://t/twilio/auth_token'], 'reason' => 'Twilio sandbox'], self::key())['connection_id']);
    }

    /** @param array<string, string> $form */
    private function twilioPost(Id $c, array $form): WebhookRequest
    {
        $url = 'https://rankini.example/hooks/whatsapp/' . $c->value;

        return new WebhookRequest('POST', ['x-twilio-signature' => ChannelRules::twilioSignature(self::AUTH_TOKEN, $url, $form)], [], http_build_query($form), $form);
    }

    /** @param list<array<string, mixed>> $messages */
    private static function metaBody(array $messages, string $numberId): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '27100000000', 'phone_number_id' => $numberId], 'messages' => $messages]]]]]],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private static function metaPost(string $body): WebhookRequest
    {
        return new WebhookRequest('POST', ['x-hub-signature-256' => ChannelRules::metaSignature(self::APP_SECRET, $body)], [], $body);
    }

    private static function key(): IdempotencyKey
    {
        return IdempotencyKey::of(bin2hex(random_bytes(16)));
    }
}
