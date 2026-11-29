<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Api;

use Nowo\InvoiceKitBundle\Domain\Value\TenantRef;

use function in_array;

/**
 * The tenants a token reaches: every tenant (but the listed exceptions) or only the listed ones (exact ids).
 */
final readonly class InvoiceApiReach
{
    /**
     * @param list<string> $tenants
     */
    private function __construct(private bool $everything, private array $tenants)
    {
    }

    /**
     * Every tenant except `$except`.
     *
     * @param list<string> $except
     */
    public static function everything(array $except = []): self
    {
        return new self(true, $except);
    }

    /**
     * Only `$tenants`.
     *
     * @param list<string> $tenants
     */
    public static function limitedTo(array $tenants): self
    {
        return new self(false, $tenants);
    }

    /**
     * Whether the tenant is in reach.
     */
    public function allows(TenantRef $tenant): bool
    {
        $listed = in_array($tenant->value, $this->tenants, true);

        return $this->everything ? !$listed : $listed;
    }
}
