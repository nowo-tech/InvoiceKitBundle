<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\InvoiceKitBundle\Application\InvoiceAccess;
use Nowo\InvoiceKitBundle\Application\InvoiceReminderServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function count;
use function is_numeric;
use function is_string;

/**
 * Sends the payment reminders due today for one tenant (block D2): schedule it daily per tenant with reminders on.
 * Each invoice is its own claim (a failure of one never stops the others); the counts only, never an address.
 */
#[AsCommand(name: 'nowo:invoice-kit:reminders:send', description: 'Send the payment reminders due today for one tenant.')]
final class RemindersSendCommand extends Command
{
    /**
     * Wires the reminder service.
     */
    public function __construct(private readonly InvoiceReminderServiceInterface $reminders, private readonly InvoiceAccess $access, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    /**
     * The options.
     */
    protected function configure(): void
    {
        $this->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant.', TenantRef::DEFAULT)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many invoices (1-500).', '100')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the count of invoices due, send nothing.')
            ->addOption('stuck-minutes', null, InputOption::VALUE_REQUIRED, 'Report reminders pending longer than this (1-10080 minutes).', '30');
    }

    /**
     * Runs the sweep.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenantOption = $input->getOption('tenant');
        $limitOption  = $input->getOption('limit');
        try {
            $tenant = new TenantRef(is_string($tenantOption) ? $tenantOption : '');
        } catch (InvalidArgumentException) {
            $output->writeln('<error>Invalid --tenant.</error>');

            return Command::INVALID;
        }
        $today = DateImmutable::of($this->clock->now(), $this->access->zone($tenant));
        try {
            $due = $this->reminders->dueFor($tenant, $today, is_numeric($limitOption) ? (int) $limitOption : 100);
        } catch (NotAvailableException) {
            $output->writeln('<error>Invoicing is not available for this tenant.</error>');

            return Command::FAILURE;
        }
        $stuckOption = $input->getOption('stuck-minutes');
        $stuck       = $this->reminders->stuckCount($tenant, is_numeric($stuckOption) ? (int) $stuckOption : 30);
        if ($stuck > 0) {
            $output->writeln('<comment>Stuck pending: ' . $stuck . ' reminder(s) claimed but never recorded (not re-sent; check the mail log).</comment>');
        }
        if ($input->getOption('dry-run') === true) {
            $output->writeln('Due: ' . count($due) . '.');

            return $stuck > 0 ? Command::FAILURE : Command::SUCCESS;
        }
        $counts = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'none' => 0];
        foreach ($due as $invoice) {
            try {
                $status = $this->reminders->send($tenant, $invoice)->status;
            } catch (UnavailableException) {
                $output->writeln('<error>No mail sender is configured.</error>');

                return Command::FAILURE;
            } catch (Throwable $e) {
                $output->writeln('<comment>' . $invoice->value . ': ' . $e::class . '</comment>');
                $status = ReminderStatus::Failed;
            }
            $key = $status instanceof ReminderStatus && $status !== ReminderStatus::Pending ? $status->value : 'none';
            ++$counts[$key];
        }
        $output->writeln('Sent ' . $counts['sent'] . ', skipped ' . $counts['skipped'] . ' (no recipient), failed ' . $counts['failed'] . ', nothing due ' . $counts['none'] . '.');

        return $counts['failed'] > 0 || $stuck > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
