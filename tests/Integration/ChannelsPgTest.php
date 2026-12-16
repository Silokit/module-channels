<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Integration;

use SiloKit\Channels\ChannelService;
use SiloKit\Channels\InboundSealer;
use SiloKit\Channels\Postgres\PgChannelRecords;
use SiloKit\Channels\Tests\Doubles\Authorizer;
use SiloKit\Channels\Tests\Doubles\Contexts;
use SiloKit\Channels\Tests\Doubles\Failures;
use SiloKit\Channels\Tests\Doubles\Handler;
use SiloKit\Contracts\Channels\ChannelRules;
use SiloKit\Contracts\Channels\WebhookRequest;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/**
 * D60 against the real Silo database: signed Meta and Twilio requests in, each message sealed and stored once, handed
 * on one sender at a time in the provider's order with a fresh assertion, retried, capped and erased; row-level
 * security keeps each Silo's connections apart; Silo migration 0001 refuses what the service would never do.
 */
final class ChannelsPgTest extends PgTestCase
{
    private const APP_SECRET = 'meta-app-secret-for-tests';
    private const AUTH_TOKEN = 'twilio-auth-token-for-tests';
    private const VAULT = ['vault://t/meta/app_secret' => self::APP_SECRET, 'vault://t/meta/verify_token' => 'verify-me',
        'vault://t/meta/access_token' => 'EAAG-test', 'vault://t/twilio/account_sid' => 'AC0000', 'vault://t/twilio/auth_token' => self::AUTH_TOKEN];
    private ChannelService $channels;
    private Failures $failures;
    private Handler $handler;

    protected function setUp(): void
    {
        self::$clock->set('2026-12-16T08:00:00Z');
        $this->failures = new Failures();
        $this->handler = new Handler();
        $this->channels = $this->service(false);
    }

    private function service(bool $liveMoney): ChannelService
    {
        $failures = $this->failures;

        return new ChannelService(self::work(), new Authorizer(), self::$clock, new PgChannelRecords(), new InboundSealer(['k1' => str_repeat('s', 32)], 'k1'),
            str_repeat('f', 32), self::VAULT, $liveMoney, null, static fn () => $failures);
    }

    public function testAMetaTextIsStoredSealedOnceAndHandedOnWithAFreshAssertion(): void
    {
        $silo = Contexts::service('SILO-CHAN-A');
        $c = $this->meta($silo);
        $body = self::metaBody([self::metaText('wamid.A1', '27821234589', 'MENU')]);
        self::assertSame(200, $this->channels->receive($silo, $c, self::metaPost($body))->status);
        self::assertSame(200, $this->channels->receive($silo, $c, self::metaPost($body))->status, 'Meta retries: answered, not stored again');

        $rows = self::$admin->query("SELECT inbound_id, status, sender_masked, encode(sealed, 'hex') AS s FROM channel_inbound")->fetchAll();
        self::assertCount(1, $rows);
        self::assertSame(['received', '+27*******89'], [$rows[0]['status'], $rows[0]['sender_masked']]);
        self::assertStringNotContainsString(bin2hex('821234589'), $rows[0]['s']);
        self::assertStringNotContainsString(bin2hex('MENU'), $rows[0]['s']);
        self::assertSame(1, (int) self::$admin->query("SELECT count(*) FROM silokit_outbox_messages WHERE event->>'event_type' = 'InboundMessageReceived'")->fetchColumn());
        $event = (string) self::$admin->query("SELECT event::text FROM silokit_outbox_messages WHERE event->>'event_type' = 'InboundMessageReceived'")->fetchColumn();
        self::assertStringNotContainsString('821234589', $event);
        self::assertStringNotContainsString('MENU', $event);

        self::$clock->set('2026-12-16T08:00:07Z');
        self::assertSame(1, $this->channels->handOnDue($silo, $this->handler));
        $h = $this->handler->handed[0];
        self::assertSame(['type' => 'text', 'text' => 'MENU'], $h->content);
        self::assertSame(['channel' => 'whatsapp', 'phone' => '+27821234589', 'asserted_at' => '2026-12-16T08:00:07Z', 'provider_message_ref' => 'wamid.A1'], $h->assertion);
        self::assertSame('live', $h->mode);
        $record = $this->channels->inboundMessage($silo, Id::of(IdType::InboundMessage, $rows[0]['inbound_id']));
        self::assertSame(['handled', 1, '2026-12-16T08:00:07Z'], [$record['status'], $record['attempts'], $record['closed_at']]);
        self::assertArrayNotHasKey('sealed', $record);
        self::assertNull(self::$admin->query('SELECT sealed FROM channel_inbound')->fetchColumn(), 'erased when handled');
        self::assertSame('2026-12-16T08:00:00Z', $this->channels->lastInboundAt($silo, $c, Recipient::of('whatsapp', '+27821234589')));
        self::assertNull($this->channels->lastInboundAt($silo, $c, Recipient::of('whatsapp', '+27821234500')));
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows');
    }

