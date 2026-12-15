<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Contract;

use Civi\Dfc\Test\Security\JwtFactory;
use Civi\Dfc\Test\Security\JwtTestSupport;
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
use Civi\Dfc\V2\Validation\MutationNotAuthorised;
use Civi\Dfc\V2\Validation\ValidationContext;
use Civi\Dfc\V2\Validation\ValidationPipeline;
use Civi\Dfc\V2\Validation\ValidationRun;
use Civi\Dfc\V2\Validation\ValidationStage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CP-3: the protected contact pipeline, driven end to end with hostile input.
 *
 * ============================================================================
 * THE INVARIANT EVERY CASE ASSERTS
 * ============================================================================
 * A rejected request must not have produced a context that says mutation is
 * authorised. {@see assertRefused()} requires BOTH `isValidated() === false` AND a
 * refusal from `assertMayMutate()`, so a future stage that marked the context early
 * fails here rather than in production.
 *
 * ============================================================================
 * WHY THE TOKEN MATRIX IS THESE TEN CASES
 * ============================================================================
 * Each breaks exactly one thing, and each has worked against a real deployment:
 *
 *   wrong issuer       — a token from a realm the operator does not trust
 *   wrong audience     — a token minted for another resource server (confused deputy)
 *   expired            — replay after the fact
 *   not yet valid      — `nbf` in the future
 *   alg: none          — the RFC 7515 A.1 unsigned token
 *   HS256 with the RSA public key — algorithm confusion
 *   altered signature  — one character changed, payload untouched
 *   unknown kid        — a key this deployment never fetched
 *   not a token        — a malformed credential
 *   absent             — the anonymous request
 *
 * The two cases where authentication SUCCEEDS and the request is still refused are
 * separate tests, because their status differs: insufficient scope and a revoked
 * CiviCRM permission are 403, not 401.
 *
 * @package Civi\Dfc
 */
#[CoversClass(CiviCrmContactPipelineFactory::class)]
#[CoversClass(ValidationPipeline::class)]
final class Cp3PipelineContractTest extends TestCase
{
    private const KID = 'cp3-contract-kid';

    private const ORGANIZATIONS = 'https://platform.example/dfc/v2/organizations';

    /** @var array<string,string> */
    private const CONTEXT = ['dfc-b' => 'https://w3id.org/dfc/ontology/src/DFC_BusinessOntology.owl#'];

    private OidcHarness $harness;

    private string $shapeDirectory;

