<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Port\InvoicePaymentLinkProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The host's *Pay* link of an invoice (block D3, FR-042), asked outside every write unit: none without a provider,
 * for an invoice that cannot be paid or has nothing outstanding, when the provider throws (logged, no detail) or answers
 * anything but a plain `https://` URL ({@see PaymentRules::isPayLink()}). Stateless.
 *
 * @internal
 */
final readonly class PayLinks
{
    private LoggerInterface $logger;

    /**
     * Wires the host's provider (null: no link).
     */
    public function __construct(private ?InvoicePaymentLinkProviderInterface $provider = null, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Whether a provider is configured.
     */
    public function enabled(): bool
    {
        return $this->provider instanceof InvoicePaymentLinkProviderInterface;
    }

    /**
     * The link of the invoice, or null.
     */
    public function of(TenantRef $tenant, Invoice $invoice): ?string
    {
        if (!$this->provider instanceof InvoicePaymentLinkProviderInterface || !$invoice->allows(InvoiceAction::Pay) || $invoice->getOutstandingMinor() <= 0) {
            return null;
        }
        try {
            $url = $this->provider->linkFor($tenant, new InvoiceId($invoice->getId()), new Money($invoice->getOutstandingMinor(), Currency::of($invoice->getCurrency())));
        } catch (Throwable $e) {
            $this->logger->warning('nowo_invoice_kit: the payment link provider failed; no Pay link is shown.', ['exception' => $e::class]);

            return null;
        }

        return $url !== null && PaymentRules::isPayLink($url) ? $url : null;
    }
}
