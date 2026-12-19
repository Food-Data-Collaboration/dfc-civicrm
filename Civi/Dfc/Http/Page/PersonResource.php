<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Mapping\CiviCrmContactPersistence;
use Civi\Dfc\V2\Mapping\ContactMapper;
use Civi\Dfc\V2\Mapping\SemanticIdConflictException;
use Civi\Dfc\V2\Policy\DfcOidcBearerAuthenticatorFactory;
use Civi\Dfc\V2\Policy\ServerAuthorizationHeaderSource;
use Civi\Dfc\V2\Security\BearerAuthenticator;
use Civi\Dfc\V2\Security\DfcSurface;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * The `/persons/{personId}` resource: conforming read, protected create, and the
 * inverse `mainContactOf` relationship.
 *
 * ============================================================================
 * A DFC PERSON IS A CIVICRM INDIVIDUAL
 * ============================================================================
 * The extension's DFC vocabulary and CiviCRM's contact types disagree on this word,
 * and the disagreement is load-bearing: the persisted `contact_type` is
 * `Individual`, the DFC `@type` is `dfc-b:Person`, and
 * {@see \Civi\Dfc\V2\Mapping\CiviCrmContactPersistence::create()} is where the two are
 * reconciled. This page reads back `dfc-b:Person` and refuses anything else, so a
 * mis-mapped row is reported rather than rendered as a person.
 *
 * ============================================================================
 * WHY THERE IS NO `/persons` CONTAINER
 * ============================================================================
 * The DFC contract has none: persons are addressed from the platform, not listed by
 * this deployment. The previous container was invented and has been removed from the
 * menu; see `xml/Menu/dfc_civicrm.xml`.
 *
 * @package Civi\Dfc
 */
final class PersonResource
{
    private CiviCrmContactPersistence $persistence;

    private ContactMapper $mapper;

    private ?BearerAuthenticator $authenticator;

    /**
     * CiviCRM instantiates a `\Page\` callback as `new $class($title, $mode)`.
     * Accepting `mixed` keeps that invocation from turning into a TypeError; the
     * values are only used when they are the expected objects (tests inject
     * them directly).
     */
    public function __construct(
        mixed $persistence = NULL,
        mixed $mapper = NULL,
        mixed $authenticator = NULL
    ) {
        $this->persistence = $persistence instanceof CiviCrmContactPersistence
            ? $persistence
            : new CiviCrmContactPersistence();
        $this->mapper = $mapper instanceof ContactMapper ? $mapper : new ContactMapper();
        $this->authenticator = $authenticator instanceof BearerAuthenticator ? $authenticator : NULL;
    }

    /**
     * Render one Person as a DFC node, WITHOUT a `@context`.
     *
     * `mainContactOf` is the inverse of the Organization's required
     * `hasMainContact`, read from the same relationship table so the two directions
     * cannot disagree.
     *
     * @return array<string,mixed>
     */
    public function render(string $personId, bool $checkPermissions = FALSE): array
    {
        $id = trim($personId);
        if ($id === '') {
            throw DfcApiException::of(ProtocolError::invalidRequest());
        }

        try {
            $node = $this->persistence->exportContactBySemanticId($id, $checkPermissions);
        } catch (\RuntimeException $notFound) {
            throw DfcApiException::of(ProtocolError::notFound());
        }
        if (($node['@type'] ?? '') !== 'dfc-b:Person') {
            throw DfcApiException::of(ProtocolError::notFound());
        }

        $mainContactOf = [];
        foreach ($this->persistence->personMainContactOfIds($id, $checkPermissions) as $organizationId) {
            $mainContactOf[] = ['@id' => $organizationId];
        }

        if ($mainContactOf !== []) {
            $node['dfc-b:mainContactOf'] = $mainContactOf;
        }

        return $node;
    }

    /** @return array<string,mixed> */
    public function renderWithContext(string $personId, bool $checkPermissions = FALSE): array
    {
        return ProtectedContactResourceSupport::output(
            $this->render($personId, $checkPermissions),
            DfcReleaseContext::contextUrl()
        );
    }

