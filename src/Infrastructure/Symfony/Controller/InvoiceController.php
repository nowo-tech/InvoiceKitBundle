<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\DeliveryServiceInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\IssueOptions;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\ProformaServiceInterface;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListResult;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceView;
use Nowo\InvoiceKitBundle\Domain\Read\RectificationView;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Decimal;
use Nowo\InvoiceKitBundle\Domain\Value\ExchangeRate;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\Text;
use Nowo\InvoiceKitBundle\Domain\Value\ViesResult;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\DraftType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\InvoiceFilterType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\IssueType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\NotesType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\RectifyType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\SendType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\SourceType;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FilterField;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\PageStatus;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\UiKitBundle\View\ShowPage;
use Psr\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function ksort;
use function mb_strlen;
use function preg_match;
use function strtoupper;
use function trim;

/**
 * The invoice pages (contract §16): list, new (blank or from a source; `?type=proforma` a pro-forma), page, edit, DRAFT
 * preview, issue, stored PDF, send, delete and internal notes; block B: rectify (a rectifying draft of an issued
 * invoice), convert a pro-forma into an invoice draft and withdraw it; block D: the payments, paid / outstanding
 * amounts and the host's Pay link on the page (the payment forms live in PaymentController). FormKit forms with CSRF; domain refusals the user can fix are shown on the form,
 * the others reach the kit's exception listener (404 / deny status / 409 / 429 / 503). Untrusted text is printed
 * escaped. Stateless.
 */
