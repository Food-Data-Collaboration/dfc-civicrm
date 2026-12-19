<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Identity\UriFactory;
use Civi\Dfc\V2\Mapping\CiviCrmContactPersistence;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * Dispatches every `/organizations...` request from the real path hierarchy.
 *
 * ============================================================================
 * ONE ROUTE, ONE PREFIX, REAL SUB-PATHS
 * ============================================================================
 * CiviCRM's menu table selects one row per prefix, and duplicate `<path>` rows
 * overwrite each other when the menu is rebuilt (they do not create two
 * routes). The previous menu declared `/organizations` twice and several
 * extension paths as flat rows, so only the last row survived and
 * `/organizations/<id>/addresses` reached the wrong handler.
 *
 * The menu now declares one row: `civicrm/dfc/v2/organizations`. This class
 * parses the remainder with {@see \Civi\Dfc\Http\SubPath\SubPath} — which
 * refuses traversal, encoded separators and doubled slashes — and dispatches:
 *
 *   (empty)                              GET  container of organizations
 *                                        POST protected create (CP-3)
 *   /{organizationId}                    GET  the Organization resource
 *   /{organizationId}/addresses          GET  nested container
 *   /{organizationId}/physical-places    GET  nested container
 *   /{organizationId}/affiliated-to      GET  nested container
 *   /{organizationId}/social-medias      GET  nested container
 *   /{organizationId}/customer-categories GET nested container
 *   /{organizationId}/physical-places/{placeId}[/index]
 *                                        GET  persisted DFC resource
 *
 * Anything else is 404 `resource_not_found`. No product, order, catalog or
 * route path is dispatched: those are permanently out of scope.
 */
final class OrganizationRoutes
{
    private const PREFIX = 'civicrm/dfc/v2/organizations';

    /** Nested containers that the contract places under an Organization. */
    private const NESTED_CONTAINERS = [
        'addresses',
        'physical-places',
        'affiliated-to',
        'social-medias',
        'customer-categories',
    ];

    private CiviCrmContactPersistence $persistence;

    private ?DfcReleaseConfig $config;

    public function __construct(mixed $persistence = NULL, mixed $config = NULL)
    {
        $this->persistence = $persistence instanceof CiviCrmContactPersistence
            ? $persistence
            : new CiviCrmContactPersistence();
        $this->config = $config instanceof DfcReleaseConfig ? $config : NULL;
    }

    public function run(): void
    {
        try {
            DfcRuntime::assertEnabled();
            ProtectedContactResourceSupport::assertRequestVersion();

            $method = DfcRuntime::method();
            $sub = DfcRuntime::subPath(self::PREFIX);
            $config = $this->config ?? DfcReleaseContext::config();
            $uris = new UriFactory($config);

            if ($sub->isEmpty()) {
                if ($method === 'GET' || $method === 'HEAD') {
                    DfcRuntime::assertMayRead();
                    $members = $this->persistence->organizationSemanticIds(FALSE);
                    $document = (new DfcJsonLdSerializer())->container(
                        $uris->ldpContainerUri(UriFactory::COLLECTION_ORGANIZATIONS),
                        $members,
                        $config->contextUrl()
                    );
                    ProtectedContactResourceSupport::emit($document);

                    return;
                }

                if ($method === 'POST') {
                    // Protected CP-3 create: delegate so its pipeline and error
                    // mapping stay in the one class that owns them. The injected
                    // persistence MUST travel with the call — a fresh instance
                    // would silently ignore the dependency this dispatcher was
                    // constructed with.
                    (new OrganizationResource($this->persistence))->run();

                    return;
                }

                throw DfcApiException::of(ProtocolError::invalidRequest());
            }

            $segments = $sub->segments();
            $organizationId = $segments[0];

            if (count($segments) === 1) {
                if ($method !== 'GET' && $method !== 'HEAD') {
                    throw DfcApiException::of(ProtocolError::invalidRequest());
                }
                DfcRuntime::assertMayRead();
                $resource = new OrganizationResource($this->persistence);
                // Compose with the dispatcher's config, not the global one, so an
                // injected release config is actually the one that is served.
                ProtectedContactResourceSupport::emit(
                    ProtectedContactResourceSupport::output(
                        $resource->render($organizationId, TRUE),
                        $config->contextUrl()
                    )
                );

                return;
            }

            if (count($segments) === 2 && in_array($segments[1], self::NESTED_CONTAINERS, TRUE)) {
                if ($method !== 'GET' && $method !== 'HEAD') {
                    throw DfcApiException::of(ProtocolError::invalidRequest());
                }
                DfcRuntime::assertMayRead();
                $key = UriFactory::COLLECTION_ORGANIZATIONS . '/' . $organizationId . '/' . $segments[1];
                $containerUri = $uris->ldpContainerUri(
                    UriFactory::COLLECTION_ORGANIZATIONS,
                    $organizationId,
                    $segments[1]
                );
                ProtectedContactResourceSupport::emit(
                    (new LdpContainerReader())->render($key, $containerUri, $config)
                );

                return;
            }

            if ($segments[1] === 'physical-places'
                && (count($segments) === 3 || (count($segments) === 4 && $segments[3] === 'index'))
            ) {
                if ($method !== 'GET' && $method !== 'HEAD') {
                    throw DfcApiException::of(ProtocolError::invalidRequest());
                }
                DfcRuntime::assertMayRead();
                $placeId = $segments[2];
                $document = (new DfcResourcePage())->renderResource($placeId, $config->contextUrl());
                ProtectedContactResourceSupport::emit($document);

                return;
            }

            throw DfcApiException::of(ProtocolError::notFound());
        } catch (\Throwable $error) {
            ProtectedContactResourceSupport::emitError($error);
        }
    }
}
