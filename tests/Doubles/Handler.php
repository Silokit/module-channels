<?php

declare(strict_types=1);

namespace SiloKit\Channels\Tests\Doubles;

use SiloKit\Contracts\Channels\InboundHandler;
use SiloKit\Contracts\Channels\InboundHandoff;

/** Remembers each hand-off; fails while $failures is above zero. */
final class Handler implements InboundHandler
{
    /** @var list<InboundHandoff> */
    public array $handed = [];
    public int $failures = 0;
    /** @var (\Closure(InboundHandoff): void)|null runs inside the hand-off, as an application's handler would (D67: fetchMedia) */
    public ?\Closure $during = null;

    public function handle(InboundHandoff $handoff): void
    {
        $this->handed[] = $handoff;
        if ($this->during !== null) {
            ($this->during)($handoff);
        }
        if ($this->failures > 0) {
            --$this->failures;
            throw new \RuntimeException('the application failed');
        }
    }

    /** @return list<string> the texts or reply ids, in hand-off order */
    public function texts(): array
    {
        return array_map(static fn (InboundHandoff $h): string => (string) ($h->content['text'] ?? $h->content['reply_id'] ?? $h->content['type']), $this->handed);
    }
}
