<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Policy;

use Civi\Dfc\Test\Security\JwtFactory;
use Civi\Dfc\Test\Security\OidcHarness;
use Civi\Dfc\V2\Controller\Error\ErrorCode;
use Civi\Dfc\V2\Policy\AuthorizationStage;
use Civi\Dfc\V2\Policy\CiviCrmPermissionChecker;
use Civi\Dfc\V2\Policy\CiviCrmPermissionCheckerInterface;
use Civi\Dfc\V2\Policy\DenyAllCiviCrmPermissions;
use Civi\Dfc\V2\Security\AccessTokenClaims;
use Civi\Dfc\V2\Security\AuthenticatedPrincipal;
use Civi\Dfc\V2\Security\DfcAction;
use Civi\Dfc\V2\Security\DfcPermission;
use Civi\Dfc\V2\Security\DfcSurface;
use Civi\Dfc\V2\Security\ScopePermissionRegistry;
use Civi\Dfc\V2\Validation\ValidationContext;
use Civi\Dfc\V2\Validation\ValidationStage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The AUTHORIZATION stage: the token's grant AND the CiviCRM permission, both.
 *
 * ============================================================================
 * THE TWO QUESTIONS, AND WHY NEITHER MAY STAND IN FOR THE OTHER
 * ============================================================================
 * "May this client use the DFC API" is a CiviCRM permission (`access dfc api`) and
 * "may this identity write an Organization" is a scope/role grant. A token cannot
 * confer the first — {@see ScopePermissionRegistry} has no way to express it — so a
 * deployment that revoked `access dfc api` must be obeyed even when the token carries
 * `ReadEnterprise`. This suite asserts that in both directions:
 *
 *   - a token with the data permission still fails when CiviCRM denies the API;
 *   - a CiviCRM user with every permission still fails when the token grants nothing.
 *
 * ============================================================================
 * A MISSING PRINCIPAL IS A 403, NOT A 401
 * ============================================================================
 * The authentication stage is where "no credential" becomes a challenge. By the time
 * this stage runs, a request with no principal is one the surface did not require a
 * token for, so the denial is "you are not authorised", not "authenticate".
 */
#[CoversClass(AuthorizationStage::class)]
#[CoversClass(CiviCrmPermissionChecker::class)]
#[CoversClass(DenyAllCiviCrmPermissions::class)]
final class AuthorizationStageTest extends TestCase
{
    private const KID = 'authorization-stage-kid';

    private OidcHarness $harness;

    protected function setUp(): void
    {
        $this->harness = OidcHarness::build(self::KID);
    }

    // -- Passing --------------------------------------------------------------

    public function testAReadGrantWithTheCivicrmPermissionsPasses(): void
    {
        $checker = new RecordingPermissionChecker();

        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::READ, $checker)->run(
            $this->write($this->principal('openid ReadEnterprise'))
        );

