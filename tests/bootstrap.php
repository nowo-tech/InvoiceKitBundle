<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

require_once __DIR__ . '/../vendor/autoload.php';

// Loads the DI configurator functions (service(), param(), …) defined in the same file as ContainerConfigurator.
class_exists(ContainerConfigurator::class);
