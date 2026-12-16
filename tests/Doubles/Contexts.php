<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Doubles;

use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;

final class Contexts
{
    public static function service(string $silo = 'SILO-SHOP'): SiloContext
    {
        return new SiloContext(SiloId::of($silo), Principal::service(Id::generate(IdType::ServicePrincipal)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext(null, null, AuthenticationAssurance::SingleFactor, RiskLevel::Low),
            ['app'], 'silo_main', new \DateTimeImmutable());
    }
}