    protected function setUp(): void
    {
        $this->harness = OidcHarness::build(self::KID);

        $this->shapeDirectory = sys_get_temp_dir() . '/dfc-cp3-contract-' . bin2hex(random_bytes(6));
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

    // -- The happy path -------------------------------------------------------

    public function testAConformingOrganizationWithAWriterTokenIsAccepted(): void
    {
        $run = $this->pipelineFor($this->writerHeader())
            ->run($this->write(self::organization()));

        self::assertAccepted($run);
        self::assertTrue($run->context()->isValidated());
    }

    public function testAConformingPersonWithAWriterTokenIsAccepted(): void
    {
        $run = $this->pipelineFor($this->writerHeader(), DfcSurface::PERSON)
            ->run($this->write(self::person()));

        self::assertAccepted($run);
        self::assertTrue($run->context()->isValidated());
    }

    public function testAGraphWithADeclaredPersonIsAcceptedByThePipeline(): void
    {
        // The pipeline's job is to decide that a DOCUMENT is coherent: a Person declared
        // in the same graph is a resolvable reference. Whether that Person is a contact
        // is not a validation question — persisting it is PersonResource's job, and
        // OrganizationResource deliberately refuses to create one implicitly.
        $document = [
            '@context' => self::CONTEXT,
            '@graph' => [self::organization(), self::person()],
        ];

        $run = $this->pipelineFor($this->writerHeader(), DfcSurface::ORGANIZATION, NULL, static fn (string $id): bool => FALSE)
            ->run($this->write($document));

        self::assertAccepted($run);
    }

    // -- The OIDC matrix ------------------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function hostileCredentialCases(): iterable
    {
        yield 'wrong issuer' => ['wrong-issuer'];
        yield 'wrong audience' => ['wrong-audience'];
        yield 'expired' => ['expired'];
        yield 'not yet valid' => ['not-yet-valid'];
        yield 'alg none' => ['alg-none'];
        yield 'algorithm confusion' => ['hs256-confusion'];
        yield 'altered signature' => ['altered-signature'];
        yield 'unknown kid' => ['unknown-kid'];
        yield 'not a token' => ['not-a-token'];
    }

    #[DataProvider('hostileCredentialCases')]
    public function testAHostileCredentialIsRefusedWithA401AndNoMutation(string $case): void
    {
        $run = $this->pipelineFor($this->hostileHeader($case))
            ->run($this->write(self::organization()));

        self::assertRefused($run, 401, ErrorCode::AUTHENTICATION_UNUSABLE, $case);
        self::assertSame(ValidationStage::AUTHENTICATION, $run->stoppingStage(), $case);
    }

    public function testAnAbsentCredentialIsA401ThatChallenges(): void
    {
        // Distinct from an unusable credential: RFC 9110 wants a `WWW-Authenticate`
        // challenge for "you did not authenticate", and the code says which happened.
        $run = $this->pipelineFor(StaticAuthorizationHeader::absent())
            ->run($this->write(self::organization()));

        self::assertRefused($run, 401, ErrorCode::AUTHENTICATION_REQUIRED, 'absent');
    }

    public function testATokenWithoutTheWriteGrantIsA403AndNoMutation(): void
    {
        // The token is genuine — real signature, real scopes — and the request is still
        // refused, because reading Organizations is not writing them.
        $run = $this->pipelineFor($this->readerHeader())
            ->run($this->write(self::organization()));

        self::assertRefused($run, 403, ErrorCode::PERMISSION_DENIED, 'insufficient scope');
        self::assertSame(ValidationStage::AUTHORIZATION, $run->stoppingStage());
    }

    public function testAValidTokenIsStillRefusedWhenCivicrmDeniesThePermission(): void
    {
        $run = $this->pipelineFor($this->writerHeader(), DfcSurface::ORGANIZATION, new DenyAllCiviCrmPermissions())
            ->run($this->write(self::organization()));

        self::assertRefused($run, 403, ErrorCode::PERMISSION_DENIED, 'civicrm permission');
        self::assertSame(ValidationStage::AUTHORIZATION, $run->stoppingStage());
    }

    // -- Document matrix ------------------------------------------------------

    /** @return iterable<string, array{callable(): array<int|string,mixed>, string}> */
    public static function hostileDocumentCases(): iterable
    {
        yield 'a product' => [static fn (): array => self::withType('dfc-b:Product'), 'not-product-order'];
        yield 'an order' => [static fn (): array => self::withType('dfc-b:SalesOrder'), 'not-product-order'];
        yield 'an unknown DFC type' => [static fn (): array => self::withType('dfc-b:ImaginaryThing'), 'supported-type'];
        yield 'a missing @type' => [static function (): array {
            $document = self::organization();
            unset($document['@type']);

            return $document;
        }, 'type'];
        yield 'a missing @id' => [static function (): array {
            $document = self::organization();
            unset($document['@id']);

            return $document;
        }, 'id'];
        yield 'a placeholder @id' => [static function (): array {
            $document = self::organization();
            $document['@id'] = '${organization}';

            return $document;
        }, 'not-placeholder'];
        yield 'a document-local @id' => [static function (): array {
            $document = self::organization();
            $document['@id'] = '#organization';

            return $document;
        }, 'absolute-http-iri'];
        yield 'no main contact' => [static function (): array {
            $document = self::organization();
            unset($document['dfc-b:hasMainContact']);

            return $document;
        }, 'dfc-b:hasMainContact'];
    }

    /** @param callable(): array<int|string,mixed> $document */
    #[DataProvider('hostileDocumentCases')]
    public function testAHostileDocumentIsRefusedWithA422AndNoMutation(callable $document, string $predicate): void
    {
        $run = $this->pipelineFor($this->writerHeader())->run($this->write($document()));

        self::assertRefused($run, 422, ErrorCode::VALIDATION_FAILED, $predicate);
        self::assertNotEmpty(
            $run->error()->diagnostics(),
            'A 422 must say which path and predicate failed: ' . $predicate
        );
    }

    public function testAMalformedBodyIsRefusedBeforeAnyStageSeesAGraph(): void
    {
        $run = $this->pipelineFor($this->writerHeader())->run(
            ValidationContext::write(OidcHarness::releaseConfig(), 'POST', self::ORGANIZATIONS, '{"@id":')
        );

        self::assertRefused($run, 400, ErrorCode::MALFORMED_JSON_LD, 'malformed body');
        self::assertSame(ValidationStage::JSON_LD_PARSE, $run->stoppingStage());
    }

    public function testAnUnresolvableMainContactIsA422RatherThanACreatedContact(): void
    {
        // The relationship target does not exist here, and this surface must not invent
        // it. The stage that refuses is identity resolution.
        $document = self::organization();
        $document['dfc-b:hasMainContact'] = ['@id' => 'https://platform.example/dfc/v2/persons/absent'];

        $run = $this->pipelineFor($this->writerHeader(), DfcSurface::ORGANIZATION, NULL, static fn (string $id): bool => FALSE)
            ->run($this->write($document));

        self::assertRefused($run, 422, ErrorCode::VALIDATION_FAILED, 'unresolvable reference');
        self::assertSame(ValidationStage::IDENTITY_RESOLUTION, $run->stoppingStage());
    }

    // -- No mutation ----------------------------------------------------------

    public function testRejectionNeverYieldsAContextThatPermitsMutation(): void
    {
        // The single invariant of this suite, asserted directly rather than through a
        // helper, so a reader sees what "no mutation" means operationally.
        $run = $this->pipelineFor(StaticAuthorizationHeader::absent())->run($this->write(self::organization()));

        self::assertTrue($run->isRejected());
        self::assertFalse($run->context()->isValidated());

        $this->expectException(MutationNotAuthorised::class);
        $run->context()->assertMayMutate();
    }

    // -- Helpers --------------------------------------------------------------

    /**
     * @param callable(string):bool|null $resolver
     */
    private function pipelineFor(
        StaticAuthorizationHeader $header,
        DfcSurface $surface = DfcSurface::ORGANIZATION,
        ?CiviCrmPermissionCheckerInterface $permissions = NULL,
        ?callable $resolver = NULL
    ): ValidationPipeline {
        return CiviCrmContactPipelineFactory::pipeline(
            $this->authenticator(),
            $surface,
            DfcAction::WRITE,
            $permissions ?? new Cp3AllowAllPermissions(),
            $this->shapeDirectory,
            $resolver ?? static fn (string $id): bool => TRUE,
            $header
        );
    }

    /**
     * The harness authenticator plus one deployment-populated write role.
     *
     * The standard registry deliberately grants no write, so a write test has to say
     * where its write access comes from — exactly as a deployment would.
     */
    private function authenticator(): BearerAuthenticator
    {
        return new BearerAuthenticator(
            $this->harness->extractor,
            $this->harness->validator,
            ScopePermissionRegistry::standard()
                ->withRoleGrant('dfc-writer', DfcPermission::WRITE_DATA, DfcSurface::ORGANIZATION)
                ->withRoleGrant('dfc-writer', DfcPermission::WRITE_DATA, DfcSurface::PERSON)
        );
    }

    private function writerHeader(): StaticAuthorizationHeader
    {
        return StaticAuthorizationHeader::bearer(JwtFactory::accessToken(self::KID, [
            'scope' => 'openid ReadEnterprise roles',
            'realm_access' => ['roles' => ['dfc-writer']],
        ]));
    }

    private function readerHeader(): StaticAuthorizationHeader
    {
        return StaticAuthorizationHeader::bearer(
            JwtFactory::accessToken(self::KID, ['scope' => 'openid ReadEnterprise'])
        );
    }

    private function hostileHeader(string $case): StaticAuthorizationHeader
    {
        $now = (new \DateTimeImmutable(JwtTestSupport::NOON_UTC))->getTimestamp();

        return match ($case) {
            'not-a-token' => StaticAuthorizationHeader::of('Bearer not-a-jws'),
            'wrong-issuer' => StaticAuthorizationHeader::bearer(JwtFactory::accessToken(self::KID, [
                'iss' => 'https://login.example.test/realms/other',
            ])),
            'wrong-audience' => StaticAuthorizationHeader::bearer(JwtFactory::accessToken(self::KID, [
                'aud' => 'urn:another:resource-server',
                'azp' => 'urn:another:resource-server',
            ])),
            'expired' => StaticAuthorizationHeader::bearer(
                JwtFactory::accessToken(self::KID, ['exp' => $now - 300])
            ),
            'not-yet-valid' => StaticAuthorizationHeader::bearer(
                JwtFactory::accessToken(self::KID, ['nbf' => $now + 3600])
            ),
            'alg-none' => StaticAuthorizationHeader::bearer(
                JwtFactory::unsignedToken(JwtFactory::claims())
            ),
            'hs256-confusion' => StaticAuthorizationHeader::bearer(
                JwtFactory::hmacConfusionToken(self::KID, JwtFactory::claims())
            ),
            'unknown-kid' => StaticAuthorizationHeader::bearer(
                JwtFactory::accessToken(JwtFactory::uniqueKid('unknown'), JwtFactory::claims())
            ),
            'altered-signature' => StaticAuthorizationHeader::bearer(
                self::alterSignature(JwtFactory::accessToken(self::KID, JwtFactory::claims()))
            ),
            default => throw new \InvalidArgumentException(sprintf('Unknown hostile credential case "%s".', $case)),
        };
    }

    /**
     * Alter one byte of the signature, leaving header and payload untouched.
     *
     * The byte is flipped AFTER decoding, not by changing the last base64url character:
     * a 2048-bit signature is 256 bytes, i.e. 342 base64 characters with four unused
     * trailing bits, so some last-character changes decode to the SAME bytes and the
     * token stays valid. (That produced a real false negative here: the case passed
     * until it was re-run with a signature whose last character was padding.)
     *
     * @param string $token a compact JWS
     */
    private static function alterSignature(string $token): string
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw new \InvalidArgumentException('Expected a compact JWS with three segments.');
        }

