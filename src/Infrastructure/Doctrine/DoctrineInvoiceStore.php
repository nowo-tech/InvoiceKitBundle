<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Nowo\InvoiceKitBundle\Application\Port\InvoiceStoreInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentOrigin;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\PdfStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\ReminderStatus;
use Nowo\InvoiceKitBundle\Domain\Model\IdempotencyRecord;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceDelivery;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceLine;
use Nowo\InvoiceKitBundle\Domain\Model\InvoicePayment;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceReminder;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceSettings;
use Nowo\InvoiceKitBundle\Domain\Model\InvoiceTaxGroup;
use Nowo\InvoiceKitBundle\Domain\Model\IssuerRecord;
use Nowo\InvoiceKitBundle\Domain\Model\Sequence;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Nowo\InvoiceKitBundle\Domain\Tax\TaxGroupTotal;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerRef;
use Nowo\InvoiceKitBundle\Domain\Value\DateImmutable;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;
use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;
use Nowo\InvoiceKitBundle\Domain\Value\Text;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function ksort;
use function mb_strtolower;
use function method_exists;
use function strtr;
use function substr;
use function usort;

/**
 * {@see InvoiceStoreInterface} on the kit's entity manager. Every query names the tenant; every row read back is kept
 * only when its tenant (and id) match byte for byte. The sequence is moved by SQL under its row lock (insert-if-absent,
 * `SELECT … FOR UPDATE`, `UPDATE`), never `MAX() + 1`. Stateless.
 */
