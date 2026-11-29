<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Exception;

use RuntimeException;

/**
 * Invalid input (422): field → translation key of the problem (`lines.2.quantity` → `error.quantity`). `INPUT_001` by
 * default, `INV_004` for an unknown or unavailable series.
 */
final class InvalidInputException extends RuntimeException
{
    /** Generic invalid input. */
    public const INPUT = 'INPUT_001';

    /** Unknown or unavailable series. */
    public const SERIES = 'INV_004';

    /**
     * @param array<string, string> $errors field => translation key
     */
    public function __construct(public readonly array $errors, public readonly string $inputCode = self::INPUT)
    {
        parent::__construct('Invalid input.');
    }

    /**
     * One field error.
     */
    public static function field(string $field, string $key, string $code = self::INPUT): self
    {
        return new self([$field => $key], $code);
    }
}
