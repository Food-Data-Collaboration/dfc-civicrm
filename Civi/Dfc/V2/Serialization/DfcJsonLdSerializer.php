<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Serialization;

use Civi\Dfc\V2\Controller\Serialisation\CanonicalJson;

/**
 * Reusable conforming JSON-LD serialisation for persisted DFC resources.
 *
 * No schema invention: predicates and `@type`s are preserved. `@context` is
 * caller-supplied release configuration, never hardcoded. Graph documents are
 * canonical JSON with stable key ordering; list order remains significant.
 *
 * ============================================================================
 * WHY `@context` CAN CARRY INLINE PREFIXES
 * ============================================================================
 * The published DFC context (`context_2.0.0.json`) declares only
 * `rdfs skos dfc dc dfc-b dfc-t dfc-m dfc-pt dfc-f dfc-v ontosec`. The
 * discovery documents in `dfc-ldp.yaml` use `foaf:` (and the user documents use
 * `pim:` / `solid:`), none of which are in it. Emitting `foaf:name` against the
 * published context alone produces a term JSON-LD cannot expand — a document
 * that validates as JSON and means nothing.
 *
 * JSON-LD 1.1 §3.1 allows a context array whose second member is an inline
 * object, so the caller supplies exactly the prefixes its document uses. The
 * published context is still first, so DFC terms keep their upstream meaning.
 */
final class DfcJsonLdSerializer
{
    public const CONTENT_TYPE = 'application/ld+json; charset=UTF-8';

    /**
     * Single-node document.
     *
     * @param array<string,string> $prefixes prefix name => absolute IRI
     */
    public function document(array $node, string $contextUrl, array $prefixes = []): array
    {
        return ['@context' => $this->context($contextUrl, $prefixes)] + $node;
    }

    /**
     * Multi-node graph document.
     *
     * @param array<string,string> $prefixes prefix name => absolute IRI
     */
    public function graph(array $nodes, string $contextUrl, ?string $id = null, array $prefixes = []): array
    {
        $document = ['@context' => $this->context($contextUrl, $prefixes), '@graph' => array_values($nodes)];
        if ($id !== null) {
            // `@id` on a graph document doesn't change member subjects; this is
            // only used by callers that want document-level provenance. Keep
            // actual resource `@id`s inside graph nodes.
            $document['@id'] = $id;
        }
        return $document;
    }

    public function encode(array $document): string
    {
        return CanonicalJson::encode($document);
    }

    public function encodeNode(array $node, string $contextUrl, array $prefixes = []): string
    {
        return $this->encode($this->document($node, $contextUrl, $prefixes));
    }

    public function encodeGraph(array $nodes, string $contextUrl, array $prefixes = []): string
    {
        return $this->encode($this->graph($nodes, $contextUrl, NULL, $prefixes));
    }

    /** LDP Basic Container + contract-shaped `ldp:contains` URI list. */
    public function container(string $id, array $memberIds, string $contextUrl): array
    {
        if (trim($id) === '') {
            throw new \InvalidArgumentException('Container id is required.');
        }
        foreach ($memberIds as $memberId) {
            if (!is_string($memberId) || trim($memberId) === '') {
                throw new \InvalidArgumentException('Container member ids must be non-empty strings.');
            }
        }
        return [
            '@context' => [$contextUrl, ['ldp' => 'http://www.w3.org/ns/ldp#']],
            '@id' => $id,
            '@type' => 'ldp:BasicContainer',
            'ldp:contains' => array_values($memberIds),
        ];
    }

    /**
     * The `@context` value: a string when no prefixes are needed, an array when
     * they are. Keeping the plain-string form for existing documents means this
     * change is additive on the wire as well as in the API.
     *
     * @param array<string,string> $prefixes
     *
     * @return string|array<int,string|array<string,string>>
     */
    private function context(string $contextUrl, array $prefixes): string|array
    {
        $this->assertContext($contextUrl);

        if ($prefixes === []) {
            return $contextUrl;
        }

        foreach ($prefixes as $name => $iri) {
            if (!is_string($name) || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name) !== 1) {
                throw new \InvalidArgumentException('A JSON-LD prefix name must be a simple term.');
            }
            if (!is_string($iri) || filter_var($iri, FILTER_VALIDATE_URL) === false) {
                throw new \InvalidArgumentException(sprintf('The JSON-LD prefix "%s" must map to an absolute IRI.', $name));
            }
        }

        return [$contextUrl, $prefixes];
    }

    private function assertContext(string $contextUrl): void
    {
        if (trim($contextUrl) === '' || !filter_var($contextUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('A valid JSON-LD @context URL is required.');
        }
    }
}
