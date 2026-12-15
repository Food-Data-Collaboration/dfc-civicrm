<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * Resolves which LWA context owns a value. Unknown/overlapping contexts are
 * reported instead of silently choosing between contradictory stores.
 */
final class ContextResolver
{
    public const ORGANIZATION = 'organization_data';
    public const FARM_INDIVIDUAL = 'farm_individual';
    public const INDIVIDUAL = 'individual';
    public const NONE = 'none';
    public const NEEDS_REVIEW = 'needs_review';

    /** @param array<string, mixed> $contact */
    public function contactContext(array $contact, bool $hasRelatedOrganization = false): string
    {
        $type = $this->contactType($contact);
        if ($type === 'Organization') {
            return self::ORGANIZATION;
        }
        if ($type !== 'Person') {
            return self::NEEDS_REVIEW;
        }

        $farmGroup = 'Farm_or_Project_Data_Individual_membership_';
        $farmIndicators = [
            $farmGroup . '.Farm_Project_Name',
            $farmGroup . '.Region',
            $farmGroup . '.Primary_Production_Type',
            $farmGroup . '.Secondary_Production_Types',
            $farmGroup . '.Holding_size',
            $farmGroup . '.Land_Holding_Size_Category',
        ];

        $hasFarmData = $this->truthy($contact[$farmGroup . '.Individual_representing_farm_project_'] ?? null);
        foreach ($farmIndicators as $field) {
            if (isset($contact[$field]) && $contact[$field] !== '' && $contact[$field] !== []) {
                $hasFarmData = true;
            }
        }

        $nestedFarm = $contact[$farmGroup] ?? [];
        if (is_array($nestedFarm)) {
            foreach ($nestedFarm as $value) {
                if ($value !== null && $value !== '' && $value !== [] && $value !== false) {
                    $hasFarmData = true;
                    break;
                }
            }
        }

        if ($hasFarmData && $hasRelatedOrganization) {
            return self::NEEDS_REVIEW; // Both stores may hold data; do not choose silently.
        }
        if ($hasRelatedOrganization) {
            return self::ORGANIZATION;
        }
        if ($hasFarmData) {
            return self::FARM_INDIVIDUAL;
        }

        // Region exists on ordinary Individual_Data too; it does not prove farm context.
        if ($this->hasNonEmpty($contact, 'Individual_Data.Region') || $this->hasNonEmpty($contact, 'Individual_Data')) {
            return self::INDIVIDUAL;
        }

        return self::INDIVIDUAL;
    }

    /** Farm/project and ordinary individual LWA contexts are mutually exclusive for production data. */
    public function productionContext(array $contact, bool $hasRelatedOrganization = false): string
    {
        return $this->contactContext($contact, $hasRelatedOrganization);
    }

    public function regionTarget(string $context): ?string
    {
        return match ($context) {
            self::ORGANIZATION => 'Organisation_Data.Region',
            self::FARM_INDIVIDUAL => 'Farm_or_Project_Data_Individual_membership_.Region',
            self::INDIVIDUAL => 'Individual_Data.Region',
            default => null,
        };
    }

    public function contactType(array $contact): string
    {
        $type = $contact['contact_type'] ?? $contact['@type'] ?? 'Person';
        if (is_array($type)) {
            $type = $type[0] ?? 'Person';
        }
        if (!is_string($type)) {
            return self::NEEDS_REVIEW;
        }
        $type = preg_replace('/^dfc-[bt]:/', '', $type) ?? $type;
        if ($type === 'Enterprise' || $type === 'Organization') {
            return 'Organization';
        }
        if ($type === 'Individual' || $type === 'Individual Contact' || $type === 'Person') {
            return 'Person';
        }
        return $type;
    }

    /** @param array<string, mixed> $contact */
    private function hasNonEmpty(array $contact, string $key): bool
    {
        return isset($contact[$key]) && $contact[$key] !== '' && $contact[$key] !== [];
    }

    private function truthy(mixed $value): bool
    {
        if (is_array($value)) {
            if (isset($value[0])) {
                return $value !== [] && $value[0] !== '' && $value[0] !== '0' && $value[0] !== 0 && $value[0] !== false;
            }
            return $value !== [];
        }
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }
}
