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
 * The `/organizations/{organizationId}` resource: conforming read, protected create,
 * and the required main-contact relationship.
 *
 * ============================================================================
 * WHAT THIS PAGE CREATES
 * ============================================================================
 * One CiviCRM `Organization` contact, its verified address/phone/email/website rows,
 * its authoritative `civicrm_dfc_identity` row, and the `DFC_Main_Contact_Of`
 * relationship to an ALREADY EXISTING verified Person. Nothing else. A Person that
 * appears in the submitted `@graph` is validated and then deliberately NOT created
 * here: creating a Person is {@see PersonResource}'s job, and doing it implicitly
 * would make this page's failure modes include half of another resource.
 *
 * ============================================================================
 * THE ORDER OF THE CHECKS IS THE SAFETY PROPERTY
 * ============================================================================
 *  1. the whole pre-mutation pipeline — authentication, JSON-LD parse, DFC
 *     type/schema, SHACL, identity resolution, authorisation;
 *  2. `assertMayMutate()`, the pipeline's own gate;
 *  3. the reference to the main contact must name a contact that exists HERE;
 *  4. the submitted `@id` must not already be claimed — **409**, see
 *     {@see create()};
 *  5. only then is a contact row written.
 *
 * The duplicate check is after authorisation on purpose. Answering 409 to a caller
 * that was never allowed to write would turn this endpoint into an oracle for
 * "does this identifier exist in your deployment".
 *
 * @package Civi\Dfc
 */
final class OrganizationResource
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
     * Render one Organization as a DFC node, WITHOUT a `@context`.
     *
     * `hasMainContact` comes from the persisted `DFC_Main_Contact_Of` relationship,
     * not from the mapper: the relationship is the verified fact, and a mapper that
     * echoed a request hint would make a read disagree with the database.
     *
     * @return array<string,mixed>
     */
    public function render(string $organizationId, bool $checkPermissions = FALSE): array
    {
        $id = trim($organizationId);
        if ($id === '') {
            throw DfcApiException::of(ProtocolError::invalidRequest());
        }

        try {
            $node = $this->persistence->exportContactBySemanticId($id, $checkPermissions);
        } catch (\RuntimeException $notFound) {
            throw DfcApiException::of(ProtocolError::notFound());
        }
        if (($node['@type'] ?? '') !== 'dfc-b:Organization') {
            throw DfcApiException::of(ProtocolError::notFound());
        }

        $mainContacts = [];
        foreach ($this->persistence->organizationMainContactIds($id, $checkPermissions) as $personId) {
            $mainContacts[] = ['@id' => $personId];
        }

        if ($mainContacts !== []) {
            $node['dfc-b:hasMainContact'] = $mainContacts;
        }

        return $node;
    }

    /** @return array<string,mixed> */
    public function renderWithContext(string $organizationId, bool $checkPermissions = FALSE): array
    {
        return ProtectedContactResourceSupport::output(
            $this->render($organizationId, $checkPermissions),
            DfcReleaseContext::contextUrl()
        );
    }

    /**
     * Protected `POST`: validate everything, then create one Organization.
     *
     * `dfc-b:Enterprise` is accepted as the alias of `dfc-b:Organization` (PRD-002
     * "Upstream refresh" item 6) and is persisted as an Organization, because CiviCRM
     * has no separate enterprise contact type. The semantic `@id` is what distinguishes
     * the resource; the type name is normalised, never invented.
     *
     * @param array<int|string,mixed> $document
     * @param array<string,mixed>     $options  `permissions`, `shacl_directory`,
     *                                          `external_reference_resolver`, `regionTarget`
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
            DfcSurface::ORGANIZATION,
            $document,
            $requestUri,
            $options,
            fn (string $id): bool => $this->persistence->findContactIdBySemanticId($id, FALSE) !== NULL
        );

        $organization = ProtectedContactResourceSupport::firstNodeOfType($document, 'Organization', 'Enterprise');
        if ($organization === NULL) {
            throw DfcApiException::of(ProtocolError::unprocessable());
        }

        $organizationId = ProtectedContactResourceSupport::nodeId($organization);
        if ($organizationId === '') {
            throw DfcApiException::of(ProtocolError::unprocessable());
        }

        $personSemanticId = ProtectedContactResourceSupport::referenceId(
            $organization['dfc-b:hasMainContact'] ?? NULL
        );
        if ($personSemanticId === NULL) {
            throw DfcApiException::of(ProtocolError::unprocessable());
        }

        // Link only to a Person this deployment already knows. A Person in the
        // submitted `@graph` is NOT created implicitly — that is PersonResource's
        // responsibility, and guessing here would silently invent a contact.
        if ($this->persistence->findContactIdBySemanticId($personSemanticId, FALSE) === NULL) {
            throw DfcApiException::of(ProtocolError::unprocessable());
        }

        // CREATE ONLY. An identifier that is already claimed is a conflict the client
        // must resolve: no match, no update, no merge, no replacement.
        if ($this->persistence->findContactIdBySemanticId($organizationId, FALSE) !== NULL) {
            throw DfcApiException::of(ProtocolError::semanticIdConflict());
        }

        $mapped = $this->mapper->import($organization, ProtectedContactResourceSupport::nodes($document));

        try {
            $this->persistence->create(
                $mapped,
                TRUE,
                $options['regionTarget'] ?? NULL,
                $organizationId,
                'dfc-b:Organization'
            );
            $this->persistence->attachMainContact($organizationId, $personSemanticId, TRUE);
        } catch (SemanticIdConflictException $conflict) {
            // The pre-check above loses a race with a concurrent create; the persistence
            // layer's own guard is the authority and reports the same conflict.
            throw DfcApiException::of(ProtocolError::semanticIdConflict());
        }

        return $this->renderWithContext($organizationId, TRUE);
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
                    $this->renderWithContext($this->requestedOrganizationId(), TRUE)
                );

                return;
            }

            if ($method === 'POST') {
                $requestUri = ProtectedContactResourceSupport::requestUri();
                $authorization = (string) ((new ServerAuthorizationHeaderSource())
                    ->headerFor($method, $requestUri) ?? '');

                // A deployment that has not injected an authenticator still has to
                // authenticate: the OIDC settings are the only source of the realm, and
                // this page cannot invent them.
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
     * The organization named by the real path first, then legacy query arguments.
     *
     * `/organizations/<id>` and `/organizations/<id>/index` both name the same
     * resource; the trailing `/index` is part of the contract's shape path, not
     * of the identifier. Query arguments are retained only so a direct handler
     * call (and the older menu shape) keeps working.
     */
    private function requestedOrganizationId(): string
    {
        $sub = DfcRuntime::subPath('civicrm/dfc/v2/organizations');
        $segments = $sub->segments();
        if ($segments !== []) {
            if (count($segments) === 1) {
                return $segments[0];
            }
            if (count($segments) === 2 && $segments[1] === 'index') {
                return $segments[0];
            }
        }

        $candidate = (string) ($_GET['organizationId'] ?? $_GET['id'] ?? $_GET['dfc_shape'] ?? '');

        return preg_replace('#/index$#', '', $candidate) ?? $candidate;
    }
}
