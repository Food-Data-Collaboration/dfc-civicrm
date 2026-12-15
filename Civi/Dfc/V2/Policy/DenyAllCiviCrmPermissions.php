<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

use Civi\Dfc\V2\Security\DfcPermission;

/**
 * Denies every permission.
 *
 * The honest default for a pipeline that has not been wired to a CiviCRM
 * deployment, and the double the tests use when the CiviCRM half is not the thing
 * under test. It exists as a named class rather than a closure so a production
 * wiring mistake that leaves it in place is visible in a stack trace.
 *
 * @package Civi\Dfc
 */
final class DenyAllCiviCrmPermissions implements CiviCrmPermissionCheckerInterface
{
    public function hasPermission(DfcPermission $permission): bool
    {
        return FALSE;
    }
}
