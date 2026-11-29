<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

/**
 * A host series catalogue answering {@see TestState::$series} (every type; the kit filters foreign types).
 */
final readonly class TestSeriesProvider implements InvoiceSeriesProviderInterface
{
    public function __construct(private TestState $state)
    {
    }

    public function seriesFor(TenantRef $tenant, DocumentType $type): array
    {
        return $this->state->series;
    }

    public function defaultSeriesKey(TenantRef $tenant, DocumentType $type): ?string
    {
        return $this->state->defaultSeries;
    }
}
