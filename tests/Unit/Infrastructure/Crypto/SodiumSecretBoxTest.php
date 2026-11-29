<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure\Crypto;

use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Infrastructure\Crypto\SodiumSecretBox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function base64_decode;
use function base64_encode;
use function chr;
use function str_repeat;
use function substr;

final class SodiumSecretBoxTest extends TestCase
{
    private const K1 = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const K2 = 'YWJjZGVmMDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODk=';

    public function testSealOpenRotate(): void
    {
        $context = new SecretContext(TenantRef::default(), 'issuer.iban');
        $old     = new SodiumSecretBox(['k1' => self::K1]);
        $sealed  = $old->seal('ES91', $context);
        $rotated = new SodiumSecretBox(['k2' => self::K2, 'k1' => self::K1]);
        self::assertSame('ES91', $rotated->unseal($sealed, $context));
        self::assertSame('ES91', $rotated->unseal($rotated->seal('ES91', $context), $context));
    }

    public function testRefusals(): void
    {
        $context = new SecretContext(TenantRef::default(), 'issuer.iban');
        $box     = new SodiumSecretBox(['k1' => self::K1]);
        $sealed  = $box->seal('ES91', $context);
        $raw     = (string) base64_decode($sealed, true);
        foreach ([
            '',
            base64_encode(chr(2) . 'k9' . str_repeat('n', 24) . 'c'),
            base64_encode(chr(2) . 'k1short'),
            base64_encode(chr(2) . 'k1' . str_repeat('n', 24) . 'c'),
            base64_encode(substr($raw, 0, -1) . 'X'),
            $box->seal('ES91', new SecretContext(new TenantRef('other'), 'issuer.iban')),
        ] as $bad) {
            try {
                $box->unseal($bad, $context);
                self::fail('Expected a refusal.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnusableOpeningKey(): void
    {
        $box = new SodiumSecretBox(['k1' => self::K1, 'k2' => 'bm90LTMyLWJ5dGVz']);
        $this->expectException(RuntimeException::class);
        $box->unseal(base64_encode(chr(2) . 'k2' . str_repeat('n', 24) . str_repeat('c', 32)), new SecretContext(TenantRef::default(), 'issuer.iban'));
    }

    public function testNoKey(): void
    {
        $this->expectException(RuntimeException::class);
        (new SodiumSecretBox())->seal('x', new SecretContext(TenantRef::default(), 'issuer.iban'));
    }

    public function testBadKey(): void
    {
        $this->expectException(RuntimeException::class);
        (new SodiumSecretBox(['k1' => 'bm90LTMyLWJ5dGVz']))->seal('x', new SecretContext(TenantRef::default(), 'issuer.iban'));
    }
}
