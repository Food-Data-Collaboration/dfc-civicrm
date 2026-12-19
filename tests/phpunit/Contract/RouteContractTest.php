<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Contract;

use Civi\Dfc\Http\Page\OrganizationRoutes;
use Civi\Dfc\Http\Page\PersonResource;
use Civi\Dfc\Http\Page\PlatformWebId;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Pins our declared routes against the published DFC contract.
 *
 * WHY THIS IS A TEST RATHER THAN A COMMENT.
 *
 * Three routes this extension originally declared did not exist in
 * dfc-ldp.yaml: /platform/webid, /persons and /places. All three were
 * invented. They would have installed cleanly, appeared in the CiviCRM menu,
 * and 404'd for every real DFC client — because no client written against the
 * standard would ever call them. Nothing in a unit suite would have caught it.
 *
 * The contract is a file we fetch, not something we ship, so the assertions
 * below run against a recorded copy of the path table rather than a live fetch:
 * a network dependency in a unit test is a flaky test, and this suite has to be
 * able to say "the contract moved and we did not" even offline.
 *
 * Update the fixture by re-fetching:
 *   curl -sS https://raw.githubusercontent.com/Food-Data-Collaboration/dfc-api-doc/main/dfc-ldp.yaml \
 *     -o tests/fixtures/contract/dfc-ldp.yaml
 * then copy the `paths:` keys into tests/fixtures/contract/dfc-ldp-paths.json.
 *
 * @see BLK-013, and https://github.com/Food-Data-Collaboration/dfc-api-doc/issues/15
 */
final class RouteContractTest extends TestCase
{
    /**
     * Our route prefixes, mapped to the DFC contract paths each one serves.
     *
     * Left column: `<path>` in xml/Menu/dfc_civicrm.xml, minus the
     * civicrm/dfc/v2 prefix. Right column: the OpenAPI path template(s) the
     * handler dispatches.
     *
     * The mapping is deliberately not 1:1 on the wire. CiviCRM selects the
     * longest matching path prefix, so one menu row owns a whole hierarchy:
     * OrganizationRoutes parses the remainder itself. This table is the
     * authoritative statement of which contract paths that dispatcher serves.
     */
    private const ROUTE_TO_CONTRACT = [
        // Discovery
        'webid' => '/webid',
        // One dispatcher for the whole organization hierarchy.
        'organizations' => [
            '/organizations',
            '/organizations/{organizationId}',
            '/organizations/{organizationId}/addresses',
            '/organizations/{organizationId}/physical-places',
            '/organizations/{organizationId}/physical-places/{placeId}/index',
            '/organizations/{organizationId}/affiliated-to',
            '/organizations/{organizationId}/social-medias',
            '/organizations/{organizationId}/customer-categories',
        ],
        // Individuals
        'persons' => '/persons/{personId}/index',
    ];

    /**
     * Contract paths with no handler yet, and therefore no route.
     *
     * Registering a route whose page class does not exist turns every request
     * into a 500 class-not-found. A 404 is the honest answer until the handler
     * lands. These entries are asserted to exist in the recorded contract, so
     * the gap is visible and a future addition is deliberate.
     */
    private const DEFERRED_CONTRACT_PATHS = [
        '/identity-service',
        '/users/{userId}/webid',
        '/users/{userId}/prefs',
        '/users/{userId}/privateTypeIndex',
        '/phone-numbers/{phoneNumberId}/index',
    ];

    /**
     * Classes PRD-002 §1 puts permanently out of scope. dfc-ldp.yaml declares
     * them; we must not route them. A route here is not a gap, it is a scope
     * violation, and it would return partial product data over HTTP.
     */
    private const OUT_OF_SCOPE_SEGMENTS = [
        'supplied-products',
        'orders',
        'orderlines',
        'catalogs',
        'certifications',
        'template-sale-sessions',
        'routes',
    ];

