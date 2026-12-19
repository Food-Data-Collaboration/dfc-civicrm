<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Http\Page;

use Civi\Dfc\Http\Page\PlatformWebId;
use Civi\Dfc\Test\Identity\IdentityFixtureTrait;
use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Identity\UriFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The public discovery document: two nodes, inline `foaf`/`dfc-t` prefixes,
 * and a name that never invents a placeholder.
 */
#[CoversClass(PlatformWebId::class)]
final class PlatformWebIdTest extends TestCase
{
    use IdentityFixtureTrait;

    private function config(): DfcReleaseConfig
    {
        return self::fixtureConfig();
    }

    public function testTheDocumentIsTheContractShape(): void
    {
        $config = $this->config();
        $document = (new PlatformWebId())->render($config);

        $uris = new UriFactory($config);
        $webId = $uris->platformWebId();
        $subject = $uris->platformSubject();

        self::assertSame(
            [
                $config->contextUrl(),
                [
                    'foaf' => 'http://xmlns.com/foaf/0.1/',
                    'dfc-t' => $config->technicalPrefixIri(),
                ],
            ],
            $document['@context']
        );
        self::assertCount(2, $document['@graph']);

        [$profile, $platform] = $document['@graph'];

        self::assertSame($webId, $profile['@id']);
        self::assertSame('foaf:PersonalProfileDocument', $profile['@type']);
        self::assertSame($subject, $profile['foaf:maker']);
        self::assertSame($subject, $profile['foaf:primaryTopic']);

        self::assertSame($subject, $platform['@id']);
        self::assertSame(['dfc-t:Platform', 'foaf:Agent'], $platform['@type']);
        self::assertSame($config->dfcVersion(), $platform['dfc-t:supportedProtocolVersion']);
        self::assertSame($config->dfcVersion(), $platform['dfc-t:supportedOntologyVersion']);
        self::assertSame($config->identityServiceUri(), $platform['dfc-t:hasIdentityService']);
    }

    public function testThePlatformNameFallsBackToTheHostAndNeverAPlaceholder(): void
    {
        // Unit environment has neither WordPress nor a CiviCRM bootstrap; the
        // host is the only honest name that exists. A placeholder is forbidden.
        $config = self::fixtureConfig('https://crm.example/dfc/v2');

        $platform = (new PlatformWebId())->render($config)['@graph'][1];

        self::assertSame('crm.example', $platform['foaf:name']);
        self::assertStringNotContainsString('PLACEHOLDER', strtoupper($platform['foaf:name']));
    }

    public function testVersionsAndIdentityServiceComeFromTheReleaseConfigNotLiterals(): void
    {
        $config = self::fixtureConfig('https://other.example/civicrm/dfc/v2');
        $platform = (new PlatformWebId())->render($config)['@graph'][1];

        self::assertSame(
            'https://other.example/civicrm/dfc/v2/identity-service',
            $platform['dfc-t:hasIdentityService']
        );
        self::assertSame($config->dfcVersion(), $platform['dfc-t:supportedProtocolVersion']);
    }

    public function testTheDocumentContainsNoCiviCrmNumericId(): void
    {
        $encoded = json_encode((new PlatformWebId())->render($this->config()), JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('contact_id', $encoded);
        self::assertStringNotContainsString('civicrm_contact', $encoded);
    }

    /**
     * CiviCRM instantiates a page class as `new $class($title, $mode)`. A typed
     * constructor would turn that into a TypeError before the handler ran.
     */
    public function testTheConstructorToleratesCivicrmTitleAndModeArguments(): void
    {
        $page = new PlatformWebId('DFC Platform WebID', 'null');

        self::assertInstanceOf(PlatformWebId::class, $page);
        self::assertSame(
            (new PlatformWebId())->render($this->config()),
            $page->render($this->config())
        );
    }

    public function testADisabledSurfaceAnswersAProblemDocumentNotHtml(): void
    {
        // No CiviCRM bootstrap -> dfc_enabled defaults to false -> 404 protocol
        // error, never an HTML page and never a 500.
        $_SERVER['REQUEST_METHOD'] = 'GET';

        ob_start();
        try {
            (new PlatformWebId())->run();
        } finally {
            $body = (string) ob_get_clean();
            unset($_SERVER['REQUEST_METHOD']);
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(404, $decoded['status']);
        self::assertSame('resource_not_found', $decoded['code']);
    }
}
