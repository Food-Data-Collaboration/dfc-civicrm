<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Security;

/**
 * The OIDC configuration this deployment accepted, after validation.
 *
 * ============================================================================
 * WHY THIS IS SEPARATE FROM {@see OidcClientConfig}
 * ============================================================================
 * {@see OidcClientConfig} is the protocol's view: one audience, an algorithm
 * allow-list, a skew budget. It is built FROM settings and knows nothing about where
 * they came from.
 *
 * This class is the deployment's view: three CiviCRM text settings, which arrive as
 * one-value-per-line strings and can be wrong in ways a protocol object cannot
 * express. Two of those ways matter enough to have a named refusal here:
 *
 *  - **Several expected audiences.** {@see OidcClientConfig} models ONE audience,
 *    because "this resource server answers to one client id" is what makes an `aud`
 *    check meaningful. A deployment that lists two has asked for something the
 *    validator does not implement, and picking the first line — which an earlier
 *    version of the factory did — silently half-configures authentication. The
 *    refusal is therefore explicit.
 *  - **A non-HTTPS issuer.** Discovery is fetched with peer verification, over HTTPS
 *    only. A plain-`http` issuer would have failed later, at request time, with a
 *    message about discovery rather than about configuration.
 *
 * ============================================================================
 * THE ISSUER IS CHOSEN FROM THE TOKEN, AND ONLY FROM THE TRUST LIST
 * ============================================================================
 * With one trusted issuer there is nothing to choose. With several, the token's own
 * `iss` — read WITHOUT verification, because the signature cannot be checked until we
 * know whose keys to fetch — selects which trusting deployment configuration applies.
 * It is a lookup in a list the operator wrote, never a redirect: the returned issuer is
 * always the configured string, never the token's. A token naming an issuer that is
 * not in the list is refused before any network call.
 *
 * @package Civi\Dfc
 */
final class OidcSettings
{
    /** @var list<string> */
    private readonly array $trustedIssuers;

    private readonly string $audience;

    /** @var list<string> */
    private readonly array $algorithms;

    /**
     * @param list<string> $trustedIssuers
     * @param list<string> $algorithms
     */
    private function __construct(array $trustedIssuers, string $audience, array $algorithms)
    {
        $this->trustedIssuers = $trustedIssuers;
        $this->audience = $audience;
        $this->algorithms = $algorithms;
    }

    /**
     * Build from the three settings exactly as CiviCRM stores them.
     *
     * @param string $trustedIssuers one absolute HTTPS issuer per line
     * @param string $audience       the client id this API answers to
     * @param string $algorithms     JWS algorithms to accept; empty for `RS256`
     *
     * @throws \RuntimeException when the configuration cannot be used
     */
    public static function fromSettingStrings(
        string $trustedIssuers,
        string $audience,
        string $algorithms = ''
    ): self {
        $issuers = self::lines($trustedIssuers);
        if ($issuers === []) {
            throw new \RuntimeException('No trusted OIDC issuer configured.');
        }

        foreach ($issuers as $issuer) {
            if (preg_match('~^https://[^\s?#]+$~', $issuer) !== 1) {
                throw new \RuntimeException('Every trusted OIDC issuer must be an absolute https URI with no query or fragment.');
            }
        }

        $audiences = self::lines($audience);
        if ($audiences === []) {
            throw new \RuntimeException('No expected OIDC audience configured.');
        }

        $distinctAudiences = array_values(array_unique($audiences));
        if (count($distinctAudiences) > 1) {
            // Not "use the first one". See the class docblock: one resource server
            // answers to one client id, and pretending otherwise weakens the `aud`
            // check without anyone noticing.
            throw new \RuntimeException(
                'More than one expected OIDC audience is configured, but this API answers to exactly one. '
                . 'Configure a single client id.'
            );
        }

        $algorithms = self::lines($algorithms);

        return new self(
            array_values(array_unique($issuers)),
            $distinctAudiences[0],
            $algorithms === [] ? OidcClientConfig::DEFAULT_ALGORITHMS : $algorithms
        );
    }

    /** @return list<string> */
    public function trustedIssuers(): array
    {
        return $this->trustedIssuers;
    }

    public function audience(): string
    {
        return $this->audience;
    }

    /** @return list<string> */
    public function algorithms(): array
    {
        return $this->algorithms;
    }

    /**
     * Which trusted issuer this request is for.
     *
     * With one configured issuer the answer is that issuer; the token's `iss` is
     * checked against it by {@see AccessTokenValidator}, after the signature.
     *
     * @throws \RuntimeException when the request names no issuer this deployment trusts
     */
    public function issuerFor(string $authorizationHeader): string
    {
        if (count($this->trustedIssuers) === 1) {
            return $this->trustedIssuers[0];
        }

        $named = self::unverifiedIssuer($authorizationHeader);
        if ($named !== NULL) {
            foreach ($this->trustedIssuers as $trusted) {
                if (self::sameIssuer($trusted, $named)) {
                    return $trusted;
                }
            }
        }

        throw new \RuntimeException('Cannot select a trusted OIDC issuer for this request.');
    }

    /**
     * The token's `iss`, read WITHOUT verifying anything.
     *
     * This is only ever used to choose which trusted configuration applies. It is not
     * a claim this class believes: {@see AccessTokenValidator} re-reads `iss` from the
     * verified claim set and compares it to the issuer whose keys were used.
     *
     * Returns NULL for anything that is not a compact JWS in a `Bearer` header.
     */
    public static function unverifiedIssuer(string $authorizationHeader): ?string
    {
        if (preg_match('/^Bearer\s+([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)$/', trim($authorizationHeader), $m) !== 1) {
            return NULL;
        }

        $payload = explode('.', $m[1])[1];
        $json = self::base64UrlDecode($payload);
        if ($json === NULL) {
            return NULL;
        }

        try {
            $claims = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $malformed) {
            return NULL;
        }

        return is_array($claims) && is_string($claims['iss'] ?? NULL) ? $claims['iss'] : NULL;
    }

    /** The discovery document URL for an issuer, per OpenID Connect Discovery §4. */
    public static function discoveryUrl(string $issuer): string
    {
        return rtrim($issuer, '/') . '/.well-known/openid-configuration';
    }

    /**
     * Issuers are compared with a trailing slash ignored, and nothing else ignored.
     *
     * A trailing slash is the one difference that changes no meaning; a different case
     * in the host does, and a different scheme certainly does. Using a normalising
     * comparison here would be the first step towards accepting an issuer the operator
     * did not write.
     */
    private static function sameIssuer(string $trusted, string $named): bool
    {
        return rtrim($trusted, '/') === rtrim($named, '/');
    }

    /** @return list<string> */
    private static function lines(string $value): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $value) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $remainder = strlen($value) % 4;
        if ($remainder !== 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), TRUE);

        return $decoded === FALSE ? NULL : $decoded;
    }
}