    /**
     * Segments that LOOK out of scope but are not, and why.
     *
     * An earlier version of this list included 'customer-categories' and the
     * test caught it. Checked against dfc-ldp.yaml: that path is "Get
     * Organization Customer Categories Container", a container of
     * dfc-b:CustomerCategory - a controlled-vocabulary enumeration. It carries
     * no Product, Order or Offer semantics, it is GET-only, and it is not in the
     * PRD-002 §1 exclusion list. Routing it is correct.
     *
     * Recorded because the name reads like commerce, and the next person to
     * touch this list will wonder.
     */
    private const IN_SCOPE_AFTER_ALL = [
        'customer-categories' => 'container of dfc-b:CustomerCategory, a vocabulary enumeration; GET-only, no product or order semantics',
        'physical-places' => 'dfc-b:PhysicalPlace, in scope per PRD-002 §1 despite being org-scoped',
        'phone-numbers' => 'dfc-b:PhoneNumber, in scope per PRD-002 §1',
        'social-medias' => 'dfc-b:SocialMedia, in scope per PRD-002 §1',
        'addresses' => 'dfc-b:Address, in scope per PRD-002 §1',
        'affiliated-to' => 'dfc-b:affiliates relationship target, in scope per PRD-002 §1',
    ];

    /** In-scope contract paths that carry product or order semantics. */
    private const OUT_OF_SCOPE_CONTRACT_PATHS = [
        '/organizations/{organizationId}/supplied-products',
        '/organizations/{organizationId}/orders',
        '/organizations/{organizationId}/orders/{orderId}/index',
        '/organizations/{organizationId}/orders/{orderId}/orderlines',
        '/organizations/{organizationId}/orders/{orderId}/orderlines/{lineId}/index',
        '/organizations/{organizationId}/catalogs',
        '/organizations/{organizationId}/catalogs/{catalogId}/index',
        '/organizations/{organizationId}/certifications',
        '/organizations/{organizationId}/certifications/{certificationId}/index',
        '/organizations/{organizationId}/template-sale-sessions',
        '/organizations/{organizationId}/template-sale-sessions/{sessionId}/index',
        '/organizations/{organizationId}/routes',
        '/organizations/{organizationId}/routes/{routeId}/index',
    ];

    private SimpleXMLElement $menu;

    private const ROUTE_PREFIX = 'civicrm/dfc/v2';

    protected function setUp(): void
    {
        $path = __DIR__ . '/../../../xml/Menu/dfc_civicrm.xml';
        self::assertFileExists($path, 'the route table under test must exist');
        $menu = @simplexml_load_file($path);
        self::assertNotFalse($menu, 'xml/Menu/dfc_civicrm.xml must be well-formed XML');
        $this->menu = $menu;
    }

    /** @return list<string> */
    private function declaredPaths(): array
    {
        $paths = [];
        foreach ($this->menu->item as $item) {
            $paths[] = (string) $item->path;
        }

        return $paths;
    }

    /** @return list<string> paths with our prefix stripped */
    private function declaredPathsRelative(): array
    {
        return array_map(
            static fn (string $p): string => str_replace(self::ROUTE_PREFIX . '/', '', $p),
            $this->declaredPaths()
        );
    }

    /** @return list<string> the recorded contract path table */
    private function contractPaths(): array
    {
        $fixture = __DIR__ . '/../../fixtures/contract/dfc-ldp-paths.json';
        self::assertFileExists($fixture, 'recorded contract path table missing; re-fetch dfc-ldp.yaml');
        $paths = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($paths);

        /** @var list<string> $paths */
        return $paths;
    }

