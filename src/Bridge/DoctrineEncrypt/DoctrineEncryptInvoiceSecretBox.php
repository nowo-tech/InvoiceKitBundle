<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Bridge\DoctrineEncrypt;

use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function base64_decode;
use function base64_encode;
use function chr;
use function ord;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * {@see InvoiceSecretBoxInterface} on DoctrineEncrypt's encryptors (`secrets.box: DoctrineEncryptInvoiceSecretBox`,
 * nowo-tech/doctrine-encrypt-bundle installed): the context (tenant + purpose) is sealed together with the plaintext and
 * checked on opening, so a value moved to another tenant or column does not open. Format: base64 of key id length (1 byte),
 * key id (`secrets.doctrine_encrypt.key_id`), ciphertext. Use an authenticated encryptor (Halite or Defuse). Stateless.
 */
final readonly class DoctrineEncryptInvoiceSecretBox implements InvoiceSecretBoxInterface
{
    /** Separates the context from the plaintext inside the sealed payload. */
    private const SEPARATOR = "\n";

    /**
     * Wires the registry, the profile (null: the default encryptor) and the key id written with each value.
     */
    public function __construct(private EncryptorRegistryInterface $registry, private ?string $profile = null, private string $keyId = 'v1')
    {
    }

    /**
     * {@inheritDoc}
     */
    public function seal(#[SensitiveParameter] string $plaintext, SecretContext $context): string
    {
        try {
            return base64_encode(chr(strlen($this->keyId)) . $this->keyId . $this->encryptor()->encrypt($context->associatedData() . self::SEPARATOR . $plaintext));
        } catch (Throwable $e) {
            throw new RuntimeException('The secret cannot be sealed.', 0, $e);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function unseal(string $sealed, SecretContext $context): string
    {
        $sealed = (string) base64_decode($sealed, true);
        $length = $sealed === '' ? 0 : ord($sealed[0]);
        if ($length === 0 || substr($sealed, 1, $length) !== $this->keyId) {
            throw new RuntimeException('The sealed secret cannot be opened.');
        }
        try {
            $payload = $this->encryptor()->decrypt(substr($sealed, 1 + $length));
        } catch (Throwable $e) {
            throw new RuntimeException('The sealed secret cannot be opened.', 0, $e);
        }
        $prefix = $context->associatedData() . self::SEPARATOR;
        if (!str_starts_with($payload, $prefix) || strlen($payload) === strlen($prefix)) {
            throw new RuntimeException('The sealed secret cannot be opened.');
        }

        return substr($payload, strlen($prefix));
    }

    private function encryptor(): EncryptorInterface
    {
        return $this->profile === null ? $this->registry->getDefault() : $this->registry->get($this->profile);
    }
}
