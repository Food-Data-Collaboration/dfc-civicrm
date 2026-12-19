<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Http\Page;

use Civi\Dfc\Http\Page\ProtectedContactResourceSupport;
use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Controller\Serialisation\CanonicalJson;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pure half of a protected resource: decode, locate, identify, encode.
 *
 * ============================================================================
 * THE TWO METHODS THAT DECIDE WHAT GETS WRITTEN
 * ============================================================================
 * {@see testAListOfTwoIsNotASingleReference()} and
 * {@see testANodeWithoutATypeIsNotLocated()}. Both return "no answer" instead of a
 * plausible one. A resource that accepted the first of two `hasMainContact` values,
 * or that fell back to the document's only node when no `@type` matched, would persist
 * a relationship the request never asserted.
 *
 * Everything here is framework-free, so it is unit-testable: no CiviCRM bootstrap is
 * involved. The parts that write (and therefore need a database) are exercised against
 * the live container instead.
 */
#[CoversClass(ProtectedContactResourceSupport::class)]
final class ProtectedContactResourceSupportTest extends TestCase
{
    // -- decode ---------------------------------------------------------------

    public function testAJsonObjectDecodes(): void
    {
        self::assertSame(
            ['@id' => 'https://platform.example/dfc/v2/organizations/farm', '@type' => 'dfc-b:Organization'],
            ProtectedContactResourceSupport::decode(
                '{"@id":"https://platform.example/dfc/v2/organizations/farm","@type":"dfc-b:Organization"}'
            )
        );
    }

    public function testAJsonGraphDecodes(): void
    {
        $decoded = ProtectedContactResourceSupport::decode('{"@graph":[{"@id":"#a"},{"@id":"#b"}]}');

        self::assertCount(2, $decoded['@graph']);
    }

    public function testABrokenBodyIsAJsonException(): void
    {
        $this->expectException(\JsonException::class);

        ProtectedContactResourceSupport::decode('{"@id":');
    }

    public function testAScalarBodyIsRefusedRatherThanBeingCastToADocument(): void
    {
        // `"Acme"` is legal JSON and legal JSON-LD. It is not a DFC node, and casting
        // it to ['Acme'] would produce a document nobody wrote.
        $this->expectException(\InvalidArgumentException::class);

        ProtectedContactResourceSupport::decode('"Acme"');
    }

    // -- nodes ----------------------------------------------------------------

    public function testAGraphIsUnwrapped(): void
    {
        $nodes = ProtectedContactResourceSupport::nodes(['@graph' => ['a', 'b']]);

        self::assertSame(['a', 'b'], $nodes);
    }

    public function testABareListIsTheGraph(): void
    {
        self::assertSame(['a', 'b'], ProtectedContactResourceSupport::nodes(['a', 'b']));
    }

    public function testASingleNodeIsWrapped(): void
    {
        $node = ['@id' => 'https://platform.example/dfc/v2/organizations/farm'];

        self::assertSame([$node], ProtectedContactResourceSupport::nodes($node));
    }

    public function testAnEmptyDocumentHasOneNodeWhichIsTheDocument(): void
    {
        // `[]` is ambiguous (empty graph or empty node); treating it as one node lets
        // the type/schema stage report the missing `@type` instead of this helper
        // silently reporting "no nodes" and letting the document pass unchecked.
        self::assertSame([[]], ProtectedContactResourceSupport::nodes([]));
    }

    public function testAnExplicitlyEmptyGraphHasNoNodes(): void
    {
        // Distinguishable from the above: `@graph: []` SAID it contains nothing.
        self::assertSame([], ProtectedContactResourceSupport::nodes(['@graph' => []]));
    }

    // -- firstNodeOfType -----------------------------------------------------

    public function testAPreferredTypeWinsOverADocumentOrderMatch(): void
    {
        $enterprise = ['@id' => 'urn:enterprise', '@type' => 'dfc-b:Enterprise'];
        $organization = ['@id' => 'urn:organization', '@type' => 'dfc-b:Organization'];

        self::assertSame(
            $organization,
            ProtectedContactResourceSupport::firstNodeOfType(
                ['@graph' => [$enterprise, $organization]],
                'Organization',
                'Enterprise'
            )
        );
    }

