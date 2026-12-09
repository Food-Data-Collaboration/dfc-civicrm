<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Mapping\DfcResourceRepository;
use Civi\Dfc\V2\Security\DfcVersionHeader;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * Existing-contract LDP Basic Container reader.
 *
 * This is intentionally read-only. Container name comes from `container`
 * (repository key); container URI from `container_id` or `id`. No contained
 * resource is created, merged, inferred, or dropped. `x-dfc-version` is
 * required. Content type is JSON-LD; other serializations are not emitted.
 */
final class LdpContainer
{
    public function run(): void
    {
        $requestedVersion = $_SERVER['HTTP_X_DFC_VERSION'] ?? NULL;
        DfcVersionHeader::validate(is_string($requestedVersion) ? $requestedVersion : NULL, DfcReleaseContext::config());

        $containerName = isset($_GET['container'])
            ? (string) $_GET['container']
            : (isset($_GET['dfc_container']) ? (string) $_GET['dfc_container'] : '');
        if ($containerName === '') {
            $containerName = isset($_GET['dfc_shape']) ? (string) $_GET['dfc_shape'] : '';
        }
        // XML `page_arguments=dfc_container=X` supplies short names such as
        // `physical-places`; repository keys use contract-relative containers.
        if ($containerName !== '' && !str_contains($containerName, '/')) {
            if ($containerName === 'addresses' || $containerName === 'physical-places' || $containerName === 'affiliated-to' || $containerName === 'social-medias' || $containerName === 'customer-categories') {
                $containerName = 'organizations/' . $containerName;
            }
        }
        $containerId = isset($_GET['container_id']) ? (string) $_GET['container_id'] : (isset($_GET['id']) ? (string) $_GET['id'] : '');
        if ($containerId === '') {
            throw new \RuntimeException('Container URI (container_id/id) is required.');
        }

        $repository = new DfcResourceRepository();
        $members = $containerName === '' ? [] : $repository->memberIds($containerName, FALSE);
        $document = (new DfcJsonLdSerializer())->container(
            $containerId,
            $members,
            DfcReleaseContext::contextUrl()
        );
        $body = (new DfcJsonLdSerializer())->encode($document);

        foreach (DfcResourcePage::headers() as $name => $values) {
            foreach ($values as $value) {
                header($name . ': ' . $value);
            }
        }
        echo $body;
        \CRM_Utils_System::civiExit();
    }
}
