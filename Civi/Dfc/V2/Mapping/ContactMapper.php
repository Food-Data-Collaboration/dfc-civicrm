<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * Bidirectional, non-destructive mapping between DFC Contact/Address/Phone/
 * Email/Website nodes and CiviCRM-shaped arrays.
 *
 * This class deliberately does not call APIv4. A persistence adapter can apply
 * `insert`, `update`, `conflict`, `unmapped`, and `relationship` results after
 * checking CiviCRM permissions, existing values, conflicts, and provenance.
 */
final class ContactMapper
{
    private ContextResolver $contexts;

    public function __construct(?ContextResolver $contexts = null)
    {
        $this->contexts = $contexts ?? new ContextResolver();
    }

    /**
     * Map one DFC Enterprise/Organization or Person node (with optional graph).
     *
     * @param array<string, mixed> $node
     * @param array<int|string, mixed> $graph
     * @return array<string, mixed>
     */
    public function import(array $node, array $graph = []): array
    {
        $originalType = $this->nodeType($node);
        $isPerson = $originalType === 'Person';
        $isOrganization = in_array($originalType, ['Organization', 'Enterprise'], true);
        $isPhysicalPlace = $originalType === 'PhysicalPlace';
        $isVirtualPlace = $originalType === 'VirtualPlace';

        $nodesById = $this->nodesById($node, $graph);
        $result = [
            'contact' => [],
            'address' => [],
            'addresses' => [],
            'phones' => [],
            'emails' => [],
            'websites' => [],
            'relationships' => [],
            'unmapped' => [],
            'conditional' => [],
            'geojson_features' => [],
        ];

        if ($isPerson) {
            $result['contact']['contact_type'] = 'Person';
            $this->put($result['contact'], 'first_name', ValueNormaliser::realValue($node['dfc-b:firstName'] ?? null));
            $this->put($result['contact'], 'last_name', ValueNormaliser::realValue($node['dfc-b:familyName'] ?? null));
        } elseif ($isOrganization || $isPhysicalPlace || $isVirtualPlace) {
            if ($isOrganization) {
                $result['contact']['contact_type'] = 'Organization';
                $this->put($result['contact'], 'organization_name', ValueNormaliser::realValue($node['dfc-b:name'] ?? null));
            }
            if ($isPhysicalPlace) {
                $result['conditional'][] = ['field' => 'dfc-b:name', 'reason' => 'Session-specific or farm place name needs a target context.'];
            }
        }

        // Email: Agent property on Person/Organization; not invented on Places.
        if (isset($node['dfc-b:email'])) {
            $email = ValueNormaliser::email($node['dfc-b:email']);
            if ($email !== null) {
                $result['emails'][] = ['email' => $email, 'is_primary' => true];
            } else {
                $result['unmapped'][] = ['predicate' => 'dfc-b:email', 'reason' => 'Invalid or placeholder email.'];
            }
        }

        // Website: verified web property on Agent; VirtualPlace also has URL/websitePage.
        $websiteValue = $node['dfc-b:websitePage']
            ?? $node['dfc-b:URL']
            ?? $node['dfc-b:website']
            ?? null;
        if ($websiteValue !== null) {
            $url = ValueNormaliser::website($websiteValue);
            if ($url !== null) {
                $result['websites'][] = ['url' => $url];
            } else {
                $result['unmapped'][] = ['predicate' => 'dfc-b:websitePage', 'reason' => 'Empty or generated-placeholder web address.'];
            }
        }

        // Phone.
        foreach (ValueNormaliser::list($node['dfc-b:hasPhoneNumber'] ?? []) as $phoneRef) {
            $phoneNode = $this->resolveReference($phoneRef, $nodesById);
            $number = ValueNormaliser::phone($phoneNode['dfc-b:phoneNumber'] ?? $phoneRef);
            if ($number === null) {
                $result['unmapped'][] = ['predicate' => 'dfc-b:hasPhoneNumber', 'reason' => 'No usable dfc-b:phoneNumber.'];
                continue;
            }
            $phone = ['phone' => $number];
            if (isset($phoneNode['@id'])) {
                $phone['source_id'] = (string) $phoneNode['@id'];
            }
            $result['phones'][] = $phone;
        }

        // Address.
        foreach (ValueNormaliser::list($node['dfc-b:hasAddress'] ?? []) as $addressRef) {
            $addressNode = $this->resolveReference($addressRef, $nodesById);
            $address = $this->importAddress($addressNode);
            if ($address === null) {
                $result['unmapped'][] = ['predicate' => 'dfc-b:hasAddress', 'reason' => 'No usable Address node/content.'];
                continue;
            }
            $result['addresses'][] = $address;
            if ($result['address'] === []) {
                $result['address'] = $address;
            }
        }

        // GeoJSON Feature(s) on PhysicalPlace. Conversion validation is separate
        // from source preservation; invalid/generated placeholders remain in
        // `unmapped`, not silently treated as coordinates. Persistence is not
        // claimed until an extension-owned or verified target is selected.
        if ($isPhysicalPlace && isset($node['dfc-b:hasGeoJsonFeature'])) {
            $geoJsonMapper = new GeoJsonFeatureMapper();
            foreach (ValueNormaliser::list($node['dfc-b:hasGeoJsonFeature']) as $featureRef) {
                if (!is_array($featureRef)) {
                    $result['unmapped'][] = ['predicate' => 'dfc-b:hasGeoJsonFeature', 'reason' => 'Feature must be an object or resolvable reference.'];
                    continue;
                }
                $featureNode = $this->resolveReference($featureRef, $nodesById);
                try {
                    $graph = array_values(array_filter($nodesById, 'is_array'));
                    $graph[] = $node;
                    $result['geojson_features'][] = $geoJsonMapper->importFeature($featureNode, $graph);
                } catch (InvalidGeoJsonException $e) {
                    $result['unmapped'][] = [
                        'predicate' => 'dfc-b:hasGeoJsonFeature',
                        'reason' => $e->getMessage(),
                        'value_retained' => true,
                        'source_id' => isset($featureNode['@id']) ? (string) $featureNode['@id'] : null,
                    ];
                }
            }
        }

        // Main contact: emit direction + inverse; persistence is a separate CP-4 concern.
        if ($isOrganization && isset($node['dfc-b:hasMainContact'])) {
            $target = ValueNormaliser::realValue($node['dfc-b:hasMainContact']);
            $target = $this->referenceId($node['dfc-b:hasMainContact']) ?? $target;
            if ($target !== null) {
                $result['relationships'][] = [
                    'predicate' => 'dfc-b:hasMainContact',
                    'inverse' => 'dfc-b:mainContactOf',
                    'relationship_type' => 'DFC_Main_Contact_Of',
                    'type_a_b' => 'DFC_Main_Contact_Of',  // Person name_a_b Organization
                    'type_b_a' => 'DFC_Has_Main_Contact', // Organization name_b_a Person
                    'name_a_b' => 'DFC_Main_Contact_Of',
                    'name_b_a' => 'DFC_Has_Main_Contact',
                    'civicrm_direction_key' => 'name_b_a', // Organization hasMainContact Person
                    'civicrm_contact_id_a_role' => 'Person',
                    'civicrm_contact_id_b_role' => 'Organization',
                    'civicrm_contact_id_a' => $target, // Person main contact
                    'civicrm_contact_id_b' => $node['@id'] ?? null, // Organization
                    'organization' => $node['@id'] ?? null,
                    'person' => $target,
                    'direction' => 'Organization hasMainContact Person',
                    'conditional' => true,
                ];
            }
        }

        // Person inverse `dfc-b:mainContactOf`; Organization `@id`s remain references.
        if ($isPerson && isset($node['dfc-b:mainContactOf'])) {
            foreach (ValueNormaliser::list($node['dfc-b:mainContactOf']) as $organizationRef) {
                $organization = $this->referenceId($organizationRef) ?? ValueNormaliser::realValue($organizationRef);
                if ($organization === null) {
                    continue;
                }
                $result['relationships'][] = [
                    'predicate' => 'dfc-b:mainContactOf',
                    'inverse' => 'dfc-b:hasMainContact',
                    'relationship_type' => 'DFC_Main_Contact_Of',
                    'type_a_b' => 'DFC_Main_Contact_Of',
                    'type_b_a' => 'DFC_Has_Main_Contact',
                    'name_a_b' => 'DFC_Main_Contact_Of',
                    'name_b_a' => 'DFC_Has_Main_Contact',
                    'civicrm_direction_key' => 'name_b_a',
                    'civicrm_contact_id_a_role' => 'Person',
                    'civicrm_contact_id_b_role' => 'Organization',
                    'civicrm_contact_id_a' => $node['@id'] ?? null,
                    'civicrm_contact_id_b' => $organization,
                    'organization' => $organization,
                    'person' => $node['@id'] ?? null,
                    'direction' => 'Person mainContactOf Organization; Organization hasMainContact Person',
                    'conditional' => true,
                ];
            }
        }

        // Never lose fields silently. Keep scanner output separate from fields
        // this adapter actually shaped above.
        $result['unmapped'] = array_merge($result['unmapped'], UnmappedReport::scan($node, $nodesById));
        $result['unmapped'] = $this->uniqueDispositions($result['unmapped']);

        return $result;
    }