    public function testABadSignatureAPausedConnectionAndAnotherNumberStoreNothing(): void
    {
        $silo = Contexts::service('SILO-CHAN-B');
        $c = $this->meta($silo, '106540352242923');
        $body = self::metaBody([self::metaText('wamid.B1', '27821234589', 'YES')], '106540352242923');
        $forged = new WebhookRequest('POST', ['x-hub-signature-256' => ChannelRules::metaSignature('guessed', $body)], [], $body);
        self::assertSame(400, $this->channels->receive($silo, $c, $forged)->status);
        self::assertSame(400, $this->channels->receive($silo, $c, new WebhookRequest('POST', [], [], $body))->status, 'no header');
        $other = self::metaBody([self::metaText('wamid.B2', '27821234589', 'YES')], '999999');
        self::assertSame(400, $this->channels->receive($silo, $c, self::metaPost($other))->status, 'addressed to another number');
        $this->channels->pause($silo, $c, 'Number under review', self::key());
        self::assertSame(400, $this->channels->receive($silo, $c, self::metaPost($body))->status, 'paused');
        self::assertSame(0, (int) self::$admin->query("SELECT count(*) FROM channel_inbound WHERE connection_id = '{$c->value}'")->fetchColumn());
        $this->channels->resume($silo, $c, 'Reviewed', self::key());
        self::assertSame(200, $this->channels->receive($silo, $c, self::metaPost($body))->status);
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows');
    }

    public function testMetaHandshake(): void
    {
        $silo = Contexts::service('SILO-CHAN-C');
        $c = $this->meta($silo, '106540352242924');
        $q = WebhookRequest::parseQuery('hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444');
        $answer = $this->channels->receive($silo, $c, new WebhookRequest('GET', [], $q, ''));
        self::assertSame([200, '1158201444'], [$answer->status, $answer->body]);
        $q['hub.verify_token'] = 'guess';
        self::assertSame(400, $this->channels->receive($silo, $c, new WebhookRequest('GET', [], $q, ''))->status);
    }

    public function testATwilioSandboxPostAndItsFailureCallback(): void
    {
        $silo = Contexts::service('SILO-CHAN-D');
        $c = $this->twilio($silo);
        $url = 'https://rankini.example/hooks/whatsapp/' . $c->value;
        $form = ['MessageSid' => 'SM1', 'From' => 'whatsapp:+263771234567', 'To' => 'whatsapp:+14155238886', 'Body' => '2', 'NumMedia' => '0'];
        $signed = static fn (array $f): WebhookRequest => new WebhookRequest('POST', ['x-twilio-signature' => ChannelRules::twilioSignature(self::AUTH_TOKEN, $url, $f)], [], http_build_query($f), $f);
        self::assertSame(200, $this->channels->receive($silo, $c, $signed($form))->status);
        $proxied = new WebhookRequest('POST', ['x-twilio-signature' => ChannelRules::twilioSignature(self::AUTH_TOKEN, 'https://10.0.0.5/hooks', $form)], [], '', $form);
        self::assertSame(400, $this->channels->receive($silo, $c, $proxied)->status, 'the signature covers the configured URL only');
        self::assertSame(1, $this->channels->handOnDue($silo, $this->handler));
        self::assertSame(['2'], $this->handler->texts());
        self::assertSame('test', $this->handler->handed[0]->mode);

        $status = ['MessageSid' => 'SMout', 'MessageStatus' => 'undelivered', 'ErrorCode' => '63016', 'To' => 'whatsapp:+14155238886', 'From' => 'whatsapp:+263771234567'];
        self::assertSame(200, $this->channels->receive($silo, $c, $signed($status))->status);
        self::assertSame([['twilio', 'SMout', '63016', '2026-12-16T08:00:00Z']], $this->failures->recorded);
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows');
    }

