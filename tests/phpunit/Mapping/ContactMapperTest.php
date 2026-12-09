<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Dfc\V2\Mapping\ContactMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContactMapper::class)]
final class ContactMapperTest extends TestCase
{
    public function testOrganizationAddressPhoneEmailWebsiteAndAliasImport(): void
    {
        $mapper = new ContactMapper();
        $result = $mapper->import([
            '@id' => 'https://example.test/organizations/new-hill-farm',
            '@type' => 'dfc-b:Enterprise', // DFC alias for Organization
            'dfc-b:name' => 'New Hill Farm',
            'dfc-b:websitePage' => 'https://newhillfarm.example',
            'dfc-b:email' => 'info@newhillfarm.example',
            'dfc-b:hasPhoneNumber' => [
                ['@type' => 'dfc-b:PhoneNumber', 'dfc-b:phoneNumber' => '07918803077'],
            ],
            'dfc-b:hasAddress' => [
                '@type' => 'dfc-b:Address',
                'dfc-b:street' => '1 Farm Road',
                'dfc-b:city' => 'Leeds',
                'dfc-b:region' => 'Yorkshire',
                'dfc-b:postcode' => 'LS1 1AA',
                'dfc-b:hasCountry' => 'GB',
                'dfc-b:latitude' => '53.8',
                'dfc-b:longitude' => '-1.5',
            ],
        ]);

        self::assertSame('Organization', $result['contact']['contact_type']);
        self::assertSame('New Hill Farm', $result['contact']['organization_name']);
        self::assertSame([['url' => 'https://newhillfarm.example']], $result['websites']);
        self::assertSame([['email' => 'info@newhillfarm.example', 'is_primary' => true]], $result['emails']);
        self::assertSame('07918803077', $result['phones'][0]['phone']);
        self::assertSame('1 Farm Road', $result['address']['street_address']);
        self::assertSame('Leeds', $result['address']['city']);
        self::assertSame('Yorkshire', $result['address']['region_candidate']);
        self::assertSame('LS1 1AA', $result['address']['postal_code']);
        self::assertSame('GB', $result['address']['country_reference']);
        self::assertSame(53.8, $result['address']['geo_code_1']);
        self::assertSame(-1.5, $result['address']['geo_code_2']);
    }

    public function testPersonNameContactAndAddressRoundTripIsIdempotent(): void
    {
        $mapper = new ContactMapper();
        $source = [
            '@type' => 'dfc-b:Person',
            'dfc-b:firstName' => 'Rachel',
            'dfc-b:familyName' => 'Smith',
            'dfc-b:email' => 'rachel@example.test',
            'dfc-b:hasPhoneNumber' => [['@type' => 'dfc-b:PhoneNumber', 'dfc-b:phoneNumber' => '01234567890']],
            'dfc-b:hasAddress' => [
                '@type' => 'dfc-b:Address',
                'dfc-b:street' => '1 Farm Road',
                'dfc-b:city' => 'Leeds',
                'dfc-b:region' => 'Yorkshire',
                'dfc-b:postcode' => 'LS1 1AA',
            ],
        ];

        $first = $mapper->import($source);
        $exported = $mapper->exportContact(
            $first['contact'],
            $first['address'],
            $first['phones'],
            $first['emails']
        );
        $second = $mapper->import($exported);

        self::assertSame($first['contact'], $second['contact']);
        self::assertSame($first['phones'], array_map(static function (array $phone): array {
            unset($phone['source_id']);
            return $phone;
        }, $second['phones']));
        self::assertSame($first['emails'], array_map(static function (array $email): array {
            // ContactMapper exports a scalar email; source `is_primary` is a
            // CiviCRM persistence hint, not a DFC predicate.
            return $email;
        }, $second['emails']));
        self::assertSame(
            ['street_address' => '1 Farm Road', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'region_candidate' => 'Yorkshire'],
            array_intersect_key($second['address'], ['street_address' => true, 'city' => true, 'postal_code' => true, 'region_candidate' => true])
        );

        // A second round trip must not accumulate duplicates or alter values.
        $reexported = $mapper->exportContact($second['contact'], $second['address'], $second['phones'], $second['emails']);
        self::assertSame($exported, $reexported);
    }

    public function testSeparateAddressLinesArePreservedWhenExplicitlySeparate(): void
    {
        $result = (new ContactMapper())->importAddress([
            '@type' => 'dfc-b:Address',
            'dfc-b:street' => '1 Farm Road',
            'supplemental_address_1' => 'Building B',
            'supplemental_address_2' => 'Gate 4',
            'supplemental_address_3' => 'Estate 5',
        ]);

        self::assertNotNull($result);
        self::assertSame('1 Farm Road', $result['street_address']);
        self::assertSame('Building B', $result['supplemental_address_1']);
        self::assertSame('Gate 4', $result['supplemental_address_2']);
        self::assertSame('Estate 5', $result['supplemental_address_3']);
    }

