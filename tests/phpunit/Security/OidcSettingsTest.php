<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Security;

use Civi\Dfc\V2\Security\OidcClientConfig;
use Civi\Dfc\V2\Security\OidcSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The deployment's OIDC settings, and the two refusals that matter.
 *
 * ============================================================================
 * THE ASSERTIONS THAT MATTER MOST
 * ============================================================================
 * {@see testTwoConfiguredAudiencesAreRefusedRatherThanHalved()} and
 * {@see testAPlainHttpIssuerIsRefused()}. Both are configuration shapes a real
 * deployment produces by accident (a newline-formatted list pasted into a single-value
 * setting; a staging issuer left on `http`). An earlier version of the factory silently
 * used the first audience and fetched discovery over plain HTTP, so authentication was
 * half-configured in a way no log line reported.
 *
 * ============================================================================
 * THE UNVERIFIED ISSUER IS NOT A CLAIM
 * ============================================================================
 * {@see OidcSettings::unverifiedIssuer()} reads `iss` from a token whose signature has
 * not been checked. It is safe for exactly one purpose — choosing among issuers the
 * operator wrote down — and {@see testItRefusesAnIssuerThatIsNotConfigured()} pins the
 * limit: an issuer that is not in the list is never returned, so the token cannot
 * redirect the key fetch.
 */
#[CoversClass(OidcSettings::class)]
final class OidcSettingsTest extends TestCase
{
    private const ISSUER = 'https://auth.example.test/auth/realms/lwa';

    // -- Accepting a usable configuration -------------------------------------

    public function testASingleIssuerAndAudienceAreAccepted(): void
    {
        $settings = OidcSettings::fromSettingStrings(self::ISSUER, 'dfc-api');

        self::assertSame([self::ISSUER], $settings->trustedIssuers());
        self::assertSame('dfc-api', $settings->audience());
        self::assertSame(OidcClientConfig::DEFAULT_ALGORITHMS, $settings->algorithms());
    }

    public function testBlankLinesAndPaddingAreIgnored(): void
    {
        $settings = OidcSettings::fromSettingStrings(
            "\n  " . self::ISSUER . "  \r\n\nhttps://second.example.test/realms/x\n",
            "\ndfc-api\n"
        );

        self::assertSame([self::ISSUER, 'https://second.example.test/realms/x'], $settings->trustedIssuers());
        self::assertSame('dfc-api', $settings->audience());
    }

    public function testADuplicatedIssuerIsOneIssuer(): void
    {
        $settings = OidcSettings::fromSettingStrings(self::ISSUER . "\n" . self::ISSUER, 'dfc-api');

        self::assertSame([self::ISSUER], $settings->trustedIssuers());
    }

    public function testTheSameAudienceListedTwiceIsStillOneAudience(): void
    {
        // Deduplicated before counting, so a repeated line is not a configuration error.
        $settings = OidcSettings::fromSettingStrings(self::ISSUER, "dfc-api\ndfc-api");

        self::assertSame('dfc-api', $settings->audience());
    }

    public function testConfiguredAlgorithmsAreKeptInOrder(): void
    {
        $settings = OidcSettings::fromSettingStrings(self::ISSUER, 'dfc-api', "RS256\nES256");

        self::assertSame(['RS256', 'ES256'], $settings->algorithms());
    }

    // -- Refusing a configuration that cannot be honoured ----------------------

    public function testNoIssuerIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/No trusted OIDC issuer/');

