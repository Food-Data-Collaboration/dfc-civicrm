<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/** Shape checks for extension-owned raw JSON-LD resource persistence. */
final class DfcResourceShape
{
    public const IN_SCOPE = [
        // DFC v2 non-product/non-order scope + geometry Feature resources.
        'Organization', 'Enterprise', 'Person', 'Agent', 'Who_Subject',
        'Address', 'PhoneNumber', 'SocialMedia',
        'Place', 'PhysicalPlace', 'VirtualPlace',
        // Organization relationships + semantic identifier scaffolding can be
        // retained as ordinary references/properties on in-scope nodes; no
        // product/order node type is admitted.
    ];

    public const GEOJSON_TYPES = [
        'Feature', 'FeatureCollection',
        'Point', 'Polygon', 'LineString', 'MultiPoint', 'MultiLineString', 'MultiPolygon',
        'GeometryCollection',
    ];

    public const LDP_TYPES = ['Container', 'BasicContainer', 'DirectContainer', 'IndirectContainer'];

    public const OUT_OF_SCOPE = [
        'Order', 'OrderLine',
        'DefinedProduct', 'SuppliedProduct', 'TechnicalProduct', 'FunctionalProduct',
        'LocalizedProduct', 'PhysicalProduct', 'Product', 'ProductBatch', 'ProductVariant',
    ];

    /** CiviCRM table storage admits raw JSON-LD for verified in-scope + GeoJSON types; conversion layer restricts Point/Polygon separately. */
    public static function accepts(string $dfcType): bool
    {
        $type = self::shortType($dfcType);
        return in_array($type, self::IN_SCOPE, true)
            || in_array($type, self::GEOJSON_TYPES, true)
            || in_array($type, self::LDP_TYPES, true);
    }

    public static function rejects(string $dfcType): bool
    {
        return in_array(self::shortType($dfcType), self::OUT_OF_SCOPE, true) || !self::accepts($dfcType);
    }

    public static function shortType(string $dfcType): string
    {
        return preg_replace('/^(dfc-[bt]:|geojson:|ldp:)/', '', trim($dfcType)) ?? trim($dfcType);
    }
}