    /**
     * Protected `POST`: validate everything, then create one Person.
     *
     * A Person carries no region: the verified Region targets are contact-level fields
     * on Organizations and memberships, and inventing one for an Individual would be
     * exactly the `state_province` → Region conflation the extension refuses.
     *
     * @param array<int|string,mixed> $document
     * @param array<string,mixed>     $options  `permissions`, `shacl_directory`,
     *                                          `external_reference_resolver`
     *
     * @return array<string,mixed>
     *
     * @throws DfcApiException 400/401/403/404/409/415/422, per the stage that failed
     */
    public function create(
        array $document,
        BearerAuthenticator $authenticator,
        string $authorizationHeader,
        string $requestUri,
        array $options = []
    ): array {
        // Every stage runs, and nothing is written, before this returns.
        ProtectedContactResourceSupport::runMutationPipeline(
            $authenticator,
            $authorizationHeader,
            DfcSurface::PERSON,
            $document,
            $requestUri,
            $options,
            fn (string $id): bool => $this->persistence->findContactIdBySemanticId($id, FALSE) !== NULL
        );

        $person = ProtectedContactResourceSupport::firstNodeOfType($document, 'Person');
        if ($person === NULL) {
            throw DfcApiException::of(ProtocolError::unprocessable());
        }

        $personId = ProtectedContactResourceSupport::nodeId($person);
        if ($personId === '') {
            throw DfcApiException::of(ProtocolError::unprocessable());
        }

        // CREATE ONLY, after authorisation, so the conflict cannot be used to probe
        // which identifiers exist. See OrganizationResource::create() for the policy.
        if ($this->persistence->findContactIdBySemanticId($personId, FALSE) !== NULL) {
            throw DfcApiException::of(ProtocolError::semanticIdConflict());
        }

        $mapped = $this->mapper->import($person, ProtectedContactResourceSupport::nodes($document));

        try {
            $this->persistence->create($mapped, TRUE, NULL, $personId, 'dfc-b:Person');
        } catch (SemanticIdConflictException $conflict) {
            throw DfcApiException::of(ProtocolError::semanticIdConflict());
        }

        return $this->renderWithContext($personId, TRUE);
    }

    /** Dispatch the HTTP request. Failures become problem documents, never HTML. */
    public function run(): void
    {
        try {
            DfcRuntime::assertEnabled();

            // The wire contract names the release. Checked before dispatch, on every
            // method, so a mismatched client is told what to send rather than being
            // half-interpreted.
            ProtectedContactResourceSupport::assertRequestVersion();

            $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

            if ($method === 'GET' || $method === 'HEAD') {
                DfcRuntime::assertMayRead();
                ProtectedContactResourceSupport::emit(
                    $this->renderWithContext($this->requestedPersonId(), TRUE)
                );

                return;
            }

            if ($method === 'POST') {
                $requestUri = ProtectedContactResourceSupport::requestUri();
                $authorization = (string) ((new ServerAuthorizationHeaderSource())
                    ->headerFor($method, $requestUri) ?? '');

                $authenticator = $this->authenticator
                    ?? DfcOidcBearerAuthenticatorFactory::fromCivicrmSettings($authorization);

                ProtectedContactResourceSupport::emit($this->create(
                    ProtectedContactResourceSupport::decode((string) file_get_contents('php://input')),
                    $authenticator,
                    $authorization,
                    $requestUri
                ));

                return;
            }

            throw DfcApiException::of(ProtocolError::invalidRequest());
        } catch (\Throwable $error) {
            ProtectedContactResourceSupport::emitError($error);
        }
    }

    /**
     * The person named by the route.
     *
     * The menu declares one `persons` prefix and this handler parses the
     * remainder, so `/persons/{personId}` and `/persons/{personId}/index` both
     * resolve to the same identifier. The `/index` suffix is part of the
     * contract's shape path and is dropped here rather than being treated as
     * part of the identifier.
     *
     * The query-string fallback is kept only for callers that have not moved to
     * the path hierarchy yet; it is not how the route is addressed.
     */
    private function requestedPersonId(): string
    {
        $sub = DfcRuntime::subPath('civicrm/dfc/v2/persons');
        $segments = $sub->segments();
        if ($segments !== []) {
            if (count($segments) === 1) {
                return $segments[0];
            }
            if (count($segments) === 2 && $segments[1] === 'index') {
                return $segments[0];
            }
        }

        $candidate = (string) ($_GET['personId'] ?? $_GET['id'] ?? $_GET['dfc_shape'] ?? '');

        return preg_replace('#/index$#', '', $candidate) ?? $candidate;
    }
}
