<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Serialization;

use Civi\Dfc\V2\Identity\DfcReleaseConfig;

/**
 * Runtime release-scoped JSON-LD context and platform base URI.
 *
 * ============================================================================
 * WHY THE BASE URI IS THE JOIN OF THE SITE BASE AND `dfc_base_path`
 * ============================================================================
 * {@see DfcReleaseConfig} mints every WebID, container URI and `ldp:contains`
 * member by appending one segment to `platform_base_uri`. If this class handed
 * it `CRM_Utils_System::baseURL()` alone, a CiviCRM site served at
 * `/civicrm/dfc/v2/webid` would emit `https://site.example/webid` — a URI the
 * site does not answer on. The DFC standard makes containment a MUST, so a
 * member URI that 404s is a protocol failure, not a cosmetic one.
 *
 * `dfc_base_path` is the *public* path the DFC interface is advertised under,
 * relative to the site base. Its default is the internal CiviCRM route path
 * (`civicrm/dfc/v2`), so a stock installation emits URIs that resolve without a
 * reverse proxy. A deployment that rewrites the prefix changes the setting; it
 * does not change the route table.
 *
 * There is deliberately no hard-coded DFC version here: the version and context
 * URL come from `config/dfc-release.yaml`, exactly as {@see DfcReleaseConfig}
 * documents.
 */
final class DfcReleaseContext
{
    /**
     * The internal CiviCRM route path, and therefore the default public path.
     *
     * Kept in sync with `xml/Menu/dfc_civicrm.xml`. CiviCRM's route table is not
     * configurable, so this is the only value that resolves out of the box.
     */
    public const DEFAULT_BASE_PATH = 'civicrm/dfc/v2';

    public static function contextUrl(): string
    {
        return self::config()->contextUrl();
    }

    public static function config(): DfcReleaseConfig
    {
        $overrides = ['platform_base_uri' => self::platformBaseUri()];

        $contextOverride = self::contextOverride();
        if ($contextOverride !== NULL) {
            $overrides['context_url'] = $contextOverride;
        }

        return DfcReleaseConfig::fromDescriptorFile(self::releaseFile(), $overrides);
    }

    /**
     * The absolute directory URI every DFC resource is minted below.
     *
     * Always ends in exactly one `/`, because {@see DfcReleaseConfig} requires a
     * directory base and appends single-segment document names to it.
     */
    public static function platformBaseUri(): string
    {
        $siteBase = 'http://localhost/';

        if (class_exists(\Civi::class) && class_exists(\CRM_Utils_System::class)) {
            try {
                $candidate = \CRM_Utils_System::baseURL();
                if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                    $siteBase = $candidate;
                }
            } catch (\Throwable $unavailable) {
                // The placeholder is used only to build a release config. It is
                // never emitted on a page that reached this class through CiviCRM.
            }
        }

        return rtrim(self::publicSiteBase($siteBase), '/') . '/' . self::basePath() . '/';
    }

    /**
     * Upgrade a public site base to https.
     *
     * ============================================================================
     * WHY THIS IS NOT COSMETIC
     * ============================================================================
     * {@see DfcReleaseConfig} refuses to publish a WebID over plaintext on a
     * non-loopback host: an identity anyone on the path can mint is not an
     * identity. A deployment that terminates TLS in front of CiviCRM (Jelastic
     * does) still reports `http://...` through `CRM_Utils_System::baseURL()`,
     * because that value comes from `CIVICRM_UF_BASEURL`, not from the request.
     *
     * Without this upgrade, every DFC route on such a box would fail while
     * BUILDING its release config — a 500 before any handler ran. Upgrading the
     * scheme is the honest reading of the deployment: the site is reachable over
     * HTTPS (the edge requires it), and a DFC WebID may only be published over
     * HTTPS. Loopback hosts keep http so the unit and local suites stay usable.
     */
    private static function publicSiteBase(string $siteBase): string
    {
        $parts = parse_url($siteBase);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'http') {
            return $siteBase;
        }

        $host = (string) ($parts['host'] ?? '');
        if ($host === '' || self::isLoopbackHost($host)) {
            return $siteBase;
        }

        return (string) preg_replace('#^http://#i', 'https://', $siteBase, 1);
    }

    private static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || $host === '::1'
            || preg_match('/^127(?:\.\d{1,3}){3}$/', $host) === 1;
    }

    /**
     * The configured public base path, normalised to no leading/trailing slash.
     *
     * An unusable value falls back to {@see self::DEFAULT_BASE_PATH} rather than
     * being concatenated into every URI: a path containing `?`, `#`, whitespace
     * or an absolute URL would produce a base that no resource can live under.
     */
    public static function basePath(): string
    {
        $configured = self::setting('dfc_base_path');
        $path = is_string($configured) ? trim($configured) : '';
        $path = trim($path, '/');

        if ($path === '') {
            return self::DEFAULT_BASE_PATH;
        }

        if (str_contains($path, '://')
            || preg_match('/[\s?#\\\\\x00-\x1F\x7F]/', $path) === 1
        ) {
            return self::DEFAULT_BASE_PATH;
        }

        return (string) preg_replace('#/{2,}#', '/', $path);
    }

    /**
     * An explicitly configured context document URL, or NULL.
     *
     * `dfc_default_namespace` is a historical setting documented as a
     * namespace/base override. Only a value that is actually a context document
     * is accepted here; an arbitrary base URL is not reinterpreted as one.
     */
    private static function contextOverride(): ?string
    {
        $override = self::setting('dfc_default_namespace');
        if (!is_string($override)) {
            return NULL;
        }

        $candidate = trim($override);
        if ($candidate === '' || !filter_var($candidate, FILTER_VALIDATE_URL)) {
            return NULL;
        }

        if (str_ends_with($candidate, '.json') || str_contains($candidate, '/context_')) {
            return $candidate;
        }

        return NULL;
    }

    /** Read one CiviCRM setting, or NULL when there is no CiviCRM bootstrap. */
    private static function setting(string $name): mixed
    {
        if (!class_exists(\Civi::class)) {
            return NULL;
        }

        try {
            return \Civi::settings()->get($name);
        } catch (\Throwable $unavailable) {
            return NULL;
        }
    }

    private static function releaseFile(): string
    {
        return dirname(__DIR__, 4) . '/config/dfc-release.yaml';
    }
}
