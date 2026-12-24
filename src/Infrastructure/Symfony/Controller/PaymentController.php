<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\Input\PaymentInput;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoicePaymentServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoiceAction;
use Nowo\InvoiceKitBundle\Domain\Enum\InvoicePermission;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceDetail;
use Nowo\InvoiceKitBundle\Domain\Read\PaymentOutcome;
use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\Decimal;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\Money;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\PaymentType;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form\VoidPaymentType;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\PageHeader;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function bin2hex;
use function is_array;
use function is_numeric;
use function is_string;
use function preg_match;
use function random_bytes;
use function trim;

/**
 * The payment pages of an issued invoice (block D, contract §16): record a payment or a refund, *Mark as paid* and
 * void a payment, each a FormKit form with CSRF, the invoice's version and (for the records) a one-time idempotency key
 * generated with the form: a double submit answers the first payment. Domain refusals the user can fix are shown on
 * the form; the others reach the kit's exception listener. Stateless.
 */
final readonly class PaymentController
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private UiSupport $ui, private InvoiceReaderInterface $reader, private InvoicePaymentServiceInterface $payments, private InvoiceAccess $access)
    {
    }

    /**
     * Records a payment or a refund (issue + amounts).
     */
    public function record(Request $request, string $id): Response
    {
        $context = $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail  = $this->reader->get($id);
        $kinds   = $this->kinds($detail, $this->paid($id));
        $view    = $detail->invoice;
        $form    = $this->ui->form(PaymentType::class, ['kind' => $kinds[0], 'amount' => $view->outstandingMinor > 0 ? Decimal::format($view->outstandingMinor, $view->exponent) : null, 'paid_on' => $context->today()->value, 'method' => PaymentMethod::Transfer->value, 'idempotency_key' => self::key(), 'version' => (string) $view->version], ['kinds' => $kinds], 'invoice_payment');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data   = $this->data($form);
            $refund = ($data['kind'] ?? null) === 'refund';
            try {
                $minor = Decimal::parse(trim($this->text($data, 'amount') ?? ''), $view->exponent);
            } catch (InvalidArgumentException) {
                $minor = 0;
            }
            try {
                $outcome = $this->payments->record(new InvoiceId($id), new PaymentInput(new Money($refund ? -$minor : $minor, Currency::of($view->currency)), $this->date($data), $this->method($data), $this->postedKey($data), $this->text($data, 'reference')), $this->version($data));

                return $this->done($request, $id, $outcome, $refund ? 'flash.refund_recorded' : 'flash.payment_recorded');
            } catch (InvalidInputException|ConflictException $e) {
                $this->ui->errors($form, $e, ['paid_on' => 'paid_on']);
            }
        }

        return $this->formPage($form, 'payment_form.title', 'payment_form.intro', 'payment_form.submit', $id, 'invoice-payment');
    }

    /**
     * *Mark as paid*: one payment of the whole outstanding amount (issue + amounts).
     */
    public function markPaid(Request $request, string $id): Response
    {
        $context = $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail  = $this->reader->get($id);
        $view    = $detail->invoice;
        if (!$view->lifecycle->allowsFor($view->type, InvoiceAction::Pay) || $view->outstandingMinor <= 0) {
            throw new ConflictException(ConflictException::STATE);
        }
        $form = $this->ui->form(PaymentType::class, ['paid_on' => $context->today()->value, 'method' => PaymentMethod::Transfer->value, 'idempotency_key' => self::key(), 'version' => (string) $view->version], ['mark_paid' => true], 'invoice_mark_paid');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $this->data($form);
            try {
                $outcome = $this->payments->markPaid(new InvoiceId($id), $this->date($data), $this->method($data), $this->version($data), $this->postedKey($data), $this->text($data, 'reference'));

                return $this->done($request, $id, $outcome, 'flash.marked_paid');
            } catch (InvalidInputException|ConflictException $e) {
                $this->ui->errors($form, $e);
            }
        }

        return $this->formPage($form, 'mark_paid.title', 'mark_paid.intro', 'mark_paid.submit', $id, 'invoice-mark-paid');
    }

    /**
     * Voids a payment or a refund (issue + amounts; a confirmation form).
     */
    public function void(Request $request, string $id, string $payment): Response
    {
        $this->access->context(InvoicePermission::Issue, InvoicePermission::AmountsView);
        $detail = $this->reader->get($id);
        $row    = null;
        foreach ($this->payments->list(new InvoiceId($id)) as $candidate) {
            if ($candidate->id === $payment && $candidate->isLive()) {
                $row = $candidate;
            }
        }
        if ($row === null) {
            throw new NotAvailableException();
        }
        $form = $this->ui->form(VoidPaymentType::class, ['version' => (string) $detail->invoice->version], [], 'invoice_payment_void');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $this->data($form);
            if (($data['confirm'] ?? false) !== true) {
                $this->ui->errors($form, InvalidInputException::field('confirm', 'error.void_confirm'));
            } else {
                try {
                    $this->payments->void($payment, $this->version($data));
                    $this->ui->flash($request, 'success', 'flash.payment_voided');

                    return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
                } catch (InvalidInputException|ConflictException $e) {
                    $this->ui->errors($form, $e);
                }
            }
        }
        $amount = Money::format($row->amount->minor, $row->amount->currency->exponent) . ' ' . $row->amount->currency->code;

        return $this->formPage($form, 'payment_void.title', 'payment_void.intro', 'payment_void.submit', $id, 'invoice-payment-void', ['%amount%' => $amount, '%date%' => $row->paidOn->value]);
    }

    /**
     * The kinds the invoice allows now (payment while it can be paid, refund once something was paid).
     *
     * @return non-empty-list<string>
     */
    private function kinds(InvoiceDetail $detail, int $paid): array
    {
        $view  = $detail->invoice;
        $kinds = [];
        if ($view->lifecycle->allowsFor($view->type, InvoiceAction::Pay) && $view->outstandingMinor > 0) {
            $kinds[] = 'payment';
        }
        if ($view->lifecycle->allowsFor($view->type, InvoiceAction::Refund) && $paid > 0) {
            $kinds[] = 'refund';
        }

        return $kinds !== [] ? $kinds : throw new ConflictException(ConflictException::STATE);
    }

    /**
     * The sum of the live payments and refunds of the invoice.
     */
    private function paid(string $id): int
    {
        $paid = 0;
        foreach ($this->payments->list(new InvoiceId($id)) as $payment) {
            $paid += $payment->isLive() ? $payment->amount->minor : 0;
        }

        return $paid;
    }

    /**
     * Flashes the outcome (a replay says so) and goes back to the invoice.
     */
    private function done(Request $request, string $id, PaymentOutcome $outcome, string $key): RedirectResponse
    {
        $this->ui->flash($request, 'success', $outcome->replayed ? 'flash.payment_replayed' : $key, ['%outstanding%' => $outcome->outstanding->decimal() . ' ' . $outcome->outstanding->currency->code]);

        return $this->ui->redirect('nowo_invoice_kit_show', ['id' => $id]);
    }

    /**
     * The form's idempotency key when it is one this page made (`ui-` + 32 hex digits), else an empty key the service
     * refuses: a typed key could otherwise collide with another payment's.
     *
     * @param array<string, mixed> $data
     */
    private function postedKey(array $data): string
    {
        $key = $this->text($data, 'idempotency_key') ?? '';

        return preg_match('/\Aui-[0-9a-f]{32}\z/D', $key) === 1 ? $key : '';
    }

    /**
     * A one-time idempotency key for a payment form (never a secret; only stops a double submit).
     */
    private static function key(): string
    {
        return 'ui-' . bin2hex(random_bytes(16));
    }

    /**
     * A form page of the payments.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, string> $params
     */
    private function formPage(FormInterface $form, string $title, string $intro, string $submit, string $id, string $testid, array $params = []): Response
    {
        $page = new FormPage(new PageHeader(UiSupport::label($title), UiSupport::label($intro, $params)), $form->createView(), UiSupport::label($submit), $this->ui->url('nowo_invoice_kit_show', ['id' => $id]), UiSupport::label('form.cancel'), bundle: UiSupport::DOMAIN, layout: $this->ui->layout(), attributes: ['data-testid' => $testid]);

        return $this->ui->render('@NowoInvoiceKitBundle/form.html.twig', ['page' => $page], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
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
     * The payment date.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidInputException a malformed date
     */
    private function date(array $data): DateImmutable
    {
        try {
            return new DateImmutable($this->text($data, 'paid_on') ?? '');
        } catch (InvalidArgumentException) {
            throw InvalidInputException::field('paid_on', 'error.date');
        }
    }

    /**
     * The method field.
     *
     * @param array<string, mixed> $data
     */
    private function method(array $data): PaymentMethod
    {
        return PaymentMethod::tryFrom($this->text($data, 'method') ?? '') ?? PaymentMethod::Other;
    }

    /**
     * The version field (-1 when missing: a stale answer).
     *
     * @param array<string, mixed> $data
     */
    private function version(array $data): int
    {
        $version = $data['version'] ?? null;

        return is_numeric($version) ? (int) $version : -1;
    }
}
