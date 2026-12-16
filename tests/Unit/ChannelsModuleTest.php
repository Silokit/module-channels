<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Channels\ChannelsModule;

final class ChannelsModuleTest extends TestCase
{
    public function testRegistryNameMatchesTheManifest(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($manifest['name'], ChannelsModule::name(), 'Core refuses an extension whose name differs from its manifest');
    }

    public function testCoreFindsTheModuleThroughComposer(): void
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $provider = $composer['extra']['silokit']['provider'] ?? null;
        self::assertSame(ChannelsModule::class, $provider, 'Boot::providers() reads extra.silokit.provider; without it Core says the module is not installed');
        self::assertTrue(is_subclass_of($provider, \SiloKit\Contracts\Module\Provider::class));
    }
}
