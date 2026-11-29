<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A reference to a customer record of the host (`crm.company:…`, `crm.contact:…`); the snapshot is what the invoice keeps.
 */
final readonly class CustomerRef
{
    /**
     * @throws InvalidArgumentException a malformed type or id
     */
    public function __construct(public string $type, public string $id)
    {
        TypedRef::check($type, $id);
    }

    /**
     * The reference written `type:id`.
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $value): self
    {
        [$type, $id] = TypedRef::split($value);

        return new self($type, $id);
    }

    /**
     * The reference written `type:id`.
     */
    public function toString(): string
    {
        return $this->type . ':' . $this->id;
    }
}
