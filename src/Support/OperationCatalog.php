<?php

namespace Abdiaziizaweis\Accounting\Support;

/**
 * Host-declared operation keys and allowed payload amount sources.
 *
 * When {@see config('accounting.operations')} is empty, any key/source is allowed
 * (backward compatible). When filled, {@see \Abdiaziizaweis\Accounting\Services\OperationMappingService::replace()}
 * rejects unknown keys and sources.
 */
final class OperationCatalog
{
    /**
     * @return array<string, array{label?: string, sources: list<string>}>
     */
    public static function definitions(): array
    {
        $raw = config('accounting.operations', []);

        return is_array($raw) ? $raw : [];
    }

    public static function isEnforced(): bool
    {
        if ((bool) config('accounting.require_operation_catalog', false)) {
            return true;
        }

        return self::definitions() !== [];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    public static function has(string $operationKey): bool
    {
        return array_key_exists($operationKey, self::definitions());
    }

    /**
     * @return list<string>
     */
    public static function sources(string $operationKey): array
    {
        $entry = self::definitions()[$operationKey] ?? null;
        if (! is_array($entry)) {
            return [];
        }

        $sources = $entry['sources'] ?? [];

        return is_array($sources) ? array_values(array_map('strval', $sources)) : [];
    }

    public static function allowsSource(string $operationKey, string $amountSource): bool
    {
        return in_array($amountSource, self::sources($operationKey), true);
    }

    public static function label(string $operationKey): ?string
    {
        $entry = self::definitions()[$operationKey] ?? null;
        if (! is_array($entry)) {
            return null;
        }

        $label = $entry['label'] ?? null;

        return is_string($label) && $label !== '' ? $label : null;
    }
}
