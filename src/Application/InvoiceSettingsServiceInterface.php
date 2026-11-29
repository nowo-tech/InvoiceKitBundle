<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Application;

use Nowo\InvoiceKitBundle\Application\Input\IssuerInput;
use Nowo\InvoiceKitBundle\Application\Input\SettingsInput;
use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceSettingsView;

/**
 * The tenant's settings and the kit-stored issuer (`manage` + `amounts_view`).
 */
interface InvoiceSettingsServiceInterface
{
    /**
     * The settings page data.
     *
     * @throws NotAvailableException|AccessDeniedException
     */
    public function get(): InvoiceSettingsView;

    /**
     * Updates the settings at `$expectedVersion` (0: none stored yet); the new version.
     *
     * @throws NotAvailableException|AccessDeniedException|InvalidInputException
     * @throws ConflictException INV_012 stale
     */
    public function update(SettingsInput $input, int $expectedVersion): int;

    /**
     * Updates the kit-stored issuer at `$expectedVersion` (0: none stored yet); the new version. Refused (404) when a
     * host provider gives the issuer.
     *
     * @throws NotAvailableException|AccessDeniedException|InvalidInputException
     * @throws ConflictException INV_012 stale
     */
    public function updateIssuer(IssuerInput $input, int $expectedVersion): int;
}