    /** @param array<string, mixed> $address */
    public function importAddress(array $address): ?array
    {
        if (in_array($this->nodeType($address), ['', 'Address'], true) === false) {
            // Address nodes in generated output are @type dfc-b:Address; accept
            // plain CiviCRM-shaped arrays too. Never reinterpret a Person.
            if ($this->nodeType($address) !== 'Address') {
                return null;
            }
        }

        $result = [];
        $street = ValueNormaliser::realValue($address['dfc-b:street'] ?? $address['street_address'] ?? null);
        $this->put($result, 'street_address', $street);

        // Explicit separate source lines can be preserved. A single concatenated
        // `dfc-b:street` is not split by comma; structure cannot be inferred.
        $supplementalSources = [
            'supplemental_address_1' => 'supplemental_address_1',
            'supplemental_address_2' => 'supplemental_address_2',
            'supplemental_address_3' => 'supplemental_address_3',
        ];
        foreach ($supplementalSources as $source => $target) {
            $this->put($result, $target, ValueNormaliser::realValue($address[$source] ?? null));
        }

        $this->put($result, 'city', ValueNormaliser::realValue($address['dfc-b:city'] ?? $address['city'] ?? null));
        $this->put($result, 'postal_code', ValueNormaliser::realValue($address['dfc-b:postcode'] ?? $address['postal_code'] ?? null));
        $this->put($result, 'region_candidate', ValueNormaliser::region($address['dfc-b:region'] ?? $address['region'] ?? null));
        $this->put($result, 'country_reference', ValueNormaliser::countryReference($address['dfc-b:hasCountry'] ?? $address['dfc-b:country'] ?? $address['country'] ?? $address['country_id'] ?? null));

        // CiviCRM `country_id` is only set when already numeric; names/codes
        // require a CiviCRM Country lookup in the persistence adapter.
        $countryId = $address['dfc-b:hasCountry'] ?? $address['dfc-b:country'] ?? $address['country_id'] ?? null;
        if (is_numeric($countryId)) {
            $result['country_id'] = (int) $countryId;
        }
        $this->putFloat($result, 'geo_code_1', ValueNormaliser::float($address['dfc-b:latitude'] ?? $address['geo_code_1'] ?? null));
        $this->putFloat($result, 'geo_code_2', ValueNormaliser::float($address['dfc-b:longitude'] ?? $address['geo_code_2'] ?? null));

        return $result === [] ? null : $result;
    }

