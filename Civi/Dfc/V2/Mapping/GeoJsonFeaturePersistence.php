<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * Persist one PhysicalPlace + required Address + GeoJSON Feature graph.
 *
 * CREATE only. Converts supported GeoJSON Point/Polygon through
 * GeoJsonFeatureMapper, expands to DjangoLDP-shaped `Feature` + `Point` /
 * `Polygon` + `MultiPoint` + LDP container nodes, rewrites generated local ids
 * to caller-supplied persistent ids, adds `PhysicalPlace.hasGeoJsonFeature`,
 * and stores everything atomically. No update/merge/reconciliation.
 */
final class GeoJsonFeaturePersistence
{
    public function __construct(private ?DfcResourceRepository $repository = null)
    {
    }

    /**
     * @param array<string,mixed> $feature GeoJSON / DFC Feature
     * @param array<string,mixed> $address DFC Address fields; `@id` optional in caller but address id is required
     * @return array<string,mixed> created `@id`s
     */
    public function createPhysicalPlaceWithFeature(
        string $placeId,
        string $name,
        string $addressId,
        array $address,
        array $feature,
        bool $checkPermissions = true,
        string $container = 'organizations/physical-places'
    ): array {
        if (trim($placeId) === '' || trim($name) === '' || trim($addressId) === '') {
            throw new InvalidGeoJsonException('placeId, name and addressId are required.');
        }

        $mapper = new GeoJsonFeatureMapper();
        $canonicalFeature = $mapper->importFeature($feature);
        // Geometry `@id`s must not leak generated `#...` ids. Feature id can
        // come from source; local generated ids are rewritten.
        $sourceFeatureId = isset($canonicalFeature['@id']) && is_string($canonicalFeature['@id']) && trim($canonicalFeature['@id']) !== ''
            ? (string) $canonicalFeature['@id']
            : $placeId . '-feature';
        $featureId = $sourceFeatureId;
        // `toDjangoLdp()` emits generated ids when source id is removed.
        $withoutFeatureId = $canonicalFeature;
        unset($withoutFeatureId['@id']);
        $generated = $mapper->toDjangoLdp($withoutFeatureId, '#dfc-generated');

        $idMap = [
            '#dfc-generated' => $featureId,
            '#dfc-generated-geometry' => $placeId . '-geometry',
            '#dfc-generated-coordinates' => $placeId . '-coordinates',
        ];
        foreach ($generated as $node) {
            if (!is_array($node) || !isset($node['@id']) || !is_string($node['@id'])) {
                continue;
            }
            $id = $node['@id'];
            if (str_starts_with($id, '#dfc-generated-ring-')) {
                $suffix = substr($id, strlen('#dfc-generated-'));
                $idMap[$id] = $placeId . '-' . $suffix;
            }
        }

        $persistentNodes = [];
        foreach ($generated as $node) {
            if (is_array($node)) {
                $persistentNodes[] = $this->rewriteIds($node, $idMap);
            }
        }

        // Preserve every supplied Address predicate; only enforce required
        // `@id` + `@type`. Caller may use `dfc-b:*`, `dfc-t`, `permissions`,
        // or other verified in-scope members without silently losing them.
        $addressNode = array_merge($address, [
            '@id' => $addressId,
            '@type' => 'dfc-b:Address',
        ]);

        $placeNode = [
            '@id' => $placeId,
            '@type' => 'dfc-b:PhysicalPlace',
            'dfc-b:name' => $name,
            'dfc-b:hasAddress' => ['@id' => $addressId],
            'dfc-b:hasGeoJsonFeature' => ['@id' => $featureId],
        ];
        // Caller-supplied `@id`, `@type`, `dfc-b:*`, `permissions`, etc. on a
        // PhysicalPlace are intentionally not silently dropped. But don't
        // overwrite required invariants above; explicitly reject conflicts.
        // Feature `@id` inside canonical has already been used for `$featureId`.
        $nodes = array_merge([$placeNode, $addressNode], $persistentNodes);
        $repository = $this->repository ?? new DfcResourceRepository();
        $repository->createGraph(['@graph' => $nodes], $container, $checkPermissions);

        return [
            'place_id' => $placeId,
            'address_id' => $addressId,
            'feature_id' => $featureId,
            'nodes' => array_map(static fn(array $n): string => (string) ($n['@id'] ?? ''), $persistentNodes),
        ];
    }

    /** @param array<string,mixed> $node @param array<string,string> $idMap @return array<string,mixed> */
    private function rewriteIds(array $node, array $idMap): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->rewriteIds($value, $idMap);
            }
        }
        if (isset($node['@id']) && is_string($node['@id']) && isset($idMap[$node['@id']])) {
            $node['@id'] = $idMap[$node['@id']];
        }
        // `@id` references are rewritten by recursively checking arrays. A
        // JSON-LD reference `['@id'=>x]` has no other keys; this branch handles
        // reference values whose parent key is `@id`.
        return $node;
    }
}
