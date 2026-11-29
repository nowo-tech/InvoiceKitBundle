<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceActorResolverInterface;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;

/**
 * The actor of {@see TestState}.
 */
final readonly class TestActorResolver implements InvoiceActorResolverInterface
{
    public function __construct(private TestState $state)
    {
    }

    public function current(): ?ActorRef
    {
        return $this->state->actor === null ? null : new ActorRef($this->state->actor);
    }
}
