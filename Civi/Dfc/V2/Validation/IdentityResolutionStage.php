<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Validation;

use Civi\Dfc\V2\Controller\Error\DfcPath;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Controller\Error\ValidationDiagnostic;
use Civi\Dfc\V2\Controller\Error\ValidationIssue;

/**
 * The IDENTITY_RESOLUTION stage: every reference must name something this request
 * can actually reach.
 *
 * ============================================================================
 * WHAT COUNTS AS A REFERENCE
 * ============================================================================
 * In JSON-LD a reference is a node object whose ONLY key is `@id`:
 *
 *     "dfc-b:hasMainContact": {"@id": "https://platform.example/persons/1"}
 *
 * A node object with `@id` AND other keys is an EMBEDDED node, not a reference: it
 * declares its own identity and carries its own properties. The two must not be
 * conflated. Treating an embedded node as a reference makes it unresolvable unless
 * it is also duplicated at the top level (which is exactly what an inline Address
 * is not), and — worse — it skips the embedded node's own references, so an
 * unresolvable `hasCountry` inside an inline Address would pass unnoticed.
 *
 * A list of references is a list whose every item is such a node object.
 *
 * ============================================================================
 * WHAT RESOLVES
 * ============================================================================
 *  - an `@id` declared anywhere in this document, top-level or embedded;
 *  - otherwise, an id the injected external resolver explicitly recognises.
 *
 * With no resolver — the default — every external reference FAILS. That is the
 * fail-closed direction: this layer cannot know whether a platform resource exists,
 * and "cannot check" must never read as "exists". It also means no request can make
 * this server dereference an arbitrary URL: resolution is a lookup the deployment
 * supplies, not an HTTP fetch.
 *
 * No fuzzy matching, no name/email matching, no invented ids.
 *
 * ============================================================================
 * PLACEHOLDERS ARE NOT IDENTITIES
 * ============================================================================
 * The onboarding generator emits `${organization}` and `PLACEHOLDER-*` where it
 * could not derive a value. Persisting one would create a resource whose identity is
 * a template, and two submissions would collide on it. They are rejected here even
 * when the same document also "declares" them, because a declaration does not make a
 * placeholder real.
 *
 * ============================================================================
 * CYCLES
 * ============================================================================
 * A cycle among declared identities is reported once, as `circular_reference`. It is
 * checked after individual references, so a document with an unresolvable reference
 * gets that more actionable diagnostic rather than a cycle report built on a graph
 * that is not yet known to be closed.
 *
 * @package Civi\Dfc
 */
final class IdentityResolutionStage implements ValidationStageInterface
{
    /** @var \Closure(string):bool */
    private readonly \Closure $externalResolver;

    public function __construct(?callable $externalResolver = null)
    {
        $this->externalResolver = $externalResolver === null
            ? static fn (string $id): bool => false
            : \Closure::fromCallable($externalResolver);
    }

    public function stage(): ValidationStage
    {
        return ValidationStage::IDENTITY_RESOLUTION;
    }