    /**
     * Export CiviCRM-shaped Contact + related records to a DFC JSON-LD node.
     *
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $address First/primary address; additional addresses can be passed in $extras.
     * @param list<array<string, mixed>> $phones
     * @param list<array<string, mixed>> $emails
     * @param list<array<string, mixed>> $websites
     * @return array<string, mixed>
     */
    public function exportContact(array $contact, array $address = [], array $phones = [], array $emails = [], array $websites = []): array
    {
        $context = $this->contexts->contactType($contact);
        $isPerson = $context === 'Person';
        $dfcClass = $isPerson ? 'dfc-b:Person' : 'dfc-b:Organization';
        $node = ['@type' => $dfcClass];

        // Never emit CiviCRM integer IDs or invented URIs. A persistence
        // adapter must attach the authoritative DFC/DfcWebId public IRI.
        $publicId = $contact['@id'] ?? $contact['dfc_webid'] ?? null;
        if (is_string($publicId) && preg_match('~^https?://~i', $publicId) === 1) {
            $node['@id'] = $publicId;
        }

        if ($isPerson) {
            $this->put($node, 'dfc-b:firstName', ValueNormaliser::realValue($contact['first_name'] ?? null));
            $this->put($node, 'dfc-b:familyName', ValueNormaliser::realValue($contact['last_name'] ?? null));
        } else {
            $name = ValueNormaliser::realValue($contact['organization_name'] ?? $contact['Farm_or_Project_Data_Individual_membership_.Farm_Project_Name'] ?? null);
            $this->put($node, 'dfc-b:name', $name);
        }

        if ($emails === [] && isset($contact['email'])) {
            $emails = [['email' => $contact['email']]];
        }
        if ($phones === [] && isset($contact['phone'])) {
            $phones = [['phone' => $contact['phone']]];
        }
        if ($websites === [] && isset($contact['website'])) {
            $websites = [['url' => $contact['website']]];
        }

        foreach ($emails as $email) {
            $value = ValueNormaliser::email($email['email'] ?? $email['email_address'] ?? null);
            if ($value !== null) {
                $node['dfc-b:email'] = $value; // DFC email is single-valued in connector; first valid primary wins.
                break;
            }
        }

        $phoneNodes = [];
        foreach ($phones as $phone) {
            $number = ValueNormaliser::phone($phone['phone'] ?? $phone['phoneNumber'] ?? null);
            if ($number !== null) {
                $phoneNodes[] = ['@type' => 'dfc-b:PhoneNumber', 'dfc-b:phoneNumber' => $number];
            }
        }
        if ($phoneNodes !== []) {
            $node['dfc-b:hasPhoneNumber'] = $phoneNodes;
        }

        if ($address !== []) {
            $addressNode = $this->exportAddress($address, $contact);
            if ($addressNode !== null) {
                $node['dfc-b:hasAddress'] = $addressNode;
            }
        }

        $websiteValues = [];
        foreach ($websites as $website) {
            $url = ValueNormaliser::website($website['url'] ?? $website['websitePage'] ?? null);
            if ($url !== null) {
                $websiteValues[] = $url;
            }
        }
        if ($websiteValues !== []) {
            // Connector accepts scalar or list for Agent websitePage; preserve
            // every verified CiviCRM website instead of silently collapsing.
            $node['dfc-b:websitePage'] = count($websiteValues) === 1
                ? $websiteValues[0]
                : array_values($websiteValues);
        }

        return $node;
    }

