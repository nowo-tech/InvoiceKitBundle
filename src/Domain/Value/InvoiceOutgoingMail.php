<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use InvalidArgumentException;

use function count;

/**
 * An invoice e-mail for the host's mail sender (FR-012): tenant, invoice id and number, recipients, subject and plain
 * body (tokens already replaced), locale, the stored PDF (file name and bytes) and the issuer's e-mail as a suggested
 * Reply-To. The host picks the sending address (a verified domain of the tenant, or its own sender).
 */
final readonly class InvoiceOutgoingMail
{
    /**
     * @param list<string> $recipients 1 to 10 e-mail addresses
     *
     * @throws InvalidArgumentException a field out of its rule
     */
    public function __construct(
        public TenantRef $tenant,
        public string $invoiceId,
        public string $number,
        public array $recipients,
        public string $subject,
        public string $body,
        public string $locale,
        public string $fileName,
        public string $pdfBytes,
        public ?string $replyTo = null,
        public ?string $senderName = null,
    ) {
        if ($recipients === [] || count($recipients) > 10) {
            throw new InvalidArgumentException('An invoice e-mail has 1 to 10 recipients.');
        }
        foreach ($recipients as $recipient) {
            if (!Text::isEmail($recipient)) {
                throw new InvalidArgumentException('Not an e-mail address.');
            }
        }
        Text::line($subject, 200, 'A subject');
        Text::optionalText($body, 10000, 'A body');
        if ($replyTo !== null && !Text::isEmail($replyTo)) {
            throw new InvalidArgumentException('Not an e-mail address.');
        }
    }
}
