<?php

namespace Abdiaziizaweis\Accounting\Support;

use Illuminate\Validation\ValidationException;

/**
 * Host-declared operation keys that use payment-method account maps.
 *
 * Config: accounting.payment_method_operations = ['sale.payment', 'purchase.payment', ...]
 * Each key must be a real operation key when accounting.operations is filled.
 */
final class PaymentMethodOperationCatalog
{
    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        $raw = config('accounting.payment_method_operations', []);
        if (! is_array($raw)) {
            return [];
        }

        $keys = [];
        foreach ($raw as $key => $value) {
            if (is_int($key) && is_string($value)) {
                $keys[] = $value;
            } elseif (is_string($key)) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    public static function isConfigured(): bool
    {
        return self::keys() !== [];
    }

    public static function has(string $operationKey): bool
    {
        return in_array($operationKey, self::keys(), true);
    }

    public static function label(string $operationKey): string
    {
        $raw = config('accounting.payment_method_operations', []);
        if (is_array($raw) && isset($raw[$operationKey]) && is_array($raw[$operationKey])) {
            $label = $raw[$operationKey]['label'] ?? null;
            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return OperationCatalog::label($operationKey) ?? $operationKey;
    }

    /**
     * @throws ValidationException
     */
    public static function assertAllowed(string $operationKey): void
    {
        if (! self::isConfigured()) {
            throw ValidationException::withMessages([
                'operation_key' => [
                    'No payment-method operations are configured. Set config(accounting.payment_method_operations).',
                ],
            ]);
        }

        if (! self::has($operationKey)) {
            throw ValidationException::withMessages([
                'operation_key' => [
                    "Operation '{$operationKey}' is not in config(accounting.payment_method_operations). Allowed: ".implode(', ', self::keys()).'.',
                ],
            ]);
        }

        if (OperationCatalog::isEnforced() && ! OperationCatalog::has($operationKey)) {
            throw ValidationException::withMessages([
                'operation_key' => [
                    "Operation '{$operationKey}' is not a real host operation key in config(accounting.operations).",
                ],
            ]);
        }
    }
}
