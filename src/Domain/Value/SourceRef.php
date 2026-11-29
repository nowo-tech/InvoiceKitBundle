<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A reference to a source document of the host (`crm.quote:…`, `crm.deal:…`), handled by the tagged source provider of its type.
 */
final readonly class SourceRef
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
