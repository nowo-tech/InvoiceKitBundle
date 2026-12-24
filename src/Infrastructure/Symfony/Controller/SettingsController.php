<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Application\InvoiceSettingsServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSettingsView;
use Nowo\InvoiceKitBundle\Domain\Value\Decimal;
use Nowo\InvoiceKitBundle\Domain\Value\Iban;
use Nowo\InvoiceKitBundle\Domain\Value\IssuerProfile;
use Nowo\InvoiceKitBundle\Domain\Value\Percent;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\IssuerType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\SettingsType;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function implode;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function strtoupper;
use function trim;

/**
 * The settings page (contract §16; `manage` alone since 0.3.0, it shows no amount): the issuer of the kit's storage (the IBAN never prefilled, an
 * empty field keeps the stored one; read-only when a host provider gives the issuer), the retention years and the
 * e-mail template. Versions guard against lost updates. Stateless.
 */
final readonly class SettingsController
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private UiSupport $ui, private InvoiceSettingsServiceInterface $settings)
    {
    }

    /**
     * The settings page and its two forms.
     */
    public function settings(Request $request): Response
    {
        $view      = $this->settings->get();
        $reminders = $view->reminders;
        $settings  = $this->ui->form(SettingsType::class, ['retention_years' => $view->retentionYears, 'mail_subject' => $view->mailSubject, 'mail_body' => $view->mailBody, 'reminders_enabled' => $reminders->enabled, 'reminder_days_before' => $reminders->daysBefore, 'reminder_every_days' => $reminders->everyDays, 'reminder_max' => $reminders->maxCount, 'reminder_subject' => $reminders->subject, 'reminder_body' => $reminders->body, 'version' => (string) $view->version], [], 'invoice_settings');
        $issuer    = $view->issuerEditable ? $this->ui->form(IssuerType::class, $this->issuerData($view), [], 'invoice_issuer') : null;
        $status    = Response::HTTP_OK;
        $settings->handleRequest($request);
        if ($settings->isSubmitted()) {
            if ($settings->isValid() && $this->saveSettings($settings)) {
                $this->ui->flash($request, 'success', 'flash.saved');

                return $this->ui->redirect('nowo_invoice_kit_settings');
            }
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        }
        if ($issuer instanceof FormInterface) {
            $issuer->handleRequest($request);
            if ($issuer->isSubmitted()) {
                if ($issuer->isValid() && $this->saveIssuer($issuer, $view->issuer)) {
                    $this->ui->flash($request, 'success', 'flash.saved');

                    return $this->ui->redirect('nowo_invoice_kit_settings');
                }
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }
        $missing = [];
        foreach ($view->missing as $field) {
            $missing[] = $this->ui->trans('issuer.field.' . $field);
        }
        $items = [
            new DetailItem(UiSupport::label('settings.issuer_name'), $view->issuer->legalName ?? '—'),
            new DetailItem(UiSupport::label('settings.issuer_tax_id'), $view->issuer->taxId->value ?? '—'),
            new DetailItem(UiSupport::label('settings.issuer_iban'), $view->ibanMasked ?? '—'),
            new DetailItem(UiSupport::label('settings.missing'), $missing === [] ? $this->ui->trans('settings.complete') : implode(', ', $missing)),
        ];
        $page = new ShowPage(new PageHeader(UiSupport::label('settings.title'), UiSupport::label($view->issuerEditable ? 'settings.intro' : 'settings.intro_provider')), [new DetailSection(UiSupport::label('settings.issuer_section'), $items, 'invoice-issuer-summary')], bundle: UiSupport::DOMAIN, layout: $this->ui->layout(), attributes: ['data-testid' => 'invoice-settings']);

        return $this->ui->render('@NowoInvoiceKitBundle/settings.html.twig', ['page' => $page, 'issuer_form' => $issuer?->createView(), 'settings_form' => $settings->createView()], $status);
    }

    /**
     * Saves the settings form; whether it was saved.
     *
     * @param FormInterface<mixed> $form
     */
    private function saveSettings(FormInterface $form): bool
    {
        $data = $this->data($form);
        try {
            $reminders = new ReminderSettings(($data['reminders_enabled'] ?? false) === true, $this->int($data, 'reminder_days_before'), $this->int($data, 'reminder_every_days'), $this->int($data, 'reminder_max'), $this->text($data, 'reminder_subject'), $this->text($data, 'reminder_body'));
            $this->settings->update(new SettingsInput($this->int($data, 'retention_years'), $this->text($data, 'mail_subject'), $this->text($data, 'mail_body'), $reminders), $this->version($data));

            return true;
        } catch (InvalidInputException|ConflictException $e) {
            $this->ui->errors($form, $e);

            return false;
        }
    }

    /**
     * Saves the issuer form; whether it was saved.
     *
     * The form has no field for the logo: the stored one is carried over. The default withholding (block B) is typed in
     * percent; empty means none.
     *
     * @param FormInterface<mixed> $form
     */
    private function saveIssuer(FormInterface $form, ?IssuerProfile $stored): bool
    {
        $data = $this->data($form);
        try {
            $withholding = $this->text($data, 'default_withholding');
            $country     = $this->text($data, 'country');
            $country     = $country === null ? null : strtoupper($country);
            $taxId       = $this->text($data, 'tax_id');
            $iban        = $this->text($data, 'iban');
            $profile     = new IssuerProfile(
                $this->text($data, 'legal_name'),
                $taxId === null ? null : new TaxId($taxId, $country),
                $country === null ? null : new PostalAddress($country, $this->text($data, 'address_line1'), $this->text($data, 'address_line2'), $this->text($data, 'postal_code'), $this->text($data, 'city'), $this->text($data, 'region')),
                $this->text($data, 'trade_name'),
                $this->text($data, 'email'),
                $this->text($data, 'phone'),
                $iban === null ? null : new Iban($iban),
                $this->text($data, 'bic'),
                $this->text($data, 'account_holder'),
                is_int($data['payment_terms_days'] ?? null) ? $data['payment_terms_days'] : 30,
                $this->text($data, 'default_notes'),
                $this->text($data, 'legal_footer'),
                $withholding === null ? null : new Percent(Decimal::parse($withholding, 4)),
                $stored?->logoDataUri,
            );
        } catch (InvalidArgumentException) {
            $this->ui->errors($form, InvalidInputException::field('_', 'error.issuer'));

            return false;
        }
        try {
            $this->settings->updateIssuer(new IssuerInput($profile, $iban === null), $this->version($data));

            return true;
        } catch (InvalidInputException|ConflictException $e) {
            $this->ui->errors($form, $e);

            return false;
        }
    }

    /**
     * The issuer form data (never the IBAN).
     *
     * @return array<string, mixed>
     */
    private function issuerData(InvoiceSettingsView $view): array
    {
        $issuer  = $view->issuer;
        $address = $issuer?->address;

        return [
            'legal_name'          => $issuer?->legalName,
            'trade_name'          => $issuer?->tradeName,
            'tax_id'              => $issuer?->taxId?->value,
            'country'             => $address?->country,
            'address_line1'       => $address?->line1,
            'address_line2'       => $address?->line2,
            'postal_code'         => $address?->postalCode,
            'city'                => $address?->city,
            'region'              => $address?->region,
            'email'               => $issuer?->email,
            'phone'               => $issuer?->phone,
            'bic'                 => $issuer?->bic,
            'account_holder'      => $issuer?->accountHolder,
            'payment_terms_days'  => $issuer->paymentTermsDays ?? 30,
            'default_notes'       => $issuer?->defaultNotes,
            'legal_footer'        => $issuer?->legalFooter,
            'default_withholding' => $issuer?->defaultWithholding instanceof Percent ? Decimal::format($issuer->defaultWithholding->e4, 4) : null,
            'version'             => (string) $view->issuerVersion,
        ];
    }

    /**
     * The submitted data of a form.
     *
     * @param FormInterface<mixed> $form
     *
     * @return array<string, mixed>
     */
    private function data(FormInterface $form): array
    {
        $data = $form->getData();
        $out  = [];
        foreach (is_array($data) ? $data : [] as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * A trimmed text field, null when empty.
     *
     * @param array<string, mixed> $data
     */
    private function text(array $data, string $field): ?string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * An integer field (-1 when missing: refused by the rules).
     *
     * @param array<string, mixed> $data
     */
    private function int(array $data, string $field): int
    {
        $value = $data[$field] ?? null;

        return is_int($value) ? $value : -1;
    }

    /**
     * The version field (-1 when missing).
     *
     * @param array<string, mixed> $data
     */
    private function version(array $data): int
    {
        $version = $data['version'] ?? null;

        return is_numeric($version) ? (int) $version : -1;
    }
}
