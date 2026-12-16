<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Doubles;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\Effect;
use SiloKit\Contracts\Policy\PolicyDecision;
use SiloKit\Contracts\Policy\PolicyRequest;

/** Allows everything except the denied actions, and remembers every request. */
final class Authorizer implements Authorization
{
    /** @var list<PolicyRequest> */
    public array $requests = [];
    /** @var list<string> */
    public array $deny = [];

    public function authorize(PolicyRequest $request, bool $sensitive = false): PolicyDecision
    {
        $this->requests[] = $request;
        if (\in_array($request->action, $this->deny, true)) {
            throw new SiloKitException(ErrorCode::PolicyDenied, "{$request->action} denied.");
        }

        return new PolicyDecision(Id::generate(IdType::Decision), Effect::Allow, ['test'], 'allowed in tests', '1.0.0');
    }
}
