<?php

declare(strict_types=1);

namespace SiloKit\Channels\Media;

/** @internal One answer: its status, its Location (a redirect), the bytes written and whether the cap stopped it. */
final class MediaResponse
{
    public function __construct(
        public readonly int $status,
        public readonly ?string $location,
        public readonly int $bytes,
        public readonly bool $overCap,
    ) {
    }
}
