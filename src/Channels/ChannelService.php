<?php

declare(strict_types=1);

namespace SiloKit\Channels;

use SiloKit\Channels\Media\MediaFetcher;
use SiloKit\Channels\Postgres\PgChannelRecords;
use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Channels\ChannelRules;
use SiloKit\Contracts\Channels\Channels;
use SiloKit\Contracts\Channels\Conversations;
use SiloKit\Contracts\Channels\InboundHandler;
use SiloKit\Contracts\Channels\InboundHandoff;
use SiloKit\Contracts\Channels\InboundMedia;
use SiloKit\Contracts\Channels\WebhookAnswer;
use SiloKit\Contracts\Channels\WebhookRequest;
use SiloKit\Contracts\Channels\WhatsAppConnection;
use SiloKit\Contracts\Communications\DeliveryFailures;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Security\SecurityEvent;
use SiloKit\Contracts\Security\SecuritySignals;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;

/**
 * WhatsApp in (contracts Channels and Conversations; D60; rules channels.*).
 *
 * receive() verifies the provider's signature before reading anything, then stores each message sealed and once,
 * moves the sender's 24-hour window and writes InboundMessageReceived, in one unit of work, and answers. It never
 * runs application code. handOnDue() is the worker: it claims one message per sender in a unit of work, opens it and
 * calls the application's handler outside any unit of work, then records the outcome in another, erasing the sealed
 * part when the message closes.
 *
 * Images (D67): fetchMedia() reaches the provider only while this worker is handing the message to the application's
 * handler, for the principal that runs the worker, and records nothing of the bytes. A Twilio image's media is
 * deleted at Twilio after the message closes, and again by purgeClosed() until Twilio confirms.
 *
 * Policy: CONFIGURE and READ on `channel_connection`; RECEIVE_WEBHOOK on `channel_connection` for the integration's
 * operator; HAND_ON, READ, FETCH_MEDIA and PURGE on `inbound_message`; CONFIGURE on `channel_settings`. Nothing audited, thrown,
 * logged or published carries a sender or content; only the record keeps the masked sender.
 */
final class ChannelService implements Channels, Conversations
{
    /** In a create request's webhook_url: the new connection's id (contracts channels/create-connection-request). */
    private const URL_ID = '{connection_id}';

    private const PRODUCER = 'module-channels';
    public const LEASE_SECONDS = 300;

    /** @var array<string, array{principal: string, media: array{ref: string, sha256: ?string}|null, claimed: ?string}> inbound id => the hand-off in progress */
    private array $handing = [];
    private const SECRETS = ['meta' => ['app_secret', 'verify_token', 'access_token'], 'twilio' => ['account_sid', 'auth_token']];

    /**
     * @param array<string, string> $vault vault reference => secret, as the integration opened them
     * @param \Closure(): ?DeliveryFailures $failures communications, looked up when a failure arrives (it boots after this module)
     */
    public function __construct(
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly PgChannelRecords $records,
        private readonly InboundSealer $sealer,
        #[\SensitiveParameter] private readonly string $fingerprintKey,
        #[\SensitiveParameter] private readonly array $vault,
        private readonly bool $liveMoney,
        private readonly ?SecuritySignals $signals = null,
        private readonly ?\Closure $failures = null,
        private readonly ?MediaFetcher $media = null,
    ) {
        if (\strlen($fingerprintKey) < 32) {
            throw new \InvalidArgumentException('The fingerprint key has at least 32 bytes.');
        }
    }