final readonly class InvoiceController
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private UiSupport $ui,
        private InvoiceReaderInterface $reader,
        private InvoiceDraftServiceInterface $drafts,
        private InvoiceIssuerServiceInterface $issuer,
        private DeliveryServiceInterface $delivery,
        private InvoiceAccess $access,
        private ClockInterface $clock,
        private RectificationServiceInterface $rectification,
        private ProformaServiceInterface $proformas,
        private string $defaultCurrency = 'EUR',
        private string $defaultLocale = 'en',
        private ?InvoicePaymentServiceInterface $payments = null,
    ) {
    }

    /**
     * The invoice list (view + amounts).
     */
    public function list(Request $request): Response
    {
        $series = $this->seriesInUse();
        $asked  = $request->query->all();
        if (in_array($asked['series_key'] ?? '', ['', ['']], true)) {
            unset($asked['series_key']); // empty is no filter, like the other parameters
        }
        $form = $this->ui->form(InvoiceFilterType::class, InvoiceFilterType::ORDER, ['series' => $series, 'with_series' => $series !== [] || isset($asked['series_key'])], '');
        if ($asked !== []) {
            $form->submit($asked, false);
        }
        $filter = $this->filter($form);
        $query  = $this->query($form, $filter ?? new InvoiceFilter(), (int) ($request->query->get('page') ?? 1));
        // A filter that cannot be read shows its error and no rows: never the wider list it was meant to narrow
        // (seriesInUse() above already asked for the permissions).
        $result = $filter instanceof InvoiceFilter ? $this->reader->list($query) : new InvoiceListResult([], 0, $query->page, $query->perPage);
        $rows   = [];
        foreach ($result->items as $item) {
            $rows[] = $this->row($item);
        }
        $canIssue = $this->access->can(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $create   = $canIssue ? Action::create($this->ui->url('nowo_invoice_kit_new'), UiSupport::label('list.new')) : null;
        $proforma = $canIssue ? new Action('create', UiSupport::label('list.new_proforma'), $this->ui->url('nowo_invoice_kit_new', ['type' => DocumentType::Proforma->value])) : null;
        $columns  = [
            new Column('number', UiSupport::label('list.col.number'), true, phone: 'primary'),
            new Column('series', UiSupport::label('list.col.series'), priority: 2),
            new Column('customer', UiSupport::label('list.col.customer'), true),
            new Column('issue_date', UiSupport::label('list.col.issue_date'), true, priority: 2),
            new Column('due_date', UiSupport::label('list.col.due_date'), true, priority: 3),
            new Column('total', UiSupport::label('list.col.total'), true, 'end'),
            new Column('lifecycle', UiSupport::label('list.col.lifecycle')),
            new Column('delivery', UiSupport::label('list.col.delivery'), priority: 2),
            new Column('payment', UiSupport::label('list.col.payment'), priority: 2),
        ];
        $page = new ListPage(
            new PageHeader(UiSupport::label('list.title'), UiSupport::label('list.intro'), array_values(array_filter([$create, $proforma]))),
            $columns,
            $rows,
            $form->createView(),
            fn (mixed $row): array => [Action::view($this->ui->url('nowo_invoice_kit_show', ['id' => is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '']), UiSupport::label('list.open'))], // @igor-ignore - per-row factory called during the render; keeps nothing
            Pagination::fromTotal($result->total, $query->page, $query->perPage, InvoiceListQuery::PER_PAGE, 25, 'nowo_invoice_kit_list', $asked),
            $filter instanceof InvoiceFilter ? new EmptyState(UiSupport::label('list.empty'), UiSupport::label('list.empty_hint'), $create) : new EmptyState(UiSupport::label('list.invalid'), UiSupport::label('list.invalid_hint')),
            $this->ui->url('nowo_invoice_kit_list'),
            $query->sort,
            $query->direction,
            bundle: UiSupport::DOMAIN,
            layout: $this->ui->layout(),
            attributes: ['data-testid' => 'invoice-list'],
            filterFields: [
                new FilterField('q', UiSupport::label('list.filter.q_placeholder')),
                new FilterField('delivery', more: true),
                new FilterField('series_key', UiSupport::label('list.filter.any_series'), more: true, several: UiSupport::label('list.filter.several_series')),
                new FilterField('currency', UiSupport::label('list.filter.currency_placeholder'), more: true),
                new FilterField('sort', more: true),
                new FilterField('direction', more: true),
                new FilterField('per_page', pager: true),
            ],
            filtersMoreOpen: $this->foldedFilterActive($form),
        );

        return $this->ui->render('@NowoUiKit/page/list.html.twig', ['page' => $page]);
    }

    /**
     * A new draft: blank, or from a source (`?source=<type>:<id>`, its lines, currency and customer copied).
     */
    public function create(Request $request): Response
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $series = $this->seriesChoices();
        $source = $request->query->get('source');
        if (is_string($source) && $source !== '') {
            try {
                $ref = SourceRef::parse($source);
            } catch (InvalidArgumentException) {
                return $this->ui->redirect('nowo_invoice_kit_new');
            }
            $form = $this->ui->form(SourceType::class, ['series' => array_values($series)[0] ?? null], ['series' => $series], 'invoice_source');
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                try {
                    /** @var array{series: ?string} $data */
                    $data = $form->getData();
                    $id   = $this->drafts->createFromSource($ref, new DraftInput(seriesKey: $data['series']));
                    $this->ui->flash($request, 'success', 'flash.created');

                    return $this->ui->redirect('nowo_invoice_kit_edit', ['id' => $id]);
                } catch (InvalidInputException $e) {
                    $this->ui->errors($form, $e);
                }
            }

            return $this->formPage($form, 'new.from_source_title', 'new.from_source_intro', 'new.from_source_submit', $this->ui->url('nowo_invoice_kit_list'), 'invoice-new-source');
        }
        $type = $request->query->get('type') === DocumentType::Proforma->value ? DocumentType::Proforma : DocumentType::Invoice;
        if ($type === DocumentType::Proforma) {
            $series = $this->seriesChoices($type);
        }
        $form = $this->ui->form(DraftType::class, DraftForms::blank(array_values($series)[0] ?? 'default', $this->defaultCurrency, $this->defaultLocale), ['series' => $series], 'invoice_draft');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $id = $this->drafts->createBlank(DraftForms::input($this->data($form), $this->today(), $type));
                $this->ui->flash($request, 'success', 'flash.created');

                return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
            } catch (InvalidInputException $e) {
                $this->ui->errors($form, $e);
            }
        }

        return $type === DocumentType::Proforma
            ? $this->formPage($form, 'new.proforma_title', 'new.proforma_intro', 'form.save', $this->ui->url('nowo_invoice_kit_list'), 'invoice-new-proforma')
            : $this->formPage($form, 'new.title', 'new.intro', 'form.save', $this->ui->url('nowo_invoice_kit_list'), 'invoice-new');
    }

    /**
     * The invoice page (view + amounts).
     */
    public function show(string $id): Response
    {
        $detail = $this->reader->get($id);
        $view   = $detail->invoice;
        $money  = static fn (int $minor): string => Money::format($minor, $view->exponent) . ' ' . $view->currency;
        $items  = [
            new DetailItem(UiSupport::label('show.type'), $this->ui->trans('type.' . $view->type->value)),
            new DetailItem(UiSupport::label('show.number'), $view->number ?? '—'),
            new DetailItem(UiSupport::label('show.series'), $view->seriesLabel),
            new DetailItem(UiSupport::label('show.lifecycle'), $this->ui->trans('lifecycle.' . $view->lifecycle->value)),
            new DetailItem(UiSupport::label('show.delivery'), $this->ui->trans('delivery.' . $view->delivery->value)),
            new DetailItem(UiSupport::label('show.payment'), $this->ui->trans($view->overdue ? 'payment.overdue' : 'payment.' . $view->payment->value)),
            new DetailItem(UiSupport::label('show.pdf'), $this->ui->trans('pdf_status.' . $view->pdf->value)),
            new DetailItem(UiSupport::label('show.issue_date'), $view->issueDate->value ?? '—'),
            new DetailItem(UiSupport::label('show.due_date'), $view->dueDate->value ?? '—'),
            new DetailItem(UiSupport::label('show.net'), $money($view->netMinor)),
            new DetailItem(UiSupport::label('show.tax'), $money($view->taxMinor)),
            new DetailItem(UiSupport::label('show.total'), $money($view->totalMinor)),
        ];
        if ($detail->surchargeMinor !== 0) {
            $items[] = new DetailItem(UiSupport::label('show.surcharge'), $money($detail->surchargeMinor));
        }
        if ($detail->withholdingMinor !== 0) {
            $items[] = new DetailItem(UiSupport::label('show.withholding', ['%rate%' => Decimal::format((int) $detail->withholdingRateE4, 4)]), '−' . $money($detail->withholdingMinor));
        }
        $items    = [...$items, ...$this->blockBItems($detail)];
        $payments = $this->paymentRows($detail);
        if ($view->type === DocumentType::Invoice && $view->lifecycle !== Lifecycle::Draft) {
            $items[] = new DetailItem(UiSupport::label('show.paid'), $money($payments['paid']));
            $items[] = new DetailItem(UiSupport::label('show.outstanding'), $money($view->outstandingMinor));
            $link    = $this->payments?->payLink(new InvoiceId($id));
            if ($link !== null) {
                $items[] = new DetailItem(UiSupport::label('show.pay_link'), $link);
            }
        }
        if ($detail->rate instanceof ExchangeRate) {
            $items[] = new DetailItem(UiSupport::label('show.rate'), $detail->rate->decimal() . ' ' . $view->currency . ' / EUR (' . $this->ui->trans('rate_source.' . $detail->rate->source) . ')');
        }
        $customer = $detail->customer;
        $buyer    = [new DetailItem(UiSupport::label('show.customer'), $customer->legalName ?? '—')];
        if ($customer instanceof CustomerSnapshot) {
            $buyer[] = new DetailItem(UiSupport::label('show.customer_tax_id'), $customer->taxId->value ?? '—');
            $buyer[] = new DetailItem(UiSupport::label('show.customer_address'), Text::isLine((string) $customer->address->line1, 200) ? $customer->address->line1 . ', ' . $customer->address->postalCode . ' ' . $customer->address->city . ' · ' . $customer->address->country : $customer->address->country);
            $buyer[] = new DetailItem(UiSupport::label('show.customer_email'), $customer->email ?? '—');
        }
        $notes = null;
        if ($this->access->can(InvoicePermission::Issue, InvoicePermission::AmountsView)) {
            $notes = $this->ui->form(NotesType::class, ['internal_notes' => $detail->internalNotes, 'version' => (string) $view->version], ['action' => $this->ui->url('nowo_invoice_kit_notes', ['id' => $id])], 'invoice_notes')->createView();
        }
        $status = match ($view->lifecycle) {
            Lifecycle::Draft                                              => new PageStatus(UiSupport::label('lifecycle.draft'), 'warning'),
            Lifecycle::Voided, Lifecycle::Withdrawn, Lifecycle::Cancelled => new PageStatus(UiSupport::label('lifecycle.' . $view->lifecycle->value), 'neutral'),
            default                                                       => new PageStatus(UiSupport::label('lifecycle.' . $view->lifecycle->value), 'success'),
        };
        $page = new ShowPage(
            new PageHeader($view->number ?? $this->ui->trans('show.draft_title'), UiSupport::label('show.intro', ['%series%' => $view->seriesLabel]), $this->actions($detail, $payments['paid']), status: $status),
            [new DetailSection(UiSupport::label('show.details'), $items, 'invoice-details', 'facts'), new DetailSection(UiSupport::label('show.customer_section'), $buyer, 'invoice-customer')],
            bundle: UiSupport::DOMAIN,
            layout: $this->ui->layout(),
            attributes: ['data-testid' => 'invoice-show'],
        );

        return $this->ui->render('@NowoInvoiceKitBundle/invoice/show.html.twig', ['page' => $page, 'detail' => $detail, 'lines' => $this->lineRows($detail), 'groups' => $this->groupRows($detail), 'notes' => $notes, 'payments' => $payments['rows']]);
    }

    /**
     * The lines of a page, formatted (decimals of the currency, e4 quantities and rates).
     *
     * @return list<array<string, string|null>>
     */
    private function lineRows(InvoiceDetail $detail): array
    {
        $e    = $detail->invoice->exponent;
        $rows = [];
        foreach ($detail->lines as $line) {
            $rows[] = [
                'description' => $line->description,
                'sku'         => $line->sku,
                'quantity'    => Decimal::format($line->quantityE4, 4),
                'unit_price'  => Money::format($line->unitPriceMinor, $e),
                'discount'    => $line->discountPercentE4 !== null ? Decimal::format($line->discountPercentE4, 4) . ' %' : ($line->discountMinor !== null ? Money::format($line->discountMinor, $e) : ''),
                'rate'        => Decimal::format($line->taxRateE4, 4),
                'exemption'   => $line->exemptionCode?->value,
                'base'        => Money::format($line->baseMinor, $e),
                'withholding' => $line->subjectToWithholding ? 'yes' : null,
            ];
        }

        return $rows;
    }

    /**
     * The tax groups of a page, formatted.
     *
     * @return list<array<string, string|null>>
     */
    private function groupRows(InvoiceDetail $detail): array
    {
        $e    = $detail->invoice->exponent;
        $rows = [];
        foreach ($detail->groups as $group) {
            $rows[] = [
                'category' => $group->category->value,
                'code'     => $group->exemptionCode?->value,
                'rate'     => Decimal::format($group->taxRateE4, 4),
                'base'     => Money::format($group->baseMinor, $e),
                'tax'      => Money::format($group->taxMinor, $e),
                'tax_eur'  => $group->taxEurMinor === null ? '—' : Money::format($group->taxEurMinor, 2),
                're_rate'  => $group->surchargeRateE4 === 0 ? null : Decimal::format($group->surchargeRateE4, 4),
                're'       => $group->surchargeRateE4 === 0 ? null : Money::format($group->surchargeMinor, $e),
            ];
        }

        return $rows;
    }

    /**
     * Edits a draft (issue + amounts; the version guards against a lost update).
     */
    public function edit(Request $request, string $id): Response
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail = $this->reader->get($id);
        if (!$detail->invoice->lifecycle->allows(InvoiceAction::Edit)) {
            throw new ConflictException(ConflictException::STATE);
        }
        $type       = $detail->invoice->type;
        $rectifying = $type === DocumentType::Rectifying;
        $full       = $rectifying && $detail->rectifies?->kind === RectificationKind::Full;
        $data       = DraftForms::data($detail);
        if ($full) {
            unset($data['lines']);
        }
        $form = $this->ui->form(DraftType::class, $data, ['series' => $this->seriesChoices($type), 'versioned' => true, 'rectifying' => $rectifying, 'lines' => !$full], 'invoice_draft');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $data = $this->data($form);
                $this->drafts->update($id, DraftForms::input($data, $this->today(), $type, $rectifying ? $detail->invoice->currency : null), $this->version($data));
                $this->ui->flash($request, 'success', 'flash.saved');

                return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
            } catch (InvalidInputException|ConflictException $e) {
                $this->ui->errors($form, $e);
            }
        }

        return $this->formPage($form, 'edit.title', 'edit.intro', 'form.save', $this->ui->url('nowo_invoice_kit_show', ['id' => $id]), 'invoice-edit');
    }

    /**
     * The DRAFT-watermarked preview of a draft (never stored).
     */
    public function preview(string $id): Response
    {
        $pdf = $this->drafts->previewPdf($id);

        return $this->pdfResponse($pdf->bytes, 'draft.pdf', 'inline');
    }

    /**
     * Issues a draft after a confirmation (issue + amounts).
     */
    public function issue(Request $request, string $id): Response
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail = $this->reader->get($id);
        if (!$detail->invoice->lifecycle->allows(InvoiceAction::Issue)) {
            throw new ConflictException(ConflictException::STATE);
        }
        $form = $this->ui->form(IssueType::class, ['confirm_over_invoicing' => false, 'confirm_vies_failure' => false, 'version' => (string) $detail->invoice->version], [], 'invoice_issue');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $data    = $this->data($form);
                $outcome = $this->issuer->issue($id, $this->version($data), new IssueOptions(($data['confirm_over_invoicing'] ?? false) === true, ($data['confirm_vies_failure'] ?? false) === true));
                $this->ui->flash($request, $outcome->pdf === PdfStatus::Stored ? 'success' : 'warning', $outcome->pdf === PdfStatus::Stored ? 'flash.issued' : 'flash.issued_pdf_pending', ['%number%' => $outcome->number]);
                foreach ($outcome->warnings as $warning) {
                    if (in_array($warning, ['vies_invalid', 'vies_unavailable'], true)) {
                        $this->ui->flash($request, 'warning', 'flash.' . $warning);
                    }
                }

                return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
            } catch (InvalidInputException|ConflictException|IssuerIncompleteException $e) {
                $this->ui->errors($form, $e);
            }
        }

        return $this->formPage($form, 'issue.title', 'issue.intro', 'issue.submit', $this->ui->url('nowo_invoice_kit_show', ['id' => $id]), 'invoice-issue');
    }

    /**
     * The stored PDF of an issued invoice (its hash re-checked).
     */
    public function pdf(string $id): Response
    {
        $pdf = $this->reader->pdf($id);

        return $this->pdfResponse($pdf->bytes, $pdf->fileName, 'attachment');
    }

    /**
     * Sends an issued invoice (issue + amounts).
     */
    public function send(Request $request, string $id): Response
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail = $this->reader->get($id);
        if (!$detail->invoice->lifecycle->allows(InvoiceAction::Send)) {
            throw new ConflictException(ConflictException::STATE);
        }
        $form = $this->ui->form(SendType::class, ['recipients' => $detail->customer?->email, 'locale' => $detail->customer->locale ?? $detail->locale], [], 'invoice_send');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data       = $this->data($form);
            $recipients = array_values(array_filter(array_map(trim(...), explode(',', is_string($data['recipients'] ?? null) ? $data['recipients'] : '')), static fn (string $r): bool => $r !== ''));
            try {
                $outcome = $this->delivery->send($id, new SendInput($recipients, $this->optional($data, 'subject'), $this->optional($data, 'body'), $this->optional($data, 'locale')));
                $this->ui->flash($request, 'success', 'flash.sent', ['%number%' => $outcome->number, '%count%' => $outcome->recipientCount]);

                return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
            } catch (InvalidInputException|ConflictException $e) {
                $this->ui->errors($form, $e);
            } catch (UnavailableException) {
                $this->ui->errors($form, InvalidInputException::field('_', 'error.sending_unavailable'));
            }
        }

        return $this->formPage($form, 'send.title', 'send.intro', 'send.submit', $this->ui->url('nowo_invoice_kit_show', ['id' => $id]), 'invoice-send');
    }

    /**
     * Deletes a draft (POST with the action token, `?version=`).
     */
    public function delete(Request $request, string $id): RedirectResponse
    {
        // The permission first (deny_status), then the request checks.
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $this->ui->checkToken($request);
        $version = $request->query->get('version');
        try {
            $this->drafts->delete($id, is_numeric($version) ? (int) $version : -1);
        } catch (ConflictException $e) {
            $this->ui->flash($request, 'error', 'conflict.' . $e->conflictCode);

            return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
        }
        $this->ui->flash($request, 'success', 'flash.deleted');

        return $this->ui->redirect('nowo_invoice_kit_list');
    }

    /**
     * Changes the internal notes (POST, any state).
     */
    public function notes(Request $request, string $id): RedirectResponse
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $form = $this->ui->form(NotesType::class, null, [], 'invoice_notes');
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->ui->flash($request, 'error', 'flash.invalid');

            return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
        }
        $data = $this->data($form);
        try {
            $this->drafts->changeInternalNotes($id, $this->optional($data, 'internal_notes'), $this->version($data));
            $this->ui->flash($request, 'success', 'flash.saved');
        } catch (ConflictException $e) {
            $this->ui->flash($request, 'error', 'conflict.' . $e->conflictCode);
        } catch (InvalidInputException) {
            $this->ui->flash($request, 'error', 'flash.invalid');
        }

        return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
    }

    /**
     * Starts a rectifying invoice of an issued invoice (issue + amounts; block B).
     */
    public function rectify(Request $request, string $id): Response
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail = $this->reader->get($id);
        if (!$detail->invoice->lifecycle->allowsFor($detail->invoice->type, InvoiceAction::Rectify)) {
            throw new ConflictException(ConflictException::STATE);
        }
        $series = $this->seriesChoices(DocumentType::Rectifying);
        $form   = $this->ui->form(RectifyType::class, ['kind' => RectificationKind::Differences->value, 'cause' => RectificationCause::R1->value, 'series' => array_values($series)[0] ?? null], ['series' => $series], 'invoice_rectify');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $this->data($form);
            try {
                $kind  = RectificationKind::from(is_string($data['kind'] ?? null) ? $data['kind'] : RectificationKind::Differences->value);
                $draft = $this->rectification->createDraft(new InvoiceId($id), new RectificationInput($kind, RectificationCause::from(is_string($data['cause'] ?? null) ? $data['cause'] : RectificationCause::R4->value), $this->optional($data, 'series'), null, $this->optional($data, 'customer_notes')));
                $this->ui->flash($request, 'success', 'flash.rectifying_created');

                return $this->ui->redirect($kind === RectificationKind::Full ? 'nowo_invoice_kit_show' : 'nowo_invoice_kit_edit', ['id' => $draft->id]);
            } catch (InvalidInputException|ConflictException $e) {
                $this->ui->errors($form, $e);
            }
        }

        return $this->formPage($form, 'rectify.title', 'rectify.intro', 'rectify.submit', $this->ui->url('nowo_invoice_kit_show', ['id' => $id]), 'invoice-rectify');
    }

    /**
     * Converts an issued pro-forma into an invoice draft (POST with the action token; block B).
     */
    public function convert(Request $request, string $id): RedirectResponse
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $this->ui->checkToken($request);
        try {
            $draft = $this->proformas->convertToInvoice(new InvoiceId($id));
        } catch (ConflictException $e) {
            $this->ui->flash($request, 'error', 'conflict.' . $e->conflictCode);

            return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
        }
        $this->ui->flash($request, 'success', 'flash.converted');

        return $this->ui->redirect('nowo_invoice_kit_edit', ['id' => $draft->id]);
    }

    /**
     * Withdraws an issued pro-forma (POST with the action token; block B).
     */
    public function withdraw(Request $request, string $id): RedirectResponse
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $this->ui->checkToken($request);
        try {
            $this->proformas->withdraw(new InvoiceId($id));
            $this->ui->flash($request, 'success', 'flash.withdrawn');
        } catch (ConflictException $e) {
            $this->ui->flash($request, 'error', 'conflict.' . $e->conflictCode);
        }

        return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
    }

    /**
     * The block B facts of a page: what a rectifying invoice rectifies, the rectifying invoices of an original, the
     * pro-forma links and the VIES answer.
     *
     * @return list<DetailItem>
     */
    private function blockBItems(InvoiceDetail $detail): array
    {
        $items = [];
        if ($detail->rectifies instanceof RectificationView) {
            $items[] = new DetailItem(UiSupport::label('show.rectifies'), $detail->rectifies->number . ' (' . $detail->rectifies->issueDate->value . ')');
            $items[] = new DetailItem(UiSupport::label('show.rectification_kind'), $this->ui->trans('rectification_kind.' . $detail->rectifies->kind->value));
            $items[] = new DetailItem(UiSupport::label('show.rectification_cause'), $this->ui->trans('rectification_cause.' . $detail->rectifies->cause->value));
        }
        foreach ($detail->rectifiedBy as $rectifying) {
            $items[] = new DetailItem(UiSupport::label('show.rectified_by'), ($rectifying->number ?? $this->ui->trans('list.draft')) . ' · ' . $this->ui->trans('lifecycle.' . $rectifying->lifecycle->value) . ' · ' . $rectifying->total->decimal() . ' ' . $rectifying->total->currency->code);
        }
        if ($detail->proformaId !== null) {
            $items[] = new DetailItem(UiSupport::label('show.from_proforma'), $detail->proformaId);
        }
        if ($detail->convertedInvoiceId !== null) {
            $items[] = new DetailItem(UiSupport::label('show.converted_into'), $detail->convertedInvoiceId);
        }
        if ($detail->vies instanceof ViesResult) {
            $items[] = new DetailItem(UiSupport::label('show.vies'), $this->ui->trans('vies.' . $detail->vies->status->value) . ($detail->viesOverridden ? ' · ' . $this->ui->trans('vies.overridden') : ''));
        }
        if ($detail->recargo) {
            $items[] = new DetailItem(UiSupport::label('show.recargo'), $this->ui->trans('draft.recargo_yes'));
        }

        return $items;
    }

    /**
     * The payments of an issued invoice, formatted (block D), with the void link of a live one when the actor may
     * void it, and the paid amount.
     *
     * @return array{rows: list<array<string, bool|string|null>>, paid: int}
     */
    private function paymentRows(InvoiceDetail $detail): array
    {
        $view = $detail->invoice;
        if (!$this->payments instanceof InvoicePaymentServiceInterface || $view->type !== DocumentType::Invoice || $view->lifecycle === Lifecycle::Draft) {
            return ['rows' => [], 'paid' => 0];
        }
        $canVoid = $view->lifecycle->allowsFor($view->type, InvoiceAction::Refund) && $this->access->can(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $rows    = [];
        $paid    = 0;
        foreach ($this->payments->list(new InvoiceId($view->id)) as $payment) {
            $paid += $payment->isLive() ? $payment->amount->minor : 0;
            $rows[] = [
                'id'        => $payment->id,
                'date'      => $payment->paidOn->value,
                'kind'      => $this->ui->trans($payment->isRefund() ? 'payment_form.kind_refund' : 'payment_form.kind_payment'),
                'amount'    => Money::format($payment->amount->minor, $view->exponent) . ' ' . $view->currency,
                'method'    => $this->ui->trans('payment_method.' . $payment->method->value),
                'reference' => $payment->reference,
                'origin'    => $this->ui->trans('payment_origin.' . $payment->origin->value),
                'voided'    => !$payment->isLive(),
                'void_url'  => $canVoid && $payment->isLive() ? $this->ui->url('nowo_invoice_kit_payment_void', ['id' => $view->id, 'payment' => $payment->id]) : null,
            ];
        }

        return ['rows' => $rows, 'paid' => $paid];
    }

    /**
     * The header actions of an invoice page, per lifecycle and permission.
     *
     * @return list<Action>
     */
    private function actions(InvoiceDetail $detail, int $paid = 0): array
    {
        $view = $detail->invoice;
        $id   = $view->id;
        if (!$this->access->can(InvoicePermission::Issue, InvoicePermission::AmountsView)) {
            return $view->lifecycle->allows(InvoiceAction::Pdf) && $view->pdf === PdfStatus::Stored ? [new Action('download', UiSupport::label('show.action.pdf'), $this->ui->url('nowo_invoice_kit_pdf', ['id' => $id]))] : [];
        }
        $actions = [];
        $l       = $view->lifecycle;
        if ($l->allows(InvoiceAction::Issue)) {
            $actions[] = new Action('custom', UiSupport::label('show.action.issue'), $this->ui->url('nowo_invoice_kit_issue', ['id' => $id]), variant: 'primary');
        }
        if ($l->allows(InvoiceAction::Edit)) {
            $actions[] = Action::edit($this->ui->url('nowo_invoice_kit_edit', ['id' => $id]), UiSupport::label('show.action.edit'));
        }
        if ($l->allows(InvoiceAction::Preview)) {
            $actions[] = new Action('view', UiSupport::label('show.action.preview'), $this->ui->url('nowo_invoice_kit_preview', ['id' => $id]));
        }
        if ($l->allows(InvoiceAction::Pdf) && $view->pdf === PdfStatus::Stored) {
            $actions[] = new Action('download', UiSupport::label('show.action.pdf'), $this->ui->url('nowo_invoice_kit_pdf', ['id' => $id]));
        }
        if ($l->allows(InvoiceAction::Send) && $view->pdf === PdfStatus::Stored && $this->delivery->canSend()) {
            $actions[] = new Action('send', UiSupport::label('show.action.send'), $this->ui->url('nowo_invoice_kit_send', ['id' => $id]));
        }
        $type = $view->type;
        if ($this->payments instanceof InvoicePaymentServiceInterface) {
            $payable = $l->allowsFor($type, InvoiceAction::Pay) && $view->outstandingMinor > 0;
            if ($payable) {
                $actions[] = new Action('custom', UiSupport::label('show.action.mark_paid'), $this->ui->url('nowo_invoice_kit_mark_paid', ['id' => $id]), variant: 'primary');
            }
            if ($payable || ($l->allowsFor($type, InvoiceAction::Refund) && $paid > 0)) {
                $actions[] = new Action('custom', UiSupport::label('show.action.record_payment'), $this->ui->url('nowo_invoice_kit_payment_new', ['id' => $id]));
            }
        }
        if ($l->allowsFor($type, InvoiceAction::Rectify)) {
            $actions[] = new Action('custom', UiSupport::label('show.action.rectify'), $this->ui->url('nowo_invoice_kit_rectify', ['id' => $id]));
        }
        if ($l->allowsFor($type, InvoiceAction::Convert)) {
            $actions[] = new Action('custom', UiSupport::label('show.action.convert'), $this->ui->url('nowo_invoice_kit_convert', ['id' => $id]), method: 'POST', csrfToken: $this->ui->actionToken(), variant: 'primary');
            $actions[] = new Action('custom', UiSupport::label('show.action.withdraw'), $this->ui->url('nowo_invoice_kit_withdraw', ['id' => $id]), method: 'POST', csrfToken: $this->ui->actionToken(), confirm: new Confirm(UiSupport::label('show.withdraw_confirm')), variant: 'danger');
        }
        if ($l->allows(InvoiceAction::Delete)) {
            $actions[] = new Action('delete', UiSupport::label('show.action.delete'), $this->ui->url('nowo_invoice_kit_delete', ['id' => $id, 'version' => $view->version]), method: 'POST', csrfToken: $this->ui->actionToken(), confirm: Confirm::delete(UiSupport::label('show.delete_confirm')), variant: 'danger');
        }

        return $actions;
    }

    /**
     * One list row (strings printed escaped by the table).
     *
     * @return array<string, string>
     */
    private function row(InvoiceView $item): array
    {
        return [
            'id'         => $item->id,
            'number'     => $item->number ?? $this->ui->trans('list.draft'),
            'series'     => $item->seriesLabel,
            'customer'   => $item->customerName ?? '—',
            'issue_date' => $item->issueDate->value ?? '—',
            'due_date'   => $item->dueDate->value ?? '—',
            'total'      => Money::format($item->totalMinor, $item->exponent) . ' ' . $item->currency,
            'lifecycle'  => $this->ui->trans('lifecycle.' . $item->lifecycle->value),
            'delivery'   => $this->ui->trans('delivery.' . $item->delivery->value),
            'payment'    => $this->ui->trans($item->overdue ? 'payment.overdue' : 'payment.' . $item->payment->value),
        ];
    }

    /**
     * Whether "More filters" starts open: one of its filters narrows the list or has an error. The order of the rows does
     * not open it, or every click on a column header would.
     *
     * @param FormInterface<mixed> $form
     */
    private function foldedFilterActive(FormInterface $form): bool
    {
        foreach (['delivery', 'series_key', 'currency', 'sort', 'direction'] as $name) {
            $field = $form->has($name) ? $form->get($name) : null;
            if ($field instanceof FormInterface && ($field->getErrors(true)->count() > 0 || (!in_array($name, ['sort', 'direction'], true) && !in_array($field->getData(), [null, '', []], true)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The filter of the form; null when a value that would narrow the list is not valid. Every field that is not valid
     * has its error, not only the first one.
     *
     * @param FormInterface<mixed> $form
     */
    private function filter(FormInterface $form): ?InvoiceFilter
    {
        $data   = $this->data($form);
        $series = is_array($data['series_key'] ?? null) ? array_values(array_filter($data['series_key'], is_string(...))) : [];
        $code   = $this->optional($data, 'currency');
        $text   = $this->optional($data, 'q');
        if ($code !== null && preg_match('/\A[A-Za-z]{3}\z/', $code) !== 1) {
            $form->get('currency')->addError(new FormError($this->ui->trans('error.currency')));
        }
        if (count($series) > InvoiceFilter::MAX_SERIES) {
            $form->get('series_key')->addError(new FormError($this->ui->trans('list.filter.series_too_many')));
        }
        if ($text !== null && mb_strlen($text) > 100) {
            $form->get('q')->addError(new FormError($this->ui->trans('list.filter.q_too_long')));
        }
        foreach (['q', 'type', 'lifecycle', 'payment', 'from', 'to', 'delivery', 'series_key', 'currency'] as $name) {
            if ($form->has($name) && $form->get($name)->getErrors(true)->count() > 0) {
                return null;
            }
        }
        $from = $this->optional($data, 'from');
        $to   = $this->optional($data, 'to');

        return new InvoiceFilter(
            $this->enums(DocumentType::class, $data['type'] ?? null),
            $this->enums(Lifecycle::class, $data['lifecycle'] ?? null),
            $this->enums(DeliveryStatus::class, $data['delivery'] ?? null),
            $this->enums(PaymentStatus::class, $data['payment'] ?? null),
            null,
            null,
            $series,
            $from !== null ? new DateImmutable($from) : null,
            $to !== null ? new DateImmutable($to) : null,
            $code !== null ? strtoupper($code) : null,
            null,
            $text,
        );
    }

    /**
     * The list query: the filter, and the order and page of the form (its defaults for a value that is not valid).
     *
     * @param FormInterface<mixed> $form
     */
    private function query(FormInterface $form, InvoiceFilter $filter, int $page): InvoiceListQuery
    {
        $data      = $this->data($form);
        $sort      = is_string($data['sort'] ?? null) ? $data['sort'] : InvoiceFilterType::ORDER['sort'];
        $direction = ($data['direction'] ?? null) === 'asc' ? 'asc' : InvoiceFilterType::ORDER['direction'];
        $perPage   = is_int($data['per_page'] ?? null) ? $data['per_page'] : InvoiceFilterType::ORDER['per_page'];

        return new InvoiceListQuery($filter, $sort, $direction, $page >= 1 && $page <= 10_000 ? $page : 1, $perPage);
    }

    /**
     * The one-value enum filter of a choice.
     *
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return list<T>
     */
    private function enums(string $enum, mixed $value): array
    {
        $case = is_string($value) ? $enum::tryFrom($value) : null;

        return $case === null ? [] : [$case];
    }

    /**
     * The choices of the series filter (label => key): every series with documents of any type, since the list shows them
     * all. A key that several types share is one choice, with the label of the first type.
     *
     * @return array<string, string>
     */
    private function seriesInUse(): array
    {
        $labels = [];
        foreach (DocumentType::cases() as $type) {
            foreach ($this->reader->seriesInUse($type) as $usage) {
                $labels[$usage->seriesKey] ??= $usage->seriesLabel;
            }
        }
        ksort($labels);
        $choices = [];
        foreach ($labels as $key => $label) {
            $choices[$label . ' (' . $key . ')'] = $key;
        }

        return $choices;
    }

    /**
     * The series picker of a draft of `$type` (label => key).
     *
     * @return array<string, string>
     */
    private function seriesChoices(DocumentType $type = DocumentType::Invoice): array
    {
        $choices = [];
        foreach ($this->reader->series($type) as $option) {
            $choices[$option->series->label . ' · ' . $option->nextNumber] = $option->series->key;
        }

        return $choices;
    }

    /**
     * A form page of the kit.
     *
     * @param FormInterface<mixed> $form
     */
    private function formPage(FormInterface $form, string $title, string $intro, string $submit, string $cancel, string $testid): Response
    {
        $page = new FormPage(new PageHeader(UiSupport::label($title), UiSupport::label($intro)), $form->createView(), UiSupport::label($submit), $cancel, UiSupport::label('form.cancel'), bundle: UiSupport::DOMAIN, layout: $this->ui->layout(), attributes: ['data-testid' => $testid]);

        return $this->ui->render('@NowoInvoiceKitBundle/form.html.twig', ['page' => $page], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * A PDF response (no-store, nosniff).
     */
    private function pdfResponse(string $bytes, string $fileName, string $disposition): Response
    {
        return new Response($bytes, Response::HTTP_OK, [
            'Content-Type'           => 'application/pdf',
            'Content-Disposition'    => $disposition . '; filename="' . $fileName . '"',
            'Cache-Control'          => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
     * The version field of the data (-1 when missing: a stale answer).
     *
     * @param array<string, mixed> $data
     */
    private function version(array $data): int
    {
        $version = $data['version'] ?? null;

        return is_numeric($version) ? (int) $version : -1;
    }

    /**
     * An optional text field (null when empty).
     *
     * @param array<string, mixed> $data
     */
    private function optional(array $data, string $field): ?string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Today in UTC (the date of a typed exchange rate).
     */
    private function today(): DateImmutable
    {
        return DateImmutable::of($this->clock->now(), 'UTC');
    }
}
