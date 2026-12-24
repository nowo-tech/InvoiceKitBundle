<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Fixtures;

use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The test services and users of the integration kernels.
 */
final class TestServices
{
    /** In-memory users (HTTP basic). */
    public const USERS = [
        'admin'  => ['password' => 'admin', 'roles' => ['ROLE_ADMIN']],
        'member' => ['password' => 'member', 'roles' => ['ROLE_USER']],
    ];

    /** The kit configuration that wires every test double. */
    public const PORTS = [
        'tenant_resolver'   => TestTenantResolver::class,
        'feature_gate'      => TestDoubles::class,
        'audit_sink'        => TestDoubles::class,
        'issue_participant' => TestDoubles::class,
        'customers'         => ['provider' => TestDoubles::class],
        'tax'               => ['exchange_rates' => TestDoubles::class, 'vies_checker' => TestDoubles::class],
        'documents'         => ['renderer' => TestDoubles::class],
        'mail'              => ['sender' => TestDoubles::class],
        'security'          => ['actor_resolver' => TestActorResolver::class, 'access_checker' => TestDoubles::class],
        'secrets'           => ['keys' => ['k1' => 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=']],
    ];

    /**
     * Registers the doubles and a mock clock (2026-11-29 10:00 UTC).
     */
    public static function register(ContainerConfigurator $container): void
    {
        $s = $container->services();
        $s->set(TestState::class)->public();
        $s->set(TestDoubles::class)->args([service(TestState::class)])->public()->tag('nowo_invoice_kit.source');
        $s->set(TestTenantResolver::class)->args([service(TestState::class)]);
        $s->set(TestActorResolver::class)->args([service(TestState::class)]);
        $s->set(TestSeriesProvider::class)->args([service(TestState::class)]);
        $s->set(TestIssuerProvider::class);
        $s->set('clock', MockClock::class)->args(['2026-11-29 10:00:00', 'UTC'])->public();
    }
}
