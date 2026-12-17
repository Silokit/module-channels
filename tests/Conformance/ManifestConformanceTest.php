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
        self::assertSame(['api.twilio.com', 'graph.facebook.com', 'lookaside.fbsbx.com', '*.twiliocdn.com'], $manifest->permissions->network_hosts,
            'only the providers\' media hosts, to fetch and delete images (D67); module-communications sends');
        self::assertContains('FETCH_MEDIA', $manifest->permissions->actions);
        self::assertSame(['vault://channels'], $manifest->permissions->secrets);
    }
}
