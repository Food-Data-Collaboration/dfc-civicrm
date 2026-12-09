<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Dfc\V2\Mapping\GeoJsonFeatureMapper;
use Civi\Dfc\V2\Mapping\InvalidGeoJsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(GeoJsonFeatureMapper::class)]
final class GeoJsonFeatureMapperTest extends TestCase
{
    private GeoJsonFeatureMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new GeoJsonFeatureMapper();
    }

    public function testValidPointRoundTripCanonicalDfcStandardAndDjangoLdpReferences(): void
    {
        $source = [
            '@id' => '#pickupPoint',
            '@type' => 'geojson:Feature',
            'geojson:geometry' => ['@type' => 'geojson:Point', 'geojson:coordinates' => [-2.36, 51.37]],
            'geojson:properties' => ['@type' => 'geojson:Properties', 'name' => 'Pickup', 'custom' => 'retained'],
        ];

        $canonical = $this->mapper->importFeature($source);
        self::assertSame('geojson:Point', $canonical['geojson:geometry']['@type']);
        self::assertSame([-2.36, 51.37], $canonical['geojson:geometry']['geojson:coordinates']);
        self::assertSame('retained', $canonical['geojson:properties']['custom']);
        self::assertSame($canonical, $this->mapper->roundTrip($source));

        $standard = $this->mapper->exportFeature($source);
        self::assertSame('Feature', $standard['type']);
        self::assertSame('Point', $standard['geometry']['type']);
        self::assertSame([-2.36, 51.37], $standard['geometry']['coordinates']);
        self::assertSame('retained', $standard['properties']['custom']);

        $djangoLdp = $this->mapper->toDjangoLdp($source, '#pickupPoint');
        self::assertSame($canonical, $this->mapper->importFeature($djangoLdp[0], $djangoLdp));
    }

    public function testValidPolygonRawGeoJsonRoundTripAndHoles(): void
    {
        $outer = [[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]];
        $hole = [[2, 2], [2, 4], [4, 4], [4, 2], [2, 2]];
        $source = [
            'type' => 'Feature',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [$outer, $hole]],
            'properties' => ['name' => 'Local Delivery', 'radiusKm' => '12km'],
        ];

        $canonical = $this->mapper->importFeature($source);
        self::assertSame('geojson:Polygon', $canonical['geojson:geometry']['@type']);
        self::assertCount(2, $canonical['geojson:geometry']['geojson:coordinates']);
        self::assertSame(12.0, $canonical['geojson:properties']['radiusKm']);
        self::assertSame($canonical, $this->mapper->roundTrip($source));
        self::assertSame('Polygon', $this->mapper->exportFeature($source)['geometry']['type']);
    }

    public function testDjangoLdpReferencedPolygonGraphRoundTrip(): void
    {
        $source = $this->mapper->polygon([[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]], ['name' => 'Area'], '#area');
        $expanded = $this->mapper->toDjangoLdp($source, '#area');
        $reimported = $this->mapper->importFeature($expanded[0], $expanded);
        self::assertSame($this->mapper->importFeature($source), $reimported);

        // Mimic DjangoLDP separate container + MultiPoint + Point resources.
        $ring = [[-1, -1], [1, -1], [1, 1], [-1, 1], [-1, -1]];
        $graph = [
            [
                '@id' => 'https://example.test/geofeatures/2',
                '@type' => 'geojson:Feature',
                'geojson:geometry' => ['@id' => 'https://example.test/polygons/1', '@type' => 'geojson:Polygon'],
                'permissions' => ['view'],
                'dfc-t:proxyOf' => '',
                'dfc-t:dataServerSource' => null,
            ],
            [
                '@id' => 'https://example.test/polygons/1',
                '@type' => 'geojson:Polygon',
                'geojson:coordinates' => ['@id' => 'https://example.test/polygons/1/coordinates/', '@type' => 'ldp:Container'],
                'permissions' => ['view'],
            ],
            [
                '@id' => 'https://example.test/polygons/1/coordinates/',
                '@type' => 'ldp:Container',
                'ldp:contains' => [['@id' => 'https://example.test/multipoints/1/', '@type' => 'geojson:MultiPoint']],
                'permissions' => ['view'],
            ],
            [
                '@id' => 'https://example.test/multipoints/1/',
                '@type' => 'geojson:MultiPoint',
                'coordinates' => $ring,
                'permissions' => ['view'],
            ],
        ];
        $result = $this->mapper->importFeature($graph[0], $graph);
        self::assertSame([$this->ringFloats($ring)], $result['geojson:geometry']['geojson:coordinates']);
    }

    public function testDjangoLdpReferencedPoint(): void
    {
        $result = $this->mapper->importFeature([
            '@type' => 'geojson:Feature',
            'geojson:geometry' => ['@id' => 'point-1', '@type' => 'geojson:Point'],
        ], [
            ['@id' => 'point-1', '@type' => 'geojson:Point', 'coordinates' => [1, 2], 'permissions' => []],
        ]);
        self::assertSame([1.0, 2.0], $result['geojson:geometry']['geojson:coordinates']);
    }

    /** @param list<list<int>> $ring @return list<list<float>> */
    private function ringFloats(array $ring): array
    {
        return array_map(fn(array $p): array => [(float) $p[0], (float) $p[1]], $ring);
    }

    /** @return array<string,list<array{array<string,mixed>}>> */
    public static function invalidFeatureProvider(): array
    {
        return [
            'generated placeholder point' => [[
                '@type' => 'geojson:Feature',
                'geojson:geometry' => ['@type' => 'geojson:Point', 'geojson:coordinates' => ['PLACEHOLDER-longitude PLACEHOLDER-latitude']],
            ]],
            'generated placeholder polygon' => [[
                '@type' => 'geojson:Feature',
                'geojson:geometry' => ['@type' => 'geojson:Polygon', 'geojson:coordinates' => [['PLACEHOLDER-longitude PLACEHOLDER-latitude']]],
            ]],
            'numeric strings' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => ['1', '2']],
            ]],
            'out of range' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [181, 0]],
            ]],
            'unclosed polygon' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1]]]],
            ]],
            'short polygon ring' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [0, 0]]]],
            ]],
            'unsupported geometry' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]],
            ]],
            'unsupported feature member' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [0, 0]], 'foo' => 'bar',
            ]],
            'bbox not silently dropped' => [[
                'type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [0, 0]], 'bbox' => [0, 0, 1, 1],
            ]],
            'not a feature' => [[
                'type' => 'Point', 'coordinates' => [0, 0],
            ]],
        ];
    }

    #[DataProvider('invalidFeatureProvider')]
    public function testRejectsInvalidPlaceholderUnsupportedOrLossyInput(array $feature): void
    {
        $this->expectException(InvalidGeoJsonException::class);
        $this->mapper->importFeature($feature);
    }

    /** @param mixed $radius */
    #[DataProvider('radiusProvider')]
    public function testRadiusKmExplicitKilometresOnly(mixed $radius, bool $valid): void
    {
        $feature = [
            'type' => 'Feature',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]]],
            'properties' => ['radiusKm' => $radius],
        ];
        if (!$valid) {
            $this->expectException(InvalidGeoJsonException::class);
        }
        $result = $this->mapper->importFeature($feature);
        if ($valid) {
            self::assertGreaterThan(0, $result['geojson:properties']['radiusKm']);
        }
    }

    /** @return array<string,array{mixed,bool}> */
    public static function radiusProvider(): array
    {
        return [
            'integer km' => [12, true],
            'float km' => [12.5, true],
            'numeric string km' => ['12', true],
            'explicit km suffix' => ['12km', true],
            'explicit km spaced' => ['12 km', true],
            'metres not km' => ['12m', false],
            'radius prose' => ['Radius: 12km', false],
            'negative' => [-1, false],
            'zero' => [0, false],
            'placeholder' => ['PLACEHOLDER-radius', false],
        ];
    }
}
