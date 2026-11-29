<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceMailSenderInterface;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceOutgoingMail;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSentMailRef;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The Symfony Mailer adapter of {@see InvoiceMailSenderInterface} (`mail.symfony_mailer.enabled`): From the configured
 * address (with the issuer's name as display name), Reply-To the issuer's e-mail, plain-text body, the stored PDF
 * attached. Hosts that send from a verified domain per tenant give their own sender. Stateless.
 */
final readonly class SymfonyMailerSender implements InvoiceMailSenderInterface
{
    /**
     * Wires the mailer and the From address.
     */
    public function __construct(private MailerInterface $mailer, private string $from)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function send(InvoiceOutgoingMail $mail): InvoiceSentMailRef
    {
        $email = (new Email())
            ->from(new Address($this->from, $mail->senderName ?? ''))
            ->to(...$mail->recipients)
            ->subject($mail->subject)
            ->text($mail->body)
            ->attach($mail->pdfBytes, $mail->fileName, 'application/pdf');
        if ($mail->replyTo !== null) {
            $email->replyTo($mail->replyTo);
        }
        $this->mailer->send($email);

        return new InvoiceSentMailRef();
    }
}
