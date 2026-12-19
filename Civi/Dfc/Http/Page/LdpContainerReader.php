<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Mapping\DfcResourceRepository;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * Reads one LDP Basic Container from extension-owned resource storage.
 *
 * ============================================================================
 * CONTAINER KEY AND CONTAINER URI ARE DIFFERENT THINGS
 * ============================================================================
 * `container_key` is the storage partition (`organizations`,
 * `organizations/<id>/addresses`, ...). `container_uri` is the public address
 * the contract names, minted from {@see \Civi\Dfc\V2\Identity\UriFactory}.
 * Mixing them up is how a container ends up listing members under a URI it does
 * not actually serve, so both are required here and neither is derived from
 * the other.
 *
 * Membership is read with `checkPermissions=FALSE`; the handler has already run
 * {@see DfcRuntime::assertMayRead()}. The repository bounds the result set; this
 * class never materialises an unbounded list.
 */
final class LdpContainerReader
{
    private DfcResourceRepository $repository;

    public function __construct(mixed $repository = NULL)
    {
        $this->repository = $repository instanceof DfcResourceRepository
            ? $repository
            : new DfcResourceRepository();
    }

    /**
     * @return array<string,mixed>
     */
    public function render(string $containerKey, string $containerUri, ?DfcReleaseConfig $config = NULL): array
    {
        $config ??= DfcReleaseContext::config();

        $members = $containerKey === ''
            ? []
            : $this->repository->memberIds($containerKey, FALSE);

        return (new DfcJsonLdSerializer())->container(
            $containerUri,
            $members,
            $config->contextUrl()
        );
    }
}
