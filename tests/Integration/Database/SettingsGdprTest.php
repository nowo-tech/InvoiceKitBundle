<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\ORM\EntityManagerInterface;
use Normalizer;
use Nowo\InvoiceKitBundle\Application\Access\SessionCaller;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsService;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Value\AuditEntry;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestIssuerProvider;

use function array_keys;
use function class_exists;
use function count;
use function json_encode;
use function mb_strtolower;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * Settings and the kit-stored issuer, and GDPR export / erasure (FR-016).
 */
final class SettingsGdprTest extends InvoiceTestCase
{
    public function testSettingsUpsertAndStale(): void
    {
        $this->kit();
        $view = $this->service($this->c, InvoiceSettingsService::class)->as($this->inner(SessionCaller::class))->get();
        self::assertSame(6, $view->retentionYears);
        self::assertSame(0, $view->version);
        self::assertSame(IssuerProfile::REQUIRED, $view->missing);
        $version = $this->settings()->update(new SettingsInput(8, 'Subject', 'Body'), 0);
        self::assertSame(1, $version);
        self::assertSame(2, $this->settings()->update(new SettingsInput(8, 'Other', 'Body'), 1));
        self::assertSame('Other', $this->settings()->get()->mailSubject);
        try {
            $this->settings()->update(new SettingsInput(8), 1);
            self::fail('INV_012 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::SETTINGS_STALE, $e->conflictCode);
        }
        try {
            $this->settings()->update(new SettingsInput(2, "a\nb", "\x01"), 2);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['retention_years' => 'error.retention_years', 'mail_subject' => 'error.subject', 'mail_body' => 'error.text'], $e->errors);
        }
    }

    public function testIssuerUpdatesKeepIbanAndValidateTaxId(): void
    {
        $this->kit();
        $this->issuer();
        $view = $this->settings()->get();
        self::assertSame(1, $view->issuerVersion);
        self::assertSame('ES** **** **** **** **05 1332', $view->ibanMasked);
        self::assertSame([], $view->missing);
        $plain = new IssuerProfile('Seller SL', new TaxId('A58818501', 'ES'), new PostalAddress('ES', 'Gran Via 2', null, '28013', 'Madrid'));
        $this->settings()->updateIssuer(new IssuerInput($plain, true), 1);
        self::assertSame('ES** **** **** **** **05 1332', $this->settings()->get()->ibanMasked);
        $this->settings()->updateIssuer(new IssuerInput($plain, false), 2);
        self::assertNull($this->settings()->get()->ibanMasked);
        $changed = array_values(array_filter($this->st()->audit, static fn (AuditEntry $e): bool => $e->action === 'invoice.issuer.changed'));
        $fields  = $changed[2]->data['fields'] ?? [];
        self::assertIsArray($fields);
        self::assertContains('iban', $fields);
        try {
            $this->settings()->updateIssuer(new IssuerInput(new IssuerProfile('X', new TaxId('12345678A', 'ES'), new PostalAddress('ES'))), 3);
            self::fail('422 expected.');
        } catch (InvalidInputException $e) {
            self::assertSame(['tax_id' => 'error.tax_id_checksum'], $e->errors);
        }
        try {
            $this->settings()->updateIssuer(new IssuerInput($plain), 1);
            self::fail('INV_012 expected.');
        } catch (ConflictException $e) {
            self::assertSame(ConflictException::SETTINGS_STALE, $e->conflictCode);
        }
        $this->settings()->updateIssuer(new IssuerInput(new IssuerProfile('Only name', null, null)), 3);
        self::assertContains('tax_id', $this->settings()->get()->missing);
    }

