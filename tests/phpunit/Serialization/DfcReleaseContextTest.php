<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Serialization;

use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Identity\Exception\InvalidConfigurationException;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The runtime join of the site base URL, `dfc_base_path` and the release file.
 *
 * There is no CiviCRM bootstrap here, so the CiviCRM branch of
 * {@see DfcReleaseContext::platformBaseUri()} falls back to loopback. That is
 * exactly the branch this suite can prove without a database; the non-loopback
 * scheme policy is pinned separately through the private helper, because a
 * public host reached over plaintext is a configuration error the release
 * config refuses.
 */
#[CoversClass(DfcReleaseContext::class)]
final class DfcReleaseContextTest extends TestCase
{
    public function testTheDefaultBasePathIsTheInternalCiviCrmRoute(): void
    {
        // The menu declares civicrm/dfc/v2/<surface>. A default that differs
        // from the route table emits @ids the site does not answer.
        self::assertSame('civicrm/dfc/v2', DfcReleaseContext::DEFAULT_BASE_PATH);

        $menu = simplexml_load_file(__DIR__ . '/../../../xml/Menu/dfc_civicrm.xml');
        self::assertNotFalse($menu);

        foreach ($menu->item as $item) {
            self::assertStringStartsWith(
                DfcReleaseContext::DEFAULT_BASE_PATH . '/',
                (string) $item->path,
                'every route must sit below the default public base path'
            );
        }
    }

    public function testWithoutACiviCrmBootstrapTheBaseIsLoopbackAndUsesTheDefaultPath(): void
    {
        self::assertSame(
            'http://localhost/civicrm/dfc/v2/',
            DfcReleaseContext::platformBaseUri()
        );
    }

    public function testTheDerivedConfigIsUsableAndPointsAtTheRealRoutePaths(): void
    {
        $config = DfcReleaseContext::config();

        self::assertSame(DfcReleaseContext::platformBaseUri(), $config->platformBaseUri());
        self::assertSame(
            DfcReleaseContext::platformBaseUri() . 'webid',
            $config->platformWebIdUri()
        );
        self::assertSame(
            DfcReleaseContext::platformBaseUri() . 'identity-service',
            $config->identityServiceUri()
        );
        self::assertSame(DfcReleaseContext::contextUrl(), $config->contextUrl());
    }

    public function testAConfiguredPlaintextPublicBaseCannotBuildAReleaseConfig(): void
    {
        // This is WHY publicSiteBase() upgrades the scheme. CiviCRM's baseURL()
        // returns CIVICRM_UF_BASEURL, which is routinely http:// even when the
        // edge terminates TLS. Without the upgrade every route would 500 while
        // constructing its config.
        $this->expectException(InvalidConfigurationException::class);

        DfcReleaseConfig::fromDescriptorFile(
            __DIR__ . '/../../fixtures/dfc-release.yaml',
            ['platform_base_uri' => 'http://crm.example/']
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function siteBases(): iterable
    {
        yield 'public http is upgraded' => ['http://crm.example/', 'https://crm.example/'];
        yield 'public http keeps port and path' => [
            'http://crm.example:8080/sub/site/',
            'https://crm.example:8080/sub/site/',
        ];
        yield 'uppercase scheme is upgraded' => ['HTTP://crm.example/', 'https://crm.example/'];
        yield 'https is untouched' => ['https://crm.example/', 'https://crm.example/'];
        yield 'https with uppercase host is untouched' => [
            'https://CRM.Example/',
            'https://CRM.Example/',
        ];
        yield 'localhost keeps http' => ['http://localhost:8080/', 'http://localhost:8080/'];
        yield 'localhost subdomain keeps http' => ['http://app.localhost/', 'http://app.localhost/'];
        yield '127.0.0.1 keeps http' => ['http://127.0.0.1/', 'http://127.0.0.1/'];
        yield '127/8 keeps http' => ['http://127.1.2.3/', 'http://127.1.2.3/'];
        yield 'IPv6 loopback keeps http' => ['http://[::1]/', 'http://[::1]/'];
    }

    #[DataProvider('siteBases')]
    public function testPublicSiteBaseUpgradesOnlyNonLoopbackPlaintext(string $input, string $expected): void
    {
        $method = new \ReflectionMethod(DfcReleaseContext::class, 'publicSiteBase');
        $method->setAccessible(true);

        self::assertSame($expected, $method->invoke(NULL, $input));
    }
}