    public function createConnection(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        $r = self::connectionRequest($request);
        if ($r['mode'] === 'test' && $this->liveMoney) {
            throw ContractViolation::validation('A test connection is refused where live money is enabled (rule channels.assertion).');
        }

        return $this->idempotent($context, 'createConnection', $key, $r, function (WorkTransaction $tx) use ($context, $r): array {
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'channel_connection', null, ['provider' => $r['provider'], 'mode' => $r['mode']]), sensitive: true);
            if ($this->records->connectionExists($tx, $r['provider'], $r['provider_number_ref'])) {
                throw ContractViolation::validation('This number is already connected in this Silo.');
            }
            $now = $this->clock->now()->toString();
            $id = Id::generate(IdType::Connection)->value;
            $c = ['connection_id' => $id, 'provider' => $r['provider'], 'provider_number_ref' => $r['provider_number_ref'],
                'number_masked' => Recipient::of('whatsapp', $r['number'])->masked(), 'mode' => $r['mode'], 'graph_api_version' => $r['graph_api_version'],
                'webhook_url' => str_replace(self::URL_ID, $id, $r['webhook_url']), 'secret_refs' => $r['secret_refs'], 'created_at' => $now];
            $this->records->insertConnection($tx, $c);
            $connection = $this->records->connection($tx, $c['connection_id']);
            $tx->audit()->record($context, 'CONFIGURE', 'channel_connection', $c['connection_id'], AuditResult::Success, $r['reason'], null,
                ['provider' => $c['provider'], 'mode' => $c['mode'], 'number' => $c['number_masked']]);

            return $connection;
        });
    }

    public function connection(SiloContext $context, Id $connectionId): array
    {
        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $connectionId): array {
            $c = $this->findConnection($tx, $connectionId);
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'channel_connection', $c['connection_id']));

            return $c;
        });
    }

    public function pause(SiloContext $context, Id $connectionId, string $reason, IdempotencyKey $key): array
    {
        return $this->setStatus($context, $connectionId, 'paused', 'pauseConnection', $reason, $key);
    }

    public function resume(SiloContext $context, Id $connectionId, string $reason, IdempotencyKey $key): array
    {
        return $this->setStatus($context, $connectionId, 'active', 'resumeConnection', $reason, $key);
    }

    public function registerTemplate(SiloContext $context, array $template, IdempotencyKey $key): array
    {
        $keys = array_keys($template);
        sort($keys);
        if ($keys !== ['category', 'connection_id', 'language', 'name', 'parameter_count', 'provider_template_ref', 'reason']
            || !\is_string($template['name']) || preg_match('/^[a-z0-9_]{1,512}$/D', $template['name']) !== 1
            || !\is_string($template['language']) || preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/D', $template['language']) !== 1
            || !\in_array($template['category'], ['utility', 'authentication'], true)
            || !\is_int($template['parameter_count']) || $template['parameter_count'] < 0 || $template['parameter_count'] > 20
            || !($template['provider_template_ref'] === null || (\is_string($template['provider_template_ref']) && $template['provider_template_ref'] !== '' && \strlen($template['provider_template_ref']) <= 200))
            || !self::reason($template['reason'])) {
            throw ContractViolation::validation('A template is {connection_id, name, language, category utility or authentication, parameter_count 0–20, provider_template_ref, reason}; marketing is refused.');
        }
        $connectionId = Id::of(IdType::Connection, (string) $template['connection_id']);

        return $this->idempotent($context, 'registerWhatsAppTemplate', $key, $template, function (WorkTransaction $tx) use ($context, $template, $connectionId): array {
            $c = $this->findConnection($tx, $connectionId);
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'channel_connection', $c['connection_id']), sensitive: true);
            if ($c['provider'] === 'twilio' && $template['provider_template_ref'] === null) {
                throw ContractViolation::validation("Twilio sends a template by its content SID (HX…): give provider_template_ref.");
            }
            $this->records->saveTemplate($tx, $template);
            $tx->audit()->record($context, 'REGISTER_TEMPLATE', 'channel_connection', $c['connection_id'], AuditResult::Success, $template['reason'], null,
                ['name' => $template['name'], 'language' => $template['language'], 'category' => $template['category']]);

            return $template;
        });
    }

    public function setSettings(SiloContext $context, array $settings, IdempotencyKey $key): array
    {
        $keys = array_keys($settings);
        sort($keys);
        $image = $settings['max_image_bytes'] ?? ChannelRules::DEFAULT_MAX_IMAGE_BYTES;
        if (array_values(array_diff($keys, ['max_image_bytes'])) !== ['flood_cap_per_minute', 'reason', 'retention_days'] || !\is_int($settings['flood_cap_per_minute']) || $settings['flood_cap_per_minute'] < 1
            || $settings['flood_cap_per_minute'] > 600 || !\is_int($settings['retention_days']) || $settings['retention_days'] < 1 || $settings['retention_days'] > 3650
            || !\is_int($image) || $image < ChannelRules::MIN_MAX_IMAGE_BYTES || $image > ChannelRules::MAX_MAX_IMAGE_BYTES
            || !self::reason($settings['reason'])) {
            throw ContractViolation::validation('Settings are {flood_cap_per_minute 1–600, retention_days 1–3650, max_image_bytes 1024–16777216 (optional), reason}.');
        }
        $settings = ['flood_cap_per_minute' => $settings['flood_cap_per_minute'], 'retention_days' => $settings['retention_days'],
            'max_image_bytes' => $image, 'reason' => $settings['reason']];

        return $this->idempotent($context, 'setChannelSettings', $key, $settings, function (WorkTransaction $tx) use ($context, $settings): array {
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'channel_settings', null), sensitive: true);
            $before = $this->settings($tx);
            $this->records->saveSettings($tx, $settings);
            $tx->audit()->record($context, 'CONFIGURE', 'channel_settings', null, AuditResult::Success, $settings['reason'],
                array_diff_key($before, ['reason' => 1]), array_diff_key($settings, ['reason' => 1]));

            return $settings;
        });
    }

    public function inboundMessage(SiloContext $context, Id $inboundId): array
    {
        if ($inboundId->type !== IdType::InboundMessage) {
            throw ContractViolation::validation('An inbound message id is required.');
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $inboundId): array {
            $row = $this->records->inbound($tx, $inboundId->value) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such inbound message in this Silo.');
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'inbound_message', $row['inbound_id']));

            return self::contract($row);
        });
    }

    public function receive(SiloContext $system, Id $connectionId, WebhookRequest $request): WebhookAnswer
    {
        try {
            return $this->receiveVerified($system, $connectionId, $request);
        } catch (SiloKitException $e) {
            if ($e->errorCode === ErrorCode::WebhookRejected) {
                $this->report($connectionId->value);

                return new WebhookAnswer(400);
            }
            throw $e;
        }
    }

    public function handOnDue(SiloContext $context, InboundHandler $handler, int $limit = 50): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw ContractViolation::validation('Hand on 1–1000 messages at a time.');
        }
        $this->work->run($context, fn (WorkTransaction $tx) => $this->authorization->authorize(new PolicyRequest($context, 'HAND_ON', 'inbound_message', null)));
        $count = 0;
        $seen = [];
        while ($count < $limit && ($claim = $this->claim($context)) !== null) {
            if (isset($seen[$claim['inbound_id']])) {
                break; // the same message again: nothing else is due
            }
            $seen[$claim['inbound_id']] = true;
            ++$count;
            if ($claim['status'] === 'handed_on') {
                $this->handOn($context, $claim, $handler);
            }
        }

        return $count;
    }

    public function fetchMedia(SiloContext $context, Id $inboundId): InboundMedia
    {
        if ($inboundId->type !== IdType::InboundMessage) {
            throw ContractViolation::validation('An inbound message id is required.');
        }
        [$row, $connection, $cap] = $this->work->run($context, function (WorkTransaction $tx) use ($context, $inboundId): array {
            $row = $this->records->inbound($tx, $inboundId->value) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such inbound message in this Silo.');
            $this->authorization->authorize(new PolicyRequest($context, 'FETCH_MEDIA', 'inbound_message', $row['inbound_id']));

            return [$row, $this->records->connection($tx, $row['connection_id']), $this->settings($tx)['max_image_bytes']];
        });
        $handing = $this->handing[$row['inbound_id']] ?? null;
        ChannelRules::assertMediaFetchable($handing === null || hash_equals($handing['principal'], $context->principal->id()->value),
            $row['type'], $handing !== null ? $row['status'] : 'not_handed_on', $handing !== null && $handing['media'] !== null);
        if ($this->media === null || $connection === null) {
            throw new SiloKitException(ErrorCode::MediaUnavailable, 'Media cannot be fetched here.');
        }
        $secrets = [];
        foreach (self::SECRETS[$connection['provider']] as $name) {
            $secrets[$name] = $this->secret($connection, $name);
        }
        $claimed = $handing['claimed'];
        try {
            $media = $this->media->fetch($inboundId, $connection, $secrets, $handing['media'], $claimed, $cap);
        } catch (SiloKitException|TransportFailure $e) {
            $code = $e instanceof SiloKitException ? $e->errorCode->value : 'TRANSPORT_FAILURE';
            $this->work->run($context, fn (WorkTransaction $tx) => $tx->audit()->record($context, 'FETCH_MEDIA', 'inbound_message', $row['inbound_id'],
                AuditResult::Failed, $code, null, ['outcome' => $code]));
            throw $e;
        }
        $this->work->run($context, fn (WorkTransaction $tx) => $tx->audit()->record($context, 'FETCH_MEDIA', 'inbound_message', $row['inbound_id'],
            AuditResult::Success, null, null, ['outcome' => 'fetched'] + array_diff_key($media->toArray(), ['inbound_id' => 1])));

        return $media;
    }

    public function purgeClosed(SiloContext $context, int $limit = 500): int
    {
        if ($limit < 1 || $limit > 10000) {
            throw ContractViolation::validation('Purge 1–10000 records at a time.');
        }
        $pending = $this->work->run($context, function (WorkTransaction $tx) use ($context, $limit): array {
            $this->authorization->authorize(new PolicyRequest($context, 'PURGE', 'inbound_message', null), sensitive: true);

            return $this->records->mediaToClean($tx, min($limit, 100));
        });
        foreach ($pending as $p) {
            $this->cleanMedia($context, $p['inbound_id'], $p['connection_id'], $p['provider_message_ref']);
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($limit): int {
            $before = Timestamp::fromDateTime($this->clock->now()->value->modify('-' . $this->settings($tx)['retention_days'] . ' days'));

            return $this->records->purgeClosed($tx, $before, $limit);
        });
    }

    public function lastInboundAt(SiloContext $context, Id $connectionId, Recipient $recipient): ?string
    {
        if ($recipient->channel !== 'whatsapp') {
            throw ContractViolation::validation('A window belongs to a WhatsApp recipient.');
        }

        return $this->work->run($context, fn (WorkTransaction $tx): ?string
            => $this->records->lastInboundAt($tx, $connectionId->value, $recipient->fingerprint($this->fingerprintKey)));
    }

    public function templates(SiloContext $context, Id $connectionId): array
    {
        return $this->work->run($context, fn (WorkTransaction $tx): array => $this->records->templates($tx, $connectionId->value));
    }

    public function sendingConnection(SiloContext $context, Id $connectionId): WhatsAppConnection
    {
        $c = $this->work->run($context, fn (WorkTransaction $tx): array => $this->findConnection($tx, $connectionId));
        if ($c['status'] !== 'active') {
            throw ContractViolation::validation('The connection is paused.');
        }
        $secrets = [];
        foreach (self::SECRETS[$c['provider']] as $name) {
            if ($name !== 'verify_token') {
                $secrets[$name] = $this->secret($c, $name);
            }
        }

        return new WhatsAppConnection(Id::of(IdType::Connection, $c['connection_id']), $c['provider'], $c['provider_number_ref'], $c['graph_api_version'], $c['mode'], $secrets);
    }

    private function receiveVerified(SiloContext $system, Id $connectionId, WebhookRequest $request): WebhookAnswer
    {
        if ($connectionId->type !== IdType::Connection) {
            throw new SiloKitException(ErrorCode::WebhookRejected);
        }
        $c = $this->work->run($system, function (WorkTransaction $tx) use ($system, $connectionId): ?array {
            $this->authorization->authorize(new PolicyRequest($system, 'RECEIVE_WEBHOOK', 'channel_connection', $connectionId->value));

            return $this->records->connection($tx, $connectionId->value);
        });
        if ($c === null || $c['status'] !== 'active' || ($c['mode'] === 'test' && !ChannelRules::assertionAllowed('test', $this->liveMoney))) {
            throw new SiloKitException(ErrorCode::WebhookRejected);
        }
        $method = strtoupper($request->method);
        if ($method === 'GET') {
            if ($c['provider'] !== 'meta') {
                throw new SiloKitException(ErrorCode::WebhookRejected);
            }

            return WebhookAnswer::ok(ChannelRules::metaHandshake($this->secret($c, 'verify_token'), $request->query));
        }
        if ($method !== 'POST') {
            throw new SiloKitException(ErrorCode::WebhookRejected);
        }
        $receivedAt = $this->clock->now()->toString();
        if ($c['provider'] === 'meta') {
            ChannelRules::verifySignature('meta', $this->secret($c, 'app_secret'), $request->header('x-hub-signature-256'), $request->rawBody);
            try {
                $payload = json_decode($request->rawBody, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new SiloKitException(ErrorCode::WebhookRejected);
            }
            $parsed = \is_array($payload) ? self::parse(static fn (): array => ChannelRules::normaliseMeta($payload, $c['provider_number_ref'])) : null;
        } else {
            ChannelRules::verifySignature('twilio', $this->secret($c, 'auth_token'), $request->header('x-twilio-signature'), url: $c['webhook_url'], params: $request->form);
            $parsed = self::parse(static fn (): array => ChannelRules::normaliseTwilio($request->form, $c['provider_number_ref'], $receivedAt));
        }
        if ($parsed === null) {
            throw new SiloKitException(ErrorCode::WebhookRejected);
        }

        if ($parsed['messages'] !== []) {
            $this->work->run($system, function (WorkTransaction $tx) use ($system, $c, $parsed, $receivedAt): void {
                foreach ($parsed['messages'] as $m) {
                    $this->store($tx, $system, $c, $m, $receivedAt);
                }
            });
        }
        if ($parsed['failures'] !== [] && ($failures = $this->failures !== null ? ($this->failures)() : null) !== null) {
            foreach ($parsed['failures'] as $f) {
                $failures->recordDeliveryFailure($system, $c['provider'], $f['provider_message_id'], $f['code'], $f['failed_at']);
            }
        }

        return WebhookAnswer::ok();
    }

    /** Rule channels.intake: one row per provider id, sealed; the window moves; the event is written. @param array<string, mixed> $c */
    private function store(WorkTransaction $tx, SiloContext $system, array $c, array $m, string $receivedAt): void
    {
        if (\strlen($m['provider_message_ref']) > 200) {
            throw new SiloKitException(ErrorCode::WebhookRejected);
        }
        $sender = Recipient::of('whatsapp', $m['sender']);
        $fingerprint = $sender->fingerprint($this->fingerprintKey);
        $content = self::bounded($m['content']);
        $row = ['inbound_id' => Id::generate(IdType::InboundMessage)->value, 'connection_id' => $c['connection_id'], 'silo_id' => $system->siloId->value,
            'provider' => $c['provider'], 'provider_message_ref' => $m['provider_message_ref'], 'sender_masked' => $sender->masked(),
            'sender_fingerprint' => $fingerprint, 'type' => $content['type'], 'provider_sent_at' => $m['provider_sent_at'], 'received_at' => $receivedAt,
            'key_id' => $this->sealer->keyId(),
            'media_cleanup' => $content['type'] === 'image' && $c['provider'] === 'twilio' ? 'pending' : 'none'];
        $row['sealed'] = $this->sealer->seal($row, $sender->value(), $content, $content['type'] === 'image' ? $m['media'] : null);
        if (!$this->records->insertInbound($tx, $row)) {
            return; // the provider sent it again
        }
        $this->records->touchWindow($tx, $c['connection_id'], $fingerprint, $receivedAt);
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), 'InboundMessageReceived', 1, Scope::silo($system->siloId), 'inbound_message',
            $row['inbound_id'], 1, $this->clock->now(), self::PRODUCER, $system->correlationId, null, $system->requestId,
            ['inbound_id' => $row['inbound_id'], 'connection_id' => $c['connection_id'], 'type' => $row['type'],
                'provider_sent_at' => $row['provider_sent_at'], 'received_at' => $receivedAt]));
    }

    /**
     * One unit of work: takes the next due message, under its sender's lock. A stale hand-off counts as a failed one;
     * a first claim over the flood cap closes `capped`; otherwise it becomes `handed_on`.
     *
     * @return array<string, mixed>|null the row as it now stands
     */
    private function claim(SiloContext $context): ?array
    {
        return $this->work->run($context, function (WorkTransaction $tx) use ($context): ?array {
            $now = $this->clock->now();
            $row = $this->records->nextDue($tx, $now, Timestamp::fromDateTime($now->value->modify('-' . self::LEASE_SECONDS . ' seconds')));
            if ($row === null) {
                return null;
            }
            $this->records->lock($tx, 'sender:' . $row['connection_id'] . ':' . $row['sender_fingerprint']);
            if ($row['status'] === 'handed_on') {
                return $this->failed($tx, $context, $row, 'The worker stopped during the hand-off.');
            }
            if ($this->records->senderBusy($tx, $row['connection_id'], $row['sender_fingerprint'], $row['inbound_id'])) {
                return $row; // another worker took this sender meanwhile
            }
            if ($row['status'] === 'received') {
                $earlier = $this->records->receivedInTheMinuteBefore($tx, $row['connection_id'], $row['sender_fingerprint'], $row['received_at'], $row['inbound_id']);
                if (!ChannelRules::floodAdmits($earlier, $row['received_at'], $this->settings($tx)['flood_cap_per_minute'])) {
                    return $this->close($tx, $context, $row, 'capped', 'Over the flood cap for this sender.');
                }
            }
            $this->records->updateInbound($tx, $row['inbound_id'], ['status' => 'handed_on', 'attempts' => $row['attempts'] + 1,
                'claimed_at' => $now->toString(), 'next_attempt_at' => null]);

            return $this->records->inbound($tx, $row['inbound_id']);
        });
    }

    /** Opens the message, calls the handler outside any unit of work, records the outcome. @param array<string, mixed> $row */
    private function handOn(SiloContext $context, array $row, InboundHandler $handler): void
    {
        $opened = $this->sealer->open($row);
        if ($opened === null) {
            $this->work->run($context, fn (WorkTransaction $tx) => $this->close($tx, $context, $this->records->inbound($tx, $row['inbound_id']), 'failed',
                'The sealed part could not be opened.'));

            return;
        }
        [$sender, $content, $media] = $opened;
        $handoff = new InboundHandoff(Id::of(IdType::InboundMessage, $row['inbound_id']), Id::of(IdType::Connection, $row['connection_id']), $context->siloId,
            $this->mode($context, $row['connection_id']), $content,
            ['channel' => 'whatsapp', 'phone' => $sender, 'asserted_at' => $this->clock->now()->toString(), 'provider_message_ref' => $row['provider_message_ref']],
            $row['provider_sent_at'], $row['attempts']);
        $this->handing[$row['inbound_id']] = ['principal' => $context->principal->id()->value, 'media' => $media,
            'claimed' => $content['type'] === 'image' ? $content['content_type'] : null];
        try {
            $handler->handle($handoff);
        } catch (\Throwable $e) {
            unset($this->handing[$row['inbound_id']]);
            $why = 'The handler failed (' . (new \ReflectionClass($e))->getShortName() . ').';
            $after = $this->work->run($context, fn (WorkTransaction $tx) => $this->failed($tx, $context, $this->records->inbound($tx, $row['inbound_id']), $why));
            $this->cleanMediaOf($context, $after);

            return;
        } finally {
            unset($this->handing[$row['inbound_id']]);
        }
        $after = $this->work->run($context, function (WorkTransaction $tx) use ($context, $row): ?array {
            $current = $this->records->inbound($tx, $row['inbound_id']);
            if ($current !== null && $current['status'] === 'handed_on') {
                return $this->close($tx, $context, $current, 'handled');
            }

            return $current;
        });
        $this->cleanMediaOf($context, $after);
    }

    /** After a close: Twilio's copy of an image is deleted now, or by purgeClosed later (D67 I7). @param array<string, mixed>|null $row */
    private function cleanMediaOf(SiloContext $context, ?array $row): void
    {
        if ($row !== null && $row['closed_at'] !== null && $row['media_cleanup'] === 'pending') {
            $this->cleanMedia($context, $row['inbound_id'], $row['connection_id'], $row['provider_message_ref']);
        }
    }

    /** Best effort: a failure leaves the record `pending` for purgeClosed. */
    private function cleanMedia(SiloContext $context, string $inboundId, string $connectionId, string $messageSid): void
    {
        if ($this->media === null) {
            return;
        }
        try {
            $c = $this->work->run($context, fn (WorkTransaction $tx): ?array => $this->records->connection($tx, $connectionId));
            if ($c === null) {
                return;
            }
            $this->media->deleteTwilioMedia(['account_sid' => $this->secret($c, 'account_sid'), 'auth_token' => $this->secret($c, 'auth_token')], $messageSid);
            $this->work->run($context, function (WorkTransaction $tx) use ($context, $inboundId): void {
                $this->records->updateInbound($tx, $inboundId, ['media_cleanup' => 'done']);
                $tx->audit()->record($context, 'DELETE_MEDIA', 'inbound_message', $inboundId, AuditResult::Success, 'Deleted at the provider (D67 I7).');
            });
        } catch (\Throwable) {
            // Left pending: purgeClosed tries again.
        }
    }

    /** A failed hand-off: retry with backoff, or close `failed` (rule channels.handler-retry). @param array<string, mixed> $row */
    private function failed(WorkTransaction $tx, SiloContext $context, array $row, string $why): array
    {
        $delay = ChannelRules::handlerRetryDelay(max(1, $row['attempts']));
        if ($delay === null) {
            return $this->close($tx, $context, $row, 'failed', $why);
        }
        $this->records->updateInbound($tx, $row['inbound_id'], ['status' => 'retrying', 'claimed_at' => null,
            'next_attempt_at' => Timestamp::fromDateTime($this->clock->now()->value->modify("+{$delay} seconds"))->toString()]);

        return $this->records->inbound($tx, $row['inbound_id']);
    }

    /** Closes a message and erases its sealed part (rule channels.sealing); audits what did not go through. @param array<string, mixed> $row */
    private function close(WorkTransaction $tx, SiloContext $context, array $row, string $status, ?string $why = null): array
    {
        $this->records->updateInbound($tx, $row['inbound_id'], ['status' => $status, 'closed_at' => $this->clock->now()->toString(),
            'next_attempt_at' => null, 'sealed' => null]);
        if ($status !== 'handled') {
            $tx->audit()->record($context, $status === 'capped' ? 'CAP' : 'FAIL', 'inbound_message', $row['inbound_id'], AuditResult::Failed, $why,
                ['status' => $row['status']], ['status' => $status]);
        }

        return $this->records->inbound($tx, $row['inbound_id']);
    }

    private function mode(SiloContext $context, string $connectionId): string
    {
        return $this->work->run($context, fn (WorkTransaction $tx): string => $this->records->connection($tx, $connectionId)['mode'] ?? 'test');
    }

    private function setStatus(SiloContext $context, Id $connectionId, string $status, string $operation, string $reason, IdempotencyKey $key): array
    {
        if (!self::reason($reason)) {
            throw ContractViolation::validation('A reason is 1–500 characters.');
        }

        return $this->idempotent($context, $operation, $key, ['connection_id' => $connectionId->value, 'reason' => $reason],
            function (WorkTransaction $tx) use ($context, $connectionId, $status, $reason): array {
                $c = $this->findConnection($tx, $connectionId);
                $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'channel_connection', $c['connection_id']), sensitive: true);
                if ($c['status'] !== $status) {
                    $this->records->setConnectionStatus($tx, $c['connection_id'], $status, $this->clock->now()->toString());
                    $tx->audit()->record($context, $status === 'paused' ? 'PAUSE' : 'RESUME', 'channel_connection', $c['connection_id'], AuditResult::Success,
                        $reason, ['status' => $c['status']], ['status' => $status]);
                }

                return $this->records->connection($tx, $c['connection_id']);
            });
    }

    /** @param callable(WorkTransaction): array<string, mixed> $fn @param array<string, mixed> $request */
    private function idempotent(SiloContext $context, string $operation, IdempotencyKey $key, array $request, callable $fn): array
    {
        $requestHash = CanonicalJson::digest($request);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $operation, $key, $requestHash, $fn): array {
            $principal = $context->principal->id()->value;
            $this->records->lock($tx, $operation . ':' . $principal . ':' . $key->hash());
            $prior = $this->records->request($tx, $principal, $operation, $key->hash());
            if ($prior !== null) {
                if (!hash_equals($prior['request_hash'], $requestHash)) {
                    throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.');
                }

                return $prior['result'];
            }
            $result = $fn($tx);
            $this->records->saveRequest($tx, $principal, $operation, $key->hash(), $requestHash, $result);

            return $result;
        });
    }

    /** @return array<string, mixed> */
    private function findConnection(WorkTransaction $tx, Id $connectionId): array
    {
        if ($connectionId->type !== IdType::Connection) {
            throw ContractViolation::validation('A connection id is required.');
        }

        return $this->records->connection($tx, $connectionId->value) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such connection in this Silo.');
    }

    /** @param array<string, mixed> $c */
    private function secret(array $c, string $name): string
    {
        $ref = $c['secret_refs'][$name] ?? null;

        return \is_string($ref) && \is_string($this->vault[$ref] ?? null) && $this->vault[$ref] !== '' ? $this->vault[$ref] : '';
    }

    /** @return array{flood_cap_per_minute: int, retention_days: int, max_image_bytes: int, reason: string} */
    private function settings(WorkTransaction $tx): array
    {
        $s = $this->records->settings($tx) ?? ['flood_cap_per_minute' => ChannelRules::DEFAULT_FLOOD_CAP_PER_MINUTE,
            'retention_days' => ChannelRules::DEFAULT_RETENTION_DAYS, 'max_image_bytes' => null, 'reason' => 'Defaults (D60).'];
        $s['max_image_bytes'] ??= ChannelRules::DEFAULT_MAX_IMAGE_BYTES;

        return $s;
    }

    private function report(string $connectionId): void
    {
        try {
            if ($this->signals !== null) {
                SecurityEvent::webhookRejected('channels:' . $connectionId)->reportTo($this->signals, null);
            }
        } catch (\Throwable) {
            // Reporting never changes the answer.
        }
    }

    /** @param callable(): array<string, mixed> $fn @return array<string, mixed>|null */
    private static function parse(callable $fn): ?array
    {
        try {
            return $fn();
        } catch (SiloKitException $e) {
            if ($e->errorCode === ErrorCode::WebhookRejected) {
                throw $e;
            }

            return null; // a sender that is not a phone number, or a malformed field
        } catch (\Throwable) {
            return null;
        }
    }

    /** Content within the contract's limits (channels/inbound-content): longer text is cut, not refused. @param array<string, mixed> $c */
    private static function bounded(array $c): array
    {
        return match ($c['type']) {
            'text' => ['type' => 'text', 'text' => mb_substr($c['text'], 0, 4096)],
            'reply' => ['type' => 'reply', 'reply_id' => mb_substr((string) $c['reply_id'], 0, 256), 'title' => mb_substr((string) $c['title'], 0, 256)],
            'location' => ['type' => 'location', 'latitude' => max(-90.0, min(90.0, (float) $c['latitude'])), 'longitude' => max(-180.0, min(180.0, (float) $c['longitude'])),
                'name' => $c['name'] === null ? null : mb_substr((string) $c['name'], 0, 256)],
            'image' => ['type' => 'image', 'content_type' => (string) $c['content_type'], 'size' => null,
                'caption' => $c['caption'] === null ? null : mb_substr((string) $c['caption'], 0, 4096)],
            default => ['type' => 'unsupported', 'provider_type' => (string) $c['provider_type']],
        };
    }

    /**
     * An https URL, at most 2048 characters once filled in. It may hold `{connection_id}` once, which createConnection
     * fills in with the new id: Twilio signs the exact URL, and a route that carries the id cannot be known earlier.
     */
    private static function webhookUrl(string $url): bool
    {
        $filled = str_replace(self::URL_ID, 'chn_' . str_repeat('0', 26), $url);

        return substr_count($url, self::URL_ID) <= 1 && !str_contains($filled, '{') && !str_contains($filled, '}')
            && str_starts_with($filled, 'https://') && \strlen($filled) <= 2048 && filter_var($filled, FILTER_VALIDATE_URL) !== false;
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function connectionRequest(array $r): array
    {
        $fields = ['provider', 'provider_number_ref', 'number', 'mode', 'graph_api_version', 'webhook_url', 'secret_refs', 'reason'];
        if (array_diff(array_keys($r), $fields) !== [] || !\in_array($r['provider'] ?? null, ['meta', 'twilio'], true)) {
            throw ContractViolation::validation('A connection request is {provider meta or twilio, provider_number_ref, number, mode, graph_api_version, webhook_url, secret_refs, reason}.');
        }
        $meta = $r['provider'] === 'meta';
        $ok = \in_array($r['mode'] ?? null, ['test', 'live'], true)
            && \is_string($r['number'] ?? null) && preg_match('/^\+[1-9][0-9]{6,14}$/D', $r['number']) === 1
            && \is_string($r['provider_number_ref'] ?? null)
            && preg_match($meta ? '/^[0-9]{5,32}$/D' : '/^\+[1-9][0-9]{6,14}$/D', $r['provider_number_ref']) === 1
            && ($meta ? \is_string($r['graph_api_version'] ?? null) && preg_match('/^v[0-9]{1,3}\.[0-9]$/D', $r['graph_api_version']) === 1 : ($r['graph_api_version'] ?? null) === null)
            && \is_string($r['webhook_url'] ?? null) && self::webhookUrl($r['webhook_url'])
            && \is_array($r['secret_refs'] ?? null) && self::reason($r['reason'] ?? null);
        $names = $ok ? array_keys($r['secret_refs']) : [];
        sort($names);
        $expected = self::SECRETS[$r['provider']];
        sort($expected);
        if (!$ok || $names !== $expected) {
            throw ContractViolation::validation($meta ? 'A Meta connection has a phone_number_id, a Graph API version (v21.0), an https webhook_url and vault references app_secret, verify_token and access_token.'
                : 'A Twilio connection has its sender number, no Graph API version, an https webhook_url and vault references account_sid and auth_token.');
        }
        foreach ($r['secret_refs'] as $ref) {
            if (!\is_string($ref) || preg_match('/^vault:\/\/[A-Za-z0-9\/_.-]+$/D', $ref) !== 1) {
                throw ContractViolation::validation('Secrets are vault references (vault://…), never values.');
            }
        }
        ksort($r['secret_refs']);
        $r['graph_api_version'] ??= null;

        return $r;
    }

    private static function reason(mixed $reason): bool
    {
        return \is_string($reason) && trim($reason) !== '' && preg_match('/^.{1,500}$/Dsu', $reason) === 1;
    }

    /** @return array<string, mixed> contracts channels/inbound-message */
    private static function contract(array $row): array
    {
        return array_diff_key($row, array_flip(PgChannelRecords::INTERNAL));
    }
}
