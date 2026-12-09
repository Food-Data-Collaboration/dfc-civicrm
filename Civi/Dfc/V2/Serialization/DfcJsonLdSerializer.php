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
 */
final class DfcJsonLdSerializer
{
    public const CONTENT_TYPE = 'application/ld+json; charset=UTF-8';

    /** Single-node document. */
    public function document(array $node, string $contextUrl): array
    {
        $this->assertContext($contextUrl);
        return ['@context' => $contextUrl] + $node;
    }

    /** Multi-node graph document. */
    public function graph(array $nodes, string $contextUrl, ?string $id = null): array
    {
        $this->assertContext($contextUrl);
        $document = ['@context' => $contextUrl, '@graph' => array_values($nodes)];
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

    public function encodeNode(array $node, string $contextUrl): string
    {
        return $this->encode($this->document($node, $contextUrl));
    }

    public function encodeGraph(array $nodes, string $contextUrl): string
    {
        return $this->encode($this->graph($nodes, $contextUrl));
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

    private function assertContext(string $contextUrl): void
    {
        if (trim($contextUrl) === '' || !filter_var($contextUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('A valid JSON-LD @context URL is required.');
        }
    }
}
