<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Port;

use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSentMailRef;
use RuntimeException;

/**
 * Sends an invoice e-mail (FR-012): the host picks the sending address (a verified domain of the tenant, or its own
 * sender with the tenant's name and Reply-To). None by default (*Send* answers 503 `INV_009`); the Symfony Mailer
 * adapter with `mail.symfony_mailer.enabled`. Called after the commit, outside every transaction.
 */
interface InvoiceMailSenderInterface
{
    /**
     * Hands the e-mail over.
     *
     * @throws RuntimeException the hand-over failed (nothing is recorded; sending again is safe)
     */
    public function send(InvoiceOutgoingMail $mail): InvoiceSentMailRef;
}