    /** @return list<string> every contract path this extension claims to serve */
    private function mappedContractPaths(): array
    {
        $targets = [];
        foreach (self::ROUTE_TO_CONTRACT as $targetsForRoute) {
            foreach ((array) $targetsForRoute as $target) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    public function testEveryDeclaredRouteIsMappedToAContractPath(): void
    {
        $declared = $this->declaredPathsRelative();
        $unmapped = array_diff($declared, array_keys(self::ROUTE_TO_CONTRACT));

        self::assertSame(
            [],
            array_values($unmapped),
            'every declared route must state which DFC contract path it implements. '
            . 'The three routes we previously invented (/platform/webid, /persons, /places) '
            . 'were exactly the unmapped ones.'
        );
    }

    public function testEveryMappedContractPathActuallyExistsInTheContract(): void
    {
        $missing = array_values(array_diff($this->mappedContractPaths(), $this->contractPaths()));

        self::assertSame(
            [],
            $missing,
            'these routes claim to implement contract paths that dfc-ldp.yaml does not declare'
        );
    }

    /**
     * The surface is small on purpose. This pins it so adding or removing a
     * route is a visible, reviewed change rather than a quiet drift.
     */
    public function testTheDeclaredSurfaceIsExactlyWhatThisExtensionImplements(): void
    {
        self::assertSame(['webid', 'organizations', 'persons'], $this->declaredPathsRelative());

        $callbacks = [];
        foreach ($this->menu->item as $item) {
            $callbacks[str_replace(self::ROUTE_PREFIX . '/', '', (string) $item->path)]
                = (string) $item->page_callback;
        }

        self::assertSame(
            [
                'webid' => PlatformWebId::class,
                'organizations' => OrganizationRoutes::class,
                'persons' => PersonResource::class,
            ],
            $callbacks
        );
    }

    /**
     * A deferred contract path must stay deferred: real in the contract, but
     * neither declared nor claimed by a dispatcher.
     */
    public function testDeferredContractPathsAreRealButNotRouted(): void
    {
        $contract = $this->contractPaths();
        $declared = $this->declaredPathsRelative();
        $mapped = $this->mappedContractPaths();

        foreach (self::DEFERRED_CONTRACT_PATHS as $path) {
            self::assertContains($path, $contract, $path . ' must still exist in the recorded contract');
            self::assertNotContains($path, $mapped, $path . ' has no handler and must not be claimed');

            $prefix = explode('/', trim($path, '/'))[0];
            self::assertNotContains(
                $prefix,
                $declared,
                'the ' . $prefix . ' prefix must not be registered until its handler exists'
            );
        }
    }

    /**
     * The regression this whole file exists for.
     */
    public function testTheRoutesWePreviouslyInventedAreNotReintroduced(): void
    {
        $declared = $this->declaredPathsRelative();

        self::assertNotContains(
            'platform/webid',
            $declared,
            'dfc-ldp.yaml has no /platform/webid - the platform WebID is served at /webid'
        );
        // 'persons' IS declared - but as the prefix that serves
        // /persons/{personId}/index, NOT as a container. There is no
        // dfc_container argument anywhere in the menu, which is the distinction
        // asserted here.
        self::assertSame(
            [],
            $this->declaredContainerPaths(),
            'dfc-ldp.yaml has no /persons container - persons sit outside any organization'
        );
        self::assertContains(
            'persons',
            $declared,
            'the /persons prefix must still be registered to serve /persons/{personId}/index'
        );
        self::assertNotContains(
            'places',
            $declared,
            'dfc-ldp.yaml has no top-level /places - places are nested as physical-places'
        );
        self::assertNotContains(
            'agents',
            $declared,
            'dfc-ldp.yaml declares no /agents container - Agent is a schema superclass'
        );
    }

    public function testNoRouteServesAnOutOfScopeClass(): void
    {
        $offenders = [];
        foreach ($this->declaredPathsRelative() as $path) {
            foreach (self::OUT_OF_SCOPE_SEGMENTS as $segment) {
                if (str_contains($path, $segment)) {
                    $offenders[] = $path . ' (matches ' . $segment . ')';
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'PRD-002 §1 puts these permanently out of scope. Serving them over HTTP would '
            . 'return partial product/order data, which the plan explicitly forbids.'
        );
    }

    public function testNoRouteIsDeclaredForAnOutOfScopeContractPath(): void
    {
        $offenders = array_values(array_intersect($this->mappedContractPaths(), self::OUT_OF_SCOPE_CONTRACT_PATHS));

        self::assertSame([], $offenders);
    }

    /**
     * The access decision belongs to the handler, not to CiviCRM's menu layer.
     *
     * A menu-level `access dfc api` refusal is an HTML permission page emitted
     * before the handler runs: the client asked for JSON-LD and gets HTML, with
     * no x-dfc-version and no protocol error code. Every route therefore opens
     * the menu gate and lets DfcRuntime / AuthorizationStage answer in the DFC
     * vocabulary. This test pins BOTH halves: no access_arguments, and the
     * numeric callback that makes the menu gate unconditional.
     */
    public function testEveryRouteDelegatesTheAccessDecisionToTheProtocolHandler(): void
    {
        foreach ($this->menu->item as $item) {
            self::assertSame(
                '1',
                (string) $item->access_callback,
                'route ' . (string) $item->path . ' must delegate access to the handler '
                . '(access_callback 1), not to CiviCRM HTML'
            );
            self::assertSame(
                '',
                trim((string) $item->access_arguments),
                'route ' . (string) $item->path . ' must not carry a menu-level permission: '
                . 'the refusal would be HTML and would omit x-dfc-version'
            );
            self::assertNotSame('', (string) $item->page_callback);
            self::assertNotSame('', (string) $item->title);
        }
    }

    /**
     * Every route needs a page class. Unlike the earlier revision of this file,
     * all three now exist; a missing one is a 500 at request time and must fail
     * here first.
     */
    public function testEveryReferencedPageClassExists(): void
    {
        $missing = [];
        foreach ($this->menu->item as $item) {
            $class = (string) $item->page_callback;
            if (!class_exists($class)) {
                $missing[] = $class;
            }
        }

        self::assertSame([], $missing, 'routes must not point at classes that do not exist');
    }

    /**
     * The organization hierarchy has exactly one menu row.
     *
     * CRM_Core_Menu::readXML() overwrites a duplicate <path>, so two rows on
     * this prefix do not mean two handlers - they mean one of them silently
     * disappears. OrganizationRoutes is the dispatcher that prevents that.
     */
    public function testTheOrganizationPrefixHasExactlyOneDispatcher(): void
    {
        $rows = [];
        foreach ($this->menu->item as $item) {
            if ((string) $item->path === self::ROUTE_PREFIX . '/organizations') {
                $rows[] = (string) $item->page_callback;
            }
        }

        self::assertSame([OrganizationRoutes::class], $rows);
    }

    /**
     * The generic query-argument container handler is not a route any more.
     *
     * Keeping this assertion means a future edit cannot reintroduce the flat
     * `organizations/addresses` style rows without noticing that the real path
     * hierarchy is the contract.
     */
    public function testNoRouteUsesTheLegacyContainerQueryHandler(): void
    {
        foreach ($this->menu->item as $item) {
            self::assertStringNotContainsString(
                'dfc_container=',
                (string) $item->page_arguments,
                'route ' . (string) $item->path . ' must be dispatched from the path hierarchy'
            );
            self::assertStringNotContainsString(
                'LdpContainer',
                (string) $item->page_callback,
                'route ' . (string) $item->path . ' must not use the legacy container handler'
            );
        }
    }

    /**
     * Duplicate <path> values are not routes: CiviCRM overwrites them.
     */
    public function testEveryRoutePrefixIsDeclaredExactlyOnce(): void
    {
        $declared = $this->declaredPaths();

        self::assertSame(
            count($declared),
            count(array_unique($declared)),
            'two menu rows share a <path>, so CiviCRM will silently drop one of them'
        );
    }

    /**
     * @return list<string> paths declared as LDP containers via query argument
     */
    private function declaredContainerPaths(): array
    {
        $paths = [];
        foreach ($this->menu->item as $item) {
            if (str_contains((string) $item->page_arguments, 'dfc_container=')) {
                $paths[] = str_replace(self::ROUTE_PREFIX . '/', '', (string) $item->path);
            }
        }

        return $paths;
    }
}
