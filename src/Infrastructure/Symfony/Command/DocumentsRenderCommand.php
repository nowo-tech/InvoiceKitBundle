<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Command;

use Nowo\InvoiceKitBundle\Application\DocumentService;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function is_numeric;
use function is_string;

/**
 * Retries the stored documents of issued invoices (contract §9): failed ones, and pending ones older than
 * `documents.stale_pending_seconds` (an in-flight render is left alone). Schedule it every few minutes.
 */
#[AsCommand(name: 'nowo:invoice-kit:documents:render', description: 'Render and store the PDFs of issued invoices that failed or stayed pending.')]
final class DocumentsRenderCommand extends Command
{
    /**
     * Wires the document service.
     */
    public function __construct(private readonly DocumentService $documents, private readonly int $staleSeconds = 300)
    {
        parent::__construct();
    }

    /**
     * Declares the options.
     */
    protected function configure(): void
    {
        $this->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Only this tenant')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many documents', '100');
    }

    /**
     * Runs the retries.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenant = $input->getOption('tenant');
        $limit  = $input->getOption('limit');
        if ((is_string($tenant) && !TenantRef::isValid($tenant)) || !is_numeric($limit) || (int) $limit < 1) {
            $output->writeln('<error>--tenant must be a tenant id and --limit a positive number.</error>');

            return Command::INVALID;
        }
        $stored = $this->documents->retry(is_string($tenant) ? new TenantRef($tenant) : null, (int) $limit, $this->staleSeconds);
        $output->writeln('Stored ' . $stored . ' document(s).');

        return Command::SUCCESS;
    }
}
