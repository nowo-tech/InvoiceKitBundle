<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Crypto;

use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function base64_decode;
use function base64_encode;
use function chr;
use function ord;
use function random_bytes;
use function sodium_crypto_aead_xchacha20poly1305_ietf_decrypt;
use function sodium_crypto_aead_xchacha20poly1305_ietf_encrypt;
use function strlen;
use function substr;

use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

/**
 * The default {@see InvoiceSecretBoxInterface}: XChaCha20-Poly1305 (libsodium) with the keys of `secrets.keys` (id =>
 * base64 32-byte key; the first one seals, every one opens), the context (tenant + purpose) as associated data, so a
 * sealed value moved to another tenant or column does not open. Format: base64 of key id length (1 byte), key id,
 * nonce, ciphertext. Keys are only constructor arguments, never parameters or logs. Stateless.
 */
final readonly class SodiumSecretBox implements InvoiceSecretBoxInterface
{
    /**
     * @param array<string, string> $keys key id => base64 32-byte key
     */
    public function __construct(#[SensitiveParameter] private array $keys = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function seal(#[SensitiveParameter] string $plaintext, SecretContext $context): string
    {
        foreach ($this->keys as $id => $key) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

            return base64_encode(chr(strlen($id)) . $id . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $context->associatedData(), $nonce, $this->raw($key)));
        }

        throw new RuntimeException('nowo_invoice_kit.secrets.keys has no key: configure one to store secrets.');
    }

    /**
     * {@inheritDoc}
     */
    public function unseal(string $sealed, SecretContext $context): string
    {
        $sealed = (string) base64_decode($sealed, true);
        $length = $sealed === '' ? 0 : ord($sealed[0]);
        $id     = substr($sealed, 1, $length);
        $nonce  = substr($sealed, 1 + $length, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = substr($sealed, 1 + $length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        if ($length === 0 || !isset($this->keys[$id]) || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new RuntimeException('The sealed secret cannot be opened.');
        }
        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, $context->associatedData(), $nonce, $this->raw($this->keys[$id]));
        } catch (Throwable) {
            $plain = false;
        }
        if ($plain === false) {
            throw new RuntimeException('The sealed secret cannot be opened.');
        }

        return $plain;
    }

    private function raw(#[SensitiveParameter] string $key): string
    {
        $raw = base64_decode($key, true);

        return $raw !== false && strlen($raw) === 32 ? $raw : throw new RuntimeException('A secret key is a base64 32-byte key.');
    }
}