    public function run(ValidationContext $context): ValidationResult
    {
        if (!$context->requiresGraph()) {
            return ValidationResult::passed($this->stage());
        }

        $nodes = $this->documentNodes($context->requireGraph());
        $declared = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $this->collectDeclarations($node, $declared);
            }
        }

        $failures = [];
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            $references = [];
            $this->collectReferences($node, $references);

            foreach ($references as $reference) {
                if ($this->isPlaceholder($reference['id'])) {
                    $failures[] = $this->diagnostic($index, $reference['predicate'], ValidationIssue::MALFORMED);

                    continue;
                }

                if (isset($declared[$reference['id']])) {
                    continue;
                }

                try {
                    $resolved = ($this->externalResolver)($reference['id']);
                } catch (\Throwable $unavailable) {
                    // A resolver that throws is not evidence that the resource exists.
                    $resolved = false;
                }

                if (!$resolved) {
                    $failures[] = $this->diagnostic(
                        $index,
                        $reference['predicate'],
                        ValidationIssue::MALFORMED
                    );
                }
            }
        }

        if ($failures === [] && $this->hasCycle($nodes)) {
            $failures[] = $this->diagnostic(0, 'reference', ValidationIssue::CIRCULAR_REFERENCE);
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
     * @param array<int|string, mixed> $graph
     *
     * @return list<mixed>
     */
    private function documentNodes(array $graph): array
    {
        if (isset($graph['@graph']) && is_array($graph['@graph'])) {
            return array_values($graph['@graph']);
        }

        // See DfcTypeSchemaStage::nodes(): `[]` is one empty node, not an empty graph.
        if ($graph !== [] && array_is_list($graph)) {
            return $graph;
        }

        return [$graph];
    }

    /**
     * Record every `@id` this document declares, including embedded nodes.
     *
     * @param array<int|string, mixed> $value
     * @param array<string, true>      $declared
     */
    private function collectDeclarations(array $value, array &$declared): void
    {
        foreach ($value as $key => $child) {
            if ($key === '@context') {
                continue;
            }

            if ($key === '@id' && is_string($child) && !$this->isPlaceholder($child)) {
                $declared[$child] = true;

                continue;
            }

            if (is_array($child)) {
                // A bare reference USES an id; it does not declare one. Without this
                // check, `{"@id": "x"}` would make `x` appear declared and every
                // dangling reference would resolve to itself.
                if ($this->isReference($child) || $this->isReferenceList($child)) {
                    continue;
                }

                $this->collectDeclarations($child, $declared);
            }
        }
    }

    /**
     * Walk one node and collect every reference it contains.
     *
     * @param array<int|string, mixed>                   $value
     * @param list<array{id: string, predicate: string}> $references
     */
    private function collectReferences(array $value, array &$references): void
    {
        foreach ($value as $key => $child) {
            if ($key === '@context' || $key === '@id') {
                // The node's own identifier is a declaration, never a reference.
                continue;
            }

            if (!is_string($key)) {
                continue;
            }

            if (is_array($child) && $this->isReference($child)) {
                $references[] = ['id' => $child['@id'], 'predicate' => $key];

                continue;
            }

            if (is_array($child) && $this->isReferenceList($child)) {
                foreach ($child as $item) {
                    $references[] = ['id' => $item['@id'], 'predicate' => $key];
                }

                continue;
            }

            if (is_array($child)) {
                $this->collectReferences($child, $references);
            }
        }
    }

    /** @param array<int|string, mixed> $value */
    private function isReference(array $value): bool
    {
        return count($value) === 1 && isset($value['@id']) && is_string($value['@id']);
    }

    /** @param array<int|string, mixed> $value */
    private function isReferenceList(array $value): bool
    {
        if ($value === [] || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_array($item) || !$this->isReference($item)) {
                return false;
            }
        }

        return true;
    }

    private function isPlaceholder(string $id): bool
    {
        return trim($id) === '' || str_contains($id, 'PLACEHOLDER-') || str_starts_with($id, '${');
    }

    /**
     * @param list<mixed> $nodes
     */
    private function hasCycle(array $nodes): bool
    {
        $edges = [];
        $declared = [];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (!is_string($node['@id'] ?? null)) {
                continue;
            }

            $id = $node['@id'];
            $declared[$id] = true;
            $references = [];
            $this->collectReferences($node, $references);

            foreach ($references as $reference) {
                $edges[$id][] = $reference['id'];
            }
        }

        $visiting = [];
        $visited = [];

        $walk = function (string $id) use (&$walk, &$visiting, &$visited, $edges, $declared): bool {
            if (isset($visiting[$id])) {
                return true;
            }

            if (isset($visited[$id]) || !isset($declared[$id])) {
                return false;
            }

            $visiting[$id] = true;
            foreach ($edges[$id] ?? [] as $next) {
                if (isset($declared[$next]) && $walk($next)) {
                    return true;
                }
            }

            unset($visiting[$id]);
            $visited[$id] = true;

            return false;
        };

        foreach (array_keys($declared) as $id) {
            if ($walk($id)) {
                return true;
            }
        }

        return false;
    }

    private function diagnostic(
        int|string $index,
        string $predicate,
        ValidationIssue $issue
    ): ValidationDiagnostic {
        // The predicate is client-supplied (a JSON key). Anything that is not a
        // usable JSON-LD term or CURIE is reported as the generic `reference`
        // rather than echoed into the problem document.
        $safe = preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]*(?::[A-Za-z0-9_][A-Za-z0-9_.\-]*)?$/', $predicate) === 1
            ? $predicate
            : 'reference';
        $token = is_int($index) ? (string) $index : '0';

        return new ValidationDiagnostic(DfcPath::fromGraph($token, $safe), $safe, $issue);
    }
}
