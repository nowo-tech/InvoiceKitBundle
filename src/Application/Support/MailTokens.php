<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Application\Port\InvoiceTextsInterface;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Value\Money;

use function preg_replace;
use function str_contains;
use function strtr;

/**
 * The e-mail tokens of an invoice (contract §10): `{number}`, `{customer}`, `{total}`, `{due_date}`, `{issuer}`, and
 * since block D `{outstanding}` and `{pay_link}` (the host's *Pay* link, empty without one). A body without
 * `{pay_link}` gets the kit's translated *Pay online* line appended when there is a link. Pure.
 *
 * @internal
 */
final class MailTokens
{
    /**
     * The token map.
     *
     * @return array<string, string>
     */
    public static function of(Invoice $invoice, ?string $payLink): array
    {
        $issuer = $invoice->getIssuerSnapshot() ?? [];

        return [
            '{number}'      => (string) $invoice->getNumber(),
            '{customer}'    => $invoice->getCustomer()->legalName ?? '',
            '{total}'       => Money::format($invoice->getTotalMinor(), $invoice->getCurrencyExponent()) . ' ' . $invoice->getCurrency(),
            '{due_date}'    => $invoice->getDueDate()->value ?? '',
            '{issuer}'      => $issuer['trade_name'] ?? $issuer['legal_name'] ?? '',
            '{outstanding}' => Money::format($invoice->getOutstandingMinor(), $invoice->getCurrencyExponent()) . ' ' . $invoice->getCurrency(),
            '{pay_link}'    => $payLink ?? '',
        ];
    }

    /**
     * The subject with its tokens replaced, on one line.
     *
     * @param array<string, string> $tokens
     */
    public static function subject(string $template, array $tokens): string
    {
        return (string) preg_replace('/[\r\n]+/', ' ', strtr($template, $tokens));
    }

    /**
     * The body with its tokens replaced, and the *Pay online* line appended when the template has no `{pay_link}`.
     *
     * @param array<string, string> $tokens
     */
    public static function body(string $template, array $tokens, InvoiceTextsInterface $texts, string $locale): string
    {
        $body = strtr($template, $tokens);
        $link = $tokens['{pay_link}'] ?? '';
        if ($link !== '' && !str_contains($template, '{pay_link}')) {
            $body .= "\n\n" . $texts->translate('mail.pay_link', ['%link%' => $link], $locale);
        }

        return $body;
    }
}
