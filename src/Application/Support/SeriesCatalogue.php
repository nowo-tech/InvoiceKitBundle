<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application\Support;

use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Numbering\NumberFormat;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSeriesProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

use function ucfirst;

/**
 * The tenant's series of a type, asked on every call (contract §9): the host's catalogue, else the kit's default series
 * of the type; series of another type or with an invalid format are ignored, the first series of a duplicate key
 * wins. Stateless.
 *
 * @internal
 */
final readonly class SeriesCatalogue
{
    /**
     * @param array<string, string> $defaults document type => default format
     * @param array<string, string> $labels document type => label of the default series
     */
    public function __construct(private InvoiceSeriesProviderInterface $provider, private array $defaults, private array $labels = [])
    {
    }

    /**
     * The usable series of the type, the default first.
     *
     * @return list<InvoiceSeries>
     */
    public function all(TenantRef $tenant, DocumentType $type): array
    {
        $series = [];
        $seen   = [];
        foreach ($this->provider->seriesFor($tenant, $type) as $one) {
            if ($one->type === $type && !isset($seen[$one->key]) && NumberFormat::validate($one->format) === []) {
                $series[]        = $one;
                $seen[$one->key] = true;
            }
        }
        if ($series === []) {
            $format = $this->defaults[$type->value] ?? 'F{YYYY}-{NUM:5}';
            $series = [new InvoiceSeries($type, InvoiceSeries::DEFAULT_KEY, $this->labels[$type->value] ?? ucfirst($type->value), $format)];
        }
        $default = $this->provider->defaultSeriesKey($tenant, $type);
        foreach ($series as $i => $one) {
            if ($one->key === $default && $i > 0) {
                unset($series[$i]);

                return [$one, ...$series];
            }
        }

        return $series;
    }

    /**
     * The host's own series of the type (no kit default), with the same rules: for labels of existing documents.
     *
     * @return list<InvoiceSeries>
     */
    public function catalogue(TenantRef $tenant, DocumentType $type): array
    {
        $series = [];
        $seen   = [];
        foreach ($this->provider->seriesFor($tenant, $type) as $one) {
            if ($one->type === $type && !isset($seen[$one->key])) {
                $series[]        = $one;
                $seen[$one->key] = true;
            }
        }

        return $series;
    }

    /**
     * The series of a key (null: the default).
     *
     * @throws InvalidInputException INV_004 an unknown or unavailable series
     */
    public function resolve(TenantRef $tenant, DocumentType $type, ?string $key): InvoiceSeries
    {
        $all = $this->all($tenant, $type);
        if ($key === null) {
            return $all[0];
        }
        foreach ($all as $one) {
            if ($one->key === $key) {
                return $one;
            }
        }

        throw InvalidInputException::field('series', 'error.series_unknown', InvalidInputException::SERIES);
    }
}
