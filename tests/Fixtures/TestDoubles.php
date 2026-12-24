<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Closure;
use DateTimeImmutable;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\RenderMode;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAccessCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceAuditSinkInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceCustomerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceDocumentRendererInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceExchangeRateProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceFeatureGateInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssueParticipantInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceMailSenderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSourceProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxRateCatalogueInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceViesCheckerInterface;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;
use Nowo\InvoiceKitBundle\Domain\Tax\BundledTaxRateCatalogue;
use Nowo\InvoiceKitBundle\Domain\Value\ActorRef;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerOption;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSentMailRef;
use Nowo\InvoiceKitBundle\Domain\Value\RecipientOption;
use Nowo\InvoiceKitBundle\Domain\Value\RenderedPdf;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TaxRateOption;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;
use RuntimeException;

use function count;

/**
 * Test doubles of every host port, answering from {@see TestState}.
 */
final readonly class TestDoubles implements InvoiceFeatureGateInterface, InvoiceAccessCheckerInterface, InvoiceAuditSinkInterface, InvoiceDocumentRendererInterface, InvoiceMailSenderInterface, InvoiceCustomerProviderInterface, InvoiceExchangeRateProviderInterface, InvoiceIssueParticipantInterface, InvoiceSourceProviderInterface, InvoiceViesCheckerInterface, InvoiceTaxRateCatalogueInterface
{
    public function __construct(private TestState $state)
    {
    }

    public function isEnabled(TenantRef $tenant): bool
    {
        return $this->state->gate;
    }

    public function isGranted(InvoicePermission $permission, TenantRef $tenant, ActorRef $actor): bool
    {
        return $this->state->grants[$permission->value] ?? false;
    }

    public function record(AuditEntry $entry): void
    {
        $this->state->audit[] = $entry;
    }

    public function render(InvoiceDocument $document, InvoiceBrand $brand, RenderMode $mode): RenderedPdf
    {
        if ($this->state->failRender) {
            throw new RuntimeException('render failed');
        }
        $hook = $this->state->onRender;
        if ($hook instanceof Closure) {
            $this->state->onRender = null;
            $hook();
        }
        $this->state->rendered[] = $document;

        return new RenderedPdf('%PDF-1.4 ' . $mode->value . ' ' . ($document->number ?? 'draft') . ' ' . count($this->state->rendered));
    }

    public function send(InvoiceOutgoingMail $mail): InvoiceSentMailRef
    {
        if ($this->state->failMail) {
            throw new RuntimeException('mail failed');
        }
        $hook = $this->state->onMail;
        if ($hook instanceof Closure) {
            $this->state->onMail = null;
            $hook();
        }
        $this->state->mails[] = $mail;

        return new InvoiceSentMailRef('msg-' . count($this->state->mails));
    }

    public function search(TenantRef $tenant, string $text, int $limit): array
    {
        $out = [];
        foreach ($this->state->customers as $key => $customer) {
            $out[] = new CustomerOption(CustomerRef::parse($key), $customer->legalName);
        }

        return $out;
    }

    public function snapshot(TenantRef $tenant, CustomerRef $customer): ?CustomerSnapshot
    {
        return $this->state->customers[$customer->toString()] ?? null;
    }

    public function contacts(TenantRef $tenant, CustomerRef $customer): array
    {
        $snapshot = $this->snapshot($tenant, $customer);

        return $snapshot?->email === null ? [] : [new RecipientOption($snapshot->email)];
    }

    public function perEur(Currency $currency, DateImmutable $on): ?ExchangeRate
    {
        if ($this->state->failRates) {
            throw new RuntimeException('rates failed');
        }
        ++$this->state->rateCalls;
        $rate = $this->state->rates[$currency->code] ?? null;
        if ($rate === null) {
            return null;
        }

        // latestPublished: the rate keeps its own (earlier) date, as the ECB's latest rate on a weekend or a holiday.
        return new ExchangeRate($rate->currency, $rate->perEurE6, $this->state->latestPublished ? $rate->date : $on, $rate->source);
    }

    public function rates(string $country, DateImmutable $on): array
    {
        // A dated catalogue: from `rateChangeOn` the Spanish general rate is 22 % (recargo 6.2 %) instead of 21 %.
        if ($this->state->rateChangeOn !== null && $country === 'ES' && $on->value >= $this->state->rateChangeOn) {
            return [new TaxRateOption(220_000, 'rate.general', 62_000), new TaxRateOption(100_000, 'rate.reduced', 14_000), new TaxRateOption(0, 'rate.zero', 0)];
        }

        return (new BundledTaxRateCatalogue())->rates($country, $on);
    }

    /**
     * The VIES answer of the state.
     */
    public function check(string $country, string $vatNumber): ViesResult
    {
        $this->state->viesChecks[] = $country . ':' . $vatNumber;
        if ($this->state->vies instanceof RuntimeException) {
            throw $this->state->vies;
        }

        return new ViesResult($this->state->vies, $this->state->vies === ViesStatus::Valid ? 'consult-1' : null, new DateTimeImmutable('2026-11-29 10:00:00'));
    }

    public function participate(IssuedInvoiceRecord $record): VerifactuStatus
    {
        if ($this->state->failParticipant instanceof RuntimeException) {
            throw $this->state->failParticipant;
        }
        $this->state->participations[] = $record;

        return $this->state->verifactu;
    }

    public function type(): string
    {
        return 'test.quote';
    }

    public function document(TenantRef $tenant, SourceRef $source): ?SourceDocument
    {
        return $this->state->sources[$source->toString()] ?? null;
    }
}
