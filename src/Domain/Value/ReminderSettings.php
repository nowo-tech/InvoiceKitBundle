<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Domain\Value;

use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;

use function intdiv;
use function min;

/**
 * A tenant's payment reminders (block D2, FR-041; settings, `manage`, no amount): off by default; one reminder
 * `$daysBefore` days before the due date (0: none), then one the day after the due date and every `$everyDays` days
 * after that, at most `$maxCount` after the due date (1 to 12, default 3); the subject and body templates (null: the
 * kit's translated texts) with the e-mail tokens plus `{outstanding}` and `{pay_link}`. Step 0 is the reminder before
 * the due date, step `k` ≥ 1 the `k`-th after it.
 */
final readonly class ReminderSettings
{
    /** The longest lead before the due date, in days. */
    public const MAX_DAYS_BEFORE = 60;

    /** The longest interval after the due date, in days. */
    public const MAX_EVERY_DAYS = 90;

    /** The most reminders after the due date. */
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
     * ran late sends one reminder, never a burst), only above the last one and at most `$maxCount`.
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
        $step = min(intdiv($late - 1, $this->everyDays) + 1, $this->maxCount);

        return $step > ($last ?? 0) ? $step : null;
    }

    /**
     * The date a step becomes due for an invoice due on `$dueDate`.
     */
    public function dueOn(int $step, DateImmutable $dueDate): DateImmutable
    {
        return $step === 0 ? $dueDate->plusDays(-$this->daysBefore) : $dueDate->plusDays(1 + ($step - 1) * $this->everyDays);
    }
}
