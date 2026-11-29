<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

use function ucfirst;

/**
 * The default series provider: one series `default` per document type on `series.defaults` (validated at compile
 * time), labelled with `series.labels` (a readable name, never the format). Stateless.
 */
final readonly class ConfiguredSeriesProvider implements InvoiceSeriesProviderInterface
{
    /**
     * @param array<string, string> $formats document type => number format
     * @param array<string, string> $labels document type => label
     */
    public function __construct(private array $formats, private array $labels = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function seriesFor(TenantRef $tenant, DocumentType $type): array
    {
        $format = $this->formats[$type->value] ?? null;

        return $format === null ? [] : [new InvoiceSeries($type, InvoiceSeries::DEFAULT_KEY, $this->labels[$type->value] ?? ucfirst($type->value), $format)];
    }

    /**
     * {@inheritDoc}
     */
    public function defaultSeriesKey(TenantRef $tenant, DocumentType $type): string
    {
        return InvoiceSeries::DEFAULT_KEY;
    }
}
