<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Validation;

use Civi\Dfc\V2\Controller\Error\DfcPath;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Controller\Error\ValidationDiagnostic;
use Civi\Dfc\V2\Controller\Error\ValidationIssue;

/**
 * The DFC_TYPE_SCHEMA stage: is this a node of a type this surface serves?
 *
 * ============================================================================
 * WHAT THIS STAGE IS, AND WHAT IT IS NOT
 * ============================================================================
 * This is the cheap, source-driven check that runs BEFORE SHACL: every node must
 * carry an `@id` and a `@type`, the type must be one CP-3 actually implements, and
 * the two class-level cardinalities the upstream LinkML model marks as mandatory
 * (`Organization.hasMainContact` 1..1, `PhysicalPlace.hasAddress` 1..1) must be
 * present.
 *
 * It is NOT a replacement for SHACL. Property presence, datatypes, cardinality and
 * `sh:closed` belong to the shape graph, and duplicating them here would create two
 * authorities that can disagree. The checks below exist because they are the ones a
 * client can be told about without loading shapes, and because they hold even when a
 * deployment has not configured a shape directory.
 *
 * ============================================================================
 * PRODUCT AND ORDER TYPES ARE REJECTED HERE, NOT IGNORED
 * ============================================================================
 * PRD-002 §1 puts every product and order class out of scope. A document declaring
 * one is not "valid but unsupported": serving it would be a promise this extension
 * does not keep, so it is a 422 with `unknown_predicate` and a constraint that names
 * the rule. The list is explicit rather than a `str_contains('Product')` heuristic,
 * because a heuristic would also reject a future in-scope class whose name happens
 * to contain the word.
 *
 * `dfc-b:Enterprise` is accepted as an alias of `dfc-b:Organization`, per PRD-002
 * "Upstream refresh" item 6. It is NOT rewritten here — the stage validates, and
 * {@see \Civi\Dfc\V2\Mapping\ContextResolver::contactType()} owns the alias — so a
 * document that says Enterprise round-trips as Enterprise at this layer.
 *
 * ============================================================================
 * ABSOLUTE IDENTIFIERS FOR THE TWO PROTECTED RESOURCES
 * ============================================================================
 * A `Person` or `Organization` submitted to a protected endpoint is persisted under
 * its `@id`, which becomes the authoritative `civicrm_dfc_identity.semantic_id`. A
 * relative fragment (`#contact`) is not a stable identity: two requests would claim
 * the same identifier. So those two types require an absolute `http(s)` IRI. Nested
 * and GeoJSON nodes may use document-local fragment identifiers, which is what the
 * upstream onboarding documents emit.
 *
 * Placeholders — `${...}` and `PLACEHOLDER-*` — are never identities and are
 * rejected for every type.
 *
 * @package Civi\Dfc
 */
final class DfcTypeSchemaStage implements ValidationStageInterface
{
    /**
     * Types this surface implements, by local name.
     *
     * Keep this in step with the CP-3/CP-4 scope in PRD-002. A type is added when a
     * mapper and an export path exist for it, not when a shape mentions it.
     */
    public const SUPPORTED_TYPES = [
        'Organization',
        'Enterprise',
        'Person',
        'Address',
        'PhoneNumber',
        'SocialMedia',
        'Place',
        'PhysicalPlace',
        'VirtualPlace',
    ];

    /**
     * Types PRD-002 excludes. Rejected rather than skipped.
     */
    public const PRODUCT_ORDER_TYPES = [
        'Order',
        'OrderLine',
        'Product',
        'DefinedProduct',
        'SuppliedProduct',
        'TechnicalProduct',
        'FunctionalProduct',
        'LocalizedProduct',
        'PhysicalProduct',
        'ProductBatch',
        'ProductVariant',
    ];

    /**
     * Types whose `@id` is persisted as an authoritative DFC identity.
     */
    private const ABSOLUTE_ID_TYPES = ['Organization', 'Enterprise', 'Person'];

    /**
     * GeoJSON and LDP nodes appear in expanded PhysicalPlace graphs and LDP
     * responses. They are accepted by local name; their constraints are GeoJSON's
     * (and {@see \Civi\Dfc\V2\Mapping\GeoJsonFeatureMapper}'s) business.
     */
    private const SUPPORTING_TYPES = [
        'Feature',
        'FeatureCollection',
        'Point',
        'Polygon',
        'MultiPoint',
        'MultiLineString',
        'MultiPolygon',
        'LineString',
        'GeometryCollection',
    ];

    public function stage(): ValidationStage
    {
        return ValidationStage::DFC_TYPE_SCHEMA;
    }

