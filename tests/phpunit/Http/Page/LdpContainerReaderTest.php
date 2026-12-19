<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Http\Page;

use Civi\Dfc\Http\Page\LdpContainerReader;
use Civi\Dfc\Test\Identity\IdentityFixtureTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The container reader's public shape.
 *
 * The non-empty branch needs the extension's resource table, so it belongs to
 * the live/integration suite. The empty branch is pure and is where the
 * "container key and container URI are different things" rule is easiest to
 * see: an empty partition still renders a container at the URI the contract
 * names, with an empty (never missing) `ldp:contains`.
 */
#[CoversClass(LdpContainerReader::class)]
final class LdpContainerReaderTest extends TestCase
{
    use IdentityFixtureTrait;

    public function testAnEmptyPartitionRendersAnEmptyContainerAtTheGivenUri(): void
    {
        $config = self::fixtureConfig();

        $document = (new LdpContainerReader())->render(
            '',
            'https://platform.example/dfc/v2/organizations/01HZY9B2W8R6K4M0P1Q3S5T7V/addresses',
            $config
        );

        self::assertSame(
            'https://platform.example/dfc/v2/organizations/01HZY9B2W8R6K4M0P1Q3S5T7V/addresses',
            $document['@id']
        );
        self::assertSame('ldp:BasicContainer', $document['@type']);
        self::assertSame([], $document['ldp:contains']);
        self::assertSame(
            [$config->contextUrl(), ['ldp' => 'http://www.w3.org/ns/ldp#']],
            $document['@context']
        );
    }
}
