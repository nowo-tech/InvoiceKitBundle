<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Access\InvoiceCallerInterface;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\Port\DuplicateRowException;
use Nowo\InvoiceKitBundle\Application\Support\Effects;
use Nowo\InvoiceKitBundle\Application\Support\IssuerSnapshot;
use Nowo\InvoiceKitBundle\Application\Support\KitSupport;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Model\IssuerRecord;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceIssuerProviderInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceSecretBoxInterface;
use Nowo\InvoiceKitBundle\Domain\Port\InvoiceTaxIdValidatorInterface;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSettingsView;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\SecretContext;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function array_keys;
use function array_unique;
use function array_values;

/**
 * The tenant's settings and the kit-stored issuer (contract §6; `manage` alone, 0.3.0+: nothing here is an amount): upserts under the row lock
 * with the version compared (409 `INV_012`); the issuer's tax id checked by the validator port; the IBAN sealed (kept
 * when the form leaves it empty). Audits list changed field names only. Stateless.
 */
final readonly class InvoiceSettingsService implements InvoiceSettingsServiceInterface
{
    /** Purpose of the sealed IBAN of the kit's issuer storage. */
    public const IBAN_PURPOSE = 'issuer.iban';

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private KitSupport $kit,
        private InvoiceIssuerProviderInterface $issuers,
        private InvoiceTaxIdValidatorInterface $taxIds,
        private InvoiceSecretBoxInterface $box,
        private bool $issuerEditable = true,
        private int $defaultRetention = 6,
        private int $minRetention = 4,
    ) {
    }

    /**
     * A copy bound to another caller for one call.
     */
    public function as(InvoiceCallerInterface $caller): self
    {
        return new self($this->kit->as($caller), $this->issuers, $this->taxIds, $this->box, $this->issuerEditable, $this->defaultRetention, $this->minRetention);
    }

    /**
     * {@inheritDoc}
     */
    public function get(): InvoiceSettingsView
    {
        $context = $this->kit->access->context(InvoicePermission::Manage);
        /** @var array{0: ?InvoiceSettings, 1: ?IssuerRecord} $rows */
        $rows                = $this->kit->runner->read(fn (): array => [$this->kit->store->settings($context->tenant), $this->issuerEditable ? $this->kit->store->issuer($context->tenant) : null]);
        [$settings, $record] = $rows;
        $issuer              = $this->issuers->issuerOf($context->tenant);

        return new InvoiceSettingsView(
            $settings?->getRetentionYears() ?? $this->defaultRetention,
            $settings?->getMailSubject(),
            $settings?->getMailBody(),
            $settings?->getVersion() ?? 0,
            $issuer instanceof IssuerProfile ? $this->withoutIban($issuer) : null,
            $issuer?->iban?->masked(),
            $record?->getVersion() ?? 0,
            $this->issuerEditable,
            $issuer instanceof IssuerProfile ? $issuer->missingFields() : IssuerProfile::REQUIRED,
            $settings?->getReminders() ?? new ReminderSettings(),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function update(SettingsInput $input, int $expectedVersion): int
    {
        $context = $this->kit->access->context(InvoicePermission::Manage);
        $errors  = [];
        if ($input->retentionYears < $this->minRetention || $input->retentionYears > 30) {
            $errors['retention_years'] = 'error.retention_years';
        }
        if ($input->mailSubject !== null && !Text::isLine($input->mailSubject, 200)) {
            $errors['mail_subject'] = 'error.subject';
        }
        if ($input->mailBody !== null && !Text::isText($input->mailBody, 10000)) {
            $errors['mail_body'] = 'error.text';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }

        return $this->upsert(function (Effects $effects) use ($context, $input, $expectedVersion): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $row = $this->kit->store->settings($context->tenant, true);
            if (($row?->getVersion() ?? 0) !== $expectedVersion) {
                throw new ConflictException(ConflictException::SETTINGS_STALE);
            }
            $changed = [];
            if (!$row instanceof InvoiceSettings) {
                $row = new InvoiceSettings($context->tenant->value, $input->retentionYears, $input->mailSubject, $input->mailBody, $context->now);
                $this->kit->store->add($row); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                $changed = ['retention_years', 'mail_subject', 'mail_body'];
                if ($input->reminders instanceof ReminderSettings) {
                    $row->changeReminders($input->reminders, $context->now);
                    $changed[] = 'reminders';
                }
            } else {
                foreach (['retention_years' => [$row->getRetentionYears(), $input->retentionYears], 'mail_subject' => [$row->getMailSubject(), $input->mailSubject], 'mail_body' => [$row->getMailBody(), $input->mailBody]] as $field => [$old, $new]) {
                    if ($old !== $new) {
                        $changed[] = $field;
                    }
                }
                if ($input->reminders instanceof ReminderSettings && !$input->reminders->equals($row->getReminders())) {
                    $changed[] = 'reminders';
                }
                $row->change($input->retentionYears, $input->mailSubject, $input->mailBody, $context->now);
                if ($input->reminders instanceof ReminderSettings) {
                    $row->changeReminders($input->reminders, $context->now);
                }
            }
            $this->kit->audit($effects, $context, 'invoice.settings.changed', null, null, ['fields' => $changed]);

            return $row->getVersion();
        }, $context);
    }

    /**
     * {@inheritDoc}
     */
    public function updateIssuer(IssuerInput $input, int $expectedVersion): int
    {
        $context = $this->kit->access->context(InvoicePermission::Manage);
        if (!$this->issuerEditable) {
            throw new NotAvailableException();
        }
        $profile = $input->profile;
        $fields  = IssuerSnapshot::fields($profile);
        if ($profile->taxId instanceof TaxId && $profile->address instanceof PostalAddress) {
            $check = $this->taxIds->validate($profile->taxId->value, $profile->address->country);
            if (!$check->valid) {
                throw InvalidInputException::field('tax_id', $check->reason ?? 'error.tax_id_format');
            }
            $fields['tax_id_kind'] = ($check->taxId ?? $profile->taxId)->kind->value;
        }
        unset($fields['payment_terms'], $fields['withholding_e4'], $fields['iban_masked']);
        $sealed = $profile->iban instanceof Iban ? $this->box->seal($profile->iban->value, new SecretContext($context->tenant, self::IBAN_PURPOSE)) : null;

        return $this->upsert(function (Effects $effects) use ($context, $input, $expectedVersion, $fields, $sealed, $profile): int { // @igor-ignore - the runner calls this closure at once and keeps nothing
            $row = $this->kit->store->issuer($context->tenant, true);
            if (($row?->getVersion() ?? 0) !== $expectedVersion) {
                throw new ConflictException(ConflictException::SETTINGS_STALE);
            }
            $iban  = $sealed;
            $last4 = $profile->iban?->last4();
            if ($iban === null && $input->keepIban && $row instanceof IssuerRecord) {
                $iban  = $row->getIbanSealed();
                $last4 = $row->getIbanLast4();
            }
            $withholding = $profile->defaultWithholding?->e4;
            if (!$row instanceof IssuerRecord) {
                $row = new IssuerRecord($context->tenant->value, $fields, $iban, $last4, $profile->paymentTermsDays, $withholding, $context->now, $context->actor->value);
                $this->kit->store->add($row); // @igor-ignore - persistence call on a stateless collaborator; nothing is kept on the service
                $changed = array_keys($fields);
            } else {
                $changed = [];
                foreach ($fields + $row->getFields() as $field => $unused) {
                    if (($fields[$field] ?? null) !== ($row->getFields()[$field] ?? null)) {
                        $changed[] = $field;
                    }
                }
                if ($iban !== $row->getIbanSealed()) {
                    $changed[] = 'iban';
                }
                $row->change($fields, $iban, $last4, $profile->paymentTermsDays, $withholding, $context->now, $context->actor->value);
            }
            $this->kit->audit($effects, $context, 'invoice.issuer.changed', null, null, ['fields' => array_values(array_unique($changed))]);

            return $row->getVersion();
        }, $context);
    }

    /**
     * The profile the view carries: the full IBAN never leaves the service (the view holds the masked one), so a
     * dump, a log or a template of the view cannot disclose it.
     */
    private function withoutIban(IssuerProfile $issuer): IssuerProfile
    {
        return new IssuerProfile(
            $issuer->legalName,
            $issuer->taxId,
            $issuer->address,
            $issuer->tradeName,
            $issuer->email,
            $issuer->phone,
            null,
            $issuer->bic,
            $issuer->accountHolder,
            $issuer->paymentTermsDays,
            $issuer->defaultNotes,
            $issuer->legalFooter,
            $issuer->defaultWithholding,
            $issuer->logoDataUri,
        );
    }

    /**
     * Runs an upsert unit; a racing first insert (the primary key) is a stale form.
     *
     * @param callable(Effects): int $work
     *
     * @throws ConflictException INV_012
     */
    private function upsert(callable $work, InvoiceContext $context): int
    {
        try {
            return $this->kit->write($context, $work);
        } catch (DuplicateRowException $e) {
            throw new ConflictException(ConflictException::SETTINGS_STALE, null, $e);
        }
    }
}