        self::assertTrue($result->isPassed());
        self::assertSame(ValidationStage::AUTHORIZATION, $result->stage());
        self::assertSame(['access dfc api', 'read dfc data'], $checker->asked);
    }

    public function testAWriteGrantSuppliedByARolePasses(): void
    {
        // The realm advertises no write scope. The only honest source of write access
        // is a deployment-populated role, so that is what this asserts.
        $registry = ScopePermissionRegistry::standard()
            ->withRoleGrant('dfc-editor', DfcPermission::WRITE_DATA, DfcSurface::ORGANIZATION);

        $checker = new RecordingPermissionChecker();

        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::WRITE, $checker, $registry)->run(
            $this->write($this->principal('openid roles', ['dfc-editor'], $registry))
        );

        self::assertTrue($result->isPassed());
        self::assertSame(['access dfc api', 'write dfc data'], $checker->asked);
    }

    public function testAnAdministerGrantSuppliesTheLowerPermissionsToo(): void
    {
        $registry = ScopePermissionRegistry::standard()
            ->withRoleGrant('dfc-admin', DfcPermission::ADMINISTER, null);

        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::WRITE, new RecordingPermissionChecker(), $registry)
            ->run($this->write($this->principal('openid roles', ['dfc-admin'], $registry)));

        self::assertTrue($result->isPassed());
    }

    // -- Failing on the token ------------------------------------------------

    public function testAMissingPrincipalIsDenied(): void
    {
        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::READ)->run($this->write(null));

        self::assertDenied($result);
    }

    public function testAPrincipalWithNoGrantIsDenied(): void
    {
        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::READ)->run(
            $this->write($this->principal('openid profile email'))
        );

        self::assertDenied($result);
    }

    public function testAReadGrantDoesNotPermitAWrite(): void
    {
        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::WRITE)->run(
            $this->write($this->principal('openid ReadEnterprise'))
        );

        self::assertDenied($result);
    }

    public function testAGrantOnAnotherSurfaceIsNotAGrantHere(): void
    {
        // ReadEnterprise reads Organizations. It must not read Addresses, even though
        // both are DFC data.
        $result = $this->stage(DfcSurface::ADDRESS, DfcAction::READ)->run(
            $this->write($this->principal('openid ReadEnterprise'))
        );

        self::assertDenied($result);
    }

    // -- Failing on CiviCRM --------------------------------------------------

    public function testAValidTokenStillFailsWhenCivicrmDeniesTheApiPermission(): void
    {
        // This is the separation the registry exists to keep: nothing a token can
        // carry confers `access dfc api`.
        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::READ, new DenyAllCiviCrmPermissions())
            ->run($this->write($this->principal('openid ReadEnterprise')));

        self::assertDenied($result);
    }

    public function testTheApiPermissionIsCheckedFirstAndShortCircuits(): void
    {
        // The data permission is not asked about once the API gate has failed. That
        // is both cheaper and more honest in the audit log: the request was refused
        // for a reason the client can act on.
        $checker = new RecordingPermissionChecker(['access dfc api']);

        $result = $this->stage(DfcSurface::ORGANIZATION, DfcAction::READ, $checker)
            ->run($this->write($this->principal('openid ReadEnterprise')));

        self::assertDenied($result);
        self::assertSame(['access dfc api'], $checker->asked);
    }

    public function testTheDefaultCheckerFailsClosedWithoutACivicrmBootstrap(): void
    {
        // The unit suite has no CRM_Core_Permission. "Cannot check" is "no".
        self::assertFalse((new CiviCrmPermissionChecker())->hasPermission(DfcPermission::ACCESS_API));
    }

    // -- Helpers --------------------------------------------------------------

    private function stage(
        DfcSurface $surface,
        DfcAction $action,
        ?CiviCrmPermissionCheckerInterface $checker = null,
        ?ScopePermissionRegistry $registry = null
    ): AuthorizationStage {
        return new AuthorizationStage($surface, $action, $checker ?? new RecordingPermissionChecker());
    }

    private function write(?AuthenticatedPrincipal $principal): ValidationContext
    {
        $context = ValidationContext::write(
            OidcHarness::releaseConfig(),
            'POST',
            'https://platform.example/dfc/v2/organizations',
            '{}'
        );

        return $principal === null ? $context : $context->withPrincipal($principal);
    }

    /**
     * @param list<string> $roles
     */
    private function principal(
        string $scope,
        array $roles = [],
        ?ScopePermissionRegistry $registry = null
    ): AuthenticatedPrincipal {
        $claims = $this->harness->validator->validate(
            JwtFactory::accessToken(self::KID, [
                'scope' => $scope,
                'realm_access' => ['roles' => $roles],
            ])
        );

        return new AuthenticatedPrincipal($claims, ($registry ?? ScopePermissionRegistry::standard())->grantsFor($claims));
    }

    private static function assertDenied(\Civi\Dfc\V2\Validation\ValidationResult $result): void
    {
        self::assertTrue($result->isFailed());
        self::assertSame(403, $result->error()->status());
        self::assertSame(ErrorCode::PERMISSION_DENIED, $result->error()->code());
    }
}

/**
 * A permission checker that records what it was asked and can deny selected names.
 */
final class RecordingPermissionChecker implements CiviCrmPermissionCheckerInterface
{
    /** @var list<string> */
    public array $asked = [];

    /** @param list<string> $denied */
    public function __construct(private readonly array $denied = [])
    {
    }

    public function hasPermission(DfcPermission $permission): bool
    {
        $this->asked[] = $permission->value;

        return !in_array($permission->value, $this->denied, true);
    }
}
