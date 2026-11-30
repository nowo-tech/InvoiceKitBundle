<?php

declare(strict_types=1);

/**
 * Rector configuration for Invoice Kit Bundle.
 *
 * @see https://getrector.com/documentation
 */
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector;
use Rector\Symfony\Symfony72\Rector\StmtsAwareInterface\PushRequestToRequestStackConstructorRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPhpVersion(PhpVersion::PHP_82)
    ->withComposerBased(symfony: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
    )
    ->withSkip([
        // The worker-request tests push / pop requests on one stack on purpose.
        PushRequestToRequestStackConstructorRector::class => [__DIR__ . '/tests'],
        // The null-logger tests pass `null` on purpose: it is what `service('logger')->nullOnInvalid()` passes (ZFG-I3).
        RemoveNullArgOnNullDefaultParamRector::class => [
            __DIR__ . '/tests/Unit/Infrastructure/Symfony/Port/PortAdaptersTest.php',
            __DIR__ . '/tests/Integration/Database/DocumentDeliveryTest.php',
        ],
        __DIR__ . '/demo',
        __DIR__ . '/vendor',
    ]);
