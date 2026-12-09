<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * Conservative production-type normalisation.
 *
 * Shipped values can pass through only when explicitly allowed. Build/spec value
 * differences remain `unmapped`; this class never invents a DFC `dfc-pt:*`
 * term, a synonym, or a source value. `$explicitAliases` is a reviewed mapping
 * table, not a fuzzy matcher.
 */
final class ProductionTypeNormaliser
{
    public const STATUS_PASSTHROUGH = 'passthrough';
    public const STATUS_ALIAS = 'explicit_alias';
    public const STATUS_UNMAPPED = 'unmapped';
    public const STATUS_PLACEHOLDER = 'placeholder';

    /** Shipped active values for `Primary_Production_Type`. */
    public const BUILD_PRIMARY = [
        'Horticulture - Veg',
        'Mixed',
        'Livestock',
        'Dairy',
        'Woodland/Forestry',
        'Arable',
        'Combination',
        'Processing',
        'Bees',
        'Mushrooms',
        'Fish',
        'Flowers',
        'Fibre',
        'Herbs',
        'Retail',
        'Other',
        'Horticulture - Soft Fruit',
        'Horticulture - Top Fruit',
        'Horticulture - Seeds',
        'Horticulture - Herbs & Flowers',
        'Agroforestry',
        'Crafts',
        'Community landwork',
        'Conservation',
        'Not specified',
    ];

    /** Shipped active values for `Secondary_Production_Types`. */
    public const BUILD_SECONDARY = [
        'Horticulture - Veg',
        'Mixed',
        'Livestock',
        'Dairy',
        'Woodland/Forestry',
        'Arable',
        'Combination',
        'Processing',
        'Bees',
        'Mushrooms',
        'Fish',
        'Flowers',
        'Fibre',
        'Herbs',
        'Retail',
        'Other',
        'Crafts',
        'Agroforestry',
        'Horticulture - Herbs & Flowers',
        'Horticulture - Seeds',
        'Horticulture - Soft Fruit',
        'Horticulture - Top Fruit',
        'Community landwork',
        'Conservation',
    ];

    /** Spec value names not present in either active LWA production list, per LWA report §4.2. */
    public const SPEC_MISSING = [
        'Forestry - Coppicing',
        'Forestry - Estate management',
        'Forestry - Tree nursery',
        'Forestry - Tree Surgery',
        'Forestry - Timber Processing',
        'Forestry - Other',
        'Livestock - Cattle (dairy)',
        'Livestock - Cattle (meat)',
        'Livestock - Conservation grazing',
        'Livestock - Eggs',
        'Livestock - Fibre',
        'Livestock - Goats (dairy)',
        'Livestock - Goats (meat)',
        'Livestock - Leather',
        'Livestock - Other',
        'Livestock - Pigs',
        'Livestock - Poultry (eggs)',
        'Livestock - Poultry (meat)',
        'Livestock - Sheep (dairy)',
        'Livestock - Sheep (meat)',
    ];

    /** Values in LWA that need a separate DFC normalisation decision. */
    public const BUILD_ONLY = [
        'Combination',
        'Dairy',
        'Flowers',
        'Herbs',
        'Livestock',
        'Mixed',
        'Woodland/Forestry',
    ];

    /**
     * Normalise one raw source value for one reviewed target list.
     *
     * @param array<string, string> $explicitAliases Exact source => target aliases approved by a human.
     * @return array{status:string, source:string, target_value:?string, reason:string}
     */
    public function normalise(string $value, array $targetValues, array $explicitAliases = []): array
    {
        $value = trim($value);

        if (ValueNormaliser::isPlaceholder($value)) {
            return ['status' => self::STATUS_PLACEHOLDER, 'source' => $value, 'target_value' => null, 'reason' => 'Generated placeholder is not data.'];
        }
        if ($value === '') {
            return ['status' => self::STATUS_UNMAPPED, 'source' => $value, 'target_value' => null, 'reason' => 'Empty value.'];
        }
        if (in_array($value, $targetValues, true)) {
            return ['status' => self::STATUS_PASSTHROUGH, 'source' => $value, 'target_value' => $value, 'reason' => 'Exact shipped value.'];
        }
        if (isset($explicitAliases[$value])) {
            $target = $explicitAliases[$value];
            if (!in_array($target, $targetValues, true)) {
                return ['status' => self::STATUS_UNMAPPED, 'source' => $value, 'target_value' => null, 'reason' => 'Reviewed alias points to a value absent from the target list.'];
            }
            return ['status' => self::STATUS_ALIAS, 'source' => $value, 'target_value' => $target, 'reason' => 'Explicitly approved alias.'];
        }

        $reason = in_array($value, self::SPEC_MISSING, true)
            ? 'Spec value has no verified LWA production-type equivalent.'
            : 'No verified source→target mapping; preserve for review rather than guessing.';

        return ['status' => self::STATUS_UNMAPPED, 'source' => $value, 'target_value' => null, 'reason' => $reason];
    }

    /** @return list<array{status:string, source:string, target_value:?string, reason:string}> */
    public function normaliseMany(array $values, array $targetValues, array $explicitAliases = []): array
    {
        $results = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $results[] = $this->normalise((string) $value, $targetValues, $explicitAliases);
        }
        return $results;
    }
}
