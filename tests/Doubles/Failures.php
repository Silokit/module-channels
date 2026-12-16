<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Doubles;

use SiloKit\Contracts\Communications\DeliveryFailures;
use SiloKit\Contracts\Context\SiloContext;

final class Failures implements DeliveryFailures
{
    /** @var list<array{string, string, string, string}> */
    public array $recorded = [];

    public function recordDeliveryFailure(SiloContext $context, string $provider, string $providerMessageId, string $code, string $failedAt): void
    {
        $this->recorded[] = [$provider, $providerMessageId, $code, $failedAt];
    }
}
