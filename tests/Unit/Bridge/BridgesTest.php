<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Bridge;

use Nowo\DoctrineEncryptBundle\Encryptors\DefuseEncryptor;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistry;
use Nowo\DoctrineEncryptBundle\Encryptors\HaliteEncryptor;
use Nowo\InvoiceKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptInvoiceSecretBox;
use Nowo\InvoiceKitBundle\Bridge\ReportKit\ReportKitInvoiceRenderer;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\RenderMode;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceBrand;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\ReportKitBundle\Contract\PdfDocumentRendererInterface;
use Nowo\ReportKitBundle\Contract\PdfOptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function base64_encode;
use function chr;

final class BridgesTest extends TestCase
{
    public function testDoctrineEncryptBox(): void
    {
        $registry = new EncryptorRegistry(['default' => new HaliteEncryptor(), 'defuse' => new DefuseEncryptor()]);
        $box      = new DoctrineEncryptInvoiceSecretBox($registry);
        $context  = new SecretContext(TenantRef::default(), 'issuer.iban');
        $sealed   = $box->seal('ES91', $context);
        self::assertSame('ES91', $box->unseal($sealed, $context));
        self::assertSame('ES91', (new DoctrineEncryptInvoiceSecretBox($registry, 'default', 'v1'))->unseal($sealed, $context));

        foreach ([
            '',                                                                          // empty
            base64_encode(chr(2) . 'v9E:x'),                                         // other key id
            base64_encode(chr(2) . 'v1garbage'),                                     // decryption failure
            base64_encode(chr(2) . 'v1E:' . $context->associatedData() . "\n"),     // empty payload
            base64_encode(chr(2) . 'v1E:other|ctx' . "\nES91"),                     // other context
        ] as $bad) {
            try {
                $box->unseal($bad, $context);
                self::fail('Expected a refusal.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $defuse = new DoctrineEncryptInvoiceSecretBox($registry, 'defuse');
        $this->expectException(RuntimeException::class);
        $defuse->unseal($defuse->seal('x', $context), $context);
    }

    public function testDoctrineEncryptSealFailure(): void
    {
        $box = new DoctrineEncryptInvoiceSecretBox(new EncryptorRegistry([]));
        $this->expectException(RuntimeException::class);
        $box->seal('x', new SecretContext(TenantRef::default(), 'issuer.iban'));
    }

    public function testReportKitRenderer(): void
    {
        $pdf = new class implements PdfDocumentRendererInterface {
            /** @var array<string, mixed> */
            public array $context = [];

            public function render(string $template, array $context, PdfOptions $options = new PdfOptions()): string
            {
                $this->context = $context;

                return '%PDF-1.4 ' . $template;
            }

            public function renderHtml(string $html, PdfOptions $options = new PdfOptions()): string
            {
                return '%PDF-';
            }
        };
        $document = new InvoiceDocument('i', DocumentType::Invoice, null, 'L', null, null, null, 'EUR', 'en', new IssuerProfile(null, null, null), new CustomerSnapshot('B', new PostalAddress('ES')), [], [], '0', '0', '0', null, '0', null, null, null, null, null, [], null);
        $out      = (new ReportKitInvoiceRenderer($pdf))->render($document, InvoiceBrand::neutral(), RenderMode::Draft);
        self::assertSame('%PDF-1.4 ' . ReportKitInvoiceRenderer::TEMPLATE, $out->bytes);
        self::assertTrue($pdf->context['draft']);
    }
}
