<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use LogicException;
use Nowo\InvoiceKitBundle\Infrastructure\Doctrine\Type\UtcDateTimeType;
use Throwable;

use function in_array;
use function is_string;
use function str_ends_with;
use function str_starts_with;

/**
 * Doctrine `loadClassMetadata` listener of the kit's entities only (on a shared entity manager the host's classes are
 * untouched): prefixes tables, indexes and unique constraints with `doctrine.table_prefix` (REQ-ORM-002), maps the id,
 * reference, key, number and hash columns with a binary NO PAD collation on MySQL / MariaDB ({@see BinaryCollation}),
 * the instants as `DATETIME(6)` / `TIMESTAMP(6)`, and the document blob as `LONGBLOB` on MySQL / MariaDB.
 *
 * @internal
 */
final readonly class InvoiceMetadataListener
{
    /** Namespace of the mapped entities. */
    public const ENTITY_NAMESPACE = 'Nowo\InvoiceKitBundle\Domain\\';

    /** Columns compared exactly besides every `id` / `*_id`. */
    public const EXACT_COLUMNS = ['number', 'series_key', 'period_key', 'document_hash', 'sha256', 'customer_tax_id_key', 'document_type', 'idem_key', 'idempotency_key', 'operation', 'request_hash', 'group_key', 'currency', 'source_type', 'customer_ref_type', 'customer_email', 'customer_email_key', 'rectified_number', 'created_by', 'issued_by', 'updated_by', 'voided_by'];

    /**
     * Wires the prefix.
     */
    public function __construct(private string $tablePrefix = 'nowo_')
    {
    }

    /**
     * Doctrine `loadClassMetadata` listener.
     */
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $metadata = $args->getClassMetadata();
        if (!str_starts_with($metadata->getName(), self::ENTITY_NAMESPACE)) {
            return;
        }
        $table = ['name' => $this->tablePrefix . $metadata->getTableName()];
        foreach (['indexes', 'uniqueConstraints'] as $key) {
            $renamed = [];
            foreach ($metadata->table[$key] ?? [] as $name => $definition) {
                $renamed[is_string($name) ? $this->tablePrefix . $name : $name] = $definition;
            }
            $table[$key] = $renamed;
        }
        $metadata->setPrimaryTable($table);
        try {
            $platform = $args->getObjectManager()->getConnection()->getDatabasePlatform();
        } catch (Throwable $exception) {
            throw new LogicException('nowo_invoice_kit needs the database platform to map its reference columns with a binary collation. Set doctrine.dbal.server_version (or make the database reachable) before warming up the cache.', 0, $exception);
        }
        $micro = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'DATETIME(6)',
            $platform instanceof PostgreSQLPlatform    => 'TIMESTAMP(6) WITHOUT TIME ZONE',
            default                                    => null,
        };
        $collation = BinaryCollation::for($platform);
        foreach ($metadata->fieldMappings as $field => $mapping) {
            $column = $mapping->columnName;
            if ($micro !== null && $mapping->type === UtcDateTimeType::NAME) {
                $metadata->fieldMappings[$field]->columnDefinition = $micro . ($mapping->nullable === true ? ' DEFAULT NULL' : ' NOT NULL');
            }
            if ($collation !== null && $mapping->type === 'blob' && $column === 'content') {
                $metadata->fieldMappings[$field]->columnDefinition = 'LONGBLOB NOT NULL';
            }
            if ($collation !== null && $mapping->type === 'string' && ($column === 'id' || str_ends_with($column, '_id') || in_array($column, self::EXACT_COLUMNS, true))) {
                $metadata->fieldMappings[$field]->options = ['charset' => 'utf8mb4', 'collation' => $collation] + ($mapping->options ?? []);
            }
        }
    }
}
