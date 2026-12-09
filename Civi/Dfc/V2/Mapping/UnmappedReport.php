<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/** Scans a DFC graph and accounts for every semantic predicate. */
final class UnmappedReport
{
    private const IGNORED_JSON_LD_KEYS = [
        '@context' => true,
        '@id' => true,
        '@type' => true,
        '@value' => true,
        '@language' => true,
        '@graph' => true,
        '@reverse' => true,
    ];

    private const SEMANTIC_PREFIXES = [
        'dfc-b:',
        'dfc-t:',
        'dfc:',
        'fdc:',
        'cal:',
        'rdfcal:',
        'icaltzd:',
        'geojson:',
        'schema:',
    ];

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, array<string, mixed>> $resolvedById Internal; not needed by callers.
     * @return list<array{predicate:string, status:string, reason:string, value_retained:bool}>
     */
    public static function scan(array $nodes, array $resolvedById = [], ?string $dfcClass = null): array
    {
        $findings = [];
        self::walk($nodes, $dfcClass, $findings);
        return self::deduplicate($findings);
    }

    /** @param array<int|string, mixed> $nodes @return list<array<string,mixed>> */
    public static function forGraph(array $nodes): array
    {
        $graph = $nodes['@graph'] ?? $nodes;
        if (!is_array($graph)) {
            return [];
        }
        return self::scan($graph);
    }

    /** @param array<string, array{predicate:string,status:string,reason:string,value_retained:bool}> $findings */
    private static function walk(mixed $value, ?string $dfcClass, array &$findings): void
    {
        if (!is_array($value)) {
            return;
        }

        $nodeClass = null;
        if (isset($value['@type'])) {
            $type = $value['@type'];
            if (is_array($type)) {
                $type = $type[0] ?? null;
            }
            if (is_string($type)) {
                $nodeClass = preg_replace('/^dfc-[bt]:/', '', $type) ?? $type;
            }
        }
        $classForKeys = $nodeClass ?? $dfcClass;

        foreach ($value as $key => $child) {
            if (!is_string($key)) {
                self::walk($child, $classForKeys, $findings);
                continue;
            }
            if (isset(self::IGNORED_JSON_LD_KEYS[$key])) {
                // GeoJSON payload keys are recorded at the semantic parent;
                // recursion into @graph happens for JSON-LD documents.
                if ($key === '@graph') {
                    self::walk($child, $classForKeys, $findings);
                }
                continue;
            }

            if (self::isSemanticKey($key)) {
                $matches = $classForKeys !== null
                    ? MappingRegistry::forClassAndPredicate($classForKeys, $key)
                    : MappingRegistry::forPredicate($key);

                if ($matches === []) {
                    // CP-3 source documents can omit @type; don't reject a known field just because class context is absent.
                    $matches = MappingRegistry::forPredicate($key);
                }

                if ($matches === []) {
                    $findings[] = [
                        'predicate' => $key,
                        'status' => PropertyMapping::UNMAPPED,
                        'reason' => 'No mapping-registry entry; preserve source value rather than dropping it.',
                        'value_retained' => true,
                    ];
                } else {
                    foreach ($matches as $mapping) {
                        if (in_array($mapping->status(), [PropertyMapping::UNMAPPED, PropertyMapping::OUT_OF_SCOPE, PropertyMapping::NEEDS_LWA_FIELD, PropertyMapping::NEEDS_DECISION], true)) {
                            $findings[] = [
                                'predicate' => $key,
                                'status' => $mapping->status(),
                                'reason' => $mapping->reason() ?? 'Explicitly not mapped; source value must not be silently discarded.',
                                'value_retained' => true,
                            ];
                        } elseif ($mapping->status() === PropertyMapping::MAP_CONDITIONAL) {
                            $findings[] = [
                                'predicate' => $key,
                                'status' => PropertyMapping::MAP_CONDITIONAL,
                                'reason' => $mapping->reason() ?? 'Conditions must be checked before writing; no lossless claim.',
                                'value_retained' => true,
                            ];
                        }
                    }
                }
            }

            if ($key === 'dfc-b:hasGeoJsonFeature') {
                // ContactMapper validates + converts (or explicitly retains as
                // unmapped) this subtree; don't duplicate nested GeoJSON keys.
                continue;
            }
            self::walk($child, $classForKeys, $findings);
        }
    }

    private static function isSemanticKey(string $key): bool
    {
        foreach (self::SEMANTIC_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array{predicate:string,status:string,reason:string,value_retained:bool}> $findings */
    private static function deduplicate(array $findings): array
    {
        $seen = [];
        $result = [];
        foreach ($findings as $finding) {
            $key = $finding['predicate'] . '|' . $finding['status'] . '|' . $finding['reason'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $finding;
        }
        return $result;
    }
}