    public function testTheViewNeverCarriesTheFullIban(): void
    {
        $this->kit();
        $this->issuer();
        $view = $this->settings()->get();
        self::assertNull($view->issuer?->iban);
        self::assertSame('ES** **** **** **** **05 1332', $view->ibanMasked);
        self::assertSame('Seller SL', $view->issuer?->legalName);
        self::assertStringNotContainsString('ES9121000418450200051332', json_encode($view, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('2100 0418 4502 0005 1332', json_encode($view, JSON_THROW_ON_ERROR));
    }

    public function testProviderModeRefusesIssuerUpdates(): void
    {
        $this->kit(['issuer' => ['storage' => 'provider', 'provider' => TestIssuerProvider::class]]);
        $view = $this->settings()->get();
        self::assertFalse($view->issuerEditable);
        self::assertSame('Host Issuer SL', $view->issuer?->legalName);
        self::assertSame(0, $view->issuerVersion);
        $this->expectException(NotAvailableException::class);
        $this->settings()->updateIssuer(new IssuerInput(self::profile()), 0);
    }

    public function testExportAndErasure(): void
    {
        $this->kit();
        $this->issuer();
        $this->st()->customers['crm.contact:9'] = self::customer('ES', '28001', 'Person@Example.com');
        $issued                                 = $this->draft(new DraftInput(customerRef: new CustomerRef('crm.contact', '9'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->issue($issued);
        $this->delivery()->send($issued, new SendInput(['person@example.com', 'Other@Example.com']));
        $typed  = $this->draft(new DraftInput(customer: self::customer('ES', '28001', 'typed@example.com'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $other  = $this->draft();
        $tenant = new TenantRef('default');

        $export = $this->gdpr()->export($tenant, new CustomerRef('crm.contact', '9'), ['PERSON@example.com', 'person@example.com'], ['b-1234567-4']);
        self::assertGreaterThanOrEqual(1, count($export));
        self::assertSame([], $this->gdpr()->export($tenant, null));
        $byMail = $this->gdpr()->export($tenant, null, ['other@example.com']);
        self::assertSame($issued, $byMail[0]['id']);
        self::assertArrayNotHasKey('lifecycle', $byMail[0]);
        // LIKE wildcards in an e-mail are literal (no match on every delivery).
        self::assertSame([], $this->gdpr()->export($tenant, null, ['%', '_@example.com']));

        $answer = $this->gdpr()->onErasure($tenant, new CustomerRef('crm.contact', '9'), ['typed@example.com', 'other@example.com']);
        self::assertSame(1, $answer['drafts_deleted']);
        self::assertSame(1, $answer['issued_kept']);
        self::assertSame(1, $answer['deliveries_redacted']);
        $detail = $this->reader()->get($issued);
        self::assertNull($detail->customerRef);
        self::assertContains('[redacted]', $detail->deliveries[0]->recipients);
        try {
            $this->reader()->get($typed);
            self::fail('The typed draft is erased.');
        } catch (NotAvailableException) {
        }
        self::assertSame($other, $this->reader()->get($other)->invoice->id);
        // A matching issued invoice of another reference keeps it.
        $again = $this->gdpr()->onErasure($tenant, new CustomerRef('crm.contact', 'x'), [], ['B12345674']);
        self::assertSame(1, $again['drafts_deleted']);
        self::assertSame(1, $again['issued_kept']);
    }

    public function testEmailOnlyExportAndErasureIgnoreTheCase(): void
    {
        $this->kit();
        $this->issuer();
        $tenant = new TenantRef('default');
        $issued = $this->draft(new DraftInput(customer: self::customer('ES', '28001', 'Ana.Garcia@Example.COM'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->issue($issued);
        $this->delivery()->send($issued, new SendInput(['Ana.Garcia@Example.COM', 'third@example.com']));
        $draft = $this->draft(new DraftInput(customer: self::customer('ES', '28001', 'ANA.garcia@example.com'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));

        // An e-mail-only subject, typed in another case than every snapshot: both invoices, with their snapshots.
        $export = $this->gdpr()->export($tenant, null, ['ana.GARCIA@example.com']);
        $byId   = [];
        foreach ($export as $row) {
            self::assertIsString($row['id']);
            $byId[$row['id']] = $row;
        }
        self::assertSame([$issued, $draft], array_keys($byId));
        $customer = $byId[$issued]['customer'];
        self::assertIsArray($customer);
        self::assertSame('Ana.Garcia@Example.COM', $customer['email']);
        // Only the subject's own address of the send, and how many others got it (never their addresses).
        $deliveries = $byId[$issued]['deliveries'];
        self::assertIsArray($deliveries);
        self::assertCount(1, $deliveries);
        self::assertIsArray($deliveries[0]);
        self::assertSame(['Ana.Garcia@Example.COM'], $deliveries[0]['recipients']);
        self::assertSame(1, $deliveries[0]['other_recipients']);
        self::assertStringNotContainsString('third@example.com', json_encode($export, JSON_THROW_ON_ERROR));

        $answer = $this->gdpr()->onErasure($tenant, null, ['Ana.Garcia@EXAMPLE.com']);
        self::assertSame(['drafts_deleted' => 1, 'issued_kept' => 1, 'deliveries_redacted' => 1], $answer);
        self::assertSame(['[redacted]', 'third@example.com'], $this->reader()->get($issued)->deliveries[0]->recipients);
        try {
            $this->reader()->get($draft);
            self::fail('The draft is erased.');
        } catch (NotAvailableException) {
        }
    }

    public function testLongAndDecomposedEmailKeysAreStoredAndMatched(): void
    {
        // Audit ZEV-v-I2: a 254-character address whose key is longer (`İ` lower-cases to two code points) is stored on
        // every engine, and an NFD spelling finds an NFC snapshot.
        $this->kit();
        $this->issuer();
        $tenant = new TenantRef('default');
        $long   = 'a@' . str_repeat("\u{0130}", 248) . '.com';
        $issued = $this->draft(new DraftInput(customer: self::customer('ES', '28001', $long), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->issue($issued);
        $export = $this->gdpr()->export($tenant, null, [$long]);
        self::assertCount(1, $export);
        self::assertSame($issued, $export[0]['id'] ?? null);
        if (!class_exists(Normalizer::class)) {
            return;
        }
        $draft  = $this->draft(new DraftInput(customer: self::customer('ES', '28001', "Jos\u{00E9}@Example.com"), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $export = $this->gdpr()->export($tenant, null, ["JOSE\u{0301}@example.com"]);
        self::assertCount(1, $export);
        self::assertSame($draft, $export[0]['id'] ?? null);
    }

    public function testExportByReferenceListsTheSendToAnAddressStoredByZeroOneZero(): void
    {
        // Audit ZEX-I2: a 0.1.0 row keeps the plain lower-cased key (no NFC); the export's own-address list is the
        // key as written now, so the send to the snapshot's NFD address is listed, not counted under other_recipients.
        $this->kit();
        $this->issuer();
        $nfd                                    = "Jose\u{0301}@Example.com";
        $this->st()->customers['crm.contact:7'] = self::customer('ES', '28001', $nfd);
        $issued                                 = $this->draft(new DraftInput(customerRef: new CustomerRef('crm.contact', '7'), lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->issue($issued);
        $this->delivery()->send($issued, new SendInput([$nfd, 'other@example.com']));
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement('UPDATE nowo_invoice SET customer_email_key = ?', [mb_strtolower($nfd, 'UTF-8')]);

        $export = $this->gdpr()->export(new TenantRef('default'), new CustomerRef('crm.contact', '7'));

        self::assertCount(1, $export);
        $deliveries = $export[0]['deliveries'] ?? null;
        self::assertIsArray($deliveries);
        $first = $deliveries[0] ?? null;
        self::assertIsArray($first);
        self::assertSame([$nfd], $first['recipients'] ?? null);
        self::assertSame(1, $first['other_recipients'] ?? null);
    }

    public function testActorExportAndErasure(): void
    {
        $this->kit();
        $this->issuer();
        $id = $this->draft();
        $this->issue($id);
        $this->delivery()->send($id, new SendInput(['a@example.com']));
        $this->st()->actor = 'bob';
        $this->draft();
        $tenant = new TenantRef('default');
        $export = $this->gdpr()->exportActor($tenant, 'alice');
        self::assertCount(2, $export);
        self::assertNotNull($export[0]['issued']);
        self::assertSame(3, $this->gdpr()->onActorErasure($tenant, 'alice', 'erased-1'));
        self::assertSame([], $this->gdpr()->exportActor($tenant, 'alice'));
        $bob = $this->gdpr()->exportActor($tenant, 'bob');
        self::assertNull($bob[0]['issued']);
    }
}
