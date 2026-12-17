<?php

declare(strict_types=1);

namespace SiloKit\Channels\Media;

use SiloKit\Contracts\Communications\TransportFailure;

/**
 * MediaHttp over ext-curl: HTTPS only, certificates verified, no redirects followed, the body written to the sink
 * and the transfer stopped as soon as it passes the cap. A failure names the curl error number only.
 *
 * @internal
 */
final class CurlMediaHttp implements MediaHttp
{
    public function __construct()
    {
        if (!\function_exists('curl_init')) {
            throw new \LogicException('Fetching media needs ext-curl.');
        }
    }

    public function get(string $url, array $headers, $sink, int $maxBytes, int $timeoutSeconds): MediaResponse
    {
        $written = 0;
        $overCap = false;
        $location = null;
        $h = $this->open($url, $headers, $timeoutSeconds);
        curl_setopt_array($h, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }

                return \strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($_, string $chunk) use ($sink, $maxBytes, &$written, &$overCap): int {
                if ($written + \strlen($chunk) > $maxBytes) {
                    $overCap = true;

                    return 0; // stops the transfer
                }
                $written += (int) fwrite($sink, $chunk);

                return \strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($h);
            if ($ok === false && !$overCap) {
                throw new TransportFailure('No answer from the media host (curl error ' . curl_errno($h) . ').');
            }

            return new MediaResponse((int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $location, $written, $overCap);
        } finally {
            curl_close($h);
        }
    }

    public function delete(string $url, array $headers, int $timeoutSeconds): int
    {
        $h = $this->open($url, $headers, $timeoutSeconds);
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true]);
        try {
            if (curl_exec($h) === false) {
                throw new TransportFailure('No answer from the media host (curl error ' . curl_errno($h) . ').');
            }

            return (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($h);
        }
    }

    /** @param array<string, string> $headers @return \CurlHandle */
    private function open(string $url, array $headers, int $timeoutSeconds): \CurlHandle
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \LogicException('Media is fetched over HTTPS only.');
        }
        $h = curl_init($url);
        curl_setopt_array($h, [
            CURLOPT_HTTPHEADER => array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($headers), $headers),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeoutSeconds)),
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
        ]);

        return $h;
    }
}
