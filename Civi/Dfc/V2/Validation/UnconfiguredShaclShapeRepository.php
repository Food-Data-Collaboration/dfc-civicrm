<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Validation;

/**
 * The repository used when no shape directory is configured.
 *
 * ============================================================================
 * WHY A NAMED FAILURE RATHER THAN A PATH THAT DOES NOT EXIST
 * ============================================================================
 * A deployment with no `dfc_shacl_directory` must fail closed — that is not in
 * question. What matters is that it fails with a message saying so, and that it fails
 * at the SHACL stage rather than at pipeline construction:
 *
 *   - **Not at construction.** The pipeline is built before the request is
 *     authenticated, so a constructor that threw would answer 500 to an unauthenticated
 *     request instead of 401. The client would learn about a server configuration
 *     problem it cannot fix, and would not learn that its credential was missing.
 *   - **Not by pointing at a temp path.** `sys_get_temp_dir() . '/something'` is an
 *     accident waiting to happen: if that directory is ever created, the "unavailable"
 *     repository starts reading whatever is in it. A named class cannot be created by
 *     accident.
 *
 * {@see ShaclValidationStage} turns this into a 500 with the configuration message,
 * after authentication and JSON-LD parsing have run.
 *
 * @package Civi\Dfc
 */
final class UnconfiguredShaclShapeRepository implements ShaclShapeRepositoryInterface
{
    public function turtle(string $graph): string
    {
        throw new ShaclShapeUnavailableException(
            'No SHACL shape directory is configured. Set dfc_shacl_directory (or DFC_SHACL_DIRECTORY) to a '
            . 'directory containing dfc_business.shacl.ttl and dfc_technical.shacl.ttl. Validation fails closed '
            . 'rather than accepting documents no shape was applied to.'
        );
    }

    /** @return list<string> */
    public function graphs(): array
    {
        // Non-empty on purpose: the failure must come from turtle(), whose message
        // names the setting, not from the stage's generic "no graphs" branch.
        return ['business', 'technical'];
    }
}
