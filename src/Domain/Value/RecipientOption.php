<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A suggested recipient of an invoice e-mail (the host's billing contacts of a customer).
 */
final readonly class RecipientOption
{
    /**
     * @throws InvalidArgumentException not an e-mail address
     */
    public function __construct(public string $email, public ?string $name = null)
    {
        if (!Text::isEmail($email)) {
            throw new InvalidArgumentException('Not an e-mail address.');
        }
    }
}