    public function testConcatenatedStreetIsNotSplitByComma(): void
    {
        $result = (new ContactMapper())->importAddress([
            '@type' => 'dfc-b:Address',
            'dfc-b:street' => 'PLACEHOLDER-street, PLACEHOLDER-street-2',
        ]);

        // The generated onboarding output contains placeholders, which are not
        // real addresses. No attempt is made to infer separate address lines.
        self::assertNull($result);
    }

    public function testRealConcatenatedStreetRemainsOneSourceLineUnlessBoundariesAreExplicit(): void
    {
        $result = (new ContactMapper())->importAddress([
            '@type' => 'dfc-b:Address',
            'dfc-b:street' => '1 Farm Road, Building B',
        ]);

        self::assertNotNull($result);
        self::assertSame('1 Farm Road, Building B', $result['street_address']);
        self::assertArrayNotHasKey('supplemental_address_1', $result);
    }

    public function testGeneratedPlaceholdersAndInvalidEmailAreNotData(): void
    {
        $result = (new ContactMapper())->import([
            '@type' => 'dfc-b:Enterprise',
            'dfc-b:name' => 'PLACEHOLDER-business-name',
            'dfc-b:email' => 'PLACEHOLDER-email',
            'dfc-b:websitePage' => 'PLACEHOLDER-website',
            'dfc-b:hasAddress' => [
                '@type' => 'dfc-b:Address',
                'dfc-b:street' => 'PLACEHOLDER-street, PLACEHOLDER-street-2',
                'dfc-b:city' => 'PLACEHOLDER-city',
                'dfc-b:region' => 'PLACEHOLDER-region',
                'dfc-b:postcode' => 'PLACEHOLDER-postcode',
            ],
        ]);

        self::assertSame(['contact_type' => 'Organization'], $result['contact']); // contact_type remains set by type even without real name.
        self::assertArrayNotHasKey('organization_name', $result['contact']);
        self::assertSame([], $result['emails']);
        self::assertSame([], $result['websites']);
        self::assertSame([], $result['addresses']);
    }

    public function testMainContactEmitsDirectionAndInverseWithoutClaimingPersistence(): void
    {
        $result = (new ContactMapper())->import([
            '@id' => '${organization}',
            '@type' => 'dfc-b:Enterprise',
            'dfc-b:name' => 'New Hill Farm',
            'dfc-b:hasMainContact' => ['@id' => '#contact'],
        ], [
            ['@id' => '#contact', '@type' => 'dfc-b:Person', 'dfc-b:firstName' => 'Rachel'],
        ]);

        $relationship = $result['relationships'][0] ?? null;
        self::assertNotNull($relationship);
        self::assertSame('dfc-b:hasMainContact', $relationship['predicate']);
        self::assertSame('dfc-b:mainContactOf', $relationship['inverse']);
        self::assertSame('DFC_Main_Contact_Of', $relationship['relationship_type']);
        self::assertSame('DFC_Main_Contact_Of', $relationship['type_a_b']);  // Person name_a_b Organization
        self::assertSame('DFC_Has_Main_Contact', $relationship['type_b_a']); // Organization name_b_a Person
        self::assertSame('name_b_a', $relationship['civicrm_direction_key']);
        self::assertSame('Person', $relationship['civicrm_contact_id_a_role']);
        self::assertSame('Organization', $relationship['civicrm_contact_id_b_role']);
        self::assertSame('#contact', $relationship['person']);
        self::assertSame('${organization}', $relationship['organization']);
        self::assertSame('#contact', $relationship['civicrm_contact_id_a']);
        self::assertSame('${organization}', $relationship['civicrm_contact_id_b']);
        self::assertTrue($relationship['conditional']);
    }

    public function testPersonInverseMainContactOfUsesSameVerifiedDirection(): void
    {
        $result = (new ContactMapper())->import([
            '@id' => 'https://example.test/persons/rachel',
            '@type' => 'dfc-b:Person',
            'dfc-b:firstName' => 'Rachel',
            'dfc-b:mainContactOf' => [['@id' => 'https://example.test/organizations/new-hill-farm']],
        ]);

        $relationship = $result['relationships'][0] ?? null;
        self::assertNotNull($relationship);
        self::assertSame('dfc-b:mainContactOf', $relationship['predicate']);
        self::assertSame('dfc-b:hasMainContact', $relationship['inverse']);
        self::assertSame('DFC_Main_Contact_Of', $relationship['relationship_type']);
        self::assertSame('name_b_a', $relationship['civicrm_direction_key']);
        self::assertSame('https://example.test/persons/rachel', $relationship['civicrm_contact_id_a']);
        self::assertSame('https://example.test/organizations/new-hill-farm', $relationship['civicrm_contact_id_b']);
        self::assertSame('https://example.test/persons/rachel', $relationship['person']);
        self::assertSame('https://example.test/organizations/new-hill-farm', $relationship['organization']);
    }

