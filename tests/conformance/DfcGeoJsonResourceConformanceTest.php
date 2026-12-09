<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Api4\DfcResource;
use Civi\Dfc\V2\Mapping\DfcResourceRepository;
use Civi\Dfc\V2\Mapping\GeoJsonFeatureMapper;
use Civi\Dfc\V2\Mapping\GeoJsonFeaturePersistence;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GeoJsonFeaturePersistence::class)]
#[CoversClass(DfcResourceRepository::class)]
#[CoversClass(DfcJsonLdSerializer::class)]
final class DfcGeoJsonResourceConformanceTest extends TestCase
{
    public function testPhysicalPlacePointPolygonPersistenceExpansionRetrievalSerializationRoundTripAndCleanup(): void
    {
        if (!class_exists(\Civi::class) || !class_exists(DfcResource::class)) {
            self::markTestSkipped('CiviCRM + dfc_civicrm schema are not booted.');
        }

        $before = count((array) DfcResource::get(FALSE)->execute());
        $createdIds = [];
        $mapper = new GeoJsonFeatureMapper();
        $repository = new DfcResourceRepository();
        $writer = new GeoJsonFeaturePersistence($repository);
        $serializer = new DfcJsonLdSerializer();
        $contextUrl = DfcReleaseContext::contextUrl();

        try {
            // Point
            $token = bin2hex(random_bytes(5));
            $placeId = 'https://example.test/organizations/disposable-' . $token . '/physical-places/pickup';
            $addressId = $placeId . '-address';
            $point = $mapper->point(-2.3618954, 51.3759993, ['name' => 'Pickup'], $placeId . '-point-feature');
            // `GeoJsonFeatureMapper::point()` `@id` names Feature, not geometry;
            // writer rewrites geometry `@id`s; explicit Feature `@id` source is
            // preserved. Use a canonical point with Feature @id set.
            $point['@id'] = $placeId . '-point-feature';
            $pointResult = $writer->createPhysicalPlaceWithFeature(
                $placeId,
                'Disposable Pickup',
                $addressId,
                ['@id' => $addressId, 'dfc-b:street' => '1 Farm Road', 'dfc-b:city' => 'Leeds'],
                $point,
                FALSE
            );
            $createdIds[] = $placeId;
            // track every created row for cleanup; query by prefix container.
            // cleanup uses captured IDs returned + place + address + generated.
            $createdIds = array_merge($createdIds, [$addressId], $pointResult['nodes'], [$pointResult['feature_id'], $pointResult['place_id'] ?? '']);

            $pointFeatureId = $pointResult['feature_id'];
            $pointFeatureNode = $repository->findById($pointFeatureId, FALSE);
            self::assertNotNull($pointFeatureNode);
            self::assertSame('geojson:Point', $pointFeatureNode['geojson:geometry']['@type'] ?? '');
            // Feature.geometry references separate Point; retrieve it.
            $pointGeometryId = $pointFeatureNode['geojson:geometry']['@id'];
            $pointGeometry = $repository->findById($pointGeometryId, FALSE);
            self::assertNotNull($pointGeometry);
            self::assertSame('geojson:Point', $pointGeometry['@type']);
            self::assertSame([-2.3618954, 51.3759993], $pointGeometry['coordinates']);
            $createdIds[] = $pointGeometryId;

            $place = $repository->findById($placeId, FALSE);
            self::assertNotNull($place);
            self::assertSame('dfc-b:PhysicalPlace', $place['@type']);
            self::assertSame(['@id' => $addressId], $place['dfc-b:hasAddress']);
            self::assertSame(['@id' => $pointFeatureId], $place['dfc-b:hasGeoJsonFeature']);
            $address = $repository->findById($addressId, FALSE);
            self::assertNotNull($address);
            self::assertSame('1 Farm Road', $address['dfc-b:street']);

            // Conforming JSON-LD serialization read by JSON-LD consumers.
            $json = $serializer->encode($serializer->document($pointFeatureNode, $contextUrl));
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($contextUrl, $decoded['@context']);
            self::assertSame('geojson:Feature', $decoded['@type']);
            self::assertArrayHasKey('geojson:geometry', $decoded);
            // DjangoLDP uses `geojson:Feature` + `@id`, not the shipped
            // DFC connector's separate `dfc-b:Feature`; validate target shape.
            self::assertSame($pointFeatureId, $decoded['@id']);
            self::assertSame('geojson:Feature', $decoded['@type']);
            self::assertSame('geojson:Point', $decoded['geojson:geometry']['@type']);
            $reimportedPoint = $mapper->importFeature($pointFeatureNode, [$pointGeometry]);
            self::assertSame($reimportedPoint, $mapper->importFeature($reimportedPoint)); // canonical stable form

            // Polygon + radius + per-ring MultiPoint + LDP container + holes.
            $outer = [[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]];
            $hole = [[2, 2], [2, 4], [4, 4], [4, 2], [2, 2]];
            $polygonFeature = [
                '@type' => 'geojson:Feature',
                'geojson:geometry' => ['@type' => 'geojson:Polygon', 'geojson:coordinates' => [$outer, $hole]],
                'geojson:properties' => ['name' => 'Local Delivery', 'radiusKm' => '12km'],
            ];
            $polygonPlaceId = 'https://example.test/organizations/disposable-' . $token . '/physical-places/delivery';
            $polygonAddressId = $polygonPlaceId . '-address';
            $polygonResult = $writer->createPhysicalPlaceWithFeature(
                $polygonPlaceId,
                'Disposable Local Delivery',
                $polygonAddressId,
                ['@id' => $polygonAddressId],
                $polygonFeature,
                FALSE
            );
            $createdIds = array_merge($createdIds, [$polygonPlaceId, $polygonAddressId], $polygonResult['nodes'], [$polygonResult['feature_id']]);
            $polygonFeatureNode = $repository->findById($polygonResult['feature_id'], FALSE);
            self::assertNotNull($polygonFeatureNode);
            self::assertSame(12.0, $polygonFeatureNode['geojson:properties']['radiusKm']);
            $polygonGeometryId = $polygonFeatureNode['geojson:geometry']['@id'];
            $polygonGeometry = $repository->findById($polygonGeometryId, FALSE);
            self::assertNotNull($polygonGeometry);
            self::assertSame('geojson:Polygon', $polygonGeometry['@type']);
            $createdIds[] = $polygonGeometryId;

            $coordinatesId = $polygonGeometry['geojson:coordinates']['@id'];
            $coordinatesContainer = $repository->findById($coordinatesId, FALSE);
            self::assertNotNull($coordinatesContainer);
            $createdIds[] = $coordinatesId;
            $ringRefs = $coordinatesContainer['ldp:contains'] ?? [];
            self::assertCount(2, $ringRefs); // outer + hole
            $ringIds = array_map(static fn(array $ref): string => (string) $ref['@id'], $ringRefs);
            $createdIds = array_merge($createdIds, $ringIds);
            $rings = [];
            foreach ($ringIds as $ringId) {
                $multiPoint = $repository->findById($ringId, FALSE);
                self::assertNotNull($multiPoint);
                self::assertSame('geojson:MultiPoint', $multiPoint['@type']);
                $rings[] = $multiPoint['coordinates'];
            }
            $canonical = $mapper->importFeature($polygonFeatureNode, array_merge(
                [$polygonGeometry, $coordinatesContainer],
                array_filter(array_map(fn(string $id): ?array => $repository->findById($id, FALSE), $ringIds))
            ));
            self::assertCount(2, $canonical['geojson:geometry']['geojson:coordinates']);
            self::assertSame(12.0, $canonical['geojson:properties']['radiusKm']);
        } finally {
            $createdIds = array_values(array_unique(array_filter($createdIds, static fn(mixed $id): bool => is_string($id) && $id !== '')));
            // Catch generated ids + query repository container cleanup as a safe backstop.
            foreach ($createdIds as $id) {
                DfcResource::delete(FALSE)->addWhere('semantic_id', '=', $id)->execute();
            }
            // Delete any other created rows with the disposable container key.
            foreach (DfcResource::get(FALSE)->addSelect('semantic_id')->execute() as $row) {
                if (isset($row['semantic_id']) && is_string($row['semantic_id']) && (str_contains($row['semantic_id'], 'disposable-'))) {
                    DfcResource::delete(FALSE)->addWhere('semantic_id', '=', $row['semantic_id'])->execute();
                }
            }
            $after = count((array) DfcResource::get(FALSE)->execute());
            self::assertSame($before, $after, 'Disposable GeoJSON + PhysicalPlace resources must be removed.');
        }
    }
}
