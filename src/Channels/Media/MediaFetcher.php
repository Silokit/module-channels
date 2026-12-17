<?php

declare(strict_types=1);

namespace SiloKit\Channels\Media;

use SiloKit\Contracts\Channels\ChannelRules;
use SiloKit\Contracts\Channels\InboundMedia;
use SiloKit\Contracts\Communications\TransportFailure;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;

/**
 * Fetches one inbound image from its provider and checks it (D67, rules channels.media-fetch and
 * channels.media-sniff); deletes a Twilio message's media (I7).
 *
 * - Meta: the media id is looked up on the Graph API for a fresh download URL, which is then fetched; both with
 *   the connection's access token. Meta's SHA-256 (from the webhook, else from the lookup) must match.
 * - Twilio: the media URL from the webhook, with the account's credentials sent to api.twilio.com only; Twilio
 *   redirects to its media host, which gets no credentials.
 *
 * Every URL and redirect is checked against the provider's hosts; at most three redirects; 15 seconds in all. The
 * body is read in full into a temporary stream (deleted when closed) up to the Silo's cap, then its type is
 * sniffed and its hash taken. The bytes are never changed.
 *
 * Provider answers: 400, 404 and 410 mean the media is gone (MEDIA_UNAVAILABLE); 401, 403, 408, 429 and 5xx, a
 * timeout or no answer are a TransportFailure, which the handler may let through to be retried.
 *
 * @internal
 */
final class MediaFetcher
{
    private const LOOKUP_MAX_BYTES = 65536;
    private const GONE = [400, 404, 410];

    public function __construct(private readonly MediaHttp $http)
    {
    }

