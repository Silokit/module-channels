<?php

declare(strict_types=1);

namespace SiloKit\Channels;

use SiloKit\Contracts\Module\Extension;

/**
 * Registry entry for the channels module: `$kit->extension('channels')`.
 * Skeleton only. Its capabilities come after its contracts are drafted in Silokit/contracts.
 */
final class ChannelsExtension implements Extension
{
    public static function name(): string
    {
        return 'channels';
    }
}
