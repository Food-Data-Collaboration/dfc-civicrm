<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Identity\UriFactory;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * The platform WebID document: `GET /webid` in dfc-ldp.yaml.
 *
 * ============================================================================
 * WHAT IT MUST SAY, AND WHERE EACH VALUE COMES FROM
 * ============================================================================
 * Two nodes, exactly as the recorded contract example shows:
 *
 *   - the profile document (`foaf:PersonalProfileDocument`) at `/webid`, with
 *     `foaf:maker` and `foaf:primaryTopic` pointing at the `#me` subject;
 *   - the platform subject (`dfc-t:Platform` + `foaf:Agent`), carrying the
 *     deployment's name, the supported protocol and ontology versions, and
 *     `dfc-t:hasIdentityService`.
 *
 * Versions come from `config/dfc-release.yaml` through
 * {@see DfcReleaseConfig::dfcVersion()}. The Identity Service URI comes from the
 * same release config, which derives it from `platform_base_uri`. Nothing is
 * hand-coded, and no contact or numeric CiviCRM id can appear: this document
 * describes the platform, not a row.
 *
 * ============================================================================
 * THE CONTEXT CARRIES `foaf:` INLINE
 * ============================================================================
 * The published DFC context does not define `foaf:`. Emitting `foaf:name` under
 * it alone would be an unexpandable term. The serializer therefore emits an
 * inline prefix object after the context URL (JSON-LD 1.1 §3.1), with `foaf`
 * fixed and `dfc-t` pinned to the configured technical prefix IRI.
 *
 * The route is reachable without a CiviCRM session (discovery is how a client
 * learns the platform exists), but it is still behind `dfc_enabled` and the
 * required `x-dfc-version` header.
 */
final class PlatformWebId
{
    private const FOAF_IRI = 'http://xmlns.com/foaf/0.1/';

    private ?DfcReleaseConfig $config;

    /**
     * Tolerates CiviCRM's `new $class($title, $mode)` invocation.
     */
    public function __construct(mixed $config = NULL)
    {
        $this->config = $config instanceof DfcReleaseConfig ? $config : NULL;
    }

    /** @return array<string,mixed> */
    public function render(?DfcReleaseConfig $config = NULL): array
    {
        $config ??= $this->config ?? DfcReleaseContext::config();

        $uris = new UriFactory($config);
        $webId = $uris->platformWebId();
        $subject = $uris->platformSubject();
        $version = $config->dfcVersion();

        $nodes = [
            [
                '@id' => $webId,
                '@type' => 'foaf:PersonalProfileDocument',
                'foaf:maker' => $subject,
                'foaf:primaryTopic' => $subject,
            ],
            [
                '@id' => $subject,
                '@type' => ['dfc-t:Platform', 'foaf:Agent'],
                'foaf:name' => $this->platformName($config),
                'dfc-t:supportedProtocolVersion' => $version,
                'dfc-t:supportedOntologyVersion' => $version,
                'dfc-t:hasIdentityService' => $config->identityServiceUri(),
            ],
        ];

        return (new DfcJsonLdSerializer())->graph(
            $nodes,
            $config->contextUrl(),
            NULL,
            [
                'foaf' => self::FOAF_IRI,
                'dfc-t' => $config->technicalPrefixIri(),
            ]
        );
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

            ProtectedContactResourceSupport::emit($this->render());
        } catch (\Throwable $error) {
            ProtectedContactResourceSupport::emitError($error);
        }
    }

    /**
     * The human name of this platform, from the CMS when it has one.
     *
     * WordPress sites expose a configured site title; CiviCRM Standalone has no
     * site-title setting, so the deployment's host is the only honest name that
     * exists. A placeholder is never substituted.
     */
    private function platformName(DfcReleaseConfig $config): string
    {
        if (function_exists('get_bloginfo')) {
            $name = \get_bloginfo('name');
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        foreach (['site_name', 'civicrm_site_name'] as $setting) {
            $name = DfcRuntime::setting($setting);
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        $host = parse_url($config->platformBaseUri(), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : $config->platformBaseUri();
    }
}
