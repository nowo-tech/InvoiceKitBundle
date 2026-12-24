<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Closure;
use Nowo\InvoiceKitBundle\Domain\Enum\VerifactuStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\ViesStatus;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Read\IssuedInvoiceRecord;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use RuntimeException;

/**
 * The mutable state of the test doubles (one public service per container): what they answer and what they saw.
 */
final class TestState
{
    /** @var list<AuditEntry> */
    public array $audit = [];

    /** @var list<InvoiceOutgoingMail> */
    public array $mails = [];

    /** @var list<InvoiceDocument> */
    public array $rendered = [];

    /** @var list<IssuedInvoiceRecord> */
    public array $participations = [];

    /** @var array<string, SourceDocument> */
    public array $sources = [];

    /** @var array<string, CustomerSnapshot> */
    public array $customers = [];

    /** @var array<string, ExchangeRate> currency => rate */
    public array $rates = [];

    /** @var list<object> */
    public array $events = [];

    public bool $failRender = false;

    /** Exchange rates keep their own date (the latest published rate) instead of the date asked. */
    public bool $latestPublished = false;

    /** How many times the exchange-rate port was asked. */
    public int $rateCalls = 0;

    public bool $failMail = false;

    public bool $failRates = false;

    /** Called (once, then cleared) inside the next render. */
    public ?Closure $onRender = null;

    /** Called (once, then cleared) inside the next mail hand-over, before it is recorded. */
    public ?Closure $onMail = null;

    public ?RuntimeException $failParticipant = null;

    public VerifactuStatus $verifactu = VerifactuStatus::Off;

    /** The VIES answer (a RuntimeException: the checker throws). */
    public ViesStatus|RuntimeException $vies = ViesStatus::Unavailable;

    /** With `tax.rate_catalogue` = TestDoubles: the date (Y-m-d) the Spanish general rate becomes 22 %. */
    public ?string $rateChangeOn = null;

    /** @var list<string> the VIES checks seen (country:number) */
    public array $viesChecks = [];

    public ?string $tenant = 'default';

    public bool $gate = true;

    /** @var array<string, bool> permission => granted */
    public array $grants = ['view' => true, 'issue' => true, 'manage' => true, 'amounts_view' => true];

    public ?string $actor = 'alice';

    public string $zone = 'Europe/Madrid';

    /** @var list<InvoiceSeries> series of TestSeriesProvider (empty: the kit default) */
    public array $series = [];

    public ?string $defaultSeries = null;
}
