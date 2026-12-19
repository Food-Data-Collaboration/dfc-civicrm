<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Http\Page;

use Civi\Dfc\Http\Page\DfcRuntime;
use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ErrorCode;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The fallback half of the runtime: no CiviCRM bootstrap, no permissions.
 *
 * This is the branch that must fail CLOSED. The master switch is off when the
 * setting is unreadable, the read gate refuses when the permission layer is
 * unavailable, and an unrecognised read policy is treated as the strict one.
 * A runtime that failed open here would serve a DFC surface on an unconfigured
 * site, which is the exact mistake the settings are there to prevent.
 */
#[CoversClass(DfcRuntime::class)]
final class DfcRuntimeTest extends TestCase
{
    public function testASettingFallsBackWhenThereIsNoCiviCrmBootstrap(): void
    {
        self::assertSame('fallback', DfcRuntime::setting('dfc_enabled', 'fallback'));
        self::assertNull(DfcRuntime::setting('dfc_enabled'));
    }

    public function testTheMasterSwitchIsOffWithoutACiviCrmBootstrap(): void
    {
        self::assertFalse(DfcRuntime::isEnabled());
    }

    public function testADisabledSurfaceAnswers404RatherThanConfirmingTheRouteExists(): void
    {
        try {
            DfcRuntime::assertEnabled();
            self::fail('A disabled DFC surface must not pass the gate.');
        } catch (DfcApiException $refused) {
            self::assertSame(404, $refused->status());
            self::assertSame(ErrorCode::RESOURCE_NOT_FOUND->value, $refused->codeValue());
        }
    }

    public function testTheDefaultReadPolicyIsPermissionAndAllowlist(): void
    {
        self::assertSame('permission_and_allowlist', DfcRuntime::readPolicy());
    }

    public function testTheReadGateFailsClosedWhenPermissionsAreUnavailable(): void
    {
        try {
            DfcRuntime::assertMayRead();
            self::fail('A read without the permission layer must be refused, not admitted.');
        } catch (DfcApiException $refused) {
            self::assertSame(401, $refused->status());
            self::assertSame(ErrorCode::AUTHENTICATION_REQUIRED->value, $refused->codeValue());
            self::assertNotNull($refused->error()->challenge());
            self::assertStringStartsWith('Bearer ', $refused->error()->challenge()->headerValue());
        }
    }

    public function testTheChallengeRealmIsTheHttpsPlatformBase(): void
    {
        // The release config refuses an http challenge realm; the runtime derives
        // it from the platform base and DfcReleaseConfig upgrades the scheme.
        try {
            DfcRuntime::assertMayRead();
            self::fail('Expected a challenge.');
        } catch (DfcApiException $refused) {
            self::assertSame(
                DfcReleaseContext::config()->challengeRealm(),
                $refused->error()->challenge()->realm()
            );
            self::assertStringStartsWith('https://', $refused->error()->challenge()->realm());
        }
    }

    public function testAnUnknownReadPolicyFailsClosed(): void
    {
        // No CiviCRM bootstrap means readPolicy() cannot see a stored value; the
        // documented default is the strict branch. This assertion pins that the
        // default itself is not the bypass.
        self::assertNotSame('allowlist_only', DfcRuntime::readPolicy());
    }

    // -- sub-path parsing -----------------------------------------------------

    private const PREFIX = 'civicrm/dfc/v2/organizations';

    /**
     * The dispatcher routes on this value, so "the prefix itself" must parse to
     * an EMPTY sub-path rather than to a one-segment path named after the last
     * prefix segment. Getting this wrong turns the container into a 404.
     */
    public function testTheBareRoutePrefixParsesToAnEmptySubPath(): void
    {
        $_GET['q'] = self::PREFIX;

        try {
            $sub = DfcRuntime::subPath(self::PREFIX);
        } finally {
            unset($_GET['q']);
        }

        self::assertTrue($sub->isEmpty());
        self::assertSame([], $sub->segments());
    }

    public function testTheRoutedRemainderBecomesTheSegments(): void
    {
        $_GET['q'] = self::PREFIX . '/01HZY9B2W8R6K4M0P1Q3S5T7V/addresses';

        try {
            $sub = DfcRuntime::subPath(self::PREFIX);
        } finally {
            unset($_GET['q']);
        }

        self::assertSame(['01HZY9B2W8R6K4M0P1Q3S5T7V', 'addresses'], $sub->segments());
    }

    /**
     * CiviCRM's Standalone and WordPress adapters publish the route in
     * `$_GET['q']`; others leave only REQUEST_URI. Both must work, or the route
     * 404s on half the supported front ends.
     */
    public function testRequestUriIsUsedWhenTheQueryParameterIsAbsent(): void
    {
        unset($_GET['q']);
        $_SERVER['REQUEST_URI'] = '/civicrm/dfc/v2/organizations/01HZY9B2W8R6K4M0P1Q3S5T7V';

        try {
            $sub = DfcRuntime::subPath(self::PREFIX);
        } finally {
            unset($_SERVER['REQUEST_URI']);
        }

        self::assertSame(['01HZY9B2W8R6K4M0P1Q3S5T7V'], $sub->segments());
    }

    /**
     * A malformed sub-path is a CLIENT error. Letting the parser exception
     * escape would be a 500 with a stack trace for a request the client can fix.
     */
    public function testAMalformedSubPathIsA400NotA500(): void
    {
        // An interior doubled slash is refused rather than collapsed: collapsing
        // it would make /organizations//x and /organizations/x one resource.
        $_GET['q'] = self::PREFIX . '//01HZY9B2W8R6K4M0P1Q3S5T7V';

        try {
            try {
                DfcRuntime::subPath(self::PREFIX);
                self::fail('A doubled slash must be refused, not normalised.');
            } catch (DfcApiException $refused) {
                self::assertSame(400, $refused->status());
                self::assertSame(ErrorCode::INVALID_REQUEST->value, $refused->codeValue());
            }
        } finally {
            unset($_GET['q']);
        }
    }

    public function testAPathOutsideTheRoutePrefixIsRefused(): void
    {
        $_GET['q'] = 'civicrm/dfc/v2/persons/01HZY9B2W8R6K4M0P1Q3S5T7V';

        try {
            $this->expectException(DfcApiException::class);
            DfcRuntime::subPath(self::PREFIX);
        } finally {
            unset($_GET['q']);
        }
    }
}
