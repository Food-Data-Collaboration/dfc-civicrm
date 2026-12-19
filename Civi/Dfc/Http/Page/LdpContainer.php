<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Identity\UriFactory;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * Existing-contract LDP Basic Container reader.
 *
 * This is intentionally read-only. Container name comes from `container`
 * (repository key); container URI from `container_id`, `id`, or — when the
 * request arrives over one of the registered prefixes — from the release
 * config's {@see UriFactory}. No contained resource is created, merged,
 * inferred, or dropped. `x-dfc-version` is required. Content type is JSON-LD;
 * other serializations are not emitted.
 *
 * The dedicated organization dispatcher ({@see OrganizationRoutes}) is the
 * route CiviCRM invokes for `/organizations...`; this page remains the generic
 * single-container handler and shares {@see LdpContainerReader} with it.
 */
final class LdpContainer
{
    public function run(): void
    {
        try {
            DfcRuntime::assertEnabled();
            ProtectedContactResourceSupport::assertRequestVersion();

            $method = DfcRuntime::method();
            if ($method !== 'GET' && $method !== 'HEAD') {
                throw DfcApiException::of(ProtocolError::invalidRequest());
            }

            DfcRuntime::assertMayRead();

            $containerName = isset($_GET['container'])
                ? (string) $_GET['container']
                : (isset($_GET['dfc_container']) ? (string) $_GET['dfc_container'] : '');
            if ($containerName === '') {
                $containerName = isset($_GET['dfc_shape']) ? (string) $_GET['dfc_shape'] : '';
            }
            // `page_arguments=dfc_container=X` supplies short names such as
            // `physical-places`; repository keys use contract-relative containers.
            if ($containerName !== '' && !str_contains($containerName, '/')) {
                if (in_array($containerName, [
                    'addresses',
                    'physical-places',
                    'affiliated-to',
                    'social-medias',
                    'customer-categories',
                ], TRUE)) {
                    $containerName = UriFactory::COLLECTION_ORGANIZATIONS . '/' . $containerName;
                }
            }

            $config = DfcReleaseContext::config();
            $containerId = isset($_GET['container_id'])
                ? (string) $_GET['container_id']
                : (isset($_GET['id']) ? (string) $_GET['id'] : '');
            if ($containerId === '') {
                if ($containerName === '') {
                    throw DfcApiException::of(ProtocolError::invalidRequest());
                }
                $segments = explode('/', trim($containerName, '/'));
                $containerId = (new UriFactory($config))->ldpContainerUri(...$segments);
            }

            ProtectedContactResourceSupport::emit(
                (new LdpContainerReader())->render($containerName, $containerId, $config)
            );
        } catch (\Throwable $error) {
            ProtectedContactResourceSupport::emitError($error);
        }
    }
}
