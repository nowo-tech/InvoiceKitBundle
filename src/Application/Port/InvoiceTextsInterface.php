<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Port;

/**
 * The kit's translated texts (domain `NowoInvoiceKitBundle`) in a given locale: legal mentions frozen at issue, the
 * default e-mail subject and body. Symfony's translator in Infrastructure.
 */
interface InvoiceTextsInterface
{
    /**
     * The text of a key in a locale.
     *
     * @param array<string, string> $parameters
     */
    public function translate(string $key, array $parameters, string $locale): string;
}
