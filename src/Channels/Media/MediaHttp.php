<?php

declare(strict_types=1);

namespace SiloKit\Channels\Media;

/**
 * The only way module-channels reaches a provider's media (D67, rule channels.media-fetch): one request at a time,
 * no redirect followed (MediaFetcher checks each one), HTTPS only, certificates verified. Implementations throw
 * SiloKit\Contracts\Communications\TransportFailure when no answer came (network, TLS or timeout), naming no URL,
 * header or body.
 *
 * @internal
 */
interface MediaHttp
{
    /**
     * Writes the body into $sink, stopping once more than $maxBytes have come.
     *
     * @param array<string, string> $headers
     * @param resource $sink
     */
    public function get(string $url, array $headers, $sink, int $maxBytes, int $timeoutSeconds): MediaResponse;

    /** @param array<string, string> $headers @return int the HTTP status */
    public function delete(string $url, array $headers, int $timeoutSeconds): int;
}
