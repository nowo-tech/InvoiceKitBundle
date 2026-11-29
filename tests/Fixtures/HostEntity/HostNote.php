<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures\HostEntity;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entity of the host on the shared entity manager (the runner must not flush its pending changes).
 */
#[ORM\Entity]
#[ORM\Table(name: 'host_note')]
class HostNote
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 36)]
        public string $id,
        #[ORM\Column(length: 100)]
        public string $text,
    ) {
    }
}
