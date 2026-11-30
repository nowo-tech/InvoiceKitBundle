<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsService;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Support\IssuerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Model\IssuerRecord;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The default issuer provider (`issuer.storage: kit`, Q-IK-4): the tenant's row of `<prefix>invoice_issuer`, the IBAN
 * unsealed per call with the secret box (an IBAN that cannot be opened is left out and logged without data). Read on
 * every call; nothing kept. Stateless.
 */
final readonly class KitIssuerProvider implements InvoiceIssuerProviderInterface
{
    /** Purpose of the sealed IBAN. */
    public const IBAN_PURPOSE = InvoiceSettingsService::IBAN_PURPOSE;

    private LoggerInterface $logger;

    /**
     * Wires the collaborators (a null logger, as a missing `logger` service passes, discards the warnings).
     */
    public function __construct(private InvoiceStoreInterface $store, private InvoiceSecretBoxInterface $box, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * {@inheritDoc}
     */
    public function issuerOf(TenantRef $tenant): ?IssuerProfile
    {
        $row = $this->store->issuer($tenant);

        return $row instanceof IssuerRecord ? $this->profile($tenant, $row) : null;
    }

    /**
     * The profile of a stored row (fields that no longer pass their rule are left out).
     */
    public function profile(TenantRef $tenant, IssuerRecord $row): IssuerProfile
    {
        $fields                   = $row->getFields();
        $fields['payment_terms']  = (string) $row->getPaymentTermsDays();
        $fields['withholding_e4'] = $row->getDefaultWithholdingE4() === null ? null : (string) $row->getDefaultWithholdingE4();

        return IssuerSnapshot::profile($fields, $this->iban($tenant, $row->getIbanSealed()));
    }

    private function iban(TenantRef $tenant, ?string $sealed): ?Iban
    {
        if ($sealed === null) {
            return null;
        }
        try {
            return new Iban($this->box->unseal($sealed, new SecretContext($tenant, self::IBAN_PURPOSE)));
        } catch (RuntimeException|InvalidArgumentException) {
            $this->logger->warning('nowo_invoice_kit: the stored issuer IBAN cannot be opened (check secrets.keys).');

            return null;
        }
    }
}
