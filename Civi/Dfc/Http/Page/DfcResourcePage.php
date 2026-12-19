<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Controller\Http\ProtocolResponse;
use Civi\Dfc\V2\Controller\Http\ResponseHeaders;
use Civi\Dfc\V2\Mapping\DfcResourceRepository;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * Conforming JSON-LD resource + LDP Basic Container reads.
 *
 * Routes use `id`, `container`, `container_id`, or the real path hierarchy.
 * `x-dfc-version` is required in HTTP `run()`, matching the DFC contract;
 * `render*()` methods are framework-free tests.
 */
final class DfcResourcePage
{
    /** @return array<string,mixed> */
    public function renderResource(string $semanticId, string $contextUrl): array
    {
        $repository = new DfcResourceRepository();
        $node = $repository->findById($semanticId, FALSE);
        if ($node === NULL) {
            throw DfcApiException::of(ProtocolError::notFound());
        }
        return (new DfcJsonLdSerializer())->document($node, $contextUrl);
    }

    /** @return array<string,mixed> */
    public function renderContainer(string $containerId, array $memberIds, string $contextUrl): array
    {
        return (new DfcJsonLdSerializer())->container($containerId, $memberIds, $contextUrl);
    }

    public function protocolResponse(string $semanticId, string $contextUrl): ProtocolResponse
    {
        $body = (new DfcJsonLdSerializer())->encode($this->renderResource($semanticId, $contextUrl));
        $headers = ResponseHeaders::create()
            ->with('Content-Type', DfcJsonLdSerializer::CONTENT_TYPE)
            ->with('Cache-Control', 'no-store');
        return new ProtocolResponse(200, $headers, $body);
    }

    /** @return array<string,list<string>> */
    public static function headers(): array
    {
        return ['Content-Type' => [DfcJsonLdSerializer::CONTENT_TYPE], 'Cache-Control' => ['no-store']];
    }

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
            $config = DfcReleaseContext::config();
            $contextUrl = $config->contextUrl();

            if (isset($_GET['container']) || isset($_GET['container_id'])) {
                $containerName = (string) ($_GET['container'] ?? '');
                $containerId = (string) ($_GET['container_id'] ?? $_GET['id'] ?? '');
                if ($containerId === '') {
                    throw DfcApiException::of(ProtocolError::invalidRequest());
                }
                $document = (new LdpContainerReader())->render($containerName, $containerId, $config);
            } else {
                $semanticId = (string) ($_GET['id'] ?? $_GET['@id'] ?? $_GET['dfc_shape'] ?? '');
                if ($semanticId === '') {
                    $semanticId = $this->pathSemanticId();
                }
                if ($semanticId === '') {
                    throw DfcApiException::of(ProtocolError::invalidRequest());
                }
                $document = $this->renderResource($semanticId, $contextUrl);
            }

            ProtectedContactResourceSupport::emit($document);
        } catch (\Throwable $error) {
            ProtectedContactResourceSupport::emitError($error);
        }
    }

    /**
     * The resource id carried by `/organizations/{orgId}/physical-places/{placeId}[/index]`.
     */
    private function pathSemanticId(): string
    {
        $sub = DfcRuntime::subPath('civicrm/dfc/v2/organizations');
        $segments = $sub->segments();
        $count = count($segments);

        if ($count >= 3 && $segments[1] === 'physical-places') {
            if ($count === 3) {
                return $segments[2];
            }
            if ($count === 4 && $segments[3] === 'index') {
                return $segments[2];
            }
        }

        return '';
    }
}