    public function testOneSenderAtATimeInTheProvidersOrderWithRetries(): void
    {
        $silo = Contexts::service('SILO-CHAN-E');
        $c = $this->meta($silo, '106540352242925');
        // Arrive out of order: "1" was sent after "MENU" but delivered first.
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText('wamid.E2', '27821234589', '1', 1797408005)], '106540352242925')));
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText('wamid.E1', '27821234589', 'MENU', 1797408001),
            self::metaText('wamid.E3', '27829999999', 'HELP', 1797408002)], '106540352242925')));
        $this->handler->failures = 1;
        self::assertSame(2, $this->channels->handOnDue($silo, $this->handler), 'MENU (fails) and the other sender\'s HELP; "1" waits behind MENU');
        self::assertSame(['MENU', 'HELP'], $this->handler->texts());
        self::assertSame(0, $this->channels->handOnDue($silo, $this->handler), 'MENU is retrying and not yet due, so "1" still waits');
        self::$clock->set('2026-12-16T08:00:31Z');
        self::assertSame(2, $this->channels->handOnDue($silo, $this->handler));
        self::assertSame(['MENU', 'HELP', 'MENU', '1'], $this->handler->texts());
        self::assertSame(2, $this->handler->handed[2]->attempt);

        $this->handler->failures = 5;
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText('wamid.E4', '27821234589', 'STUCK', 1797408040)], '106540352242925')));
        foreach (['2026-12-16T08:00:40Z', '2026-12-16T08:01:20Z', '2026-12-16T08:02:30Z', '2026-12-16T08:04:40Z', '2026-12-16T08:08:50Z'] as $at) {
            self::$clock->set($at);
            $this->channels->handOnDue($silo, $this->handler);
        }
        $stuck = self::$admin->query("SELECT status, attempts, sealed FROM channel_inbound WHERE provider_message_ref = 'wamid.E4'")->fetch();
        self::assertSame(['failed', 5, null], [$stuck['status'], (int) $stuck['attempts'], $stuck['sealed']], 'gives up after five, erased');
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows');
    }

    public function testARealClockWithMicrosecondsHandsOnInOrder(): void
    {
        $silo = Contexts::service('SILO-CHAN-U');
        $c = $this->meta($silo, '106540352242927');
        // A real clock has microseconds: received_at and the window keep them through timestamptz.
        self::$clock->set('2026-12-16T08:00:00.250001Z');
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText('wamid.U1', '27821234500', 'MENU', 1797408000)], '106540352242927')));
        self::$clock->set('2026-12-16T08:00:00.75Z');
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText('wamid.U2', '27821234500', '1', 1797408000)], '106540352242927')));
        self::$clock->set('2026-12-16T08:00:01.000001Z');
        self::assertSame(2, $this->channels->handOnDue($silo, $this->handler));
        self::assertSame(['MENU', '1'], $this->handler->texts(), 'same provider second: received order decides');
        self::assertSame('2026-12-16T08:00:00.75Z', $this->channels->lastInboundAt($silo, $c, \SiloKit\Contracts\Communications\Recipient::of('whatsapp', '+27821234500')));
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows');
    }

    public function testTheFloodCapClosesExtraMessagesCapped(): void
    {
        $silo = Contexts::service('SILO-CHAN-F');
        $c = $this->meta($silo, '106540352242926');
        $this->channels->setSettings($silo, ['flood_cap_per_minute' => 2, 'retention_days' => 1, 'reason' => 'test'], self::key());
        foreach (['a', 'b', 'c'] as $n => $id) {
            self::$clock->set('2026-12-16T08:00:0' . $n . 'Z');
            $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText("wamid.F{$id}", '27821234589', "m{$n}", 1797408000 + $n)], '106540352242926')));
        }
        for ($i = 0; $i < 3; ++$i) {
            $this->channels->handOnDue($silo, $this->handler);
        }
        self::assertSame(['m0', 'm1'], $this->handler->texts());
        self::assertSame('capped', self::$admin->query("SELECT status FROM channel_inbound WHERE provider_message_ref = 'wamid.Fc'")->fetchColumn());
        self::$clock->set('2026-12-18T08:00:00Z');
        self::assertSame(3, $this->channels->purgeClosed($silo), 'closed records go after the Silo\'s retention');
    }

    public function testConnectionsAreValidatedIsolatedAndTestModeIsRefusedWithLiveMoney(): void
    {
        $a = Contexts::service('SILO-CHAN-G');
        $c = $this->meta($a, '106540352242927');
        $b = Contexts::service('SILO-CHAN-H');
        try {
            $this->channels->connection($b, $c);
            self::fail('Another Silo cannot see the connection.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ResourceNotFound, $e->errorCode);
        }
        $connection = $this->channels->connection($a, $c);
        self::assertSame(['+27*******00', 'active', 'vault://t/meta/app_secret'], [$connection['number_masked'], $connection['status'], $connection['secret_refs']['app_secret']]);
        $sending = $this->channels->sendingConnection($a, $c);
        self::assertSame(['meta', 'EAAG-test'], [$sending->provider, $sending->secret('access_token')]);
        self::assertStringNotContainsString('EAAG', print_r($sending, true));
        foreach ([['secret_refs' => ['app_secret' => 'plain-secret', 'verify_token' => 'vault://x', 'access_token' => 'vault://y']], ['webhook_url' => 'http://insecure.example/h'],
            ['webhook_url' => 'https://rankini.example/{connection_id}/{connection_id}'], ['webhook_url' => 'https://rankini.example/{silo_id}'],
            ['graph_api_version' => null]] as $bad) {
            try {
                $this->channels->createConnection($a, array_merge(self::metaRequest('106540352242999'), $bad), self::key());
                self::fail('Refused: ' . json_encode($bad));
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
            }
        }
        try {
            $this->service(true)->createConnection($a, self::twilioRequest(), self::key());
            self::fail('A sandbox is never trusted with live money.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
        }
        $key = self::key();
        $t = ['connection_id' => $c->value, 'name' => 'order_update', 'language' => 'en', 'category' => 'utility', 'parameter_count' => 2, 'provider_template_ref' => null, 'reason' => 'Approved'];
        self::assertSame($t, $this->channels->registerTemplate($a, $t, $key));
        self::assertSame($t, $this->channels->registerTemplate($a, $t, $key), 'replayed');
        self::assertSame([['name' => 'order_update', 'language' => 'en', 'category' => 'utility', 'parameter_count' => 2, 'provider_template_ref' => null]], $this->channels->templates($a, $c));
        try {
            $this->channels->registerTemplate($a, ['category' => 'marketing'] + $t, self::key());
            self::fail('Marketing templates are refused.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
        }
    }

    public function testTheDatabaseRefusesWhatTheServiceNeverDoes(): void
    {
        $silo = Contexts::service('SILO-CHAN-I');
        $c = $this->meta($silo, '106540352242928');
        $this->channels->receive($silo, $c, self::metaPost(self::metaBody([self::metaText('wamid.I1', '27821234589', 'hi')], '106540352242928')));
        foreach (["UPDATE channel_inbound SET status = 'handled'" => 'skips handed_on and keeps its sealed part',
            "UPDATE channel_inbound SET provider_message_ref = 'x'" => 'identity', "UPDATE channel_connections SET mode = 'test'" => 'only status changes'] as $sql => $why) {
            try {
                self::in($silo, static fn ($tx) => $tx->connection()->exec($sql));
                self::fail($why);
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
        }
        self::$admin->exec('TRUNCATE channel_inbound, channel_windows');
    }

    private function meta(SiloContext $silo, string $numberId = '106540352242922'): Id
    {
        return Id::of(IdType::Connection, $this->channels->createConnection($silo, self::metaRequest($numberId), self::key())['connection_id']);
    }

    private function twilio(SiloContext $silo): Id
    {
        // The route names the connection, whose id does not exist yet: the server fills in {connection_id}.
        $c = $this->channels->createConnection($silo, self::twilioRequest(), self::key());
        self::assertSame("https://rankini.example/hooks/whatsapp/{$c['connection_id']}", $c['webhook_url']);

        return Id::of(IdType::Connection, $c['connection_id']);
    }

    /** @return array<string, mixed> */
    private static function metaRequest(string $numberId): array
    {
        return ['provider' => 'meta', 'provider_number_ref' => $numberId, 'number' => '+27100000000', 'mode' => 'live', 'graph_api_version' => 'v21.0',
            'webhook_url' => 'https://rankini.example/hooks/whatsapp', 'secret_refs' => ['app_secret' => 'vault://t/meta/app_secret',
                'verify_token' => 'vault://t/meta/verify_token', 'access_token' => 'vault://t/meta/access_token'], 'reason' => "Rankini's number"];
    }

    /** @return array<string, mixed> */
    private static function twilioRequest(): array
    {
        return ['provider' => 'twilio', 'provider_number_ref' => '+14155238886', 'number' => '+14155238886', 'mode' => 'test', 'graph_api_version' => null,
            'webhook_url' => 'https://rankini.example/hooks/whatsapp/{connection_id}', 'secret_refs' => ['account_sid' => 'vault://t/twilio/account_sid',
                'auth_token' => 'vault://t/twilio/auth_token'], 'reason' => 'Twilio sandbox'];
    }

    /** @param list<array<string, mixed>> $messages */
    private static function metaBody(array $messages, string $numberId = '106540352242922'): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '27100000000', 'phone_number_id' => $numberId], 'messages' => $messages]]]]]],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    private static function metaText(string $id, string $from, string $text, int $at = 1797408000): array
    {
        return ['from' => $from, 'id' => $id, 'timestamp' => (string) $at, 'type' => 'text', 'text' => ['body' => $text]];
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