final readonly class DoctrineInvoiceStore implements InvoiceStoreInterface
{
    /** Lifecycles of issued documents. */
    private const ISSUED = ['issued', 'rectified_partially', 'voided', 'cancelled', 'converted', 'withdrawn'];

    /**
     * Wires the runner (it owns the entity manager).
     */
    public function __construct(private DoctrineTransactionRunner $runner)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function add(object $entity): void
    {
        $this->em()->persist($entity); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * {@inheritDoc}
     */
    public function remove(object $entity): void
    {
        $this->em()->remove($entity); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * {@inheritDoc}
     */
    public function flush(): void
    {
        $this->em()->flush(); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * {@inheritDoc}
     */
    public function invoice(TenantRef $tenant, string $id, bool $lock = false): ?Invoice
    {
        $query = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')->where('i.id = :id')->andWhere('i.tenantId = :tenant')
            ->setParameter('id', $id)->setParameter('tenant', $tenant->value)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }
        $row = $this->exact($query->getResult(), Invoice::class, $tenant)[0] ?? null;

        return $row instanceof Invoice && $row->getId() === $id ? $row : null;
    }

    /**
     * {@inheritDoc}
     */
    public function lines(TenantRef $tenant, string $invoiceId): array
    {
        return $this->linesOf($tenant, [$invoiceId])[$invoiceId] ?? [];
    }

    /**
     * {@inheritDoc}
     */
    public function linesOf(TenantRef $tenant, array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('l')->from(InvoiceLine::class, 'l')
            ->where('l.tenantId = :tenant')->andWhere('l.invoiceId IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $invoiceIds)
            ->orderBy('l.invoiceId')->addOrderBy('l.position')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $by = [];
        foreach ($this->exact($rows, InvoiceLine::class, $tenant) as $line) {
            $by[$line->getInvoiceId()][] = $line;
        }

        return $by;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteLines(TenantRef $tenant, string $invoiceId): void
    {
        foreach ($this->lines($tenant, $invoiceId) as $line) {
            $this->em()->remove($line); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
    }

    /**
     * {@inheritDoc}
     */
    public function taxGroups(TenantRef $tenant, string $invoiceId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('g')->from(InvoiceTaxGroup::class, 'g')
            ->where('g.tenantId = :tenant')->andWhere('g.invoiceId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $invoiceId)
            ->orderBy('g.groupKey')->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, InvoiceTaxGroup::class, $tenant) as $group) {
            if ($group->getInvoiceId() === $invoiceId) {
                $kept[] = $group;
            }
        }

        usort($kept, static fn (InvoiceTaxGroup $x, InvoiceTaxGroup $y): int => TaxGroupTotal::compare($x->toTotal(), $y->toTotal()));

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function deliveries(TenantRef $tenant, string $invoiceId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('d')->from(InvoiceDelivery::class, 'd')
            ->where('d.tenantId = :tenant')->andWhere('d.invoiceId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $invoiceId)
            ->orderBy('d.sentAt', 'DESC')->addOrderBy('d.id', 'DESC')->setMaxResults(100)->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, InvoiceDelivery::class, $tenant) as $delivery) {
            if ($delivery->getInvoiceId() === $invoiceId) {
                $kept[] = $delivery;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function nextValue(TenantRef $tenant, DocumentType $type, string $series, string $scope, DateImmutable $issueDate): ?int
    {
        $db       = $this->db();
        $table    = $this->table(Sequence::class);
        $platform = $db->getDatabasePlatform();
        $where    = ' WHERE tenant_id = ? AND document_type = ? AND series_key = ? AND period_key = ?';
        $params   = [$tenant->value, $type->value, $series, $scope];
        $select   = 'SELECT next_value, last_issue_date FROM ' . $table . $where . ($platform instanceof SQLitePlatform ? '' : ' FOR UPDATE');
        $row      = $db->fetchAssociative($select, $params);
        if ($row === false) {
            $insert = match (true) {
                $platform instanceof AbstractMySQLPlatform => 'INSERT IGNORE INTO ' . $table . ' (tenant_id, document_type, series_key, period_key, next_value) VALUES (?, ?, ?, ?, 1)',
                $platform instanceof PostgreSQLPlatform    => 'INSERT INTO ' . $table . ' (tenant_id, document_type, series_key, period_key, next_value) VALUES (?, ?, ?, ?, 1) ON CONFLICT DO NOTHING',
                default                                    => 'INSERT OR IGNORE INTO ' . $table . ' (tenant_id, document_type, series_key, period_key, next_value) VALUES (?, ?, ?, ?, 1)',
            };
            $db->executeStatement($insert, $params);
            $row = $db->fetchAssociative($select, $params);
        }
        $last = $row === false ? null : $row['last_issue_date'];
        if (is_string($last) && substr($last, 0, 10) > $issueDate->value) {
            return null;
        }
        $next = $row !== false && is_numeric($row['next_value']) ? (int) $row['next_value'] : 1;
        $db->executeStatement('UPDATE ' . $table . ' SET next_value = ?, last_issue_date = ?' . $where, [$next + 1, $issueDate->value, ...$params], [0 => ParameterType::INTEGER]);

        return $next;
    }

    /**
     * {@inheritDoc}
     */
    public function peekValue(TenantRef $tenant, DocumentType $type, string $series, string $scope): int
    {
        $value = $this->db()->fetchOne('SELECT next_value FROM ' . $this->table(Sequence::class) . ' WHERE tenant_id = ? AND document_type = ? AND series_key = ? AND period_key = ?', [$tenant->value, $type->value, $series, $scope]);

        return is_numeric($value) ? (int) $value : 1;
    }

    /**
     * {@inheritDoc}
     */
    public function numberTaken(TenantRef $tenant, string $number): bool
    {
        $rows = $this->db()->fetchAllAssociative('SELECT tenant_id, number FROM ' . $this->table(Invoice::class) . ' WHERE tenant_id = ? AND number = ?', [$tenant->value, $number]);
        foreach ($rows as $row) {
            if ($row['tenant_id'] === $tenant->value && $row['number'] === $number) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function search(TenantRef $tenant, InvoiceListQuery $query, DateImmutable $today): array
    {
        $qb = $this->em()->createQueryBuilder()->from(Invoice::class, 'i')->where('i.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        $this->filter($qb, $query->filter, $today);
        $count = (clone $qb)->select('COUNT(i.id)')->getQuery()->getSingleScalarResult();
        $sort  = match ($query->sort) {
            'issue_date' => 'i.issueDate',
            'number'     => 'i.number',
            'customer'   => 'i.customerName',
            'total'      => 'i.totalMinor',
            'due_date'   => 'i.dueDate',
            default      => 'i.createdAt',
        };
        $rows = $qb->select('i')->orderBy($sort, $query->direction === 'asc' ? 'ASC' : 'DESC')->addOrderBy('i.id', 'DESC')
            ->setFirstResult(($query->page - 1) * $query->perPage)->setMaxResults($query->perPage)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return ['items' => $this->exact($rows, Invoice::class, $tenant), 'total' => is_numeric($count) ? (int) $count : 0];
    }

    private function filter(QueryBuilder $qb, InvoiceFilter $query, DateImmutable $today, bool $issuedByDefault = false): void
    {
        if ($query->types !== []) {
            $qb->andWhere('i.documentType IN (:types)')->setParameter('types', array_map(static fn (DocumentType $t): string => $t->value, $query->types));
        }
        if ($query->lifecycles === [] && $issuedByDefault) {
            $qb->andWhere('i.lifecycle IN (:lifecycles)')->setParameter('lifecycles', self::ISSUED);
        }
        if ($query->lifecycles !== []) {
            $qb->andWhere('i.lifecycle IN (:lifecycles)')->setParameter('lifecycles', array_map(static fn (Lifecycle $l): string => $l->value, $query->lifecycles));
        }
        if ($query->deliveries !== []) {
            $qb->andWhere('i.deliveryStatus IN (:deliveries)')->setParameter('deliveries', array_map(static fn (DeliveryStatus $d): string => $d->value, $query->deliveries));
        }
        if ($query->payments !== []) {
            // Payments are an invoice's: a rectifying invoice (settled through its original), a pro-forma or a voided
            // invoice (annulled, not paid) never matches.
            $qb->andWhere('i.paymentStatus IN (:payments)')->andWhere('i.documentType = :payable')->andWhere('i.lifecycle <> :annulled')->setParameter('payments', array_map(static fn (PaymentStatus $p): string => $p->value, $query->payments))->setParameter('payable', DocumentType::Invoice->value)->setParameter('annulled', Lifecycle::Voided->value);
        }
        if ($query->overdue !== null) {
            $overdue = 'i.lifecycle IN (:open) AND i.outstandingMinor > 0 AND i.dueDate < :today';
            $qb->andWhere($query->overdue ? $overdue : 'NOT (' . $overdue . ') OR i.dueDate IS NULL')
                ->setParameter('open', ['issued', 'rectified_partially'])->setParameter('today', $today->toDateTime(), 'date_immutable');
        }
        if ($query->customer instanceof CustomerRef) {
            $qb->andWhere('i.customerRefType = :ctype')->andWhere('i.customerRefId = :cid')->setParameter('ctype', $query->customer->type)->setParameter('cid', $query->customer->id);
        }
        if ($query->source instanceof SourceRef) {
            $qb->andWhere('i.sourceType = :stype')->andWhere('i.sourceId = :sid')->setParameter('stype', $query->source->type)->setParameter('sid', $query->source->id);
        }
        if ($query->seriesKeys !== []) {
            $qb->andWhere('i.seriesKey IN (:series)')->setParameter('series', $query->seriesKeys);
        }
        if ($query->from instanceof DateImmutable) {
            $qb->andWhere('i.issueDate >= :from')->setParameter('from', $query->from->toDateTime(), 'date_immutable');
        }
        if ($query->to instanceof DateImmutable) {
            $qb->andWhere('i.issueDate <= :to')->setParameter('to', $query->to->toDateTime(), 'date_immutable');
        }
        if ($query->currency !== null) {
            $qb->andWhere('i.currency = :currency')->setParameter('currency', $query->currency);
        }
        if ($query->text !== null && $query->text !== '') {
            // Case-insensitive on every engine (PostgreSQL LIKE is case-sensitive; SQLite LOWER() folds ASCII only).
            $qb->andWhere("(LOWER(i.number) LIKE :text ESCAPE '!' OR LOWER(i.customerName) LIKE :text ESCAPE '!')")->setParameter('text', $this->contains(mb_strtolower($query->text)));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function byCustomer(TenantRef $tenant, CustomerRef $customer): array
    {
        $rows = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')
            ->where('i.tenantId = :tenant')->andWhere('i.customerRefType = :type')->andWhere('i.customerRefId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('type', $customer->type)->setParameter('id', $customer->id)
            ->orderBy('i.createdAt', 'DESC')->setMaxResults(1000)->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, Invoice::class, $tenant) as $invoice) {
            $ref = $invoice->getCustomerRef();
            if ($ref instanceof CustomerRef && $ref->type === $customer->type && $ref->id === $customer->id) {
                $kept[] = $invoice;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function rectifyingOf(TenantRef $tenant, string $originalId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')
            ->where('i.tenantId = :tenant')->andWhere('i.rectifiesInvoiceId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $originalId)
            ->orderBy('i.createdAt')->addOrderBy('i.id')->setMaxResults(500)->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, Invoice::class, $tenant) as $invoice) {
            if ($invoice->getRectifiesInvoiceId() === $originalId) {
                $kept[] = $invoice;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function bySource(TenantRef $tenant, SourceRef $source): array
    {
        $rows = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')
            ->where('i.tenantId = :tenant')->andWhere('i.sourceType = :type')->andWhere('i.sourceId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('type', $source->type)->setParameter('id', $source->id)
            ->orderBy('i.createdAt')->addOrderBy('i.id')->setMaxResults(500)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($this->exact($rows, Invoice::class, $tenant) as $invoice) {
            $ref = $invoice->getSource();
            if ($ref instanceof SourceRef && $ref->type === $source->type && $ref->id === $source->id) {
                $kept[] = $invoice;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function totalsBySeries(TenantRef $tenant, InvoiceFilter $filter, DateImmutable $today): array
    {
        $qb = $this->em()->createQueryBuilder()->from(Invoice::class, 'i')->where('i.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        $this->filter($qb, $filter, $today, true);
        $rows = $qb->select('i.tenantId AS tenant, i.seriesKey AS series, i.currency AS currency, COUNT(i.id) AS n, SUM(i.netMinor) AS net, SUM(i.taxMinor) AS tax, SUM(i.surchargeMinor) AS surcharge, SUM(i.withholdingMinor) AS withholding, SUM(i.totalMinor) AS total')
            ->groupBy('i.tenantId')->addGroupBy('i.seriesKey')->addGroupBy('i.currency')->orderBy('i.seriesKey')->addOrderBy('i.currency')
            ->getQuery()->getArrayResult();
        $kept = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($row['tenant'] ?? null) === $tenant->value) {
                $kept[] = ['series' => $this->str($row['series'] ?? null), 'currency' => $this->str($row['currency'] ?? null), 'count' => $this->int($row['n'] ?? null), 'net' => $this->int($row['net'] ?? null), 'tax' => $this->int($row['tax'] ?? null), 'surcharge' => $this->int($row['surcharge'] ?? null), 'withholding' => $this->int($row['withholding'] ?? null), 'total' => $this->int($row['total'] ?? null)];
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function seriesInUse(TenantRef $tenant, DocumentType $type): array
    {
        $rows = $this->em()->createQueryBuilder()->select('i.tenantId AS tenant, i.seriesKey AS series, i.seriesLabel AS label, COUNT(i.id) AS n, MAX(i.createdAt) AS latest')
            ->from(Invoice::class, 'i')->where('i.tenantId = :tenant')->andWhere('i.documentType = :type')
            ->setParameter('tenant', $tenant->value)->setParameter('type', $type->value)
            ->groupBy('i.tenantId')->addGroupBy('i.seriesKey')->addGroupBy('i.seriesLabel')->getQuery()->getArrayResult();
        $by   = [];
        $mine = array_filter($rows, static fn (mixed $row): bool => is_array($row) && ($row['tenant'] ?? null) === $tenant->value);
        foreach ($mine as $row) {
            $key    = $this->str($row['series'] ?? null);
            $latest = $this->str($row['latest'] ?? null);
            $count  = $this->int($row['n'] ?? null);
            if (!isset($by[$key])) {
                $by[$key] = ['series' => $key, 'label' => $this->str($row['label'] ?? null), 'count' => $count, 'latest' => $latest];
                continue;
            }
            $by[$key]['count'] += $count;
            if ($latest > $by[$key]['latest']) {
                $by[$key]['label']  = $this->str($row['label'] ?? null);
                $by[$key]['latest'] = $latest;
            }
        }
        ksort($by);
        $out = [];
        foreach ($by as $one) {
            $out[] = ['series' => $one['series'], 'label' => $one['label'], 'count' => $one['count']];
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function pendingDocuments(?TenantRef $tenant, DateTimeImmutable $staleBefore, int $limit): array
    {
        $qb = $this->em()->createQueryBuilder()->select('i.tenantId AS tenant, i.id AS id')->from(Invoice::class, 'i')
            ->where('(i.pdfStatus = :failed OR (i.pdfStatus = :pending AND i.issuedAt < :stale))')
            ->setParameter('failed', PdfStatus::Failed->value)->setParameter('pending', PdfStatus::Pending->value)->setParameter('stale', $staleBefore, Type\UtcDateTimeType::NAME);
        if ($tenant instanceof TenantRef) {
            $qb->andWhere('i.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        }
        $rows = $qb->orderBy('i.issuedAt')->addOrderBy('i.id')->setMaxResults($limit)->getQuery()->getArrayResult();
        $out  = [];
        foreach ($rows as $row) {
            $t  = is_array($row) ? ($row['tenant'] ?? null) : null;
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            if (is_string($t) && is_string($id) && (!$tenant instanceof TenantRef || $t === $tenant->value)) {
                $out[] = ['tenant' => $t, 'id' => $id];
            }
        }

        return $out;
    }

    /**
     * {@inheritDoc}
     */
    public function deliveriesTo(TenantRef $tenant, array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $qb  = $this->em()->createQueryBuilder()->select('d')->from(InvoiceDelivery::class, 'd')->where('d.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        $any = [];
        foreach (array_values($emails) as $n => $email) {
            $any[] = "d.recipientsKey LIKE :e{$n} ESCAPE '!'";
            $qb->setParameter('e' . $n, $this->contains(substr(InvoiceDelivery::encode([$email]), 2, -2)));
        }
        $rows = $qb->andWhere(implode(' OR ', $any))->orderBy('d.sentAt')->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, InvoiceDelivery::class, $tenant) as $delivery) {
            foreach ($delivery->getRecipients() as $recipient) {
                if (in_array(Text::emailKey($recipient), $emails, true)) {
                    $kept[] = $delivery;
                    break;
                }
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function byActor(TenantRef $tenant, string $actorId): array
    {
        $invoices = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')
            ->where('i.tenantId = :tenant')->andWhere('i.createdBy = :actor OR i.issuedBy = :actor')
            ->setParameter('tenant', $tenant->value)->setParameter('actor', $actorId)->orderBy('i.createdAt')->getQuery()->getResult();
        $deliveries = $this->em()->createQueryBuilder()->select('d')->from(InvoiceDelivery::class, 'd')
            ->where('d.tenantId = :tenant')->andWhere('d.actorId = :actor')
            ->setParameter('tenant', $tenant->value)->setParameter('actor', $actorId)->orderBy('d.sentAt')->getQuery()->getResult();
        $keptInvoices = [];
        foreach ($this->exact($invoices, Invoice::class, $tenant) as $invoice) {
            if ($invoice->getCreatedBy() === $actorId || $invoice->getIssuedBy() === $actorId) {
                $keptInvoices[] = $invoice;
            }
        }
        $keptDeliveries = [];
        foreach ($this->exact($deliveries, InvoiceDelivery::class, $tenant) as $delivery) {
            if ($delivery->getActorId() === $actorId) {
                $keptDeliveries[] = $delivery;
            }
        }
        $payments = $this->em()->createQueryBuilder()->select('p')->from(InvoicePayment::class, 'p')
            ->where('p.tenantId = :tenant')->andWhere('p.actorId = :actor OR p.voidedBy = :actor')
            ->setParameter('tenant', $tenant->value)->setParameter('actor', $actorId)->orderBy('p.createdAt')->getQuery()->getResult();
        $keptPayments = [];
        foreach ($this->exact($payments, InvoicePayment::class, $tenant) as $payment) {
            if ($payment->getActorId() === $actorId || $payment->getVoidedBy() === $actorId) {
                $keptPayments[] = $payment;
            }
        }

        return ['invoices' => $keptInvoices, 'deliveries' => $keptDeliveries, 'payments' => $keptPayments];
    }

    /**
     * {@inheritDoc}
     */
    public function replaceActor(TenantRef $tenant, string $actorId, string $pseudonym): int
    {
        $db      = $this->db();
        $invoice = $this->table(Invoice::class);
        $changed = (int) $db->executeStatement('UPDATE ' . $invoice . ' SET created_by = ? WHERE tenant_id = ? AND created_by = ?', [$pseudonym, $tenant->value, $actorId]);
        $changed += (int) $db->executeStatement('UPDATE ' . $invoice . ' SET issued_by = ? WHERE tenant_id = ? AND issued_by = ?', [$pseudonym, $tenant->value, $actorId]);

        $changed += (int) $db->executeStatement('UPDATE ' . $this->table(InvoiceDelivery::class) . ' SET actor_id = ? WHERE tenant_id = ? AND actor_id = ?', [$pseudonym, $tenant->value, $actorId]);
        $payment = $this->table(InvoicePayment::class);
        $changed += (int) $db->executeStatement('UPDATE ' . $payment . ' SET actor_id = ? WHERE tenant_id = ? AND actor_id = ?', [$pseudonym, $tenant->value, $actorId]);

        return $changed + (int) $db->executeStatement('UPDATE ' . $payment . ' SET voided_by = ? WHERE tenant_id = ? AND voided_by = ?', [$pseudonym, $tenant->value, $actorId]);
    }

    /**
     * {@inheritDoc}
     */
    public function settings(TenantRef $tenant, bool $lock = false): ?InvoiceSettings
    {
        $row = $this->one(InvoiceSettings::class, $tenant, $lock);

        return $row instanceof InvoiceSettings ? $row : null;
    }

    /**
     * {@inheritDoc}
     */
    public function issuer(TenantRef $tenant, bool $lock = false): ?IssuerRecord
    {
        $row = $this->one(IssuerRecord::class, $tenant, $lock);

        return $row instanceof IssuerRecord ? $row : null;
    }

    /**
     * {@inheritDoc}
     */
    public function forSubject(TenantRef $tenant, ?CustomerRef $customer, array $emails, array $taxIdKeys): array
    {
        $qb  = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')->where('i.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        $any = [];
        if ($customer instanceof CustomerRef) {
            $any[] = '(i.customerRefType = :ctype AND i.customerRefId = :cid)';
            $qb->setParameter('ctype', $customer->type)->setParameter('cid', $customer->id);
        }
        if ($emails !== []) {
            $any[] = 'i.customerEmailKey IN (:emails)';
            $qb->setParameter('emails', $emails);
        }
        if ($taxIdKeys !== []) {
            $any[] = 'i.customerTaxIdKey IN (:taxids)';
            $qb->setParameter('taxids', $taxIdKeys);
        }
        if ($any === []) {
            return [];
        }
        $rows = $qb->andWhere(implode(' OR ', $any))->orderBy('i.createdAt')->addOrderBy('i.id')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $this->exact($rows, Invoice::class, $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function payment(TenantRef $tenant, string $id): ?InvoicePayment
    {
        $row = $this->onePayment($tenant, 'p.id = :value', $id);

        return $row?->getId() === $id ? $row : null;
    }

    /**
     * {@inheritDoc}
     */
    public function paymentByKey(TenantRef $tenant, PaymentOrigin $origin, string $key): ?InvoicePayment
    {
        $rows = $this->em()->createQueryBuilder()->select('p')->from(InvoicePayment::class, 'p')->where('p.tenantId = :tenant')
            ->andWhere('p.origin = :origin')->andWhere('p.idempotencyKey = :key')
            ->setParameter('tenant', $tenant->value)->setParameter('origin', $origin->value)->setParameter('key', $key)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($this->exact($rows, InvoicePayment::class, $tenant) as $row) {
            if ($row->getIdempotencyKey() === $key && $row->getOrigin() === $origin) {
                return $row;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function payments(TenantRef $tenant, string $invoiceId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('p')->from(InvoicePayment::class, 'p')
            ->where('p.tenantId = :tenant')->andWhere('p.invoiceId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $invoiceId)
            ->orderBy('p.createdAt')->addOrderBy('p.id')->setMaxResults(500)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($this->exact($rows, InvoicePayment::class, $tenant) as $payment) {
            if ($payment->getInvoiceId() === $invoiceId) {
                $kept[] = $payment;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function reminderCandidates(TenantRef $tenant, array $windows, int $limit): array
    {
        if ($windows === []) {
            return [];
        }
        $query = $this->em()->createQueryBuilder()->select('i')->from(Invoice::class, 'i')
            ->where('i.tenantId = :tenant')->andWhere('i.documentType = :type')->andWhere('i.lifecycle IN (:open)')
            ->andWhere('i.paymentStatus IN (:owing)')->andWhere('i.outstandingMinor > 0')->andWhere('i.dueDate IS NOT NULL')
            ->andWhere('i.pdfStatus = :stored')->andWhere('i.redactedAt IS NULL')
            ->setParameter('owing', [PaymentStatus::Unpaid->value, PaymentStatus::PartiallyPaid->value])
            ->setParameter('tenant', $tenant->value)->setParameter('type', DocumentType::Invoice->value)->setParameter('open', [Lifecycle::Issued->value, Lifecycle::RectifiedPartially->value])
            ->setParameter('stored', PdfStatus::Stored->value);
        $any = $query->expr()->orX();
        foreach ($windows as $n => [$last, $from, $to]) {
            $one = $query->expr()->andX($last === null ? 'i.lastReminderStep IS NULL' : 'i.lastReminderStep = :last' . $n, 'i.dueDate <= :to' . $n);
            if ($last !== null) {
                $query->setParameter('last' . $n, $last);
            }
            if ($from instanceof DateImmutable) {
                $one->add('i.dueDate >= :from' . $n);
                $query->setParameter('from' . $n, $from->toDateTime(), 'date_immutable');
            }
            $query->setParameter('to' . $n, $to->toDateTime(), 'date_immutable');
            $any->add($one);
        }
        $rows = $query->andWhere($any)->orderBy('i.dueDate')->addOrderBy('i.id')->setMaxResults($limit)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $this->exact($rows, Invoice::class, $tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function stuckReminders(TenantRef $tenant, DateTimeImmutable $from, DateTimeImmutable $before): int
    {
        // tenant_id compares exactly (binary collation on MySQL / MariaDB): a COUNT needs no re-check in PHP.
        return $this->int($this->em()->createQueryBuilder()->select('COUNT(r.id)')->from(InvoiceReminder::class, 'r')
            ->where('r.tenantId = :tenant')->andWhere('r.status = :pending')->andWhere('r.createdAt >= :from')->andWhere('r.createdAt < :before')
            ->setParameter('tenant', $tenant->value)->setParameter('pending', ReminderStatus::Pending->value)
            ->setParameter('from', $from, Type\UtcDateTimeType::NAME)->setParameter('before', $before, Type\UtcDateTimeType::NAME)
            ->getQuery()->getSingleScalarResult());
    }

    /**
     * {@inheritDoc}
     */
    public function reminders(TenantRef $tenant, string $invoiceId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('r')->from(InvoiceReminder::class, 'r')
            ->where('r.tenantId = :tenant')->andWhere('r.invoiceId = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $invoiceId)
            ->orderBy('r.step')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($this->exact($rows, InvoiceReminder::class, $tenant) as $reminder) {
            if ($reminder->getInvoiceId() === $invoiceId) {
                $kept[] = $reminder;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function idempotency(TenantRef $tenant, string $key, string $operation): ?IdempotencyRecord
    {
        $row = $this->em()->find(IdempotencyRecord::class, ['tenantId' => $tenant->value, 'idemKey' => $key, 'operation' => $operation]);

        return $row instanceof IdempotencyRecord && $row->getTenantId() === $tenant->value && $row->getIdemKey() === $key && $row->getOperation() === $operation ? $row : null;
    }

    /**
     * {@inheritDoc}
     */
    public function purgeIdempotency(DateTimeImmutable $before): int
    {
        return $this->int($this->em()->createQueryBuilder()->delete(IdempotencyRecord::class, 'r')->where('r.createdAt < :before')
            ->setParameter('before', $before, Type\UtcDateTimeType::NAME)->getQuery()->execute());
    }

    /**
     * The tenant's payment matching one column (`:value`), re-read from the database.
     */
    private function onePayment(TenantRef $tenant, string $where, string $value): ?InvoicePayment
    {
        $rows = $this->em()->createQueryBuilder()->select('p')->from(InvoicePayment::class, 'p')->where('p.tenantId = :tenant')->andWhere($where)
            ->setParameter('tenant', $tenant->value)->setParameter('value', $value)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $this->exact($rows, InvoicePayment::class, $tenant)[0] ?? null;
    }

    /**
     * The tenant's single row of a per-tenant table.
     *
     * @param class-string $class
     */
    private function one(string $class, TenantRef $tenant, bool $lock): ?object
    {
        $query = $this->em()->createQueryBuilder()->select('r')->from($class, 'r')->where('r.tenantId = :tenant')->setParameter('tenant', $tenant->value)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }

        return $this->exact($query->getResult(), $class, $tenant)[0] ?? null;
    }

    /**
     * The rows of the class whose tenant matches byte for byte.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function exact(mixed $rows, string $class, TenantRef $tenant): array
    {
        $kept = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ($row instanceof $class && method_exists($row, 'getTenantId') && $row->getTenantId() === $tenant->value) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    private function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * The (prefixed) table of an entity.
     *
     * @param class-string $class
     */
    private function table(string $class): string
    {
        return $this->em()->getClassMetadata($class)->getTableName();
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }

    /**
     * A `LIKE … ESCAPE '!'` pattern matching `$text` anywhere, its wildcards taken literally.
     */
    private function contains(string $text): string
    {
        return '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private function em(): EntityManagerInterface
    {
        return $this->runner->manager();
    }
}
