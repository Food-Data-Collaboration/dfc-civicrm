<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

use Civi\Api4\Address;
use Civi\Api4\Contact;
use Civi\Api4\DfcIdentity;
use Civi\Api4\Email;
use Civi\Api4\Phone;
use Civi\Api4\Relationship;
use Civi\Api4\RelationshipType;
use Civi\Api4\Website;

/**
 * Explicitly-scoped APIv4 persistence for ContactMapper output.
 *
 * CREATE + EXPORT, plus shape filtering. This class intentionally does NOT:
 * match/find an existing contact, merge, overwrite, replace, delete, infer
 * country/region, invent location types, create external agents, persist
 * production type values, or create relationships. Reconciliation/conflict
 * policy and canonical selection belong to CP-6/CP-4 work, not hidden defaults.
 */
final class CiviCrmContactPersistence
{
    private const CONTACT_FIELDS = [
        'contact_type',
        'first_name',
        'last_name',
        'organization_name',
        'nick_name',
        'legal_name',
        'preferred_communication_method',
    ];

    private const ADDRESS_FIELDS = [
        'street_address',
        'supplemental_address_1',
        'supplemental_address_2',
        'supplemental_address_3',
        'city',
        'postal_code',
        'country_id',
        'state_province_id',
        'geo_code_1',
        'geo_code_2',
        'location_type_id',
        'is_primary',
    ];

    private const PHONE_FIELDS = ['phone', 'phone_type_id', 'location_type_id', 'is_primary'];
    private const EMAIL_FIELDS = ['email', 'location_type_id', 'is_primary'];
    private const WEBSITE_FIELDS = ['url', 'website_type_id'];
    private const CUSTOM_GROUPS = [
        'Individual_Data.',
        'Organisation_Data.',
        'Farm_or_Project_Data_Individual_membership_.',
        'Member_Data.',
        'Search_fields.',
        'Organisation_details.',
    ];

    /** Verified LWA single-select Region targets; County (`state_province_id`) is not Region. */
    private const REGION_TARGETS = [
        'Individual_Data.Region',
        'Organisation_Data.Region',
        'Farm_or_Project_Data_Individual_membership_.Region',
        'Search_fields.Region',
    ];

    /**
     * Atomically insert one NEW contact + supplied related records.
     *
     * No pre-existing contact is modified. Caller must choose checkPermissions;
     * matching an existing contact is intentionally not attempted.
     *
     * @param array<string, mixed> $mapped ContactMapper::import output or equivalent.
     */
    public function create(
        array $mapped,
        bool $checkPermissions = true,
        ?string $regionTarget = null,
        ?string $semanticId = null,
        ?string $dfcType = null
    ): int {
        if ($regionTarget !== null && !in_array($regionTarget, self::REGION_TARGETS, true)) {
            throw new \InvalidArgumentException('regionTarget must be one verified LWA Region field; County/state_province is not Region.');
        }

        $contactValues = $this->contactValues($mapped['contact'] ?? []);
        if (!isset($contactValues['contact_type'])) {
            $contactValues['contact_type'] = 'Organization';
        }
        // DFC Person is CiviCRM Individual; DFC Organization is CiviCRM
        // Organization. ContactMapper uses DFC terminology upstream.
        $contactValues['contact_type'] = match ((string) $contactValues['contact_type']) {
            'Person', 'Individual', 'Individual Contact' => 'Individual',
            'Enterprise' => 'Organization',
            'Organization' => 'Organization',
            default => (string) $contactValues['contact_type'],
        };

        $addressValues = [];
        $sourceAddresses = $mapped['addresses'] ?? [];
        if ($sourceAddresses === [] && ($mapped['address'] ?? []) !== []) {
            $sourceAddresses = [$mapped['address']];
        }

        $regionCandidates = [];
        if (is_array($sourceAddresses)) {
            foreach ($sourceAddresses as $address) {
                if (!is_array($address)) {
                    continue;
                }
                $filtered = $this->fields($address, self::ADDRESS_FIELDS);
                if ($this->hasNonEmpty($filtered)) {
                    $addressValues[] = $filtered;
                }
                $region = ValueNormaliser::region($address['region_candidate'] ?? $address['region'] ?? null);
                if ($region !== null) {
                    $regionCandidates[] = $region;
                }
            }
        }

        $regionCandidates = array_values(array_unique($regionCandidates));
        if (count($regionCandidates) > 1) {
            throw new \InvalidArgumentException('Contradictory region values require review; no canonical address can be chosen silently.');
        }
        if ($regionCandidates !== []) {
            if ($regionTarget === null) {
                throw new \InvalidArgumentException('A DFC region was supplied but no verified LWA Region target was chosen; nothing was silently discarded.');
            }
            if (isset($contactValues[$regionTarget]) && $contactValues[$regionTarget] !== $regionCandidates[0]) {
                throw new \InvalidArgumentException('Conflicting contact/address region values require review.');
            }
            $contactValues[$regionTarget] = $regionCandidates[0];
        }

        $phoneValues = [];
        foreach ($this->arrayRows($mapped['phones'] ?? []) as $phone) {
            $filtered = $this->fields($phone, self::PHONE_FIELDS);
            $number = $phone['phone'] ?? null;
            if (is_scalar($number) && trim((string) $number) !== '') {
                $filtered['phone'] = (string) $number;
                $phoneValues[] = $filtered;
            }
        }

        $emailValues = [];
        foreach ($this->arrayRows($mapped['emails'] ?? []) as $email) {
            $value = $email['email'] ?? $email['email_address'] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $filtered = $this->fields($email, self::EMAIL_FIELDS);
                $filtered['email'] = trim((string) $value);
                $emailValues[] = $filtered;
            }
        }

