<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

use Civi\Dfc\V2\Security\AccessTokenValidator;
use Civi\Dfc\V2\Security\BearerAuthenticator;
use Civi\Dfc\V2\Security\BearerTokenExtractor;
use Civi\Dfc\V2\Security\HttpJwksFetcher;
use Civi\Dfc\V2\Security\JwksCache;
use Civi\Dfc\V2\Security\LocalJwtDecoder;
use Civi\Dfc\V2\Security\OidcClientConfig;
use Civi\Dfc\V2\Security\OidcEndpoints;
use Civi\Dfc\V2\Security\OidcSettings;
use Civi\Dfc\V2\Security\ScopePermissionRegistry;
use Civi\Dfc\V2\Security\SystemClock;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * Builds the production bearer authenticator from this deployment's OIDC settings.
 *
 * ============================================================================
 * WHAT ARRIVES FROM CONFIGURATION, AND WHAT DOES NOT
 * ============================================================================
 * Configured: the trusted issuers, the one audience (client id) this API answers to,
 * and the accepted signing algorithms. Validated by {@see OidcSettings}, which refuses
 * a configuration the validator cannot honour — including several audiences, which an
 * earlier version silently reduced to the first line.
 *
 * NOT configured: any endpoint. `authorization_endpoint`, `token_endpoint` and
 * `jwks_uri` come from the issuer's discovery document at request time, because the
 * URL in all four published specs returns 404 and a hardcoded base would pass review
 * and 401 on every request (PRD-002 "Upstream refresh" item 1).
 *
 * ============================================================================
 * THE DISCOVERY FETCH IS THE ONE PLACE THIS CLASS TOUCHES THE NETWORK
 * ============================================================================
 * HTTPS only, peer verification on, redirects disabled. A redirect is refused rather
 * than followed because following one would let the *issuer's* configuration decide
 * where this server fetches keys from — an SSRF primitive handed to whoever can answer
 * for the issuer.
 *
 * Everything else here is assembly: the same objects the tests build by hand, wired to
 * the clock and the fetcher a live deployment needs.
 *
 * @package Civi\Dfc
 */
final class DfcOidcBearerAuthenticatorFactory
{
    /**
     * @param string $authorizationHeader the request's `Authorization` header, used ONLY
     *                                    to choose among several trusted issuers
     *
     * @throws \RuntimeException when the configuration is unusable or discovery fails
     */
    public static function fromCivicrmSettings(string $authorizationHeader = ''): BearerAuthenticator
    {
        $settings = OidcSettings::fromSettingStrings(
            self::setting('dfc_oidc_trusted_issuers'),
            self::setting('dfc_oidc_expected_audience'),
            self::setting('dfc_oidc_accepted_algorithms')
        );

        $issuer = $settings->issuerFor($authorizationHeader);
        $endpoints = OidcEndpoints::fromDiscoveryDocument(
            self::fetchDiscoveryDocument(OidcSettings::discoveryUrl($issuer)),
            $issuer
        );

        $clock = new SystemClock();
        $keys = new JwksCache(new HttpJwksFetcher(), $clock, $endpoints->jwksUri());

        $validator = new AccessTokenValidator(
            new LocalJwtDecoder(),
            $keys,
            $endpoints,
            new OidcClientConfig($settings->audience(), $settings->algorithms()),
            $clock
        );

        return new BearerAuthenticator(
            new BearerTokenExtractor(DfcReleaseContext::config()),
            $validator,
            ScopePermissionRegistry::standard()
        );
    }

    /**
     * Fetch and decode one discovery document.
     *
     * @return array<string,mixed>
     *
     * @throws \RuntimeException on a non-HTTPS URL, a transport failure or a document
     *                           that is not a JSON object
     */
    private static function fetchDiscoveryDocument(string $url): array
    {
        if (preg_match('#^https://#', $url) !== 1) {
            throw new \RuntimeException('OIDC discovery requires an HTTPS issuer.');
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 5,
                'follow_location' => 0,
                'max_redirects' => 0,
                'header' => "Accept: application/json\r\n",
            ],
            'ssl' => [
                'verify_peer' => TRUE,
                'verify_peer_name' => TRUE,
                'allow_self_signed' => FALSE,
            ],
        ]);

        $raw = @file_get_contents($url, FALSE, $context);
        if ($raw === FALSE) {
            throw new \RuntimeException('Unable to fetch OIDC discovery.');
        }

        try {
            $document = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $malformed) {
            throw new \RuntimeException('Malformed OIDC discovery.');
        }

        if (!is_array($document)) {
            throw new \RuntimeException('Malformed OIDC discovery.');
        }

        return $document;
    }

    /**
     * Read one CiviCRM setting as a string.
     *
     * An absent class (the CiviCRM bootstrap is not loaded), an unreadable setting and a
     * non-string value all read as '' — which {@see OidcSettings} then refuses with a
     * message naming the setting. Failing closed here, rather than defaulting to
     * something plausible, is the whole point.
     */
    private static function setting(string $name): string
    {
        if (!class_exists(\Civi::class)) {
            return '';
        }

        try {
            $value = \Civi::settings()->get($name);
        } catch (\Throwable $unavailable) {
            return '';
        }

        return is_string($value) ? $value : '';
    }
}
