<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Command;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Application\Port\TransactionRunnerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes the stored API outcomes older than `api.idempotency_hours`. Schedule it daily when the API is on.
 */
#[AsCommand(name: 'nowo:invoice-kit:api:purge-idempotency', description: 'Delete the expired API idempotency records.')]
final class ApiPurgeIdempotencyCommand extends Command
{
    /**
     * Wires the store.
     */
    public function __construct(private readonly InvoiceStoreInterface $store, private readonly TransactionRunnerInterface $runner, private readonly int $hours = 24)
    {
        parent::__construct();
    }

    /**
     * Runs the purge.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before  = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . $this->hours . ' hours');
        $deleted = $this->runner->write(fn (): int => $this->store->purgeIdempotency($before));
        $output->writeln('Deleted ' . $deleted . ' record(s).');

        return Command::SUCCESS;
    }
}
