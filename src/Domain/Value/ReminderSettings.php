<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;

use function intdiv;
use function min;

/**
 * A tenant's payment reminders (block D2, FR-041; settings, `manage`, no amount): off by default; one reminder
 * `$daysBefore` days before the due date (0: none), then one the day after the due date and every `$everyDays` days
 * after that, at most `$maxCount` reminders in total, the one before the due date included (1 to 12, default 3); the subject and body templates (null: the
 * kit's translated texts) with the e-mail tokens plus `{outstanding}` and `{pay_link}`. Step 0 is the reminder before
 * the due date, step `k` ≥ 1 the `k`-th after it.
 */
final readonly class ReminderSettings
{
    /** The longest lead before the due date, in days. */
    public const MAX_DAYS_BEFORE = 60;

    /** The longest interval after the due date, in days. */
    public const MAX_EVERY_DAYS = 90;

    /** The most reminders in total (the one before the due date included). */
    public const MAX_COUNT = 12;

    /**
     * @throws InvalidInputException a value out of range (field => key)
     */
    public function __construct(
        public bool $enabled = false,
        public int $daysBefore = 0,
        public int $everyDays = 7,
        public int $maxCount = 3,
        public ?string $subject = null,
        public ?string $body = null,
    ) {
        $errors = [];
        if ($daysBefore < 0 || $daysBefore > self::MAX_DAYS_BEFORE) {
            $errors['reminder_days_before'] = 'error.reminder_days_before';
        }
        if ($everyDays < 1 || $everyDays > self::MAX_EVERY_DAYS) {
            $errors['reminder_every_days'] = 'error.reminder_every_days';
        }
        if ($maxCount < 1 || $maxCount > self::MAX_COUNT) {
            $errors['reminder_max'] = 'error.reminder_max';
        }
        if ($subject !== null && !Text::isLine($subject, 200)) {
            $errors['reminder_subject'] = 'error.subject';
        }
        if ($body !== null && !Text::isText($body, 10000)) {
            $errors['reminder_body'] = 'error.text';
        }
        if ($errors !== []) {
            throw new InvalidInputException($errors);
        }
    }

    /**
     * Whether two settings are the same.
     */
    public function equals(self $other): bool
    {
        return $this->enabled === $other->enabled && $this->daysBefore === $other->daysBefore && $this->everyDays === $other->everyDays
            && $this->maxCount === $other->maxCount && $this->subject === $other->subject && $this->body === $other->body;
    }

    /**
     * The step due on `$today` for an invoice due on `$dueDate` whose last recorded step is `$last` (null: none), or
     * null. Step 0 only while the invoice is not overdue yet; after the due date the latest step reached (a sweep that
     * ran late sends one reminder, never a burst), only above the last one and at most {@see self::afterCount()}.
     */
    public function nextStep(?int $last, DateImmutable $dueDate, DateImmutable $today): ?int
    {
        if (!$this->enabled) {
            return null;
        }
        $late = $dueDate->daysTo($today);
        if ($late <= 0) {
            return $last === null && $this->daysBefore > 0 && -$late <= $this->daysBefore ? 0 : null;
        }
        $after = $this->afterCount();
        if ($after === 0) {
            return null;
        }
        $step = min(intdiv($late - 1, $this->everyDays) + 1, $after);

        return $step > ($last ?? 0) ? $step : null;
    }

    /**
     * The most reminders after the due date: `$maxCount`, less the one before it when there is one.
     */
    public function afterCount(): int
    {
        return $this->maxCount - ($this->daysBefore > 0 ? 1 : 0);
    }

    /**
     * The due-date windows that make a step due on `$today`, per last recorded step (the exact SQL filter of the
     * candidates, so a tenant with many invoices waiting for their next interval never starves the others): a list of
     * [last step (null: none), earliest due date or null, latest due date], all inclusive; {@see self::nextStep()} is
     * true exactly inside them. Empty while disabled.
     *
     * @return list<array{0: ?int, 1: ?DateImmutable, 2: DateImmutable}>
     */
    public function dueWindows(DateImmutable $today): array
    {
        if (!$this->enabled) {
            return [];
        }
        $after   = $this->afterCount();
        $windows = [];
        if ($this->daysBefore > 0) {
            $windows[] = [null, $after > 0 ? null : $today, $today->plusDays($this->daysBefore)];
        } else {
            $windows[] = [null, null, $today->plusDays(-1)];
        }
        for ($last = 0; $last < $after; ++$last) {
            $windows[] = [$last, null, $today->plusDays(-($last * $this->everyDays + 1))];
        }

        return $windows;
    }

    /**
     * The date a step becomes due for an invoice due on `$dueDate`.
     */
    public function dueOn(int $step, DateImmutable $dueDate): DateImmutable
    {
        return $step === 0 ? $dueDate->plusDays(-$this->daysBefore) : $dueDate->plusDays(1 + ($step - 1) * $this->everyDays);
    }
}