    public function testAnEnterpriseIsFoundWhenThatIsAllThereIs(): void
    {
        // dfc-b:Enterprise is the alias of dfc-b:Organization (PRD-002 "Upstream
        // refresh" item 6), so a document using only the alias must still locate its
        // organization node.
        $enterprise = ['@id' => 'urn:enterprise', '@type' => 'dfc-b:Enterprise'];

        self::assertSame(
            $enterprise,
            ProtectedContactResourceSupport::firstNodeOfType(['@graph' => [$enterprise]], 'Organization', 'Enterprise')
        );
    }

    public function testAListOfTypesMatchesIfAnyMemberMatches(): void
    {
        $node = ['@id' => 'urn:a', '@type' => ['dfc-b:Organization', 'dfc-b:Enterprise']];

        self::assertSame($node, ProtectedContactResourceSupport::firstNodeOfType(['@graph' => [$node]], 'Organization'));
    }

    public function testANodeWithoutATypeIsNotLocated(): void
    {
        // No fallback to "the only node": an untyped node is not an Organization, and
        // persisting it as one would be an invention.
        self::assertNull(
            ProtectedContactResourceSupport::firstNodeOfType(['@graph' => [['@id' => 'urn:a']]], 'Organization')
        );
    }

    public function testAnUnqualifiedTypeIsAccepted(): void
    {
        $node = ['@id' => 'urn:a', '@type' => 'Person'];

        self::assertSame($node, ProtectedContactResourceSupport::firstNodeOfType(['@graph' => [$node]], 'Person'));
    }

    public function testAnAdjacentTypeIsNotAMatch(): void
    {
        // `PhysicalPlace` must not satisfy a request for `Place`, and vice versa:
        // prefix matching is how a near-miss type becomes a persisted resource.
        $node = ['@id' => 'urn:a', '@type' => 'dfc-b:PhysicalPlace'];

        self::assertNull(ProtectedContactResourceSupport::firstNodeOfType(['@graph' => [$node]], 'Place'));
    }

    // -- shortType ------------------------------------------------------------

    /** @return iterable<string, array{string, string}> */
    public static function types(): iterable
    {
        yield 'business CURIE' => ['dfc-b:Organization', 'Organization'];
        yield 'technical CURIE' => ['dfc-t:Address', 'Address'];
        yield 'unqualified' => ['Person', 'Person'];
        yield 'an absolute IRI is untouched' => [
            'https://w3id.org/dfc/ontology/v2.0.0/src/DFC_BusinessOntology.owl#Organization',
            'https://w3id.org/dfc/ontology/v2.0.0/src/DFC_BusinessOntology.owl#Organization',
        ];
    }

    #[DataProvider('types')]
    public function testShortTypeStripsOnlyTheDfcPrefixes(string $type, string $expected): void
    {
        self::assertSame($expected, ProtectedContactResourceSupport::shortType($type));
    }

    // -- nodeId --------------------------------------------------------------

    public function testTheJsonLdKeywordAndTheBarePropertyAreBothRead(): void
    {
        self::assertSame('urn:a', ProtectedContactResourceSupport::nodeId(['@id' => 'urn:a']));
        self::assertSame('urn:b', ProtectedContactResourceSupport::nodeId(['id' => 'urn:b']));
    }

