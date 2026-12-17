<?php

declare(strict_types=1);

namespace SiloKit\Channels;

use SiloKit\Channels\Media\CurlMediaHttp;
use SiloKit\Channels\Media\MediaFetcher;
use SiloKit\Channels\Postgres\PgChannelRecords;
use SiloKit\Contracts\Channels\Channels;
use SiloKit\Contracts\Channels\Conversations;
use SiloKit\Contracts\Communications\DeliveryFailures;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Module\Extension;
use SiloKit\Contracts\Module\HubServices;
use SiloKit\Contracts\Module\Provider;
use SiloKit\Contracts\Module\Services;

/**
 * WhatsApp in, as an application gets it (D60): `$kit->extension('channels')->channels`, booted by Core. Every call
 * shares Core's units of work, Policy and Audit. module-communications reaches `->conversations` to check the 24-hour
 * window and open a connection for sending.
 *
 * Configuration (the `channels` section):
 *   sealing_key_id: the key id that seals new inbound messages;
 * and at runtime, from the environment or a vault (vault://channels), never silokit.yaml:
 *   secrets.sealing: {key_id: secret ≥32 bytes, …} (earlier keys still open older messages),
 *   secrets.fingerprint: ≥32 bytes,
 *   secrets.vault: {vault reference: secret}, the connections' provider secrets (app secret, verify token, access
 *   token; Twilio account SID and auth token).
 * Images (D67) are fetched with ext-curl from the providers' media hosts; without ext-curl fetchMedia answers
 * MEDIA_UNAVAILABLE.
 * Live money is not yet enabled by a signed record (§21.2), so `production` counts as live money here: a test
 * connection (a provider sandbox) is refused there (rule channels.assertion).
 */
final class ChannelsModule implements Provider, Extension
{
    private function __construct(public readonly Channels $channels, public readonly Conversations $conversations)
    {
    }

    public static function name(): string
    {
        return 'channels';
    }

    public static function after(): array
    {
        return ['security'];
    }

    public static function boot(Services $services): Extension
    {
        $config = $services->config();
        $secrets = \is_array($config['secrets'] ?? null) ? $config['secrets'] : [];
        $sealing = $secrets['sealing'] ?? null;
        $keyId = $config['sealing_key_id'] ?? null;
        $fingerprint = $secrets['fingerprint'] ?? null;
        $vault = $secrets['vault'] ?? [];
        if (!\is_array($sealing) || !\is_string($keyId) || !\is_string($fingerprint) || !\is_array($vault)) {
            throw ContractViolation::validation('channels needs sealing_key_id, secrets.sealing, secrets.fingerprint and secrets.vault (from a vault).');
        }
        foreach ($vault as $ref => $value) {
            if (preg_match('/^vault:\/\/[A-Za-z0-9\/_.-]+$/D', (string) $ref) !== 1 || !\is_string($value)) {
                throw ContractViolation::validation('secrets.vault maps vault references to secrets.');
            }
        }
        $failures = $services instanceof HubServices
            ? static function () use ($services): ?DeliveryFailures {
                $c = $services->extension('communications');
                $messages = $c !== null && property_exists($c, 'messages') ? $c->messages : null;

                return $messages instanceof DeliveryFailures ? $messages : null;
            }
            : null;
        try {
            $service = new ChannelService($services->work(), $services->authorization(), $services->clock(), new PgChannelRecords(),
                new InboundSealer($sealing, $keyId), $fingerprint, $vault, $services->environment() === 'production', $services->signals(), $failures,
                \function_exists('curl_init') ? new MediaFetcher(new CurlMediaHttp()) : null);
        } catch (\InvalidArgumentException $e) {
            throw ContractViolation::validation($e->getMessage());
        }

        return new self($service, $service);
    }
}
