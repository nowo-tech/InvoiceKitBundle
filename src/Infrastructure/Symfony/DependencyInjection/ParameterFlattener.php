<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\DependencyInjection;

use function array_is_list;
use function is_array;

/**
 * Flattens the validated configuration into `nowo_invoice_kit.<path>` container parameters (lists and leaves kept as
 * values; the secret keys are never published).
 */
final class ParameterFlattener
{
    /**
     * The parameters of a configuration.
     *
     * @param array<mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function flatten(string $prefix, array $config): array
    {
        $out = [];
        foreach ($config as $key => $value) {
            $name = $prefix . '.' . $key;
            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                $out += self::flatten($name, $value);
                continue;
            }
            $out[$name] = $value;
        }

        return $out;
    }
}