    /** @param array<string, mixed> $address @param array<string, mixed> $contact */
    public function exportAddress(array $address, array $contact = []): ?array
    {
        $node = ['@type' => 'dfc-b:Address'];

        $streetParts = [];
        foreach (['street_address', 'supplemental_address_1', 'supplemental_address_2', 'supplemental_address_3'] as $field) {
            $part = ValueNormaliser::realValue($address[$field] ?? null);
            if ($part !== null) {
                $streetParts[] = $part;
            }
        }
        if ($streetParts !== []) {
            $node['dfc-b:street'] = implode(', ', $streetParts); // Combined only; original line boundaries are not recoverable.
        }

        $this->put($node, 'dfc-b:city', ValueNormaliser::realValue($address['city'] ?? null));
        $this->put($node, 'dfc-b:postcode', ValueNormaliser::realValue($address['postal_code'] ?? $address['postcode'] ?? null));

        $region = $address['region']
            ?? $address['region_candidate']
            ?? $contact['Individual_Data.Region']
            ?? $contact['Organisation_Data.Region']
            ?? $contact['Farm_or_Project_Data_Individual_membership_.Region']
            ?? null;
        $this->put($node, 'dfc-b:region', ValueNormaliser::region($region));

        $country = $address['country_reference']
            ?? $address['country']
            ?? $address['country_name']
            ?? $address['country_id']
            ?? null;
        if (is_array($country)) {
            // Preserve an explicitly supplied JSON-LD reference; don't stringify arrays.
            if (isset($country['@id']) && is_string($country['@id']) && $country['@id'] !== '') {
                $node['dfc-b:hasCountry'] = ['@id' => $country['@id']];
            }
        } elseif ($country !== null && $country !== '') {
            // Raw CiviCRM IDs/names/codes are adapter instructions, not proof
            // of a DFC Country IRI. A persistence adapter must resolve them.
            $node['dfc-b:hasCountry'] = (string) $country;
        }

        return count($node) === 1 ? null : $node;
    }

