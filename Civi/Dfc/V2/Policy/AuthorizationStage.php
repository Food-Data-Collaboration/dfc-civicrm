<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Security\DfcAction;
use Civi\Dfc\V2\Security\DfcSurface;
use Civi\Dfc\V2\Security\ScopePermissionRegistry;
use Civi\Dfc\V2\Validation\ValidationContext;
use Civi\Dfc\V2\Validation\ValidationResult;
use Civi\Dfc\V2\Validation\ValidationStage;

/**
 * The AUTHORIZATION stage: both authorities must agree, and it mutates nothing.
 *
 * ============================================================================
 * TWO QUESTIONS, ONE ANSWER, NO SHORTCUTS
 * ============================================================================
 *  1. Does the authenticated principal's grant cover this SURFACE and ACTION?
 *     Owned by {@see ScopePermissionRegistry}, derived from the token.
 *  2. Does the current CiviCRM user hold the permissions the action requires?
 *     Owned by {@see CiviCrmPermissionCheckerInterface}, checked by name.
 *
 * A request passes only if BOTH say yes. Neither can stand in for the other:
 * a token cannot confer `access dfc api` (there is no scope or role that maps to
 * it), and a CiviCRM administrator cannot confer a DFC write grant by being an
 * administrator.
 *
 * ============================================================================
 * WHY A MISSING PRINCIPAL IS A 403 AND NOT A 401
 * ============================================================================
 * Authentication owns the 401. By the time this stage runs, a request with no
 * principal is one whose surface did not require a credential — so the correct
 * answer is "this identity may not do that", which is 403 `permission_denied`.
 *
 * ============================================================================
 * THE ORDER OF THE TWO CHECKS IS DELIBERATE
 * ============================================================================
 * The token grant is checked first because it is cheap and local. The CiviCRM
 * permission is checked second, and only for the permissions the action requires,
 * so a read never asks the permission store about writing. Both are logged by the
 * caller's audit layer from {@see \Civi\Dfc\V2\Security\AuthenticatedPrincipal::toArray()},
 * not invented here.
 *
 * @package Civi\Dfc
 */
final class AuthorizationStage implements \Civi\Dfc\V2\Validation\ValidationStageInterface
{
    private readonly CiviCrmPermissionCheckerInterface $permissions;

    public function __construct(
        private readonly DfcSurface $surface,
        private readonly DfcAction $action = DfcAction::WRITE,
        ?CiviCrmPermissionCheckerInterface $permissions = null
    ) {
        $this->permissions = $permissions ?? new CiviCrmPermissionChecker();
    }

    public function stage(): ValidationStage
    {
        return ValidationStage::AUTHORIZATION;
    }

    public function run(ValidationContext $context): ValidationResult
    {
        $principal = $context->principal();

        if ($principal === null || !$principal->isAllowed($this->surface, $this->action)) {
            return $this->denied();
        }

        foreach (ScopePermissionRegistry::requiredPermissionsFor($this->action) as $required) {
            if (!$this->permissions->hasPermission($required)) {
                return $this->denied();
            }
        }

        return ValidationResult::passed($this->stage());
    }

    private function denied(): ValidationResult
    {
        return ValidationResult::failed($this->stage(), ProtocolError::permissionDenied());
    }
}
