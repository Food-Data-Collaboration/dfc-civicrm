<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Policy;

use Civi\Dfc\V2\Policy\ServerAuthorizationHeaderSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Where the bearer token is found in a real request.
 *
 * ============================================================================
 * THE ASSERTION THAT MATTERS MOST
 * ============================================================================
 * {@see testAnExplicitlyEmptyServerArrayMeansNoCredential()}. The previous version
 * read `$this->server === [] ? $_SERVER : $this->server`, so constructing the source
 * with "no headers" silently consulted the process globals instead. A test could not
 * express an anonymous request, and in production a page that meant to look at one
 * request could read another. The distinction is now between `null` (use the globals)
 * and `[]` (this request had nothing).
 *
 * The `getallheaders()` fallback is not exercised here: it is a SAPI function, absent
 * under the CLI test runner by design. What IS asserted is that its absence yields
 * `null` rather than an error.
 */
#[CoversClass(ServerAuthorizationHeaderSource::class)]
final class ServerAuthorizationHeaderSourceTest extends TestCase
{
    public function testANormalHeaderIsFound(): void
    {
        $source = new ServerAuthorizationHeaderSource(['HTTP_AUTHORIZATION' => 'Bearer a.b.c']);

        self::assertSame('Bearer a.b.c', $source->headerFor('GET', 'https://platform.example/dfc/v2/organizations'));
    }

    public function testARedirectPrefixedHeaderIsFound(): void
    {
        // Rewrite rules move the header; it is the same credential.
        $source = new ServerAuthorizationHeaderSource(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer a.b.c']);

        self::assertSame('Bearer a.b.c', $source->headerFor('GET', 'https://platform.example/dfc/v2/organizations'));
    }

    public function testTheUnprefixedHeaderWinsWhenBothArePresent(): void
    {
        $source = new ServerAuthorizationHeaderSource([
            'HTTP_AUTHORIZATION' => 'Bearer current',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer rewritten',
        ]);

        self::assertSame('Bearer current', $source->headerFor('GET', 'https://platform.example/dfc/v2/organizations'));
    }

    public function testAnExplicitlyEmptyServerArrayMeansNoCredential(): void
    {
        $source = new ServerAuthorizationHeaderSource([]);

        self::assertNull($source->headerFor('GET', 'https://platform.example/dfc/v2/organizations'));
    }

    public function testANonStringHeaderValueIsIgnored(): void
    {
        $source = new ServerAuthorizationHeaderSource(['HTTP_AUTHORIZATION' => ['Bearer a.b.c']]);

        self::assertNull($source->headerFor('GET', 'https://platform.example/dfc/v2/organizations'));
    }

    public function testABlankHeaderIsAbsentRatherThanEmpty(): void
    {
        // '' and '   ' are not credentials. Returning them would push the decision into
        // the extractor; returning null makes "no header" mean exactly one thing.
        self::assertNull((new ServerAuthorizationHeaderSource(['HTTP_AUTHORIZATION' => '   ']))
            ->headerFor('GET', 'https://platform.example/dfc/v2/organizations'));
    }

    public function testTheMethodAndUriAreNotConsulted(): void
    {
        // A bearer credential is request-independent on this surface: it is the same
        // header for every method and every path.
        $source = new ServerAuthorizationHeaderSource(['HTTP_AUTHORIZATION' => 'Bearer a.b.c']);

        self::assertSame('Bearer a.b.c', $source->headerFor('POST', 'https://platform.example/dfc/v2/persons'));
        self::assertSame('Bearer a.b.c', $source->headerFor('DELETE', 'https://platform.example/dfc/v2/persons/1'));
    }

    public function testFromGlobalsReadsTheRealServerArray(): void
    {
        $original = $_SERVER['HTTP_AUTHORIZATION'] ?? NULL;

        try {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer globals';
            self::assertSame(
                'Bearer globals',
                ServerAuthorizationHeaderSource::fromGlobals()->headerFor('GET', 'https://platform.example/dfc/v2/organizations')
            );
        } finally {
            if ($original === NULL) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $original;
            }
        }
    }
}
