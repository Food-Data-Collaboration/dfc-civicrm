<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Http\Page;

use Civi\Dfc\Http\Page\OrganizationRoutes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The organization dispatcher's contract-level guarantees.
 *
 * The database-backed dispatch branches are exercised against the live
 * container (CP-3). What this suite can prove without a CiviCRM bootstrap is
 * that the page never falls through to HTML: a disabled surface is a 404
 * problem document, and CiviCRM's `new $class($title, $mode)` invocation does
 * not become a TypeError.
 */
#[CoversClass(OrganizationRoutes::class)]
final class OrganizationRoutesTest extends TestCase
{
    public function testTheConstructorToleratesCivicrmTitleAndModeArguments(): void
    {
        $routes = new OrganizationRoutes('DFC Organizations', 'null');

        self::assertInstanceOf(OrganizationRoutes::class, $routes);
    }

    public function testADisabledSurfaceAnswersAProblemDocumentNotHtml(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/civicrm/dfc/v2/organizations';

        ob_start();
        try {
            (new OrganizationRoutes())->run();
        } finally {
            $body = (string) ob_get_clean();
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_GET['q']);
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $decoded['status']);
        self::assertSame('resource_not_found', $decoded['code']);
        self::assertStringNotContainsString('<html', strtolower($body));
    }
}