    public function testAnIdentifierIsTrimmed(): void
    {
        self::assertSame('urn:a', ProtectedContactResourceSupport::nodeId(['@id' => '  urn:a  ']));
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function nodesWithoutAUsableId(): iterable
    {
        yield 'absent' => [[]];
        yield 'null' => [['@id' => null]];
        yield 'an array' => [['@id' => ['urn:a']]];
        yield 'blank' => [['@id' => '   ']];
        yield 'a boolean typo' => [['@id' => true]];
        yield 'an integer' => [['@id' => 42]];
    }

    #[DataProvider('nodesWithoutAUsableId')]
    public function testANodeWithoutAUsableIdYieldsTheEmptyString(array $node): void
    {
        self::assertSame('', ProtectedContactResourceSupport::nodeId($node));
    }

    // -- referenceId ----------------------------------------------------------

    public function testAReferenceNodeYieldsItsId(): void
    {
        self::assertSame('urn:a', ProtectedContactResourceSupport::referenceId(['@id' => 'urn:a']));
        self::assertSame('urn:a', ProtectedContactResourceSupport::referenceId(['id' => 'urn:a']));
    }

    public function testAOneElementListYieldsItsId(): void
    {
        self::assertSame('urn:a', ProtectedContactResourceSupport::referenceId([['@id' => 'urn:a']]));
    }

    public function testABareStringYieldsItself(): void
    {
        self::assertSame('urn:a', ProtectedContactResourceSupport::referenceId('urn:a'));
    }

    public function testAOneElementListOfStringsYieldsTheString(): void
    {
        self::assertSame('urn:a', ProtectedContactResourceSupport::referenceId(['urn:a']));
    }

    public function testAnEmbeddedNodeNamesTheSameResourceAndIsAccepted(): void
    {
        // A client may inline a Person it already knows. Its `@id` is the identity of
        // the same resource; whether that resource exists here is the caller's check,
        // not this method's guess.
        self::assertSame(
            'urn:a',
            ProtectedContactResourceSupport::referenceId(['@id' => 'urn:a', '@type' => 'dfc-b:Person'])
        );
        self::assertSame(
            'urn:a',
            ProtectedContactResourceSupport::referenceId([['@id' => 'urn:a', 'dfc-b:firstName' => 'Rachel']])
        );
    }

    public function testAListOfTwoIsNotASingleReference(): void
    {
        // hasMainContact is 1..1 upstream. Choosing one of two submitted values would
        // persist a relationship the request did not assert.
        self::assertNull(ProtectedContactResourceSupport::referenceId([['@id' => 'urn:a'], ['@id' => 'urn:b']]));
        self::assertNull(ProtectedContactResourceSupport::referenceId(['urn:a', 'urn:b']));
    }

    /** @return iterable<string, array{mixed}> */
    public static function valuesThatAreNotAReference(): iterable
    {
        yield 'null' => [null];
        yield 'an empty list' => [[]];
        yield 'a bool' => [true];
        yield 'an intersection id' => [42];
        yield 'a property bag with no identity' => [['@type' => 'dfc-b:Person']];
        yield 'a blank string' => ['   '];
        yield 'a two-element list' => [['urn:a', 'urn:b']];
    }

    #[DataProvider('valuesThatAreNotAReference')]
    public function testSomethingThatIsNotAReferenceYieldsNull(mixed $value): void
    {
        self::assertNull(ProtectedContactResourceSupport::referenceId($value));
    }

    // -- output --------------------------------------------------------------

    public function testTheContextIsPrependableAndDoesNotOverwriteADocumentKey(): void
    {
        $output = ProtectedContactResourceSupport::output(
            ['@id' => 'urn:a', '@context' => 'https://example.test/other'],
            'https://platform.example/dfc/v2/context.jsonld'
        );

        self::assertSame('https://platform.example/dfc/v2/context.jsonld', $output['@context']);
        self::assertSame('urn:a', $output['@id']);
    }

    public function testOutputIsSerialisedInCanonicalOrder(): void
    {
        // Two orderings of the same node must produce the same bytes, because that is
        // what makes a re-read comparable.
        $a = ProtectedContactResourceSupport::output(['b' => 1, 'a' => 2], 'https://example.test/ctx');
        $b = ProtectedContactResourceSupport::output(['a' => 2, 'b' => 1], 'https://example.test/ctx');

        self::assertSame(CanonicalJson::encode($a), CanonicalJson::encode($b));
        self::assertStringStartsWith('{"@context":', CanonicalJson::encode($a));
    }

    public function testAListOfNodesIsRefusedRatherThanGivenNumericKeys(): void
    {
        // `['@context' => $c] + $list` produces {"0": ..., "1": ..., "@context": ...},
        // which is neither a node nor a graph. Refusing keeps a future caller from
        // shipping it.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/@graph/');

        ProtectedContactResourceSupport::output(
            [['@id' => 'urn:a'], ['@id' => 'urn:b']],
            'https://example.test/ctx'
        );
    }

    public function testAnUnusableContextUrlIsRefusedRatherThanEmitted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProtectedContactResourceSupport::output(['@id' => 'urn:a'], '   ');
    }

