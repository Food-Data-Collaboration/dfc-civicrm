<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Dfc\V2\Mapping\MappingRegistry;
use Civi\Dfc\V2\Mapping\PropertyMapping;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MappingRegistry::class)]
final class MappingRegistryTest extends TestCase
{
    public function testContainsSupportedAndExplicitlyUnsupportedSourceFields(): void
    {
        $required = [
            'dfc-b:name',
            'dfc-b:firstName',
            'dfc-b:familyName',
            'dfc-b:email',
            'dfc-b:hasPhoneNumber',
            'dfc-b:hasAddress',
            'dfc-b:street',
            'dfc-b:city',
            'dfc-b:region',
            'dfc-b:postcode',
            'dfc-b:hasCountry',
            'dfc-b:websitePage',
            'dfc-b:hasMainContact',
            'dfc-b:hasType',
            'dfc-b:affiliatedTo',
            'dfc:turnoverBand',
            'dfc-b:hasGeoJsonFeature',
            'dfc-b:occursAt',
            'dfc-b:hostedAt',
            'dfc-b:hasOption',
            'cal:dtstart',
            'cal:dtend',
            'cal:freq',
            'cal:byday',
        ];

        foreach ($required as $predicate) {
            self::assertTrue(MappingRegistry::hasPredicate($predicate), $predicate);
        }
    }

    public function testOrganizationAndEnterpriseAlias(): void
    {
        self::assertNotSame([], MappingRegistry::forClassAndPredicate('Enterprise', 'dfc-b:name'));
        self::assertNotSame([], MappingRegistry::forClassAndPredicate('Organization', 'dfc-b:name'));
    }

    public function testNoTargetUsesTheDeadCountyTableOrInventedAddressRegionColumn(): void
    {
        foreach (MappingRegistry::entries() as $mapping) {
            foreach ($mapping->civiFields() as $field) {
                self::assertStringNotContainsStringIgnoringCase('civicrm_county', $field);
                self::assertStringNotContainsStringIgnoringCase('county_id', $field);
                self::assertNotSame('Address.region', $field);
            }
        }
    }

    public function testVerifiedCiviCRMFieldNamesAreUsed(): void
    {
        $usedTargets = [];
        foreach (MappingRegistry::entries() as $mapping) {
            foreach ($mapping->civiFields() as $target) {
                $usedTargets[$target] = true;
            }
        }

        foreach ([
            'Contact.first_name',
            'Contact.last_name',
            'Contact.organization_name',
            'Email.email',
            'Address.street_address',
            'Address.supplemental_address_1',
            'Address.supplemental_address_2',
            'Address.supplemental_address_3',
            'Address.city',
            'Address.postal_code',
            'Address.country_id',
            'Address.state_province_id',
            'Website.url',
            'Organisation_Data.Region',
            'Organisation_Data.Primary_Production_Type',
            'Organisation_Data.Other_Production_Types',
            'Organisation_Data.Other_primary_production_type',
            'Organisation_Data.Other_Secondary_Production_Types',
            'Organisation_Data.Forestry_Subsector_checkboxes_',
            'Organisation_Data.Livestock_Subsector_checkboxes_',
            'Farm_or_Project_Data_Individual_membership_.Farm_Project_Name',
            'Farm_or_Project_Data_Individual_membership_.Region',
            'Farm_or_Project_Data_Individual_membership_.Primary_Production_Type',
            'Farm_or_Project_Data_Individual_membership_.Secondary_Production_Types',
            'Search_fields.Region',
        ] as $target) {
            self::assertArrayHasKey($target, $usedTargets, $target);
        }
    }

    public function testProductAndOrderRemainOutOfScope(): void
    {
        self::assertSame(PropertyMapping::OUT_OF_SCOPE, MappingRegistry::forClassAndPredicate('Order', 'dfc-b:name')[0]->status());
        self::assertSame(PropertyMapping::OUT_OF_SCOPE, MappingRegistry::forClassAndPredicate('SuppliedProduct', 'dfc-b:name')[0]->status());
    }
}