        OidcSettings::fromSettingStrings('   ', 'dfc-api');
    }

    public function testNoAudienceIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/No expected OIDC audience/');

        OidcSettings::fromSettingStrings(self::ISSUER, '');
    }

    public function testTwoConfiguredAudiencesAreRefusedRatherThanHalved(): void
    {
        // The validator models ONE audience. Using the first line silently is the
        // failure mode this refusal exists to prevent.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/exactly one/');

        OidcSettings::fromSettingStrings(self::ISSUER, "dfc-api\ndfc-admin-api");
    }

    public function testAPlainHttpIssuerIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/https/');

        OidcSettings::fromSettingStrings('http://auth.example.test/realms/lwa', 'dfc-api');
    }

    /** @return iterable<string, array{string}> */
    public static function unusableIssuers(): iterable
    {
        yield 'a relative path' => ['/realms/lwa'];
        yield 'a bare host' => ['auth.example.test'];
        yield 'a query string' => ['https://auth.example.test/realms/lwa?x=1'];
        yield 'a fragment' => ['https://auth.example.test/realms/lwa#frag'];
        yield 'an internal space' => ['https://auth.example.test/realms/ lwa'];
    }

    #[DataProvider('unusableIssuers')]
    public function testAnIssuerThatIsNotAnAbsoluteHttpsUriIsRefused(string $issuer): void
    {
        $this->expectException(\RuntimeException::class);

        OidcSettings::fromSettingStrings($issuer, 'dfc-api');
    }

    // -- Choosing among trusted issuers ---------------------------------------

    public function testASingleTrustedIssuerNeedsNoTokenToSelectIt(): void
    {
        $settings = OidcSettings::fromSettingStrings(self::ISSUER, 'dfc-api');

        // Even with no header at all: there is nothing to choose, and the token's `iss`
        // is compared after signature verification.
        self::assertSame(self::ISSUER, $settings->issuerFor(''));
    }

    public function testTheTokensIssuerSelectsAmongSeveralTrustedOnes(): void
    {
        $second = 'https://login.example.test/realms/other';
        $settings = OidcSettings::fromSettingStrings(self::ISSUER . "\n" . $second, 'dfc-api');

        $token = self::compactToken(['iss' => $second, 'sub' => 'user-1']);

        self::assertSame($second, $settings->issuerFor('Bearer ' . $token));
    }

    public function testATrailingSlashInTheTokenIsIgnored(): void
    {
        $settings = OidcSettings::fromSettingStrings(self::ISSUER, 'dfc-api');

        $token = self::compactToken(['iss' => self::ISSUER . '/']);

        self::assertSame(self::ISSUER, $settings->issuerFor('Bearer ' . $token));
    }

    public function testItRefusesAnIssuerThatIsNotConfigured(): void
    {
        $settings = OidcSettings::fromSettingStrings(
            self::ISSUER . "\nhttps://login.example.test/realms/other",
            'dfc-api'
        );

        $token = self::compactToken(['iss' => 'https://attacker.example.test/realms/lwa']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Cannot select/');

        $settings->issuerFor('Bearer ' . $token);
    }

    public function testItRefusesWhenSeveralIssuersAreTrustedAndTheHeaderIsNotAToken(): void
    {
        $settings = OidcSettings::fromSettingStrings(
            self::ISSUER . "\nhttps://login.example.test/realms/other",
            'dfc-api'
        );

        $this->expectException(\RuntimeException::class);

        $settings->issuerFor('Bearer not-a-jws');
    }

    // -- Reading the unverified issuer ----------------------------------------

    /** @return iterable<string, array{string}> */
    public static function headersWithoutAnIssuer(): iterable
    {
        yield 'empty' => [''];
        yield 'no scheme' => ['abc.def.ghi'];
        yield 'another scheme' => ['Basic dXNlcjpwYXNz'];
        yield 'two parts' => ['Bearer abc.def'];
        yield 'four parts' => ['Bearer a.b.c.d'];
        yield 'not base64' => ['Bearer a.!!!.c'];
        yield 'not json' => ['Bearer a.' . self::base64Url('not json') . '.c'];
        yield 'json without iss' => ['Bearer a.' . self::base64Url('{"sub":"x"}') . '.c'];
        yield 'json with a non-string iss' => ['Bearer a.' . self::base64Url('{"iss":42}') . '.c'];
    }

    #[DataProvider('headersWithoutAnIssuer')]
    public function testAHeaderWithoutAUsableIssuerYieldsNull(string $header): void
    {
        self::assertNull(OidcSettings::unverifiedIssuer($header));
    }

    public function testTheIssuerIsReadFromThePayload(): void
    {
        $token = self::compactToken(['iss' => self::ISSUER, 'sub' => 'user-1']);

        self::assertSame(self::ISSUER, OidcSettings::unverifiedIssuer('Bearer ' . $token));
    }

    // -- Discovery ------------------------------------------------------------

    public function testTheDiscoveryUrlIsTheIssuerPlusTheWellKnownPath(): void
    {
        self::assertSame(
            self::ISSUER . '/.well-known/openid-configuration',
            OidcSettings::discoveryUrl(self::ISSUER)
        );
    }

    public function testATrailingSlashDoesNotDoubleInTheDiscoveryUrl(): void
    {
        self::assertSame(
            self::ISSUER . '/.well-known/openid-configuration',
            OidcSettings::discoveryUrl(self::ISSUER . '/')
        );
    }

    /**
     * A syntactically valid compact JWS with a placeholder signature.
     *
     * `unverifiedIssuer()` reads the payload without verifying anything, so the
     * signature does not have to be real — which is exactly the property under test.
     *
     * @param array<string,mixed> $claims
     */
    private static function compactToken(array $claims): string
    {
        return self::base64Url('{"alg":"RS256","typ":"JWT"}')
            . '.' . self::base64Url((string) json_encode($claims, JSON_THROW_ON_ERROR))
            . '.' . self::base64Url('not-a-real-signature');
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
