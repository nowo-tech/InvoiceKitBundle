<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;

/**
 * The acting person of the current call (default: the signed-in user's identifier). Null answers 404.
 */
interface InvoiceActorResolverInterface
{
    /**
     * The actor of the current call.
     */
    public function current(): ?ActorRef;
}