        $websiteValues = [];
        foreach ($this->arrayRows($mapped['websites'] ?? []) as $website) {
            $url = $website['url'] ?? $website['websitePage'] ?? null;
            if (is_scalar($url) && trim((string) $url) !== '') {
                $filtered = $this->fields($website, self::WEBSITE_FIELDS);
                $filtered['url'] = trim((string) $url);
                $websiteValues[] = $filtered;
            }
        }

        $transaction = new \CRM_Core_Transaction();
        try {
            // Inside the transaction, before the first row: a duplicate identifier must
            // leave no contact behind, not even for the moment between the insert and
            // the rollback. The unique index would refuse the identity row anyway; this
            // makes the refusal deliberate and typed.
            if ($semanticId !== null && trim($semanticId) !== '') {
                $this->assertSemanticIdAvailable($semanticId, $checkPermissions);
            }

            $created = Contact::create($checkPermissions)
                ->setValues($contactValues)
                ->execute()
                ->first();
            $contactId = (int) ($created['id'] ?? 0);
            if ($contactId <= 0) {
                throw new \RuntimeException('CiviCRM did not return a created contact ID.');
            }

            if ($semanticId !== null && trim($semanticId) !== '') {
                $id = trim($semanticId);
                if (str_contains($id, 'PLACEHOLDER-') || str_starts_with($id, '${')) {
                    throw new \InvalidArgumentException('Generated placeholder @id cannot be persisted.');
                }
                $defaultType = ($contactValues['contact_type'] ?? 'Organization') === 'Individual'
                    ? 'dfc-b:Person'
                    : 'dfc-b:Organization';
                DfcIdentity::create($checkPermissions)
                    ->setValues([
                        'semantic_id' => $id,
                        'entity_table' => 'civicrm_contact',
                        'entity_id' => $contactId,
                        'dfc_type' => $dfcType ?? $defaultType,
                    ])
                    ->execute();
            }

            foreach ($addressValues as $values) {
                Address::create($checkPermissions)
                    ->setValues($values + ['contact_id' => $contactId])
                    ->execute();
            }
            foreach ($phoneValues as $values) {
                Phone::create($checkPermissions)
                    ->setValues($values + ['contact_id' => $contactId])
                    ->execute();
            }
            foreach ($emailValues as $values) {
                Email::create($checkPermissions)
                    ->setValues($values + ['contact_id' => $contactId])
                    ->execute();
            }
            foreach ($websiteValues as $values) {
                Website::create($checkPermissions)
                    ->setValues($values + ['contact_id' => $contactId])
                    ->execute();
            }

            return $contactId;
        } catch (\Throwable $e) {
            $transaction->rollback();
            throw $e;
        }
    }

    /**
     * Add verified DFC_Main_Contact_Of relationship. No silent merge; an
     * already-active identical relationship is an idempotent no-op.
     */
    public function attachMainContact(string $organizationSemanticId, string $personSemanticId, bool $checkPermissions = true): void
    {
        $organizationId = $this->findContactIdBySemanticId($organizationSemanticId, $checkPermissions);
        $personId = $this->findContactIdBySemanticId($personSemanticId, $checkPermissions);
        if ($organizationId === null || $personId === null) {
            throw new \RuntimeException('Cannot attach main contact: organization or person not found.');
        }

        $relationshipType = RelationshipType::get($checkPermissions)
            ->addWhere('name_a_b', '=', 'DFC_Main_Contact_Of')
            ->addWhere('name_b_a', '=', 'DFC_Has_Main_Contact')
            ->addSelect('id')
            ->setLimit(1)
            ->execute()
            ->first();
        if ($relationshipType === null || empty($relationshipType['id'])) {
            throw new \RuntimeException('Verified DFC_Main_Contact_Of relationship type is unavailable.');
        }
        $relationshipTypeId = (int) $relationshipType['id'];

        $existing = Relationship::get($checkPermissions)
            ->addWhere('relationship_type_id', '=', $relationshipTypeId)
            ->addWhere('contact_id_a', '=', $personId)
            ->addWhere('contact_id_b', '=', $organizationId)
            ->addWhere('is_active', '=', TRUE)
            ->setLimit(1)
            ->execute()
            ->first();
        if ($existing !== null) {
            return;
        }

        Relationship::create($checkPermissions)
            ->setValues([
                'relationship_type_id' => $relationshipTypeId,
                'contact_id_a' => $personId,      // DFC_Main_Contact_Of: Person name_a_b Organization
                'contact_id_b' => $organizationId, // Organization name_b_a Person = hasMainContact
                'is_active' => TRUE,
            ])
            ->execute();
    }

    /** Person inverse `dfc-b:mainContactOf`. */
    public function personMainContactOfIds(string $personSemanticId, bool $checkPermissions = true): array
    {
        $personId = $this->findContactIdBySemanticId($personSemanticId, $checkPermissions);
        if ($personId === null) return [];
        $relationshipType = RelationshipType::get($checkPermissions)
            ->addWhere('name_a_b', '=', 'DFC_Main_Contact_Of')
            ->addWhere('name_b_a', '=', 'DFC_Has_Main_Contact')
            ->addSelect('id')->setLimit(1)->execute()->first();
        if ($relationshipType === null || empty($relationshipType['id'])) return [];
        $rows = Relationship::get($checkPermissions)
            ->addWhere('relationship_type_id', '=', (int) $relationshipType['id'])
            ->addWhere('contact_id_a', '=', $personId)
            ->addWhere('is_active', '=', TRUE)
            ->addSelect('contact_id_b')->execute();
        $organizationSemanticIds = [];
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['contact_id_b'])) continue;
            $identity = DfcIdentity::get($checkPermissions)
                ->addWhere('entity_table', '=', 'civicrm_contact')
                ->addWhere('entity_id', '=', (int) $row['contact_id_b'])
                ->addSelect('semantic_id')->setLimit(1)->execute()->first();
            if (isset($identity['semantic_id'])) $organizationSemanticIds[] = (string) $identity['semantic_id'];
        }
        return array_values(array_unique($organizationSemanticIds));
    }

    /** Query Organization `dfc-b:hasMainContact`, references only. */
    public function organizationMainContactIds(string $organizationSemanticId, bool $checkPermissions = true): array
    {
        $organizationId = $this->findContactIdBySemanticId($organizationSemanticId, $checkPermissions);
        if ($organizationId === null) return [];
        $relationshipType = RelationshipType::get($checkPermissions)
            ->addWhere('name_a_b', '=', 'DFC_Main_Contact_Of')
            ->addWhere('name_b_a', '=', 'DFC_Has_Main_Contact')
            ->addSelect('id')->setLimit(1)->execute()->first();
        if ($relationshipType === null || empty($relationshipType['id'])) return [];

        $rows = Relationship::get($checkPermissions)
            ->addWhere('relationship_type_id', '=', (int) $relationshipType['id'])
            ->addWhere('contact_id_b', '=', $organizationId)
            ->addWhere('is_active', '=', TRUE)
            ->addSelect('contact_id_a')->execute();

        $personSemanticIds = [];
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['contact_id_a'])) continue;
            $identity = DfcIdentity::get($checkPermissions)
                ->addWhere('entity_table', '=', 'civicrm_contact')
                ->addWhere('entity_id', '=', (int) $row['contact_id_a'])
                ->addSelect('semantic_id')->setLimit(1)->execute()->first();
            if (isset($identity['semantic_id'])) $personSemanticIds[] = (string) $identity['semantic_id'];
        }
        return array_values(array_unique($personSemanticIds));
    }

    /**
     * Refuse a semantic id that is already claimed, before anything is written.
     *
     * This is the CREATE-ONLY half of the conflict policy: no match, no update, no
     * merge, and no "the second one wins". The unique index
     * `civicrm_dfc_identity.UI_semantic_id` is the authority; this method exists so
     * the conflict is discovered before a contact row, an address row and a
     * half-written identity are created and then rolled back, and so the caller can
     * answer 409 instead of 500.
     *
     * An empty id is not a conflict: a document may omit `@id` and let the platform
     * mint one, in which case there is nothing to collide with.
     *
     * @throws SemanticIdConflictException when the id is already claimed
     */
    public function assertSemanticIdAvailable(string $semanticId, bool $checkPermissions = true): void
    {
        $id = trim($semanticId);
        if ($id === '') {
            return;
        }

        if ($this->findContactIdBySemanticId($id, $checkPermissions) !== null) {
            throw new SemanticIdConflictException();
        }
    }

    /** Find CiviCRM contact id only through authoritative `civicrm_dfc_identity`, never display name/email. */
    public function findContactIdBySemanticId(string $semanticId, bool $checkPermissions = true): ?int
    {
        $identity = DfcIdentity::get($checkPermissions)
            ->addWhere('semantic_id', '=', trim($semanticId))
            ->addWhere('entity_table', '=', 'civicrm_contact')
            ->addSelect('entity_id')
            ->setLimit(1)
            ->execute()
            ->first();
        if ($identity === null || !isset($identity['entity_id'])) {
            return NULL;
        }
        $contactId = (int) $identity['entity_id'];
        return $contactId > 0 ? $contactId : NULL;
    }

    /**
     * Every Organization semantic id that has been assigned in this deployment.
     *
     * Used to build the `/organizations` LDP container from the authoritative
     * identity table. Sorted so the container's `ldp:contains` is deterministic:
     * two reads of unchanged data produce the same bytes.
     *
     * @return list<string>
     */
    public function organizationSemanticIds(bool $checkPermissions = false): array
    {
        $rows = DfcIdentity::get($checkPermissions)
            ->addWhere('dfc_type', 'IN', ['dfc-b:Organization', 'dfc-b:Enterprise'])
            ->addSelect('semantic_id')
            ->execute();

        $ids = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? ($row['semantic_id'] ?? '') : ($row->semantic_id ?? '');
            if (is_string($id) && trim($id) !== '') {
                $ids[] = $id;
            }
        }

        sort($ids);

        return $ids;
    }

    /** Export one contact by authoritative DFC @id + attach it to output. */
    public function exportContactBySemanticId(string $semanticId, bool $checkPermissions = true, ?string $regionTarget = null): array
    {
        $id = trim($semanticId);
        $contactId = $this->findContactIdBySemanticId($id, $checkPermissions);
        if ($contactId === null) {
            throw new \RuntimeException('DFC resource not found.');
        }
        $node = $this->exportContact($contactId, $checkPermissions, $regionTarget);
        $node['@id'] = $id;
        return $node;
    }

    /** @return array<string, mixed> DFC JSON-LD node */
    public function exportContact(int $contactId, bool $checkPermissions = true, ?string $regionTarget = null): array
    {
        if ($regionTarget !== null && !in_array($regionTarget, self::REGION_TARGETS, true)) {
            throw new \InvalidArgumentException('regionTarget must be one verified LWA Region field; County/state_province is not Region.');
        }

        $contact = $this->exportCiviContact($contactId, $checkPermissions, $regionTarget);
        $address = $this->exportPrimaryAddress($contactId, $checkPermissions);
        if ($regionTarget !== null && isset($contact[$regionTarget]) && $contact[$regionTarget] !== '' && $contact[$regionTarget] !== []) {
            // `region_candidate`, not CiviCRM `state_province` (County).
            $address['region_candidate'] = $contact[$regionTarget];
        }

        $mapper = new ContactMapper();
        return $mapper->exportContact(
            $contact,
            $address,
            $this->exportPhones($contactId, $checkPermissions),
            $this->exportEmails($contactId, $checkPermissions),
            $this->exportWebsites($contactId, $checkPermissions)
        );
    }

    /**
     * Return native Contact fields + an explicitly requested verified custom
     * Region field. Related address/phone/email/website records are separate.
     *
     * @return array<string, mixed>
     */
    public function exportCiviContact(int $contactId, bool $checkPermissions = true, ?string $regionTarget = null): array
    {
        if ($regionTarget !== null && !in_array($regionTarget, self::REGION_TARGETS, true)) {
            throw new \InvalidArgumentException('regionTarget must be one verified LWA Region field.');
        }
        $query = Contact::get($checkPermissions)
            ->addWhere('id', '=', $contactId)
            ->setLimit(1);
        if ($regionTarget !== null) {
            $query->addSelect('*');
            $query->addSelect($regionTarget);
        }
        $contact = $query->execute()->first();
        if ($contact === null) {
            throw new \RuntimeException(sprintf('Contact %d not found.', $contactId));
        }

        // ContactMapper::exportContact needs original custom keys; callers can
        // use this method to inspect exactly what was persisted. `Contact::get`
        // above intentionally does not pretend native-only output has custom data.
        return $contact;
    }

    /** @return array<string, mixed> */
    public function exportPrimaryAddress(int $contactId, bool $checkPermissions = true): array
    {
        $rows = $this->exportAddresses($contactId, $checkPermissions);
        return $rows[0] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function exportAddresses(int $contactId, bool $checkPermissions = true): array
    {
        $query = Address::get($checkPermissions)
            ->addWhere('contact_id', '=', $contactId)
            ->addOrderBy('is_primary', 'DESC')
            ->addOrderBy('id', 'ASC');
        foreach (['id', ...self::ADDRESS_FIELDS] as $field) {
            $query->addSelect($field);
        }
        $rows = (array) $query->execute();
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @return list<array<string, mixed>> */
    public function exportPhones(int $contactId, bool $checkPermissions = true): array
    {
        return $this->related('Phone', $contactId, ['id', 'phone', 'phone_type_id', 'location_type_id', 'is_primary'], $checkPermissions);
    }

    /** @return list<array<string, mixed>> */
    public function exportEmails(int $contactId, bool $checkPermissions = true): array
    {
        return $this->related('Email', $contactId, ['id', 'email', 'location_type_id', 'is_primary'], $checkPermissions);
    }

    /** @return list<array<string, mixed>> */
    public function exportWebsites(int $contactId, bool $checkPermissions = true): array
    {
        return $this->related('Website', $contactId, ['id', 'url', 'website_type_id'], $checkPermissions);
    }

    /** @return list<array<string,mixed>> */
    private function related(string $entity, int $contactId, array $fields, bool $checkPermissions): array
    {
        $api = match ($entity) {
            'Phone' => Phone::get($checkPermissions),
            'Email' => Email::get($checkPermissions),
            'Website' => Website::get($checkPermissions),
            default => throw new \InvalidArgumentException('Unsupported related entity.'),
        };
        $query = $api->addWhere('contact_id', '=', $contactId);
        foreach ($fields as $field) {
            $query->addSelect($field);
        }
        if (in_array('is_primary', $fields, true)) {
            $query->addOrderBy('is_primary', 'DESC');
        }
        $query->addOrderBy('id', 'ASC');
        $rows = (array) $query->execute();
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @param array<string, mixed> $contact @return array<string, mixed> */
    private function contactValues(array $contact): array
    {
        $values = $this->fields($contact, self::CONTACT_FIELDS);

        // Only custom fields verified in MappingRegistry can be passed through.
        $registeredCustom = [];
        foreach (MappingRegistry::entries() as $mapping) {
            foreach ($mapping->civiFields() as $field) {
                foreach (self::CUSTOM_GROUPS as $prefix) {
                    if (str_starts_with($field, $prefix)) {
                        $registeredCustom[$field] = true;
                    }
                }
            }
        }
        // Registry also verifies fields not currently emitted by ContactMapper;
        // callers may explicitly supply them. Require runtime CiviCRM checks in
        // integration; unknown custom keys are not silently invented here.
        foreach ($contact as $key => $value) {
            if (is_string($key) && (isset($registeredCustom[$key]) || self::looksLikeVerifiedCustomField($key))) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    private static function looksLikeVerifiedCustomField(string $key): bool
    {
        // Keep this closed list synchronised with MappingRegistry tests; do not
        // pass arbitrary `Group.Field` input through merely because it has a dot.
        static $verified = [
            'Individual_Data.Region' => true,
            'Individual_Data.Nationality' => true,
            'Individual_Data.Ethnic_Origin' => true,
            'Individual_Data.Gender' => true,
            'Individual_Data.Disability' => true,
            'Individual_Data.Economic_Background' => true,
            'Individual_Data.Welsh_speaker' => true,
            'Individual_Data.Communication_in_Welsh' => true,
            'Individual_Data.BPOC_member_led_group' => true,
            'Individual_Data.LGBTQIA_member_led_group' => true,
            'Individual_Data.LGTBQIA_Community' => true,
            'Individual_Data.New_entrant' => true,
            'Individual_Data.Support_six_pillars' => true,
            'Individual_Data.Support_agroecology' => true,
            'Individual_Data.Privacy_policy' => true,
            'Individual_Data.Things_to_offer' => true,
            'Individual_Data.Reason_Causes' => true,
            'Member_Data.Public_map' => true,
            'Member_Data.Members_map' => true,
            'Member_Data.Annual_Report' => true,
            'Member_Data.Member_Type' => true,
            'Organisation_Data.Region' => true,
            'Organisation_Data.Primary_Production_Type' => true,
            'Organisation_Data.Other_Production_Types' => true,
            'Organisation_Data.Other_primary_production_type' => true,
            'Organisation_Data.Other_Secondary_Production_Types' => true,
            'Organisation_Data.Forestry_Subsector_checkboxes_' => true,
            'Organisation_Data.Livestock_Subsector_checkboxes_' => true,
            'Farm_or_Project_Data_Individual_membership_.Farm_Project_Name' => true,
            'Farm_or_Project_Data_Individual_membership_.Region' => true,
            'Farm_or_Project_Data_Individual_membership_.Primary_Production_Type' => true,
            'Farm_or_Project_Data_Individual_membership_.Secondary_Production_Types' => true,
            'Farm_or_Project_Data_Individual_membership_.Individual_representing_farm_project_' => true,
        ];
        return isset($verified[$key]);
    }

    /**
     * @param array<string, mixed> $source
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function fields(array $source, array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $source) && $source[$field] !== null && $source[$field] !== '') {
                $result[$field] = $source[$field];
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $values */
    private function hasNonEmpty(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '' && $value !== [] && $value !== false) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function arrayRows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $result[] = $row;
            }
        }
        return $result;
    }
}