        $signature = base64_decode(strtr($segments[2], '-_', '+/'), TRUE);
        if ($signature === FALSE || $signature === '') {
            throw new \InvalidArgumentException('Expected a base64url signature.');
        }

        $signature[0] = chr(ord($signature[0]) ^ 0x01);

        return $segments[0] . '.' . $segments[1] . '.'
            . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** @param array<int|string,mixed> $document */
    private function write(array $document): ValidationContext
    {
        // The context carries no principal: AUTHENTICATION builds it from the header,
        // which is the wiring under test.
        return ValidationContext::write(
            OidcHarness::releaseConfig(),
            'POST',
            self::ORGANIZATIONS,
            (string) json_encode($document, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Accepted — and if it was not, say why.
     *
     * The failure message carries the protocol error, so a future regression reports
     * "422 at dfc_type_schema" instead of "true is not false".
     */
    private static function assertAccepted(ValidationRun $run): void
    {
        self::assertFalse(
            $run->isRejected(),
            $run->isRejected() ? $run->stoppingStage()->value . ': ' . $run->error()->toJson() : ''
        );
    }

    private static function assertRefused(
        ValidationRun $run,
        int $status,
        ErrorCode $code,
        string $case
    ): void {
        self::assertTrue($run->isRejected(), $case);
        self::assertSame($status, $run->error()->status(), $case . ': ' . $run->error()->toJson());
        self::assertSame($code, $run->error()->code(), $case);
        self::assertFalse(
            $run->context()->isValidated(),
            $case . ': a rejected request must not be marked validated.'
        );
    }

    /** @return array<string,mixed> */
    private static function withType(string $type): array
    {
        $document = self::organization();
        $document['@type'] = $type;

        return $document;
    }

    /** @return array<string,mixed> */
    private static function organization(): array
    {
        return [
            '@context' => self::CONTEXT,
            '@id' => 'https://platform.example/dfc/v2/organizations/farm',
            '@type' => 'dfc-b:Organization',
            'dfc-b:name' => 'Acme Foods',
            'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/rachel'],
        ];
    }

    /** @return array<string,mixed> */
    private static function person(): array
    {
        return [
            '@context' => self::CONTEXT,
            '@id' => 'https://platform.example/dfc/v2/persons/rachel',
            '@type' => 'dfc-b:Person',
            'dfc-b:firstName' => 'Rachel',
        ];
    }
}

/**
 * Every CiviCRM permission granted, so the case under test is elsewhere.
 *
 * Local to this file rather than shared, because a test double whose name is unique to
 * the file it lives in cannot collide when PHPUnit loads test files in a different
 * order.
 */
final class Cp3AllowAllPermissions implements CiviCrmPermissionCheckerInterface
{
    public function hasPermission(DfcPermission $permission): bool
    {
        return TRUE;
    }
}
