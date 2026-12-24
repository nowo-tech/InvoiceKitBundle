<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Database;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\SendInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The reminder sweep command (block D2): one tenant per run, the counts only (never an address), a failure of one
 * invoice never stops the others, and its refusals (a bad tenant, the gate off, no mail sender).
 */
final class ReminderCommandTest extends InvoiceTestCase
{
    public function testSweep(): void
    {
        $this->kit();
        $this->issuer();
        $sent   = $this->invoiceDue('2026-11-20', true);
        $silent = $this->invoiceDue('2026-11-21', false);
        $broken = $this->invoiceDue('2026-11-22', true);
        $view   = $this->settings()->get();
        $this->settings()->update(new SettingsInput($view->retentionYears, null, null, new ReminderSettings(true)), $view->version);
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement('UPDATE nowo_invoice_document SET content = ? WHERE invoice_id = ?', ['%PDF-tampered', $broken]);
        $command = $this->command();
        self::assertSame(2, $command->execute(['--tenant' => ' bad']));
        self::assertSame(0, $command->execute(['--dry-run' => true]));
        self::assertStringContainsString('Due: 3.', $command->getDisplay());
        self::assertSame(1, $command->execute(['--limit' => '10']));
        $display = $command->getDisplay();
        self::assertStringContainsString('Sent 1, skipped 1 (no recipient), failed 1, nothing due 0.', $display);
        self::assertStringContainsString($broken . ': Nowo\\InvoiceKitBundle\\Domain\\Exception\\DocumentTamperedException', $display);
        self::assertStringNotContainsString('buyer@example.com', $display);
        self::assertNotSame($sent, $silent);
        // The broken one is still due (its claim was rolled back); a rerun with a mail refusal counts it failed.
        $content = $em->getConnection()->fetchOne('SELECT content FROM nowo_invoice_document WHERE invoice_id = ?', [$sent]);
        $em->getConnection()->executeStatement('UPDATE nowo_invoice_document SET content = ? WHERE invoice_id = ?', [$content, $broken]);
        self::assertSame(0, $command->execute(['--dry-run' => true]));
        self::assertStringContainsString('Due: 1.', $command->getDisplay());
        // A claim whose process died (still pending after the grace period) is reported, never re-sent (ZPR-6).
        $em->getConnection()->executeStatement("UPDATE nowo_invoice_reminder SET status = 'pending' WHERE invoice_id = ?", [$sent]);
        $this->clock()->modify('+31 minutes');
        self::assertSame(1, $command->execute(['--dry-run' => true, '--stuck-minutes' => 'x']));
        self::assertStringContainsString('Stuck pending: 1 reminder(s)', $command->getDisplay());
        self::assertSame(0, $command->execute(['--dry-run' => true, '--stuck-minutes' => '120']));
        self::assertSame(1, $command->execute(['--stuck-minutes' => '1']));
        self::assertStringContainsString('Stuck pending: 1', $command->getDisplay());
        $this->st()->gate = false;
        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString('not available', $command->getDisplay());
    }

    public function testWithoutASender(): void
    {
        $this->kit(['mail' => ['sender' => null]]);
        $this->issuer();
        $id = $this->draft(new DraftInput(customer: self::customer(), dueDate: new DateImmutable('2026-11-20'), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $this->issue($id);
        $view = $this->settings()->get();
        $this->settings()->update(new SettingsInput($view->retentionYears, null, null, new ReminderSettings(true)), $view->version);
        $command = $this->command();
        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString('No mail sender is configured.', $command->getDisplay());
    }

    private function command(): CommandTester
    {
        $kernel = $this->c->get('kernel');
        self::assertInstanceOf(TestKernel::class, $kernel);

        return new CommandTester((new Application($kernel))->find('nowo:invoice-kit:reminders:send'));
    }

    private function invoiceDue(string $due, bool $send): string
    {
        $id = $this->draft(new DraftInput(customer: self::customer(), dueDate: new DateImmutable($due), lines: [new DraftLineInput('Work', 10_000, 10_000, 210_000)]));
        $this->issue($id);
        if ($send) {
            $this->delivery()->send($id, new SendInput(['buyer@example.com']));
        }

        return $id;
    }
}
