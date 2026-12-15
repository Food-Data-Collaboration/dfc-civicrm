<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Policy;

use Civi\Dfc\Test\Security\JwtFactory;
use Civi\Dfc\Test\Security\OidcHarness;
use Civi\Dfc\V2\Controller\Error\ErrorCode;
use Civi\Dfc\V2\Policy\CiviCrmContactPipelineFactory;
use Civi\Dfc\V2\Policy\CiviCrmPermissionCheckerInterface;
use Civi\Dfc\V2\Policy\DenyAllCiviCrmPermissions;
use Civi\Dfc\V2\Policy\StaticAuthorizationHeader;
use Civi\Dfc\V2\Security\BearerAuthenticator;
use Civi\Dfc\V2\Security\DfcAction;
use Civi\Dfc\V2\Security\DfcPermission;
use Civi\Dfc\V2\Security\DfcSurface;
use Civi\Dfc\V2\Security\ScopePermissionRegistry;
use Civi\Dfc\V2\Validation\ShaclShapeUnavailableException;
use Civi\Dfc\V2\Validation\ValidationContext;
use Civi\Dfc\V2\Validation\ValidationPipeline;
use Civi\Dfc\V2\Validation\ValidationStage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The production CP-3 pipeline: the PRD's stage order, and the ordering of failures.
 *
 * ============================================================================
 * THE ASSERTION THAT MATTERS MOST
 * ============================================================================
 * {@see testAnUnauthenticatedRequestNeverReachesTheShapeLoader()}. A missing shape
 * directory is a deployment fault (500), and an unauthenticated request is a client
 * fault (401). If the pipeline loaded shapes before authenticating, every anonymous
 * probe would learn that this deployment is misconfigured — and a caller with a bad
 * token would be told to fix the server instead of their credential. The stage order
 * is therefore asserted by its CONSEQUENCES, not only by the enum.
 */
#[CoversClass(CiviCrmContactPipelineFactory::class)]
final class CiviCrmContactPipelineFactoryTest extends TestCase
{
    private const KID = 'pipeline-factory-kid';

    private OidcHarness $harness;

    private BearerAuthenticator $authenticator;

    private string $shapeDirectory;

    protected function setUp(): void
    {
        $this->harness = OidcHarness::build(self::KID);

        // The standard registry grants no write. This suite is about ordering, so the
        // deployment-populated role grant is supplied explicitly here rather than
        // assumed to exist in production.
        $this->authenticator = new BearerAuthenticator(
            $this->harness->extractor,
            $this->harness->validator,
            ScopePermissionRegistry::standard()
                ->withRoleGrant('dfc-writer', DfcPermission::WRITE_DATA, DfcSurface::ORGANIZATION)
        );

        $this->shapeDirectory = sys_get_temp_dir() . '/dfc-shacl-pipeline-' . bin2hex(random_bytes(6));
        mkdir($this->shapeDirectory);

        $fixture = (string) file_get_contents(__DIR__ . '/../../fixtures/security/shacl/organization-fixture.shacl.ttl');
        file_put_contents($this->shapeDirectory . '/dfc_business.shacl.ttl', $fixture);
        file_put_contents($this->shapeDirectory . '/dfc_technical.shacl.ttl', $fixture);
    }

    protected function tearDown(): void
    {
        foreach (['dfc_business.shacl.ttl', 'dfc_technical.shacl.ttl'] as $file) {
            @unlink($this->shapeDirectory . '/' . $file);
        }
        @rmdir($this->shapeDirectory);
    }

    public function testThePipelineRegistersEveryStageInThePrdOrder(): void
    {
        $pipeline = $this->pipeline($this->shapeDirectory);

        self::assertSame([
            ValidationStage::AUTHENTICATION,
            ValidationStage::JSON_LD_PARSE,
            ValidationStage::DFC_TYPE_SCHEMA,
            ValidationStage::SHACL,
            ValidationStage::IDENTITY_RESOLUTION,
            ValidationStage::AUTHORIZATION,
        ], $pipeline->stages());

        self::assertSame([], $pipeline->missingRequiredStages());
    }

    public function testAValidRequestPassesThroughEveryStage(): void
    {
        $run = $this->pipeline($this->shapeDirectory)->run($this->write(self::organization()));

        self::assertFalse($run->isRejected());
        self::assertTrue($run->context()->isValidated());
        self::assertTrue($run->context()->assertMayMutate() === NULL);
    }