    /** @param array<string, mixed> $result */
    private function put(array &$result, string $key, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $result[$key] = $value;
        }
    }

    /** @param array<string, mixed> $result */
    private function putFloat(array &$result, string $key, ?float $value): void
    {
        if ($value !== null) {
            $result[$key] = $value;
        }
    }

    /** @param array<string, mixed> $node */
    private function nodeType(array $node): string
    {
        $type = $node['@type'] ?? $node['contact_type'] ?? '';
        if (is_array($type)) {
            $type = $type[0] ?? '';
        }
        if (!is_string($type)) {
            return '';
        }
        $type = preg_replace('/^dfc-[bt]:/', '', $type) ?? $type;
        return $type === 'Enterprise' ? 'Organization' : $type;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int|string, mixed> $graph
     * @return array<string, array<string, mixed>>
     */
    private function nodesById(array $node, array $graph): array
    {
        $nodesById = [];
        $candidates = [$node];
        foreach ($graph as $key => $value) {
            if (is_array($value)) {
                if (isset($value['@graph']) && is_array($value['@graph'])) {
                    foreach ($value['@graph'] as $graphNode) {
                        if (is_array($graphNode)) {
                            $candidates[] = $graphNode;
                        }
                    }
                } else {
                    $candidates[] = $value;
                    if (is_string($key)) {
                        $nodesById[$key] = $value;
                    }
                }
            }
        }
        foreach ($candidates as $candidate) {
            if (isset($candidate['@id']) && is_string($candidate['@id'])) {
                $nodesById[$candidate['@id']] = $candidate;
            }
        }
        return $nodesById;
    }

    /**
     * @param mixed $reference
     * @param array<string, array<string, mixed>> $nodesById
     * @return array<string, mixed>
     */
    private function resolveReference(mixed $reference, array $nodesById): array
    {
        if (!is_array($reference)) {
            return [];
        }
        $id = $this->referenceId($reference);
        if ($id !== null && isset($nodesById[$id])) {
            return $nodesById[$id];
        }
        return $reference;
    }

    private function referenceId(mixed $reference): ?string
    {
        if (is_string($reference)) {
            return $reference;
        }
        if (is_array($reference) && isset($reference['@id']) && is_string($reference['@id'])) {
            return $reference['@id'];
        }
        return null;
    }

    /** @param list<array<string, mixed>> $items @return list<array<string, mixed>> */
    private function uniqueDispositions(array $items): array
    {
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            $key = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($key === false || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $item;
        }
        return $result;
    }
}
