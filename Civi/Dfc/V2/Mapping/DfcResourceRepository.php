<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

use Civi\Api4\DfcResource;
use Civi\Dfc\V2\Controller\Serialisation\CanonicalJson;

/**
 * Extension-owned JSON-LD resource persistence.
 *
 * CREATE + READ only. No matching, update, replacement, merge, conflict
 * resolution, product/order, silent data loss, or Civi/LWA projection. Caller
 * supplies `@id`, `@type`, all predicates; CiviCRM stores canonical JSON-LD.
 * Unique `@id` collisions are errors, not silently updated.
 */
final class DfcResourceRepository
{
    /** @param array<string,mixed> $node @return array<string,mixed> */
    public function create(array $node, string $container = '', bool $checkPermissions = true, ?int $ownerId = null): array
    {
        $this->validateNode($node);

        $id = (string) ($node['@id'] ?? $node['id'] ?? '');
        $type = $this->primaryType($node['@type'] ?? $node['type'] ?? null);
        $json = CanonicalJson::encode($node);

        $created = DfcResource::create($checkPermissions)
            ->setValues([
                'semantic_id' => $id,
                'dfc_type' => $type,
                'container' => $container === '' ? NULL : $container,
                'owner_id' => $ownerId,
                'json_ld' => $json,
            ])
            ->execute()
            ->first();

        return ['id' => (int) ($created['id'] ?? 0), 'node' => $node, 'row_id' => (int) ($created['id'] ?? 0)];
    }

    /**
     * Create every node in a JSON-LD document atomically. Original `@context`
     * is retained inside nodes when supplied; output serializer adds release
     * context without overwriting conflicting node-level context.
     *
     * @param array<string,mixed> $document @return list<array<string,mixed>>
     */
    public function createGraph(array $document, string $container = '', bool $checkPermissions = true): array
    {
        $nodes = [];
        if (isset($document['@graph'])) {
            if (!is_array($document['@graph']) || !array_is_list($document['@graph'])) {
                throw new InvalidGeoJsonException('@graph must be a list.');
            }
            $nodes = $document['@graph'];
        } else {
            $nodes = [$document];
        }
        if ($nodes === []) {
            return [];
        }

        $transaction = new \CRM_Core_Transaction();
        try {
            $created = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    throw new InvalidGeoJsonException('Every @graph member must be a node object.');
                }
                // Source `@context` applies to graph members; retain it rather
                // than silently stripping it. Output normally wraps @context
                // only if member doesn't already define its own.
                $created[] = $this->create($node, $container, $checkPermissions)['node'];
            }
            return $created;
        } catch (\Throwable $e) {
            $transaction->rollback();
            throw $e;
        }
    }

    /** @return array<string,mixed>|null */
    public function findById(string $semanticId, bool $checkPermissions = true): ?array
    {
        $row = DfcResource::get($checkPermissions)
            ->addWhere('semantic_id', '=', $semanticId)
            ->addSelect('json_ld', 'semantic_id', 'dfc_type', 'container', 'owner_id')
            ->setLimit(1)
            ->execute()
            ->first();
        if ($row === null) {
            return null;
        }
        $node = json_decode((string) $row['json_ld'], true, 512, JSON_THROW_ON_ERROR);
        return is_array($node) ? $node : null;
    }

    /** @return list<array<string,mixed>> */
    public function list(string $container = '', ?string $dfcType = NULL, bool $checkPermissions = true): array
    {
        $query = DfcResource::get($checkPermissions)->addSelect('json_ld');
        if ($container !== '') {
            $query->addWhere('container', '=', $container);
        }
        if ($dfcType !== NULL) {
            $query->addWhere('dfc_type', '=', $dfcType);
        }
        $query->addOrderBy('id', 'ASC');
        $nodes = [];
        foreach ($query->execute() as $row) {
            if (!is_array($row) || !isset($row['json_ld'])) {
                continue;
            }
            $node = json_decode((string) $row['json_ld'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($node)) {
                $nodes[] = $node;
            }
        }
        return $nodes;
    }

    /** @return list<string> */
    public function memberIds(string $container, bool $checkPermissions = true): array
    {
        $query = DfcResource::get($checkPermissions)
            ->addWhere('container', '=', $container)
            ->addSelect('semantic_id')
            ->addOrderBy('id', 'ASC');
        $ids = [];
        foreach ($query->execute() as $row) {
            if (isset($row['semantic_id']) && is_string($row['semantic_id'])) {
                $ids[] = $row['semantic_id'];
            }
        }
        return $ids;
    }

    /** @param array<string,mixed> $node */
    private function validateNode(array $node): void
    {
        $id = $node['@id'] ?? $node['id'] ?? null;
        if (!is_scalar($id) || trim((string) $id) === '') {
            throw new InvalidGeoJsonException('DFC resource @id is required for persistence.');
        }
        if (str_contains((string) $id, 'PLACEHOLDER-') || str_starts_with((string) $id, '${')) {
            throw new InvalidGeoJsonException('Generated placeholder @id cannot be persisted.');
        }

        $rawType = $node['@type'] ?? $node['type'] ?? null;
        $types = is_array($rawType) ? $rawType : [$rawType];
        if ($types === []) {
            throw new InvalidGeoJsonException('DFC resource @type is required.');
        }
        foreach ($types as $type) {
            if (!is_string($type) || trim($type) === '') {
                throw new InvalidGeoJsonException('DFC resource @type must be a non-empty string or list.');
            }
            if (DfcResourceShape::rejects($type)) {
                throw new InvalidGeoJsonException(sprintf('Unsupported or out-of-scope DFC @type "%s"; no partial persist.', $type));
            }
        }

        if (isset($node['@graph'])) {
            throw new InvalidGeoJsonException('Use createGraph() for documents; @graph cannot be stored as a single node.');
        }
    }

    private function primaryType(mixed $type): string
    {
        if (is_array($type)) {
            $type = $type[0] ?? '';
        }
        return is_string($type) ? $type : '';
    }
}