    public function run(ValidationContext $context): ValidationResult
    {
        if (!$context->requiresGraph()) {
            return ValidationResult::passed($this->stage());
        }

        $failures = [];

        foreach ($this->nodes($context->requireGraph()) as $index => $node) {
            if (!is_array($node)) {
                $failures[] = $this->diagnostic($index, 'type', ValidationIssue::TYPE_MISMATCH, 'node-object');

                continue;
            }

            $failures = [...$failures, ...$this->checkIdentity($index, $node)];
            $failures = [...$failures, ...$this->checkRawTypes($index, $node)];
            $types = $this->types($node);

            if ($types === []) {
                $failures[] = $this->diagnostic($index, 'type', ValidationIssue::REQUIRED, 'minCount>=1');

                continue;
            }

            $failures = [...$failures, ...$this->checkTypes($index, $types)];

            if (in_array('Organization', $types, true) || in_array('Enterprise', $types, true)) {
                if (!$this->hasValue($node['dfc-b:hasMainContact'] ?? null)) {
                    $failures[] = $this->diagnostic(
                        $index,
                        'dfc-b:hasMainContact',
                        ValidationIssue::REQUIRED,
                        'minCount>=1'
                    );
                }
            }

            if (in_array('PhysicalPlace', $types, true) && !$this->hasValue($node['dfc-b:hasAddress'] ?? null)) {
                $failures[] = $this->diagnostic(
                    $index,
                    'dfc-b:hasAddress',
                    ValidationIssue::REQUIRED,
                    'minCount>=1'
                );
            }
        }

        if ($failures === []) {
            return ValidationResult::passed($this->stage());
        }

        return ValidationResult::failed(
            $this->stage(),
            ProtocolError::unprocessable($failures, DfcPath::root())
        );
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return list<ValidationDiagnostic>
     */
    private function checkIdentity(int|string $index, array $node): array
    {
        $id = $node['@id'] ?? $node['id'] ?? null;

        if (!is_scalar($id) || trim((string) $id) === '') {
            return [$this->diagnostic($index, 'id', ValidationIssue::REQUIRED, 'minCount>=1')];
        }

        $id = trim((string) $id);

        if (str_contains($id, 'PLACEHOLDER-') || str_starts_with($id, '${')) {
            return [$this->diagnostic($index, 'id', ValidationIssue::MALFORMED, 'not-placeholder')];
        }

        $types = $this->types($node);
        $requiresAbsolute = array_intersect($types, self::ABSOLUTE_ID_TYPES) !== [];

        if ($requiresAbsolute && preg_match('#^https?://[^\s]+$#i', $id) !== 1) {
            return [$this->diagnostic($index, 'id', ValidationIssue::NOT_ABSOLUTE_URI, 'absolute-http-iri')];
        }

        return [];
    }

    /**
     * @param list<string> $types Local names.
     *
     * @return list<ValidationDiagnostic>
     */
    private function checkTypes(int|string $index, array $types): array
    {
        $failures = [];

        foreach ($types as $type) {
            if (in_array($type, self::PRODUCT_ORDER_TYPES, true)) {
                $failures[] = $this->diagnostic(
                    $index,
                    'type',
                    ValidationIssue::UNKNOWN_PREDICATE,
                    'not-product-order'
                );

                continue;
            }

            if (in_array($type, self::SUPPORTED_TYPES, true)
                || in_array($type, self::SUPPORTING_TYPES, true)
                || str_starts_with($type, 'Container')
                || str_starts_with($type, 'BasicContainer')
            ) {
                continue;
            }

            $failures[] = $this->diagnostic($index, 'type', ValidationIssue::UNKNOWN_PREDICATE, 'supported-type');
        }

        return $failures;
    }

    /**
     * Flatten the document's top-level nodes.
     *
     * Nested values are deliberately NOT walked: a nested Address is part of the
     * Organization that carries it, and applying target shapes to it is the SHACL
     * validator's job (it walks every node map). This stage only decides whether the
     * document is made of node types this surface serves.
     *
     * @param array<int|string, mixed> $graph
     *
     * @return list<mixed>
     */
    private function nodes(array $graph): array
    {
        if (isset($graph['@graph']) && is_array($graph['@graph'])) {
            return array_values($graph['@graph']);
        }

        // `[]` is ambiguous: it is both "a list of no nodes" and "a node with no
        // keys". It is resolved as ONE node here, so an empty body is reported as a
        // node missing `@type` rather than as a document that vacuously passes. An
        // explicit `@graph: []` is handled above and really does mean no nodes.
        if ($graph !== [] && array_is_list($graph)) {
            return $graph;
        }

        return [$graph];
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return list<ValidationDiagnostic>
     */
    private function checkRawTypes(int|string $index, array $node): array
    {
        $raw = $node['@type'] ?? $node['type'] ?? [];
        $raw = is_array($raw) ? $raw : [$raw];
        $failures = [];

        foreach ($raw as $type) {
            if (!is_string($type) || trim($type) === '') {
                $failures[] = $this->diagnostic($index, 'type', ValidationIssue::TYPE_MISMATCH, 'string');
            }
        }

        return $failures;
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return list<string> Local names, deduplicated, raw strings that are not
     *                      usable types removed.
     */
    private function types(array $node): array
    {
        $raw = $node['@type'] ?? $node['type'] ?? [];
        $raw = is_array($raw) ? $raw : [$raw];

        $types = [];
        foreach ($raw as $type) {
            if (!is_string($type) || trim($type) === '') {
                continue;
            }

            $types[] = $this->shortType($type);
        }

        return array_values(array_unique($types));
    }

    private function shortType(string $type): string
    {
        return preg_replace('/^(?:dfc-b|dfc-t|geojson|ldp):/', '', trim($type)) ?? trim($type);
    }

    private function hasValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === [] || $value === false) {
            return false;
        }

        return true;
    }

    private function diagnostic(
        int|string $index,
        string $predicate,
        ValidationIssue $issue,
        string $constraint
    ): ValidationDiagnostic {
        $token = is_int($index) ? (string) $index : preg_replace('/[^A-Za-z0-9_.-]/', '_', $index) ?? '0';

        return new ValidationDiagnostic(
            DfcPath::fromGraph($token, $predicate),
            $predicate,
            $issue,
            $constraint
        );
    }
}
