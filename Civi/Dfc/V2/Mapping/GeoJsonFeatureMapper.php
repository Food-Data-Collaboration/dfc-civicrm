<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * Conservative GeoJSON Feature conversion for onboarding + DjangoLDP shapes.
 *
 * Input accepts standards GeoJSON (`type` / `geometry` / `properties`) and
 * DFC JSON-LD (`@type` / `geojson:geometry` / `geojson:properties`, with
 * `@type=geojson:Point`, `geojson:Polygon`, `geojson:MultiPoint`). Supports
 * Point + Polygon only. Referenced DjangoLDP geometry (`@id`) is resolved
 * against `$graph`. No coordinates are inferred or placeholders accepted.
 */
final class GeoJsonFeatureMapper
{
    private const SUPPORTED_GEOMETRY = ['Point', 'Polygon'];

    /** @param array<int|string,mixed> $graph */
    public function importFeature(array $feature, array $graph = []): array
    {
        $nodesById = $this->nodesById($feature, $graph);
        $featureType = $this->shortType($feature['@type'] ?? $feature['type'] ?? null);
        if ($featureType !== 'Feature') {
            throw new InvalidGeoJsonException(sprintf('Expected GeoJSON Feature, got "%s".', $featureType));
        }

        // Reject unsupported fields explicitly rather than silently discarding
        // foreign members. DjangoLDP bookkeeping keys are accepted + ignored
        // only for reference reading; they are not emitted in canonical output.
        foreach (array_keys($feature) as $member) {
            if (in_array($member, ['dfc-b:name', 'dfc-b:description', 'dfc-b:date'], true)) {
                throw new InvalidGeoJsonException(sprintf('Feature member "%s" needs explicit property mapping.', $member));
            }
            if (!in_array($member, [
                '@context', '@id', 'id', '@type', 'type',
                'geojson:geometry', 'geometry', 'geojson:properties', 'properties',
                'dfc-t:proxyOf', 'dfc-t:dataServerSource', 'permissions',
            ], true)) {
                throw new InvalidGeoJsonException(sprintf('Unsupported Feature member "%s".', $member));
            }
        }

        $id = $feature['@id'] ?? $feature['id'] ?? null;
        if ($id !== null && (!is_scalar($id) || trim((string) $id) === '')) {
            throw new InvalidGeoJsonException('Feature id, when supplied, must be non-empty.');
        }

        $geometryRef = $feature['geojson:geometry'] ?? $feature['geometry'] ?? null;
        if (!is_array($geometryRef)) {
            throw new InvalidGeoJsonException('Feature geometry is required.');
        }
        $geometry = $this->resolveReference($geometryRef, $nodesById);
        if ($geometry === []) {
            throw new InvalidGeoJsonException('Feature geometry reference cannot be resolved.');
        }

        $geometryType = $this->shortType($geometry['@type'] ?? $geometry['type'] ?? null);
        if (!in_array($geometryType, self::SUPPORTED_GEOMETRY, true)) {
            throw new InvalidGeoJsonException(sprintf('Unsupported geometry type "%s"; supported Point, Polygon.', $geometryType));
        }

        if ($geometryType === 'Point') {
            $rawCoordinates = $geometry['coordinates'] ?? $geometry['geojson:coordinates'] ?? null;
            if (!is_array($rawCoordinates)) {
                throw new InvalidGeoJsonException('Point coordinates are required.');
            }
            $coordinates = $this->position($rawCoordinates);
        } else {
            $rawCoordinates = $geometry['coordinates'] ?? $geometry['geojson:coordinates'] ?? null;
            $coordinates = $this->polygonCoordinates($rawCoordinates, $nodesById);
        }

        $properties = $feature['geojson:properties'] ?? $feature['properties'] ?? [];
        if (!is_array($properties) || (array_is_list($properties) && $properties !== [])) {
            throw new InvalidGeoJsonException('Feature properties must be an object.');
        }
        $properties = $this->normaliseProperties($properties);

        // Reject unsupported `bbox`, CRS, and foreign members explicitly.
        foreach (['bbox', 'crs'] as $member) {
            if (isset($feature[$member]) || isset($geometry[$member])) {
                throw new InvalidGeoJsonException(sprintf('%s requires explicit transformation; not silently discarded.', $member));
            }
        }

        $result = [
            '@type' => 'geojson:Feature',
            'geojson:geometry' => [
                '@type' => 'geojson:' . $geometryType,
                'geojson:coordinates' => $coordinates,
            ],
            'geojson:properties' => $properties + ['@type' => 'geojson:Properties'],
        ];
        // Preserve a validated `geojson:Properties` @type rather than relying
        // on array union's no-overwrite semantics, then normalize it.
        $result['geojson:properties']['@type'] = 'geojson:Properties';
        if ($id !== null) {
            $result['@id'] = (string) $id;
        }
        return $result;
    }

