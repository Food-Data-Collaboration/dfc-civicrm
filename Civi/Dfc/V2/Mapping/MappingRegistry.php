<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * Source-driven inventory of DFC fields and their verified LWA destinations.
 *
 * This registry records both supported and unsupported fields. An unsupported
 * field must never disappear silently. It does not create LWA custom fields,
 * invent DFC vocabulary, or assert that a partial match is lossless.
 */
final class MappingRegistry
{
    public const DFC = 'dfc-b';
    public const ORGANIZATION = 'Organization';
    public const ENTERPRISE = 'Enterprise';
    public const PERSON = 'Person';
    public const ADDRESS = 'Address';
    public const PHYSICAL_PLACE = 'PhysicalPlace';
    public const VIRTUAL_PLACE = 'VirtualPlace';
    public const TEMPLATE_SALE_SESSION = 'TemplateSaleSession';
    public const SHIPPING_OPTION = 'ShippingOption';
    public const VEVENT = 'Vevent';
    public const VALUE_RECUR = 'Value_RECUR';

    /** @var list<PropertyMapping>|null */
    private static ?array $entries = null;

    /** @return list<PropertyMapping> */
    public static function entries(): array
    {
        if (self::$entries !== null) {
            return self::$entries;
        }

        $contactAddress = [
            'Address.street_address',
            'Address.supplemental_address_1',
            'Address.supplemental_address_2',
            'Address.supplemental_address_3',
            'Address.city',
            'Address.postal_code',
            'Address.country_id',
            'Address.state_province_id',
            'Address.geo_code_1',
            'Address.geo_code_2',
        ];
        $regionTargets = [
            'Individual_Data.Region',
            'Organisation_Data.Region',
            'Farm_or_Project_Data_Individual_membership_.Region',
            'Search_fields.Region',
            'Address.state_province_id',
        ];
        $productionTargets = [
            'Organisation_Data.Primary_Production_Type',
            'Organisation_Data.Other_Production_Types',
            'Organisation_Data.Other_primary_production_type',
            'Organisation_Data.Other_Secondary_Production_Types',
            'Organisation_Data.Forestry_Subsector_checkboxes_',
            'Organisation_Data.Livestock_Subsector_checkboxes_',
            'Farm_or_Project_Data_Individual_membership_.Primary_Production_Type',
            'Farm_or_Project_Data_Individual_membership_.Secondary_Production_Types',
            'Farm_or_Project_Data_Individual_membership_.Other_Primary_Production_Type',
            'Farm_or_Project_Data_Individual_membership_.Other_Secondary_Production_Types',
            'Farm_or_Project_Data_Individual_membership_.Forestry_Subsector_checkboxes_',
            'Farm_or_Project_Data_Individual_membership_.Livestock_Subsector_checkboxes_',
            'Search_fields.Primary_Production_Type_search_',
            'Search_fields.Secondary_Production_Types_search_',
            'Search_fields.Other_Primary_Production_Type_search_',
            'Search_fields.Other_Secondary_Production_Types_search_',
            'Search_fields.Forestry_Subsector_search_',
            'Search_fields.Livestock_Subsector_search_',
        ];

        self::$entries = [
            // Enterprise / Organization --------------------------------------
            new PropertyMapping('Enterprise', 'dfc-b:name', ['Contact.organization_name', 'Farm_or_Project_Data_Individual_membership_.Farm_Project_Name', 'Search_fields.Farm_Project_Name_search_'], PropertyMapping::MAP_CONDITIONAL, transform: 'choose_organization_or_farm_name', context: 'organization_or_farm'),
            new PropertyMapping('Enterprise', 'dfc-b:websitePage', ['Website.url'], PropertyMapping::MAP, 'Website', transform: 'website_url'),
            new PropertyMapping('Enterprise', 'dfc-b:email', ['Email.email'], PropertyMapping::MAP, 'Email', transform: 'email_address'),
            new PropertyMapping('Enterprise', 'dfc-b:hasPhoneNumber', ['Phone'], PropertyMapping::MAP_CONDITIONAL, 'Phone', cardinality: 'multi', transform: 'phone_number', context: 'organization_phone'),
            new PropertyMapping('Enterprise', 'dfc-b:hasAddress', array_merge($contactAddress, $regionTargets), PropertyMapping::MAP_CONDITIONAL, 'Address', cardinality: 'multi', transform: 'address_fields', context: 'organization_or_farm'),
            new PropertyMapping('Enterprise', 'dfc-b:hasMainContact', ['DFC_Main_Contact_Of', 'DFC_Has_Main_Contact', 'Partner_details', 'Partner_data_Individual_', 'Additional_members'], PropertyMapping::MAP_CONDITIONAL, 'Relationship', cardinality: 'multi', transform: 'relationship_inverse', context: 'organization_main_contact', reason: 'Extension relationship shell exists; CP-4 registry/direction wiring is not built.'),
            new PropertyMapping('Enterprise', 'dfc-b:hasType', $productionTargets, PropertyMapping::MAP_CONDITIONAL, transform: 'production_type_normalisation', context: 'organization_or_farm', reason: 'DFC ontology says hasType applies to Defined product; onboarding output on Enterprise needs domain clarification.'),
            new PropertyMapping('Enterprise', 'dfc-b:affiliatedTo', [], PropertyMapping::NEEDS_DECISION, 'Relationship', cardinality: 'multi', reason: 'Requires external Agent resolution, WebID, authorization and an affiliatedTo relationship mapping.'),
            new PropertyMapping('Enterprise', 'dfc:turnoverBand', [], PropertyMapping::NEEDS_LWA_FIELD, reason: 'No verified LWA turnover field; custom term in fdc-onboarding-mapping is not proof.'),
            new PropertyMapping('Enterprise', 'dfc-b:isCertifiedBy', [], PropertyMapping::NEEDS_DECISION, 'Relationship', cardinality: 'multi', reason: 'Certification body source and relationship policy are not verified in LWA.'),

            // Person ----------------------------------------------------------
            new PropertyMapping('Person', 'dfc-b:firstName', ['Contact.first_name'], transform: 'trim'),
            new PropertyMapping('Person', 'dfc-b:familyName', ['Contact.last_name'], transform: 'trim'),
            new PropertyMapping('Person', 'dfc-b:name', [], PropertyMapping::NEEDS_DECISION, reason: 'Do not split an unrestricted name into first/family name without a source contract.'),
            new PropertyMapping('Person', 'dfc-b:email', ['Email.email'], PropertyMapping::MAP, 'Email', transform: 'email_address'),
            new PropertyMapping('Person', 'dfc-b:hasPhoneNumber', ['Phone'], PropertyMapping::MAP, 'Phone', cardinality: 'multi', transform: 'phone_number'),
            new PropertyMapping('Person', 'dfc-b:hasAddress', $contactAddress, PropertyMapping::MAP_CONDITIONAL, 'Address', cardinality: 'multi', transform: 'address_fields'),
            new PropertyMapping('Person', 'dfc-b:websitePage', ['Website.url'], PropertyMapping::MAP, 'Website', transform: 'website_url'),
            new PropertyMapping('Person', 'dfc-b:mainContactOf', ['DFC_Main_Contact_Of', 'DFC_Has_Main_Contact'], PropertyMapping::MAP_CONDITIONAL, 'Relationship', cardinality: 'multi', transform: 'relationship_inverse', reason: 'Person name_a_b Organization uses name_b_a; organization uses hasMainContact inverse.'),

            // Address ---------------------------------------------------------
            new PropertyMapping('Address', 'dfc-b:street', ['Address.street_address', 'Address.supplemental_address_1', 'Address.supplemental_address_2', 'Address.supplemental_address_3'], PropertyMapping::MAP_CONDITIONAL, 'Address', transform: 'address_lines_only_when_explicit', reason: 'One source string can fill street_address; separate supplemental lines require explicit boundaries.'),
            new PropertyMapping('Address', 'dfc-b:city', ['Address.city'], PropertyMapping::MAP, 'Address'),
            new PropertyMapping('Address', 'dfc-b:region', array_merge($regionTargets), PropertyMapping::MAP_CONDITIONAL, transform: 'region_choice', reason: 'Choose LWA Region, County/state_province, or another authority; no silent conflation.'),
            new PropertyMapping('Address', 'dfc-b:postcode', ['Address.postal_code'], PropertyMapping::MAP, 'Address'),
            new PropertyMapping('Address', 'dfc-b:hasCountry', ['Address.country_id', 'Country'], PropertyMapping::MAP_CONDITIONAL, 'Address', transform: 'country_reference', reason: 'Resolve CiviCRM country ID or core country value; never assume raw country name.'),
            new PropertyMapping('Address', 'dfc-b:country', ['Address.country_id', 'Country'], PropertyMapping::MAP_CONDITIONAL, 'Address', transform: 'country_reference'),
            new PropertyMapping('Address', 'dfc-b:latitude', ['Address.geo_code_1'], PropertyMapping::MAP_CONDITIONAL, 'Address', transform: 'float'),
            new PropertyMapping('Address', 'dfc-b:longitude', ['Address.geo_code_2'], PropertyMapping::MAP_CONDITIONAL, 'Address', transform: 'float'),
            new PropertyMapping('Address', 'fdc:what3words', [], PropertyMapping::NEEDS_LWA_FIELD, reason: 'No LWA what3words field; latitude/longitude can only receive client-geocoded output.'),

            // Places ----------------------------------------------------------
            new PropertyMapping('PhysicalPlace', 'dfc-b:name', ['Farm_or_Project_Data_Individual_membership_.Farm_Project_Name', 'Contact.organization_name'], PropertyMapping::MAP_CONDITIONAL, transform: 'place_name', reason: 'Session-specific place names are not stored in verified LWA membership fields.'),
            new PropertyMapping('PhysicalPlace', 'dfc-b:hasAddress', $contactAddress, PropertyMapping::MAP_CONDITIONAL, 'Address', cardinality: 'multi', transform: 'address_fields', reason: 'Related organization/farm address can be reused only when correct; session-specific place address needs separate storage.'),
            new PropertyMapping('PhysicalPlace', 'dfc-b:hasPhoneNumber', ['Phone'], PropertyMapping::MAP_CONDITIONAL, 'Phone', cardinality: 'multi', transform: 'phone_number'),
            new PropertyMapping('PhysicalPlace', 'dfc-b:hasMainContact', [], PropertyMapping::UNMAPPED, reason: 'Cannot reuse DFC_Main_Contact_Of: it requires Organization as contact B. A PhysicalPlace main contact needs a separate verified relationship type.'),
            new PropertyMapping('PhysicalPlace', 'dfc-b:hasGeoJsonFeature', ['GeoJsonFeatureMapper'], PropertyMapping::MAP_CONDITIONAL, 'GeoJsonFeature', cardinality: 'multi', transform: 'geojson_point_polygon', reason: 'Validated Point/Polygon conversion incl. DjangoLDP references; no verified LWA target or extension-owned persistence selected. Invalid/generated placeholders remain unmapped.'),
            new PropertyMapping('PhysicalPlace', 'dfc-b:websitePage', ['Website.url'], PropertyMapping::MAP_CONDITIONAL, 'Website', transform: 'website_url'),
            new PropertyMapping('VirtualPlace', 'dfc-b:name', ['Farm_or_Project_Data_Individual_membership_.Farm_Project_Name', 'Contact.organization_name'], PropertyMapping::MAP_CONDITIONAL, transform: 'place_name'),
            new PropertyMapping('VirtualPlace', 'dfc-b:websitePage', ['Website.url'], PropertyMapping::MAP_CONDITIONAL, 'Website', transform: 'website_url'),
            new PropertyMapping('VirtualPlace', 'dfc-b:URL', ['Website.url'], PropertyMapping::MAP, 'Website', transform: 'website_url'),

            // Sales scheduling: source-driven explicit disposition, not silent drop.
            new PropertyMapping('TemplateSaleSession', 'dfc-b:name', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA sales-session source; cannot infer session storage.'),
            new PropertyMapping('TemplateSaleSession', 'dfc-b:description', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA sales-session description source.'),
            new PropertyMapping('TemplateSaleSession', 'dfc-b:date', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA sales-session date source.'),
            new PropertyMapping('TemplateSaleSession', 'dfc-b:isTemplateSaleSessionOf', [], PropertyMapping::MAP_CONDITIONAL, 'Relationship', transform: 'organization_link', reason: 'Organization link can be created only when session storage exists; no verified DFC session registry.'),
            new PropertyMapping('Organization', 'dfc-b:hasTemplateSaleSession', [], PropertyMapping::MAP_CONDITIONAL, 'Relationship', cardinality: 'multi', transform: 'relationship_inverse', reason: 'Inverse required by DFC; no verified LWA session source.'),
            new PropertyMapping('Enterprise', 'dfc-b:hasTemplateSaleSession', [], PropertyMapping::MAP_CONDITIONAL, 'Relationship', cardinality: 'multi', transform: 'relationship_inverse', reason: 'Inverse required by DFC; no verified LWA session source.'),
            new PropertyMapping('TemplateSaleSession', 'dfc-b:occursAt', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA scheduling source.'),
            new PropertyMapping('TemplateSaleSession', 'dfc-b:hostedAt', [], PropertyMapping::MAP_CONDITIONAL, 'Relationship', transform: 'session_place', reason: 'Reuse farm/org address only when correct; session-specific place storage is not verified.'),
            new PropertyMapping('TemplateSaleSession', 'dfc-b:hasOption', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA shipping/courier source.'),
            new PropertyMapping('ShippingOption', 'dfc-b:name', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA shipping/courier source.'),
            new PropertyMapping('Vevent', 'cal:dtstart', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA scheduling source.'),
            new PropertyMapping('Vevent', 'cal:dtend', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA scheduling source.'),
            new PropertyMapping('Vevent', 'rdfcal:rrule', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA scheduling source.'),
            new PropertyMapping('Value_RECUR', 'cal:freq', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA scheduling source.'),
            new PropertyMapping('Value_RECUR', 'cal:byday', [], PropertyMapping::UNMAPPED, reason: 'No verified LWA scheduling source.'),
            new PropertyMapping('PhysicalPlace', 'geojson:geometry', [], PropertyMapping::UNMAPPED, reason: 'GeoJSON feature storage is not verified in LWA.'),
            new PropertyMapping('PhysicalPlace', 'geojson:properties', [], PropertyMapping::UNMAPPED, reason: 'GeoJSON feature properties are not verified in LWA.'),

            // Product/order are explicitly rejected, never partially persisted.
            new PropertyMapping('Order', '*', [], PropertyMapping::OUT_OF_SCOPE, reason: 'Order and OrderLine are permanently out of scope.'),
            new PropertyMapping('OrderLine', '*', [], PropertyMapping::OUT_OF_SCOPE, reason: 'Order and OrderLine are permanently out of scope.'),
            new PropertyMapping('DefinedProduct', '*', [], PropertyMapping::OUT_OF_SCOPE, reason: 'Product classes are permanently out of scope.'),
            new PropertyMapping('SuppliedProduct', '*', [], PropertyMapping::OUT_OF_SCOPE, reason: 'Product classes are permanently out of scope.'),
        ];

        return self::$entries;
    }

    /** @return list<PropertyMapping> */
    public static function forPredicate(string $predicate): array
    {
        $predicate = self::normalisePredicate($predicate);
        return array_values(array_filter(
            self::entries(),
            static fn(PropertyMapping $m): bool => self::normalisePredicate($m->dfcPredicate()) === $predicate
                || $m->dfcPredicate() === '*'
        ));
    }

    /** @return list<PropertyMapping> */
    public static function forClassAndPredicate(string $dfcClass, string $predicate): array
    {
        $dfcClass = self::normaliseClass($dfcClass);
        $predicate = self::normalisePredicate($predicate);

        return array_values(array_filter(self::forPredicate($predicate), static function (PropertyMapping $m) use ($dfcClass): bool {
            $class = self::normaliseClass($m->dfcClass());
            return $class === $dfcClass
                || ($dfcClass === 'Organization' && $class === 'Enterprise')
                || ($dfcClass === 'Enterprise' && $class === 'Organization');
        }));
    }

    public static function hasPredicate(string $predicate): bool
    {
        return self::forPredicate($predicate) !== [];
    }

    /** @return list<string> */
    public static function predicates(): array
    {
        $predicates = [];
        foreach (self::entries() as $mapping) {
            $predicates[$mapping->dfcPredicate()] = true;
        }
        ksort($predicates);
        return array_keys($predicates);
    }

    /** @return array<string, int> */
    public static function coverageByStatus(): array
    {
        $counts = [];
        foreach (self::entries() as $mapping) {
            $counts[$mapping->status()] = ($counts[$mapping->status()] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }

    public static function normaliseClass(string $class): string
    {
        $class = preg_replace('/^dfc-[bt]:/', '', trim($class)) ?? trim($class);
        if ($class === 'dfc-b:Enterprise' || $class === 'Enterprise') {
            return 'Enterprise';
        }
        return $class;
    }

    public static function normalisePredicate(string $predicate): string
    {
        $predicate = trim($predicate);
        if (str_starts_with($predicate, 'dfc-b:')) {
            return $predicate;
        }
        if (str_starts_with($predicate, 'fdc:') || str_starts_with($predicate, 'cal:') || str_starts_with($predicate, 'rdfcal:') || str_starts_with($predicate, 'geojson:')) {
            return $predicate;
        }
        return 'dfc-b:' . $predicate;
    }
}
