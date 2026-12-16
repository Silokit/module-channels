<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Conformance;

use Opis\JsonSchema\Validator;

final class ManifestConformanceTest extends ContractsTestCase
{
    public function testTheModuleManifestIsValidAndLeastPrivilege(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'));
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        self::assertTrue($v->validate($manifest, 'https://silokit.local/contracts/schemas/module/manifest.schema.json')->isValid());
        self::assertSame('optional', $manifest->class);
        self::assertSame('via_core_repositories', $manifest->permissions->database, 'through Core\'s units of work only');
        self::assertSame([], $manifest->permissions->network_hosts, 'channels receives; it calls no provider (module-communications sends)');
        self::assertSame(['vault://channels'], $manifest->permissions->secrets);
    }
}
