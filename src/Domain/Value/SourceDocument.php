<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

/**
 * A source document the host can invoice (an accepted quote, a won deal): its reference, the customer reference, the
 * currency, a label and link for the pages, its lines and its total (net + taxes, minor units) for the source ledger.
 */
final readonly class SourceDocument
{
    /**
     * @param list<SourceLine> $lines
     *
     * @throws InvalidArgumentException no line, or a malformed label
     */
    public function __construct(
        public SourceRef $ref,
        public Currency $currency,
        public string $label,
        public array $lines,
        public int $totalMinor,
        public ?CustomerRef $customer = null,
        public ?string $url = null,
    ) {
        Text::line($label, 200, 'A source label');
        if ($lines === []) {
            throw new InvalidArgumentException('A source document has at least one line.');
        }
        Text::optionalLine($url, 2000, 'A source URL');
    }
}