    /**
     * @param array{provider: string, graph_api_version: ?string} $connection
     * @param array<string, string> $secrets access_token (Meta), or account_sid and auth_token (Twilio)
     * @param array{ref: string, sha256: ?string} $media the sealed part
     */
    public function fetch(Id $inboundId, array $connection, #[\SensitiveParameter] array $secrets, #[\SensitiveParameter] array $media,
        string $claimedType, int $cap): InboundMedia
    {
        $deadline = hrtime(true) + ChannelRules::MEDIA_TIMEOUT_SECONDS * 1_000_000_000;
        $provider = $connection['provider'];
        $expected = $media['sha256'];
        if ($provider === 'meta') {
            $token = $secrets['access_token'] ?? '';
            if ($token === '') {
                throw new TransportFailure('The connection has no access token.');
            }
            $auth = ['Authorization' => 'Bearer ' . $token];
            $lookup = $this->lookup('https://graph.facebook.com/' . $connection['graph_api_version'] . '/' . rawurlencode($media['ref']), $auth, $deadline);
            if (isset($lookup['file_size']) && \is_int($lookup['file_size']) && $lookup['file_size'] > $cap) {
                throw new SiloKitException(ErrorCode::MediaRefused, 'Larger than the Silo allows.');
            }
            $fromLookup = self::hex($lookup['sha256'] ?? null);
            if ($expected !== null && $fromLookup !== null && !hash_equals($expected, $fromLookup)) {
                throw new SiloKitException(ErrorCode::MediaRefused, 'The provider gave two different hashes.');
            }
            $expected ??= $fromLookup;
            $url = $lookup['url'] ?? null;
            if (!\is_string($url)) {
                throw new SiloKitException(ErrorCode::MediaUnavailable, 'The provider gave no download URL.');
            }
            $headersFor = static fn (string $u): array => $auth;
        } else {
            $sid = $secrets['account_sid'] ?? '';
            $token = $secrets['auth_token'] ?? '';
            if ($sid === '' || $token === '') {
                throw new TransportFailure('The connection has no Twilio credentials.');
            }
            $basic = ['Authorization' => 'Basic ' . base64_encode($sid . ':' . $token)];
            $url = $media['ref'];
            $headersFor = static fn (string $u): array => parse_url($u, PHP_URL_HOST) === 'api.twilio.com' ? $basic : [];
        }

        $sink = fopen('php://temp/maxmemory:1048576', 'w+b');
        try {
            $size = $this->follow($provider, $url, $headersFor, $sink, $cap, $deadline);
            rewind($sink);
            $head = (string) fread($sink, 12);
            rewind($sink);
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $sink);
            $sha256 = hash_final($ctx);
            $checked = ChannelRules::mediaCheck($claimedType, $head, $size, $cap, $sha256, $expected);
            rewind($sink);
            $result = new InboundMedia($inboundId, $checked['content_type'], $checked['size'], $checked['sha256'], $sink);
            $sink = null;

            return $result;
        } finally {
            if ($sink !== null) {
                fclose($sink);
            }
        }
    }

    /**
     * Deletes every media item of a Twilio message (I7); a message or media already gone counts as deleted.
     *
     * @param array<string, string> $secrets account_sid and auth_token
     * @throws TransportFailure when Twilio did not confirm
     */
    public function deleteTwilioMedia(#[\SensitiveParameter] array $secrets, string $messageSid): void
    {
        $sid = $secrets['account_sid'] ?? '';
        $token = $secrets['auth_token'] ?? '';
        if ($sid === '' || $token === '' || preg_match('/^[A-Z]{2}[0-9a-zA-Z]{1,64}$/D', $messageSid) !== 1) {
            throw new TransportFailure('Cannot ask Twilio to delete this media.');
        }
        $auth = ['Authorization' => 'Basic ' . base64_encode($sid . ':' . $token)];
        $base = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages/' . rawurlencode($messageSid) . '/Media';
        $sink = fopen('php://memory', 'w+b');
        try {
            $r = $this->http->get($base . '.json', $auth, $sink, self::LOOKUP_MAX_BYTES, ChannelRules::MEDIA_TIMEOUT_SECONDS);
            if ($r->status === 404) {
                return;
            }
            if ($r->status !== 200 || $r->overCap) {
                throw new TransportFailure("Twilio answered {$r->status} listing media.");
            }
            rewind($sink);
            $list = json_decode((string) stream_get_contents($sink), true);
        } finally {
            fclose($sink);
        }
        foreach (\is_array($list['media_list'] ?? null) ? $list['media_list'] : [] as $item) {
            $me = $item['sid'] ?? null;
            if (!\is_string($me) || preg_match('/^ME[0-9a-f]{32}$/D', $me) !== 1) {
                continue;
            }
            $status = $this->http->delete($base . '/' . $me . '.json', $auth, ChannelRules::MEDIA_TIMEOUT_SECONDS);
            if ($status !== 204 && $status !== 404) {
                throw new TransportFailure("Twilio answered {$status} deleting media.");
            }
        }
    }

    /** @param array<string, string> $auth @return array<string, mixed> */
    private function lookup(string $url, array $auth, int $deadline): array
    {
        $sink = fopen('php://memory', 'w+b');
        try {
            if (!ChannelRules::mediaUrlAllowed('meta', $url)) {
                throw new SiloKitException(ErrorCode::MediaRefused);
            }
            $r = $this->http->get($url, $auth, $sink, self::LOOKUP_MAX_BYTES, self::remaining($deadline));
            self::answer($r->status);
            if ($r->status !== 200 || $r->overCap) {
                throw new SiloKitException(ErrorCode::MediaUnavailable, 'The provider did not describe the media.');
            }
            rewind($sink);
            $data = json_decode((string) stream_get_contents($sink), true);

            return \is_array($data) ? $data : throw new SiloKitException(ErrorCode::MediaUnavailable, 'The provider did not describe the media.');
        } finally {
            fclose($sink);
        }
    }

    /**
     * GETs the URL, following at most three redirects, each checked (rule channels.media-fetch). @param resource $sink
     *
     * @param \Closure(string): array<string, string> $headersFor
     * @return int the bytes read
     */
    private function follow(string $provider, string $url, \Closure $headersFor, $sink, int $cap, int $deadline): int
    {
        $chain = [$url];
        while (true) {
            ChannelRules::assertMediaRedirects($provider, $chain);
            ftruncate($sink, 0);
            rewind($sink);
            $current = $chain[\count($chain) - 1];
            $r = $this->http->get($current, $headersFor($current), $sink, $cap, self::remaining($deadline));
            if ($r->overCap) {
                throw new SiloKitException(ErrorCode::MediaRefused, 'Larger than the Silo allows.');
            }
            if (\in_array($r->status, [301, 302, 303, 307, 308], true)) {
                if ($r->location === null || $r->location === '') {
                    throw new SiloKitException(ErrorCode::MediaRefused, 'A redirect without a location.');
                }
                $chain[] = self::resolve($current, $r->location);
                continue;
            }
            self::answer($r->status);
            if ($r->status !== 200) {
                throw new SiloKitException(ErrorCode::MediaUnavailable, "The provider answered {$r->status}.");
            }

            return $r->bytes;
        }
    }

    private static function answer(int $status): void
    {
        if (\in_array($status, self::GONE, true)) {
            throw new SiloKitException(ErrorCode::MediaUnavailable, 'The provider no longer has the media.');
        }
        if ($status === 0 || \in_array($status, [401, 403, 408, 429], true) || $status >= 500) {
            throw new TransportFailure("The media host answered {$status}.");
        }
    }

    private static function remaining(int $deadline): int
    {
        $left = intdiv($deadline - hrtime(true), 1_000_000_000);
        if ($left < 1) {
            throw new TransportFailure('Fetching the media took too long.');
        }

        return $left;
    }

    /** A Location may be relative to the URL it came from. */
    private static function resolve(string $base, string $location): string
    {
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $location) === 1) {
            return $location;
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($b['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');

        return $origin . $dir . $location;
    }

    /** Meta's SHA-256 as lowercase hex (it may come as Base64), or null. */
    private static function hex(mixed $digest): ?string
    {
        if (!\is_string($digest)) {
            return null;
        }
        if (preg_match('/^[0-9a-fA-F]{64}$/D', $digest) === 1) {
            return strtolower($digest);
        }
        $raw = preg_match('#^[A-Za-z0-9+/]{43}=$#D', $digest) === 1 ? base64_decode($digest, true) : false;

        return $raw !== false && \strlen($raw) === 32 ? bin2hex($raw) : null;
    }
}
