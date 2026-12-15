<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

/**
 * The real `Authorization` header of the current HTTP request.
 *
 * ============================================================================
 * WHY THERE ARE THREE PLACES TO LOOK
 * ============================================================================
 * A DFC bearer token has to reach the pipeline intact, and PHP deployments are not
 * consistent about where they put it:
 *
 *  - `HTTP_AUTHORIZATION` — the normal case under most SAPI configurations;
 *  - `REDIRECT_HTTP_AUTHORIZATION` — what some rewrite rules leave behind;
 *  - `getallheaders()` — the WordPress/Apache combination where the header is
 *    stripped from `$_SERVER` before userland code runs. This is not hypothetical:
 *    it is the deployment this extension runs on.
 *
 * ============================================================================
 * IT NEVER INVENTS A HEADER, AND NEVER FAILS OPEN
 * ============================================================================
 * Absent is absent: `null` means the request carried no credential, which
 * {@see \Civi\Dfc\V2\Security\BearerAuthenticator} turns into a 401 challenge. The
 * `getallheaders()` fallback is wrapped because it is a WordPress function whose
 * failure mode is a fatal error; a header source that throws would turn a missing
 * credential into a 500.
 *
 * The constructor takes the server array explicitly so a test can say "this request
 * had no `Authorization`" without touching the process globals. Passing `[]` really
 * means "no headers" — the globals are only consulted when nothing was passed.
 *
 * @package Civi\Dfc
 */
final class ServerAuthorizationHeaderSource implements AuthorizationHeaderSource
{
    /** @var array<string,mixed>|null null means "the real $_SERVER" */
    private readonly ?array $server;

    /** @param array<string,mixed>|null $server */
    public function __construct(?array $server = NULL)
    {
        $this->server = $server;
    }

    public static function fromGlobals(): self
    {
        return new self($_SERVER);
    }

    public function headerFor(string $method, string $requestUri): ?string
    {
        $server = $this->server ?? $_SERVER;

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            $value = $server[$key] ?? NULL;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return $this->fromAllHeaders();
    }

    /**
     * The WordPress/Apache fallback: ask the SAPI for every request header.
     *
     * Case-insensitive, because HTTP header names are, and only the first non-empty
     * `Authorization` value is returned.
     */
    private function fromAllHeaders(): ?string
    {
        if (!function_exists('getallheaders')) {
            return NULL;
        }

        try {
            $headers = getallheaders();
        } catch (\Throwable $unavailable) {
            return NULL;
        }

        if (!is_array($headers)) {
            return NULL;
        }

        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === 'authorization' && is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return NULL;
    }
}