    /** Standards-shaped GeoJSON output. */
    public function exportFeature(array $feature, array $graph = []): array
    {
        $canonical = $this->importFeature($feature, $graph);
        $result = [
            'type' => 'Feature',
            'geometry' => [
                'type' => preg_replace('/^geojson:/', '', $canonical['geojson:geometry']['@type']) ?? '',
                'coordinates' => $canonical['geojson:geometry']['geojson:coordinates'],
            ],
            'properties' => $canonical['geojson:properties'],
        ];
        unset($result['properties']['@type']);
        if (isset($canonical['@id'])) {
            $result['id'] = $canonical['@id'];
        }
        return $result;
    }

    public function roundTrip(array $feature, array $graph = []): array
    {
        return $this->importFeature($this->importFeature($feature, $graph));
    }

    /**
     * Expand canonical Point/Polygon Feature into DjangoLDP-shaped nodes.
     *
     * Returned graph uses `geojson:Feature`, referenced `geojson:geometry`,
     * `geojson:Point` + `coordinates`, or `geojson:Polygon` +
     * `geojson:coordinates` → `ldp:Container` → `geojson:MultiPoint` per ring.
     * No network `@id`s are minted for persistence; caller supplies `$baseId`.
     * Local JSON-LD ids are safe and are not invented public URLs.
     *
     * @return list<array<string,mixed>>
     */
    public function toDjangoLdp(array $feature, string $baseId = '#feature', array $graph = []): array
    {
        if (trim($baseId) === '') {
            throw new InvalidGeoJsonException('baseId must be non-empty.');
        }
        $canonical = $this->importFeature($feature, $graph);
        $featureId = isset($canonical['@id']) && is_string($canonical['@id']) ? $canonical['@id'] : $baseId;
        $geometryId = $baseId . '-geometry';
        $geometryType = preg_replace('/^geojson:/', '', $canonical['geojson:geometry']['@type']) ?? '';
        $coordinates = $canonical['geojson:geometry']['geojson:coordinates'];

        $featureNode = [
            '@id' => $featureId,
            '@type' => 'geojson:Feature',
            'geojson:geometry' => ['@id' => $geometryId, '@type' => 'geojson:' . $geometryType],
            'geojson:properties' => $canonical['geojson:properties'],
        ];

        if ($geometryType === 'Point') {
            return [$featureNode, ['@id' => $geometryId, '@type' => 'geojson:Point', 'coordinates' => $coordinates]];
        }

        $multiPoints = [];
        $multiPointIds = [];
        foreach ($coordinates as $index => $ring) {
            $multiPointId = $baseId . '-ring-' . $index;
            $multiPointIds[] = ['@id' => $multiPointId];
            $multiPoints[] = [
                '@id' => $multiPointId,
                '@type' => 'geojson:MultiPoint',
                'coordinates' => $ring,
            ];
        }
        $geometryNode = [
            '@id' => $geometryId,
            '@type' => 'geojson:Polygon',
            'geojson:coordinates' => [
                '@id' => $baseId . '-coordinates',
                '@type' => 'ldp:Container',
                'ldp:contains' => $multiPointIds,
            ],
        ];
        $containerNode = [
            '@id' => $baseId . '-coordinates',
            '@type' => 'ldp:Container',
            'ldp:contains' => $multiPoints, // embedded form; a persistence adapter can split into separate resources
        ];
        return array_merge([$featureNode, $geometryNode], $multiPoints, [$containerNode]);
    }

    public function point(float $longitude, float $latitude, array $properties = [], ?string $id = null): array
    {
        $feature = [
            '@type' => 'geojson:Feature',
            'geojson:geometry' => ['@type' => 'geojson:Point', 'geojson:coordinates' => [$longitude, $latitude]],
            'geojson:properties' => $properties,
        ];
        if ($id !== null) {
            $feature['@id'] = $id;
        }
        return $this->importFeature($feature);
    }

