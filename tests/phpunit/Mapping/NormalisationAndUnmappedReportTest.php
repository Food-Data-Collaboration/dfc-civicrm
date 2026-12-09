<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Dfc\V2\Mapping\ProductionTypeNormaliser;
use Civi\Dfc\V2\Mapping\UnmappedReport;
use Civi\Dfc\V2\Mapping\ValueNormaliser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProductionTypeNormaliser::class)]
#[CoversClass(ValueNormaliser::class)]
#[CoversClass(UnmappedReport::class)]
final class NormalisationAndUnmappedReportTest extends TestCase
{
    public function testShippedProductionValuePassesThroughExactly(): void
    {
        $result = (new ProductionTypeNormaliser())->normalise('Livestock', ProductionTypeNormaliser::BUILD_PRIMARY);
        self::assertSame(ProductionTypeNormaliser::STATUS_PASSTHROUGH, $result['status']);
        self::assertSame('Livestock', $result['target_value']);
    }

    public function testShippedProductionListsMatchVerifiedShippedCounts(): void
    {
        self::assertCount(25, ProductionTypeNormaliser::BUILD_PRIMARY);
        self::assertCount(24, ProductionTypeNormaliser::BUILD_SECONDARY);
        self::assertContains('Not specified', ProductionTypeNormaliser::BUILD_PRIMARY);
        self::assertNotContains('Not specified', ProductionTypeNormaliser::BUILD_SECONDARY);
    }

    public function testSpecOnlyProductionValueRemainsUnmapped(): void
    {
        $result = (new ProductionTypeNormaliser())->normalise('Livestock - Cattle (dairy)', ProductionTypeNormaliser::BUILD_PRIMARY);
        self::assertSame(ProductionTypeNormaliser::STATUS_UNMAPPED, $result['status']);
        self::assertNull($result['target_value']);
        self::assertContains('Livestock - Cattle (dairy)', ProductionTypeNormaliser::SPEC_MISSING);
    }

    public function testBuildOnlyProductionValueRequiresExplicitMapping(): void
    {
        $result = (new ProductionTypeNormaliser())->normalise('Dairy', ['Milk', 'Meat']);
        self::assertSame(ProductionTypeNormaliser::STATUS_UNMAPPED, $result['status']);
    }

    public function testOnlyExplicitReviewedAliasIsAccepted(): void
    {
        $normaliser = new ProductionTypeNormaliser();
        $result = $normaliser->normalise('Cattle dairy', ProductionTypeNormaliser::BUILD_PRIMARY, ['Cattle dairy' => 'Livestock']);
        self::assertSame(ProductionTypeNormaliser::STATUS_ALIAS, $result['status']);
        self::assertSame('Livestock', $result['target_value']);
    }

    public function testExplicitAliasToAbsentTargetFailsClosed(): void
    {
        $result = (new ProductionTypeNormaliser())->normalise('Cattle', ['Livestock'], ['Cattle' => 'Cattle (dairy)']);
        self::assertSame(ProductionTypeNormaliser::STATUS_UNMAPPED, $result['status']);
    }

    public function testGeneratedPlaceholderIsNotData(): void
    {
        $result = (new ProductionTypeNormaliser())->normalise('PLACEHOLDER', ProductionTypeNormaliser::BUILD_PRIMARY);
        // `PLACEHOLDER` alone is not generated marker; `PLACEHOLDER-X` is.
        self::assertSame(ProductionTypeNormaliser::STATUS_UNMAPPED, $result['status']);

        $generated = (new ProductionTypeNormaliser())->normalise('PLACEHOLDER-choice', ProductionTypeNormaliser::BUILD_PRIMARY);
        self::assertSame(ProductionTypeNormaliser::STATUS_PLACEHOLDER, $generated['status']);
    }

    public function testConservativeScalarNormalisation(): void
    {
        self::assertSame('a', ValueNormaliser::realValue(' a '));
        self::assertNull(ValueNormaliser::realValue('PLACEHOLDER-street, PLACEHOLDER-street-2'));
        self::assertNull(ValueNormaliser::realValue('${organization}'));
        self::assertNull(ValueNormaliser::email('PLACEHOLDER-email'));
        self::assertSame('https://example.test', ValueNormaliser::website('https://example.test')); // already valid, not rewritten
        self::assertSame('www.example.test', ValueNormaliser::website('www.example.test')); // no scheme is invented
    }

    public function testUnmappedReportCoversOnboardingSchedulingSessionsShippingGeojsonAndCustomTerms(): void
    {
        $report = UnmappedReport::forGraph(json_decode(<<<'JSON'
{
  "@graph": [
    {
      "@type": "dfc-b:Enterprise",
      "dfc-b:name": "New Hill Farm",
      "dfc-b:hasType": ["dfc-pt:eggs"],
      "dfc-b:affiliatedTo": [{"@id": "https://example.test/agents/soil-association"}],
      "dfc:turnoverBand": "£0 - £85k"
    },
    {
      "@type": "dfc-b:TemplateSaleSession",
      "dfc-b:name": "Online",
      "dfc-b:occursAt": {
        "@type": "cal:Vevent",
        "cal:dtstart": "2026-01-01T09:00:00Z",
        "cal:dtend": "2026-01-01T17:00:00Z",
        "rdfcal:rrule": {
          "@type": "cal:Value_RECUR",
          "cal:freq": "WEEKLY",
          "cal:byday": ["MO"]
        }
      },
      "dfc-b:hostedAt": {"@id": "#place"},
      "dfc-b:hasOption": {"@id": "#shipping"}
    },
    {"@id": "#shipping", "@type": "dfc-b:ShippingOption", "dfc-b:name": "Royal Mail"},
    {"@id": "#place", "@type": "dfc-b:PhysicalPlace", "dfc-b:hasGeoJsonFeature": [{"@type": "geojson:Feature", "geojson:geometry": {}}]}
  ]
}
JSON, true, flags: JSON_THROW_ON_ERROR));

        $predicates = array_column($report, 'predicate');
        foreach ([
            'dfc-b:hasType',
            'dfc-b:affiliatedTo',
            'dfc:turnoverBand',
            'dfc-b:occursAt',
            'cal:dtstart',
            'cal:dtend',
            'cal:freq',
            'cal:byday',
            'rdfcal:rrule',
            'dfc-b:hostedAt',
            'dfc-b:hasOption',
            'dfc-b:hasGeoJsonFeature',
            'geojson:geometry',
        ] as $predicate) {
            self::assertContains($predicate, $predicates, $predicate);
        }

        // ShippingOption `name` and session `name` are semantic keys. They are
        // not silently omitted merely because their class-specific match needs review.
        self::assertContains('dfc-b:name', $predicates);
    }

    public function testUnknownSemanticFieldsAreNotSilentlyDropped(): void
    {
        $report = UnmappedReport::scan(['@type' => 'dfc-b:Organization', 'dfc-b:somethingNew' => 'value']);
        self::assertContains('dfc-b:somethingNew', array_column($report, 'predicate'));
    }
}
