<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Doubles;

use SiloKit\Contracts\Time\Timestamp;

final class Clock implements \SiloKit\Contracts\Time\Clock
{
    public Timestamp $at;

    public function __construct(string $at = '2026-12-16T08:00:00Z')
    {
        $this->at = Timestamp::parse($at);
    }

    public function now(): Timestamp
    {
        return $this->at;
    }

    public function set(string $at): void
    {
        $this->at = Timestamp::parse($at);
    }
}
