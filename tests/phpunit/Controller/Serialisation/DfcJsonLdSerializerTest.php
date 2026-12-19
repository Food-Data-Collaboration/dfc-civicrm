<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Controller\Serialisation;

use Civi\Dfc\V2\Controller\Serialisation\CanonicalJson;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The additive inline-context change, and the shapes that must not move.
 *
 * The published DFC context has no `foaf:`, `pim:` or `solid:` prefix, so the
 * discovery documents need an inline prefix map after the context URL. Existing
 * documents must keep emitting a plain string context: a serializer that
 * silently changed every document's context array would be a wire break for
 * every client.
 */
#[CoversClass(DfcJsonLdSerializer::class)]
final class DfcJsonLdSerializerTest extends TestCase
{
    private const CONTEXT = 'https://w3id.org/dfc/ontology/v2.0.0/context/context_2.0.0.json';

    public function testANodeWithoutPrefixesKeepsThePlainStringContext(): void
    {
        $document = (new DfcJsonLdSerializer())->document(
            ['@id' => 'https://platform.example/dfc/v2/organizations/farm', '@type' => 'dfc-b:Organization'],
            self::CONTEXT
        );

        self::assertSame(self::CONTEXT, $document['@context']);
        self::assertSame('https://platform.example/dfc/v2/organizations/farm', $document['@id']);
    }

    public function testPrefixesBecomeTheSecondContextMemberAndDoNotOverwriteTheFirst(): void
    {
        $document = (new DfcJsonLdSerializer())->document(
            ['@id' => 'urn:a', 'foaf:name' => 'A'],
            self::CONTEXT,
            ['foaf' => 'http://xmlns.com/foaf/0.1/']
        );

        self::assertSame(
            [self::CONTEXT, ['foaf' => 'http://xmlns.com/foaf/0.1/']],
            $document['@context']
        );
    }

    public function testAGraphCarriesTheSameInlineContext(): void
    {
        $document = (new DfcJsonLdSerializer())->graph(
            [['@id' => 'urn:a'], ['@id' => 'urn:b']],
            self::CONTEXT,
            NULL,
            ['dfc-t' => 'https://w3id.org/dfc/ontology/src/DFC_TechnicalOntology.owl#']
        );

        self::assertSame(
            [self::CONTEXT, ['dfc-t' => 'https://w3id.org/dfc/ontology/src/DFC_TechnicalOntology.owl#']],
            $document['@context']
        );
        self::assertSame([['@id' => 'urn:a'], ['@id' => 'urn:b']], $document['@graph']);
    }

    public function testEncodeNodeAndEncodeGraphProduceTheSameBytesAsTheirArrayForms(): void
    {
        $serializer = new DfcJsonLdSerializer();
        $prefixes = ['foaf' => 'http://xmlns.com/foaf/0.1/'];

        self::assertSame(
            CanonicalJson::encode($serializer->document(['@id' => 'urn:a'], self::CONTEXT, $prefixes)),
            $serializer->encodeNode(['@id' => 'urn:a'], self::CONTEXT, $prefixes)
        );
        self::assertSame(
            CanonicalJson::encode($serializer->graph([['@id' => 'urn:a']], self::CONTEXT, NULL, $prefixes)),
            $serializer->encodeGraph([['@id' => 'urn:a']], self::CONTEXT, $prefixes)
        );
    }

    public function testTheLdpContainerShapeIsUnchanged(): void
    {
        $container = (new DfcJsonLdSerializer())->container(
            'https://platform.example/dfc/v2/organizations',
            ['https://platform.example/dfc/v2/organizations/farm'],
            self::CONTEXT
        );

        self::assertSame(
            [self::CONTEXT, ['ldp' => 'http://www.w3.org/ns/ldp#']],
            $container['@context']
        );
        self::assertSame('ldp:BasicContainer', $container['@type']);
        self::assertSame(['https://platform.example/dfc/v2/organizations/farm'], $container['ldp:contains']);
    }

    public function testAnEmptyContainerStillEmitsAnArray(): void
    {
        // BLK-010: ldp:contains must always be an array, even when empty.
        $container = (new DfcJsonLdSerializer())->container(
            'https://platform.example/dfc/v2/organizations',
            [],
            self::CONTEXT
        );

        self::assertSame([], $container['ldp:contains']);
    }

    /** @return iterable<string, array{array<string,string>}> */
    public static function invalidPrefixMaps(): iterable
    {
        yield 'a name with a colon' => [['foaf:' => 'http://xmlns.com/foaf/0.1/']];
        yield 'a name starting with a digit' => [['1foaf' => 'http://xmlns.com/foaf/0.1/']];
        yield 'a name with a space' => [['foo bar' => 'http://example.test/']];
        yield 'a relative IRI' => [['foaf' => '/ns/foaf#']];
        yield 'an empty IRI' => [['foaf' => '']];
    }

    /**
     * @param array<string,string> $prefixes
     */
    #[DataProvider('invalidPrefixMaps')]
    public function testAnUnusablePrefixMapIsRefusedRatherThanEmitted(array $prefixes): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DfcJsonLdSerializer())->document(['@id' => 'urn:a'], self::CONTEXT, $prefixes);
    }

    public function testAnUnusableContextUrlIsStillRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DfcJsonLdSerializer())->document(['@id' => 'urn:a'], 'not a url');
    }
}