    /** `$outerRing` uses [longitude, latitude] positions; first==last required. */
    public function polygon(array $outerRing, array $properties = [], ?string $id = null): array
    {
        $feature = [
            '@type' => 'geojson:Feature',
            'geojson:geometry' => ['@type' => 'geojson:Polygon', 'geojson:coordinates' => [$outerRing]],
            'geojson:properties' => $properties,
        ];
        if ($id !== null) {
            $feature['@id'] = $id;
        }
        return $this->importFeature($feature);
    }

    /** @return list<mixed> */
    private function polygonCoordinates(mixed $rawCoordinates, array $nodesById): array
    {
        if (!is_array($rawCoordinates) || $rawCoordinates === []) {
            throw new InvalidGeoJsonException('Polygon requires at least one linear ring.');
        }

        // DjangoLDP Polygon: geojson:coordinates is an LDP Container whose
        // ldp:contains lists one geojson:MultiPoint per ring.
        if (isset($rawCoordinates['@id']) || isset($rawCoordinates['id']) || isset($rawCoordinates['ldp:contains'])) {
            $container = $this->resolveReference($rawCoordinates, $nodesById);
            $contains = $container['ldp:contains'] ?? $container['@graph'] ?? [];
            if (isset($container['@id']) && $container['@id'] === ($rawCoordinates['@id'] ?? null) && $contains === []) {
                // Live containers may need a second GET; dereferencing policy
                // belongs in the caller. We don't invent coordinates.
                throw new InvalidGeoJsonException('Polygon LDP coordinates container has no embedded ldp:contains; supply expanded graph.');
            }
            $rawCoordinates = $contains;
        }

        if ($rawCoordinates === []) {
            throw new InvalidGeoJsonException('Polygon LDP coordinates container is empty.');
        }

        // Distinguish raw GeoJSON `[[[lon,lat],...]]` from expanded
        // MultiPoint references by inspecting first item.
        $first = $rawCoordinates[0] ?? null;
        if (is_array($first) && (isset($first[0]) || isset($first['@id']) || isset($first['id']) || isset($first['@type']) || isset($first['type']))) {
            // Raw GeoJSON Polygon first item is a ring (list of positions),
            // whose first nested item is a numeric position.
            $firstInner = $first[0] ?? null;
            if (!isset($first['@id']) && !isset($first['id']) && !isset($first['@type']) && !isset($first['type']) && is_array($firstInner) && (is_numeric($firstInner[0] ?? null) || is_numeric($firstInner[1] ?? null))) {
                return $this->rawPolygonRings($rawCoordinates);
            }
        }

        // LDP references / inline MultiPoint per ring.
        $rings = [];
        foreach ($rawCoordinates as $ringSource) {
            $ringSource = is_array($ringSource) ? $this->resolveReference($ringSource, $nodesById) : [];
            if ($ringSource === []) {
                throw new InvalidGeoJsonException('Polygon ring reference cannot be resolved.');
            }
            $ringType = isset($ringSource['@type']) || isset($ringSource['type'])
                ? $this->shortType($ringSource['@type'] ?? $ringSource['type'] ?? null)
                : 'MultiPoint';
            if ($ringType !== 'MultiPoint') {
                // Could be raw ring if no DjangoLDP types; handle separately.
                if (isset($ringSource[0]) && is_array($ringSource[0])) {
                    $rings[] = $this->ring($ringSource);
                    continue;
                }
                throw new InvalidGeoJsonException(sprintf('Expected MultiPoint ring, got "%s".', $ringType));
            }
            $positions = $ringSource['coordinates'] ?? $ringSource['geojson:coordinates'] ?? null;
            if (!is_array($positions)) {
                throw new InvalidGeoJsonException('MultiPoint coordinates are required.');
            }
            $rings[] = $this->ring($positions);
        }
        return $this->checkRings($rings);
    }

    /** @return list<list<list<float>>> */
    private function rawPolygonRings(array $rings): array
    {
        $result = [];
        foreach ($rings as $ring) {
            if (!is_array($ring)) {
                throw new InvalidGeoJsonException('Polygon ring must contain positions.');
            }
            $result[] = $this->ring($ring);
        }
        return $this->checkRings($result);
    }

    /** @return list<list<float>> */
    private function ring(array $positions): array
    {
        if (count($positions) < 4) {
            throw new InvalidGeoJsonException('Polygon linear ring needs at least four positions.');
        }
        $result = [];
        foreach ($positions as $position) {
            if (!is_array($position)) {
                throw new InvalidGeoJsonException('Polygon ring positions must be numeric.');
            }
            $result[] = $this->position($position);
        }
        if ($result[0] !== $result[count($result) - 1]) {
            throw new InvalidGeoJsonException('Polygon linear ring must be closed.');
        }
        return $result;
    }