    public function testAnUnauthenticatedRequestNeverReachesTheShapeLoader(): void
    {
        // No shape directory is configured, so the SHACL stage WOULD fail with a 500.
        // Authentication must get there first and answer 401.
        $pipeline = CiviCrmContactPipelineFactory::pipeline(
            $this->authenticator,
            DfcSurface::ORGANIZATION,
            DfcAction::WRITE,
            new AllowAllCiviCrmPermissions(),
            '',
            null,
            StaticAuthorizationHeader::absent()
        );

        $run = $pipeline->run($this->write(self::organization()));

        self::assertTrue($run->isRejected());
        self::assertSame(401, $run->error()->status());
        self::assertSame(ErrorCode::AUTHENTICATION_REQUIRED, $run->error()->code());
        self::assertSame(ValidationStage::AUTHENTICATION, $run->stoppingStage());
    }

    public function testAMissingShapeDirectoryIsA500AfterAuthentication(): void
    {
        // The same missing directory, with a valid token: now the deployment fault is
        // the correct answer, and it is not turned into a pass.
        $this->expectException(ShaclShapeUnavailableException::class);
        $this->expectExceptionMessageMatches('/No SHACL shape directory is configured/');

        $this->pipeline('')->run($this->write(self::organization()));
    }

    public function testTheAuthorizationStageRunsLastAndCanDeny(): void
    {
        $pipeline = CiviCrmContactPipelineFactory::pipeline(
            $this->authenticator,
            DfcSurface::ORGANIZATION,
            DfcAction::WRITE,
            new DenyAllCiviCrmPermissions(),
            $this->shapeDirectory,
            // A resolvable reference, so the only reason left to fail is the
            // authorisation stage this test is about.
            static fn (string $id): bool => true,
            StaticAuthorizationHeader::bearer($this->validToken())
        );

        $run = $pipeline->run($this->write(self::organization()));

        self::assertTrue($run->isRejected());
        self::assertSame(403, $run->error()->status());
        self::assertSame(ValidationStage::AUTHORIZATION, $run->stoppingStage());
    }

    public function testAnUnresolvableReferenceIsRejectedBeforeAuthorization(): void
    {
        $document = self::organization();
        $document['dfc-b:hasMainContact'] = ['@id' => 'https://platform.example/dfc/v2/persons/unknown'];

        $run = $this->pipeline($this->shapeDirectory, static fn (string $id): bool => false)
            ->run($this->write($document));

        self::assertTrue($run->isRejected());
        self::assertSame(422, $run->error()->status());
        self::assertSame(ValidationStage::IDENTITY_RESOLUTION, $run->stoppingStage());
    }

    // -- Helpers --------------------------------------------------------------

    private function pipeline(
        string $shapeDirectory,
        ?callable $externalReferenceResolver = null
    ): ValidationPipeline {
        return CiviCrmContactPipelineFactory::pipeline(
            $this->authenticator,
            DfcSurface::ORGANIZATION,
            DfcAction::WRITE,
            new AllowAllCiviCrmPermissions(),
            $shapeDirectory,
            $externalReferenceResolver ?? static fn (string $id): bool => true,
            StaticAuthorizationHeader::bearer($this->validToken())
        );
    }

    private function validToken(): string
    {
        return JwtFactory::accessToken(self::KID, [
            'scope' => 'openid ReadEnterprise roles',
            'realm_access' => ['roles' => ['dfc-writer']],
        ]);
    }

    private function write(array $document): ValidationContext
    {
        // The context itself carries no principal: the AUTHENTICATION stage builds it
        // from the header, which is the wiring this test exists to exercise.
        return ValidationContext::write(
            OidcHarness::releaseConfig(),
            'POST',
            'https://platform.example/dfc/v2/organizations',
            (string) json_encode($document, JSON_THROW_ON_ERROR)
        );
    }

    private static function organization(): array
    {
        return [
            '@context' => ['dfc-b' => 'https://w3id.org/dfc/ontology/src/DFC_BusinessOntology.owl#'],
            '@id' => 'https://platform.example/dfc/v2/organizations/farm',
            '@type' => 'dfc-b:Organization',
            'dfc-b:name' => 'Acme Foods',
            'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/rachel'],
        ];
    }
}

final class AllowAllCiviCrmPermissions implements CiviCrmPermissionCheckerInterface
{
    public function hasPermission(DfcPermission $permission): bool
    {
        return TRUE;
    }
}
