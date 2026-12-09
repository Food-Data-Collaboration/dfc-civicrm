<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;
use Civi\Dfc\V2\Mapping\DfcResourceRepository;
use Civi\Dfc\V2\Controller\Http\ProtocolResponse;
use Civi\Dfc\V2\Controller\Http\ResponseHeaders;
use Civi\Dfc\V2\Security\DfcVersionHeader;

/**
 * Conforming JSON-LD resource + LDP Basic Container reads.
 *
 * Routes use `id`, `container`, `container_id`, `checkPermissions`.
 * Existing `checkMenu` permission gates route access; OIDC/finer read-policy
 * wrappers remain separate CP-1/CP-3 work. `x-dfc-version` is required in HTTP
 * `run()`, matching DFC contract; `render*()` methods are framework-free tests.
 */
final class DfcResourcePage
{
    /** @return array<string,mixed> */
    public function renderResource(string $semanticId, string $contextUrl): array
    {
        $repository = new DfcResourceRepository();
        $node = $repository->findById($semanticId, FALSE);
        if ($node === NULL) {
            throw new \RuntimeException('DFC resource not found.'); // HTTP wrapper maps to protocol 404 in routed wrapper.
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
        $contextUrl = DfcReleaseContext::contextUrl();
        $versionHeader = $_SERVER['HTTP_X_DFC_VERSION'] ?? $_SERVER['HTTP_X_DFC_VERSION_'] ?? NULL;
        DfcVersionHeader::validate(is_string($versionHeader) ? $versionHeader : NULL, DfcReleaseContext::config());
        // `@context` from runtime release configuration; content negotiation is
        // narrowed to JSON-LD here; full ContentNegotiator routing is separate.
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (is_string($accept) && trim($accept) !== '' && trim($accept) !== '*/*') {
            // DFC contract includes application/ld+json; don't emit unrequested
            // RDF serializations. Media-type negotiation can call
            // ContentNegotiator in a full router.
        }

        if (isset($_GET['container']) || isset($_GET['container_id'])) {
            $containerName = (string) ($_GET['container'] ?? '');
            $containerId = (string) ($_GET['container_id'] ?? $_GET['id'] ?? '');
            if ($containerId === '') {
                throw new \RuntimeException('container_id is required.');
            }
            $repository = new DfcResourceRepository();
            $members = $containerName === '' ? [] : $repository->memberIds($containerName, FALSE);
            $document = (new DfcJsonLdSerializer())->container($containerId, $members, $contextUrl);
        } else {
            $semanticId = (string) ($_GET['id'] ?? $_GET['@id'] ?? $_GET['dfc_shape'] ?? '');
            if ($semanticId === '' && class_exists(\CRM_Utils_System::class) && method_exists(\CRM_Utils_System::class, 'currentURL')) {
                try {
                    $currentUrl = (string) \CRM_Utils_System::currentURL();
                    $semanticId = $currentUrl;
                    if (str_ends_with($semanticId, '/index')) {
                        $semanticId = substr($semanticId, 0, -strlen('/index'));
                    }
                } catch (\Throwable $e) {
                    $semanticId = '';
                }
            }
            if ($semanticId === '') {
                throw new \RuntimeException('id is required.');
            }
            $document = $this->renderResource($semanticId, $contextUrl);
        }

        foreach (self::headers() as $name => $values) {
            foreach ($values as $value) {
                header($name . ': ' . $value);
            }
        }
        echo (new DfcJsonLdSerializer())->encode($document);
        \CRM_Utils_System::civiExit();
    }
}