    /** @return list<list<list<float>>> */
    private function checkRings(array $rings): array
    {
        if ($rings === []) {
            throw new InvalidGeoJsonException('Polygon needs at least one ring.');
        }
        return $rings;
    }

    /** @return list<float> */
    private function position(array $position): array
    {
        if (!array_is_list($position) || count($position) < 2 || count($position) > 3) {
            throw new InvalidGeoJsonException('Position must be [longitude, latitude] with optional altitude.');
        }
        foreach ($position as $value) {
            if (!is_int($value) && !is_float($value)) {
                if (is_string($value) && ValueNormaliser::isPlaceholder($value)) {
                    throw new InvalidGeoJsonException('Generated placeholder coordinate is not real.');
                }
                throw new InvalidGeoJsonException('Coordinates must be numeric, not numeric strings or placeholders.');
            }
            if (!is_finite((float) $value)) {
                throw new InvalidGeoJsonException('Coordinates must be finite.');
            }
        }
        $lon = (float) $position[0];
        $lat = (float) $position[1];
        if ($lon < -180.0 || $lon > 180.0 || $lat < -90.0 || $lat > 90.0) {
            throw new InvalidGeoJsonException('Longitude/latitude out of range.');
        }
        $result = [$lon, $lat];
        if (isset($position[2])) {
            $result[] = (float) $position[2];
        }
        return $result;
    }

    /** @param array<string,mixed> $properties @return array<string,mixed> */
    private function normaliseProperties(array $properties): array
    {
        if (isset($properties['@type'])) {
            $type = $this->shortType($properties['@type']);
            if ($type !== 'Properties' && $type !== 'geojson:Properties') {
                throw new InvalidGeoJsonException('Unexpected properties type.');
            }
            $properties['@type'] = 'geojson:Properties';
        }
        if (array_key_exists('radiusKm', $properties) && $properties['radiusKm'] !== null && $properties['radiusKm'] !== '') {
            $properties['radiusKm'] = $this->radiusKm($properties['radiusKm']);
        }
        return $properties;
    }

    private function radiusKm(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value)) {
            if (ValueNormaliser::isPlaceholder($value)) {
                throw new InvalidGeoJsonException('Generated placeholder radiusKm is not real.');
            }
            $trimmed = trim($value);
            if (preg_match('/^(\d+(?:\.\d+)?)\s*(km|kilometre|kilometer|kilometres|kilometers)?$/i', $trimmed, $m) !== 1) {
                throw new InvalidGeoJsonException('radiusKm must be kilometres, e.g. 12, 12km, or 12 km.');
            }
            $number = (float) $m[1];
        } else {
            throw new InvalidGeoJsonException('radiusKm must be numeric kilometres when present.');
        }
        if (!is_finite($number) || $number <= 0.0) {
            throw new InvalidGeoJsonException('radiusKm must be positive and finite.');
        }
        return $number;
    }

    private function shortType(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidGeoJsonException('GeoJSON type/@type is required.');
        }
        $value = trim($value);
        return preg_replace('/^geojson:/', '', $value) ?? $value;
    }

    /** @param array<int|string,mixed> $graph @return array<string,array<string,mixed>> */
    private function nodesById(array $feature, array $graph): array
    {
        $candidates = [$feature];
        foreach ($graph as $node) {
            if (is_array($node)) {
                if (isset($node['@graph']) && is_array($node['@graph'])) {
                    foreach ($node['@graph'] as $graphNode) {
                        if (is_array($graphNode)) {
                            $candidates[] = $graphNode;
                        }
                    }
                } else {
                    $candidates[] = $node;
                }
            }
        }
        $nodes = [];
        foreach ($candidates as $candidate) {
            $id = $candidate['@id'] ?? $candidate['id'] ?? null;
            if (is_scalar($id)) {
                $nodes[(string) $id] = $candidate;
            }
        }
        return $nodes;
    }

    /** @param array<string,mixed> $reference @param array<string,array<string,mixed>> $nodesById @return array<string,mixed> */
    private function resolveReference(array $reference, array $nodesById): array
    {
        $id = $reference['@id'] ?? $reference['id'] ?? null;
        if (is_scalar($id) && isset($nodesById[(string) $id])) {
            return $nodesById[(string) $id];
        }
        return $reference;
    }
}
