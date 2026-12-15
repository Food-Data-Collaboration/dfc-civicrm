<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

use Civi\Dfc\V2\Security\DfcPermission;

/**
 * Asks CiviCRM's permission backend about the CURRENT request's user.
 *
 * ============================================================================
 * WHY `CRM_Core_Permission::check()` AND NOT A ROUTE `access_callback`
 * ============================================================================
 * The route's own callback answers "may this request enter the page". That is not
 * the same question as "does this identity hold `access dfc api`", and a route that
 * is reachable by an anonymous user must not become a data surface because the
 * menu item was misconfigured. So the permission is checked here, by name, at the
 * point the decision is made.
 *
 * ============================================================================
 * FAIL CLOSED
 * ============================================================================
 * No CiviCRM class (the unit suite), an unavailable permission store, or a thrown
 * exception all answer FALSE. "I could not check" is never "allowed".
 *
 * No impersonation and no override parameter: the CMS user is whatever the request
 * resolved to, and this class has no way to ask about somebody else.
 *
 * @package Civi\Dfc
 */
final class CiviCrmPermissionChecker implements CiviCrmPermissionCheckerInterface
{
    public function hasPermission(DfcPermission $permission): bool
    {
        if (!class_exists(\CRM_Core_Permission::class)) {
            return FALSE;
        }

        try {
            return (bool) \CRM_Core_Permission::check($permission->value);
        } catch (\Throwable $unavailable) {
            return FALSE;
        }
    }
}
