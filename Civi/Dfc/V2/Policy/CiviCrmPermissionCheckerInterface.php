<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

use Civi\Dfc\V2\Security\DfcPermission;

/**
 * The CiviCRM half of an authorisation decision.
 *
 * A separate interface, rather than a static call to `CRM_Core_Permission`, because
 * the unit suite has no CiviCRM bootstrap and because a test must be able to deny
 * exactly one permission and prove the pipeline noticed. Production is
 * {@see CiviCrmPermissionChecker}; tests and pre-bootstrap pipelines use
 * {@see DenyAllCiviCrmPermissions} or a recording double.
 *
 * @package Civi\Dfc
 */
interface CiviCrmPermissionCheckerInterface
{
    public function hasPermission(DfcPermission $permission): bool;
}