    public function testPhysicalPlaceGeoJsonPointAndPolygonFeaturesAreConvertedNotSilentlyDropped(): void
    {
        $ring = [[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]];
        $result = (new ContactMapper())->import([
            '@id' => '#place',
            '@type' => 'dfc-b:PhysicalPlace',
            'dfc-b:name' => 'Local Delivery',
            'dfc-b:hasGeoJsonFeature' => [
                [
                    '@id' => '#pickupPoint',
                    '@type' => 'geojson:Feature',
                    'geojson:geometry' => ['@type' => 'geojson:Point', 'geojson:coordinates' => [1, 2]],
                    'geojson:properties' => ['name' => 'Pickup'],
                ],
                [
                    '@id' => '#deliveryArea',
                    '@type' => 'geojson:Feature',
                    'geojson:geometry' => ['@type' => 'geojson:Polygon', 'geojson:coordinates' => [$ring]],
                    'geojson:properties' => ['name' => 'Local Delivery', 'radiusKm' => '12km'],
                ],
            ],
        ]);

        self::assertCount(2, $result['geojson_features']);
        self::assertSame('geojson:Point', $result['geojson_features'][0]['geojson:geometry']['@type']);
        self::assertSame('geojson:Polygon', $result['geojson_features'][1]['geojson:geometry']['@type']);
        self::assertSame(12.0, $result['geojson_features'][1]['geojson:properties']['radiusKm']);
    }

    public function testPhysicalPlaceGeneratedPlaceholderGeoJsonRemainsExplicitlyUnmapped(): void
    {
        $result = (new ContactMapper())->import([
            '@type' => 'dfc-b:PhysicalPlace',
            'dfc-b:name' => 'Pickup',
            'dfc-b:hasGeoJsonFeature' => [[
                '@id' => '#pickupPoint',
                '@type' => 'geojson:Feature',
                'geojson:geometry' => ['@type' => 'geojson:Point', 'geojson:coordinates' => ['PLACEHOLDER-longitude PLACEHOLDER-latitude']],
            ]],
        ]);

        self::assertSame([], $result['geojson_features']);
        $dispositions = array_values(array_filter($result['unmapped'], static fn(array $u): bool => $u['predicate'] === 'dfc-b:hasGeoJsonFeature'));
        self::assertNotSame([], $dispositions);
        self::assertTrue($dispositions[0]['value_retained'] ?? false);
    }

    public function testPhysicalPlaceMainContactDoesNotReuseOrganizationRelationshipType(): void
    {
        $result = (new ContactMapper())->import([
            '@type' => 'dfc-b:PhysicalPlace',
            'dfc-b:name' => 'Shop',
            'dfc-b:hasMainContact' => ['@id' => '#contact'],
        ]);
        self::assertSame([], $result['relationships']);
        $predicates = array_column($result['unmapped'], 'predicate');
        self::assertContains('dfc-b:hasMainContact', $predicates);
    }

    public function testUnsupportedFieldsAreExplicitlyRetainedInDispositionReport(): void
    {
        $result = (new ContactMapper())->import([
            '@type' => 'dfc-b:Enterprise',
            'dfc-b:name' => 'New Hill Farm',
            'dfc-b:hasType' => ['dfc-pt:eggs'],
            'dfc-b:affiliatedTo' => ['@id' => 'https://example.test/affiliations/soil-association'],
            'dfc:turnoverBand' => '£0 - £85k',
            'dfc-b:hasTemplateSaleSession' => ['@id' => '${session}'],
            'cal:dtstart' => '2026-01-01T09:00:00Z', // Unknown key remains reported, not silently dropped.
        ]);

        $predicates = array_column($result['unmapped'], 'predicate');
        self::assertContains('dfc-b:hasType', $predicates); // Conditional, not silently lossless.
        self::assertContains('dfc-b:affiliatedTo', $predicates);
        self::assertContains('dfc:turnoverBand', $predicates);
        self::assertContains('dfc-b:hasTemplateSaleSession', $predicates);
        self::assertContains('cal:dtstart', $predicates);
    }
}