    // -- x-dfc-version --------------------------------------------------------

    public function testTheConfiguredVersionIsAccepted(): void
    {
        $configured = DfcReleaseContext::config()->dfcVersion();
        $_SERVER['HTTP_X_DFC_VERSION'] = $configured;

        try {
            ProtectedContactResourceSupport::assertRequestVersion();
            self::assertTrue(TRUE, 'The configured version must be accepted.');
        } finally {
            unset($_SERVER['HTTP_X_DFC_VERSION']);
        }
    }

    public function testAMissingVersionHeaderIsA422(): void
    {
        unset($_SERVER['HTTP_X_DFC_VERSION']);

        try {
            ProtectedContactResourceSupport::assertRequestVersion();
            self::fail('A missing x-dfc-version must be refused.');
        } catch (DfcApiException $refused) {
            self::assertSame(422, $refused->status());
            self::assertSame('x-dfc-version', $refused->error()->diagnostics()[0]->predicate());
        }
    }

    public function testAnotherReleaseIsA422ThatNamesTheServedOne(): void
    {
        // The client has to be able to fix this without reading our source: the
        // constraint carries the value this deployment serves.
        $_SERVER['HTTP_X_DFC_VERSION'] = '9.9.9';

        try {
            ProtectedContactResourceSupport::assertRequestVersion();
            self::fail('A mismatched x-dfc-version must be refused.');
        } catch (DfcApiException $refused) {
            self::assertSame(422, $refused->status());
            self::assertSame(
                'equals=' . DfcReleaseContext::config()->dfcVersion(),
                $refused->error()->diagnostics()[0]->constraint()
            );
        } finally {
            unset($_SERVER['HTTP_X_DFC_VERSION']);
        }
    }

    public function testAVersionListIsRefusedRatherThanGuessedAt(): void
    {
        // `x-dfc-version: 2.0.0, 1.0.0` is legal HTTP list syntax. Picking one would be a
        // guess about which release the client meant.
        $_SERVER['HTTP_X_DFC_VERSION'] = DfcReleaseContext::config()->dfcVersion() . ', 1.0.0';

        try {
            ProtectedContactResourceSupport::assertRequestVersion();
            self::fail('A version list must be refused.');
        } catch (DfcApiException $refused) {
            self::assertSame(422, $refused->status());
        } finally {
            unset($_SERVER['HTTP_X_DFC_VERSION']);
        }
    }

    // -- emit / emitError -----------------------------------------------------

    public function testEmitWritesCanonicalJsonLd(): void
    {
        $document = ProtectedContactResourceSupport::output(
            ['@id' => 'urn:a', '@type' => 'dfc-b:Organization'],
            'https://platform.example/dfc/v2/context.jsonld'
        );

        ob_start();
        try {
            ProtectedContactResourceSupport::emit($document);
        } finally {
            $body = (string) ob_get_clean();
        }

        self::assertSame(CanonicalJson::encode($document), $body);
        self::assertStringStartsWith('{"@context":', $body);
    }

    public function testEmitErrorWritesAProblemDocumentAndNotHtml(): void
    {
        ob_start();
        try {
            ProtectedContactResourceSupport::emitError(
                DfcApiException::of(ProtocolError::notFound())
            );
        } finally {
            $body = (string) ob_get_clean();
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $decoded['status']);
        self::assertSame('resource_not_found', $decoded['code']);
        self::assertStringNotContainsString('<html', strtolower($body));
    }

    public function testEmitErrorPreservesTheProtocolStatusAndDiagnostics(): void
    {
        $_SERVER['HTTP_X_DFC_VERSION'] = '9.9.9';

        try {
            try {
                ProtectedContactResourceSupport::assertRequestVersion();
                self::fail('A mismatched version must be refused.');
            } catch (DfcApiException $refused) {
                ob_start();
                try {
                    ProtectedContactResourceSupport::emitError($refused);
                } finally {
                    $body = (string) ob_get_clean();
                }
            }
        } finally {
            unset($_SERVER['HTTP_X_DFC_VERSION']);
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(422, $decoded['status']);
        self::assertSame('validation_failed', $decoded['code']);
        self::assertSame('x-dfc-version', $decoded['violations'][0]['predicate']);
    }
}
