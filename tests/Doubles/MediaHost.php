<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Doubles;

use SiloKit\Channels\Media\MediaHttp;
use SiloKit\Channels\Media\MediaResponse;
use SiloKit\Contracts\Communications\TransportFailure;

/**
 * A local stand-in for Meta's and Twilio's media hosts (D67): answers by URL, writes bodies as a real transfer would
 * (stopping past the cap), and remembers every request with its headers.
 */
final class MediaHost implements MediaHttp
{
    /** @var array<string, array{status: int, body?: string, location?: string}|'timeout'> */
    public array $routes = [];
    /** @var array<string, int|'timeout'> DELETE url => status */
    public array $deletes = [];
    /** @var list<array{method: string, url: string, headers: array<string, string>}> */
    public array $requests = [];

    public function get(string $url, array $headers, $sink, int $maxBytes, int $timeoutSeconds): MediaResponse
    {
        $this->requests[] = ['method' => 'GET', 'url' => $url, 'headers' => $headers];
        $route = $this->routes[$url] ?? ['status' => 404];
        if ($route === 'timeout') {
            throw new TransportFailure('No answer from the media host (curl error 28).');
        }
        $body = $route['body'] ?? '';
        if (\strlen($body) > $maxBytes) {
            fwrite($sink, substr($body, 0, $maxBytes));

            return new MediaResponse($route['status'], null, $maxBytes, true);
        }
        fwrite($sink, $body);

        return new MediaResponse($route['status'], $route['location'] ?? null, \strlen($body), false);
    }

    public function delete(string $url, array $headers, int $timeoutSeconds): int
    {
        $this->requests[] = ['method' => 'DELETE', 'url' => $url, 'headers' => $headers];
        $status = $this->deletes[$url] ?? 404;
        if ($status === 'timeout') {
            throw new TransportFailure('No answer from the media host (curl error 28).');
        }

        return $status;
    }

    /** @return list<string> */
    public function urls(string $method = 'GET'): array
    {
        return array_values(array_map(static fn (array $r): string => $r['url'], array_filter($this->requests, static fn (array $r): bool => $r['method'] === $method)));
    }
}
