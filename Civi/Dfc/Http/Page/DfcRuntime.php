<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\Http\SubPath\MalformedSubPathException;
use Civi\Dfc\Http\SubPath\SubPath;
use Civi\Dfc\V2\Controller\Error\AuthenticateChallenge;
use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;

/**
 * The runtime half of a DFC page: settings, path parsing and the read gate.
 *
 * ============================================================================
 * WHY ROUTES NO LONGER CARRY `access dfc api`
 * ============================================================================
 * CiviCRM's menu layer can express exactly one permission string per route and
 * answers a refusal with its own HTML permission page. That is the wrong answer
 * for a DFC client twice over: the client asked for JSON-LD, and the HTML page
 * says nothing about the protocol condition. It also happens before the handler
 * can emit the required `x-dfc-version` response header or a problem document.
 *
 * The routes therefore carry `<access_callback>1</access_callback>` (see
 * xml/Menu/dfc_civicrm.xml) and the authorization decision moved here, where it
 * is expressed in the DFC error vocabulary. This is not a weakening: the
 * permissions are still checked, by name, and a refusal is still a 401/403.
 *
 * ============================================================================
 * WHAT `dfc_enabled` MEANS
 * ============================================================================
 * The master switch is off by default. When it is off, every DFC route answers
 * 404 `resource_not_found` — not an HTML page, and not a 403 that confirms the
 * route exists.
 *
 * ============================================================================
 * THE READ GATE
 * ============================================================================
 * `dfc_read_policy` has two documented values:
 *
 *   - `permission_and_allowlist` (default): the caller must hold both
 *     `access dfc api` and `read dfc data`. A caller without them gets 401 with
 *     an RFC 6750 challenge, because the surface has no anonymous mode.
 *   - `allowlist_only`: the permission check is dropped. The export allow-list
 *     still decides what is disclosed.
 *
 * An unrecognised value fails closed as `permission_and_allowlist`.
 *
 * The token is deliberately NOT validated here. Token validation and the
 * scope-to-permission grant belong to {@see \Civi\Dfc\V2\Policy\AuthorizationStage}
 * on the write path; a read that reaches this gate has already been admitted by
 * the site's CiviCRM role policy. See BLK-019 and the CP-3 notes: serving OIDC
 * callers that have no CiviCRM session requires granting the two read
 * permissions to the role that serves API traffic.
 */
final class DfcRuntime
{
    /** The DFC permission that admits a caller to the surface. */
    public const PERMISSION_ACCESS = 'access dfc api';

    /** The DFC permission that admits a caller to read data. */
    public const PERMISSION_READ = 'read dfc data';

    public static function isEnabled(): bool
    {
        $value = self::setting('dfc_enabled', FALSE);

        return $value === TRUE || $value === 1 || $value === '1';
    }

    /**
     * @throws DfcApiException 404 when the DFC interface is switched off
     */
    public static function assertEnabled(): void
    {
        if (!self::isEnabled()) {
            throw DfcApiException::of(ProtocolError::notFound());
        }
    }

    public static function readPolicy(): string
    {
        $policy = self::setting('dfc_read_policy', 'permission_and_allowlist');

        return is_string($policy) && $policy !== '' ? $policy : 'permission_and_allowlist';
    }

    /**
     * Enforce the configured read policy.
     *
     * @throws DfcApiException 401 when the read permission is not held
     */
    public static function assertMayRead(): void
    {
        if (self::readPolicy() === 'allowlist_only') {
            return;
        }

        if (self::hasPermission(self::PERMISSION_ACCESS) && self::hasPermission(self::PERMISSION_READ)) {
            return;
        }

        throw DfcApiException::of(ProtocolError::authenticationRequired(
            AuthenticateChallenge::bearer(DfcReleaseContext::config()->challengeRealm())
        ));
    }

    /** True when the current CiviCRM user holds $permission. */
    public static function hasPermission(string $permission): bool
    {
        if (!class_exists(\CRM_Core_Permission::class)) {
            return FALSE;
        }

        try {
            return (bool) \CRM_Core_Permission::check($permission);
        } catch (\Throwable $unavailable) {
            return FALSE;
        }
    }

    /**
     * The sub-path routed to a page, with the CiviCRM route prefix removed.
     *
     * CiviCRM's Standalone and WordPress adapters both publish the canonical
     * route path in `$_GET['q']`; other adapters expose it through `REQUEST_URI`.
     * Both shapes are accepted by {@see SubPath}. A path that cannot be parsed
     * is a client error (400), not a 500: the parser refuses traversal and
     * encoded separators by design.
     *
     * @throws DfcApiException 400 when the sub-path is malformed
     */
    public static function subPath(string $routePrefix): SubPath
    {
        $candidate = $_GET['q'] ?? $_SERVER['REQUEST_URI'] ?? '';

        try {
            return SubPath::fromRequestPath(is_string($candidate) ? $candidate : '', $routePrefix);
        } catch (MalformedSubPathException $malformed) {
            throw DfcApiException::of(ProtocolError::invalidRequest());
        }
    }

    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /**
     * Read one CiviCRM setting, or $default when there is no CiviCRM bootstrap.
     *
     * A NULL stored value means "not configured" and therefore falls back to the
     * declared default. CiviCRM's settings layer returns the metadata default for
     * a registered setting, but a box that has not rebuilt its settings metadata
     * yet returns NULL; treating that as the default keeps the route usable
     * without silently re-enabling a disabled switch.
     */
    public static function setting(string $name, mixed $default = NULL): mixed
    {
        if (!class_exists(\Civi::class)) {
            return $default;
        }

        try {
            $value = \Civi::settings()->get($name);
        } catch (\Throwable $unavailable) {
            return $default;
        }

        return $value ?? $default;
    }
}
