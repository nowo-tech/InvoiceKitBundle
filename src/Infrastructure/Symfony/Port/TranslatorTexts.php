<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The kit's texts through Symfony's translator (domain `NowoInvoiceKitBundle`), in the locale asked. Stateless.
 */
final readonly class TranslatorTexts implements InvoiceTextsInterface
{
    /** The translation domain. */
    public const DOMAIN = 'NowoInvoiceKitBundle';

    /**
     * Wires the translator.
     */
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function translate(string $key, array $parameters, string $locale): string
    {
        return $this->translator->trans($key, $parameters, self::DOMAIN, $locale);
    }
}
