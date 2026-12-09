<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * One source-field decision in the DFC -> LWA/CiviCRM mapping contract.
 *
 * Field names are stable CiviCRM names, never numeric IDs. Custom fields are
 * addressed as "CustomGroup.CustomField"; native fields are addressed as
 * "Entity.field". Conditions and reasons explain what cannot be inferred.
 */
final class PropertyMapping
{
    public const MAP = 'map';
    public const MAP_WITH_TRANSFORM = 'map_with_transform';
    public const MAP_CONDITIONAL = 'map_conditional';
    public const UNMAPPED = 'unmapped';
    public const OUT_OF_SCOPE = 'out_of_scope';
    public const NEEDS_LWA_FIELD = 'needs_lwa_field';
    public const NEEDS_DECISION = 'needs_decision';

    public const DIRECTION_IMPORT = 'import';
    public const DIRECTION_EXPORT = 'export';
    public const DIRECTION_BOTH = 'both';

    /** @var list<string> */
    private array $civiFields;

    /** @var list<string> */
    private array $conditions;

    /**
     * @param list<string> $civiFields
     * @param list<string> $conditions
     */
    public function __construct(
        private string $dfcClass,
        private string $dfcPredicate,
        array $civiFields = [],
        private string $status = self::MAP,
        private string $civiEntity = 'Contact',
        private string $direction = self::DIRECTION_BOTH,
        private string $cardinality = 'single',
        private string $transform = 'identity',
        private string $context = 'contact',
        private ?string $reason = null,
        array $conditions = [],
        private string $provenance = 'DFC-field-mapping-summary.md'
    ) {
        $this->civiFields = array_values($civiFields);
        $this->conditions = array_values($conditions);
    }

    public function dfcClass(): string
    {
        return $this->dfcClass;
    }

    public function dfcPredicate(): string
    {
        return $this->dfcPredicate;
    }

    /** @return list<string> */
    public function civiFields(): array
    {
        return $this->civiFields;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function civiEntity(): string
    {
        return $this->civiEntity;
    }

    public function direction(): string
    {
        return $this->direction;
    }

    public function cardinality(): string
    {
        return $this->cardinality;
    }

    public function transform(): string
    {
        return $this->transform;
    }

    public function context(): string
    {
        return $this->context;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    /** @return list<string> */
    public function conditions(): array
    {
        return $this->conditions;
    }

    public function provenance(): string
    {
        return $this->provenance;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'dfc_class' => $this->dfcClass,
            'dfc_predicate' => $this->dfcPredicate,
            'civi_entity' => $this->civiEntity,
            'civi_fields' => $this->civiFields,
            'status' => $this->status,
            'direction' => $this->direction,
            'cardinality' => $this->cardinality,
            'transform' => $this->transform,
            'context' => $this->context,
            'reason' => $this->reason,
            'conditions' => $this->conditions,
            'provenance' => $this->provenance,
        ];
    }
}
