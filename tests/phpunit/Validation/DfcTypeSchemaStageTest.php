<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Validation;

use Civi\Dfc\V2\Controller\Error\ValidationIssue;
use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Validation\DfcTypeSchemaStage;
use Civi\Dfc\V2\Validation\ValidationContext;
use Civi\Dfc\V2\Validation\ValidationStage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The DFC_TYPE_SCHEMA stage: supported types, stable identities, and the two
 * cardinalities the upstream model marks mandatory.
 *
 * ============================================================================
 * THE ASSERTION THAT MATTERS MOST
 * ============================================================================
 * {@see testProductAndOrderTypesAreRejectedRatherThanServed()} and
 * {@see testAPlaceholderIsNeverAnIdentity()}. PRD-002 excludes every product and
 * order class, and the onboarding generator emits `${...}` where it could not derive
 * a value. A stage that "supported" either would persist a promise the extension does
 * not keep; a placeholder stored as a `semantic_id` would collide on the second
 * request.
 *
 * This stage is not SHACL and does not pretend to be: property presence, datatypes
 * and `sh:closed` belong to the shape graph. The tests below therefore assert the
 * class-level checks only, and one negative test records that nested nodes are NOT
 * walked here.
 */
#[CoversClass(DfcTypeSchemaStage::class)]
final class DfcTypeSchemaStageTest extends TestCase
{
    private DfcReleaseConfig $release;

    private string $requestUri;

    protected function setUp(): void
    {
        $this->release = DfcReleaseConfig::fromDescriptorFile(
            __DIR__ . '/../../fixtures/dfc-release.yaml',
            ['platform_base_uri' => 'https://platform.example/dfc/v2']
        );
        $this->requestUri = 'https://platform.example/dfc/v2/organizations';
    }

    // -- The happy paths ------------------------------------------------------

    public function testAValidOrganizationPasses(): void
    {
        $result = (new DfcTypeSchemaStage())->run($this->write(self::organization()));

        self::assertTrue($result->isPassed());
        self::assertSame(ValidationStage::DFC_TYPE_SCHEMA, $result->stage());
    }

    public function testEnterpriseIsAcceptedAsAnOrganizationAlias(): void
    {
        // PRD-002 "Upstream refresh" item 6: dfc-b:Enterprise maps to
        // dfc-b:Organization. The stage accepts the name and does not rewrite it.
        $document = self::organization();
        $document['@type'] = 'dfc-b:Enterprise';

        self::assertTrue((new DfcTypeSchemaStage())->run($this->write($document))->isPassed());
    }

    public function testAValidPersonPassesWithoutAMainContact(): void
    {
        // hasMainContact is an Organization slot. Requiring it of a Person would be
        // an invented cardinality.
        $document = [
            '@context' => self::context(),
            '@id' => 'https://platform.example/dfc/v2/persons/rachel',
            '@type' => 'dfc-b:Person',
            'dfc-b:firstName' => 'Rachel',
        ];

        self::assertTrue((new DfcTypeSchemaStage())->run($this->write($document))->isPassed());
    }

    public function testANonNodeDocumentIsAcceptedAndCheckedByNobodyHere(): void
    {
        // A list of nodes is the `@graph` shape without the keyword. Each is checked
        // as its own node.
        $document = [...self::person(), ...self::organization()];

        self::assertTrue((new DfcTypeSchemaStage())->run($this->write($document))->isPassed());
    }

    // -- Identity -------------------------------------------------------------

    public function testAMissingIdIsRequired(): void
    {
        $document = self::organization();
        unset($document['@id']);

        $diagnostics = $this->failures($document);

        self::assertSame('id', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::REQUIRED, $diagnostics[0]->issue());
        self::assertSame('minCount>=1', $diagnostics[0]->constraint());
    }

    public function testAPlaceholderIsNeverAnIdentity(): void
    {
        foreach (['${organization}', 'PLACEHOLDER-organization-1'] as $placeholder) {
            $document = self::organization();
            $document['@id'] = $placeholder;

            $diagnostics = $this->failures($document);

            self::assertSame(ValidationIssue::MALFORMED, $diagnostics[0]->issue(), $placeholder);
            self::assertSame('not-placeholder', $diagnostics[0]->constraint(), $placeholder);
        }
    }

    public function testAProtectedResourceNeedsAnAbsoluteIdentifier(): void
    {
        // `#contact` is a document-local fragment, not a stable identity. Persisting
        // it as semantic_id would let two requests claim the same identifier.
        $document = self::organization();
        $document['@id'] = '#contact';

        $diagnostics = $this->failures($document);

        self::assertSame(ValidationIssue::NOT_ABSOLUTE_URI, $diagnostics[0]->issue());
        self::assertSame('absolute-http-iri', $diagnostics[0]->constraint());
    }

    public function testANestedNodeMayUseAFragmentIdentifier(): void
    {
        // The upstream onboarding documents identify an Address as `#address`. That
        // is local to the document and is not persisted as a semantic_id, so it is
        // not held to the absolute-IRI rule. It is not walked by this stage at all.
        $document = self::organization();
        $document['dfc-b:hasAddress'] = [
            '@id' => '#address',
            '@type' => 'dfc-b:Address',
            'dfc-b:city' => 'Bristol',
        ];

        self::assertTrue((new DfcTypeSchemaStage())->run($this->write($document))->isPassed());
    }

    // -- Types ----------------------------------------------------------------

    public function testAMissingTypeIsRequired(): void
    {
        $document = self::organization();
        unset($document['@type']);

        $diagnostics = $this->failures($document);

        self::assertSame('type', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::REQUIRED, $diagnostics[0]->issue());
    }

    public function testANonStringTypeIsATypeMismatch(): void
    {
        $document = self::organization();
        $document['@type'] = 42;

        $diagnostics = $this->failures($document);

        self::assertSame('type', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::TYPE_MISMATCH, $diagnostics[0]->issue());
    }

    /** @return iterable<string, array{string}> */
    public static function productAndOrderTypes(): iterable
    {
        foreach (DfcTypeSchemaStage::PRODUCT_ORDER_TYPES as $type) {
            yield $type => ['dfc-b:' . $type];
        }
    }

    #[DataProvider('productAndOrderTypes')]
    public function testProductAndOrderTypesAreRejectedRatherThanServed(string $type): void
    {
        $document = self::organization();
        $document['@type'] = $type;

        $diagnostics = $this->failures($document);

        self::assertSame('type', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::UNKNOWN_PREDICATE, $diagnostics[0]->issue());
        self::assertSame('not-product-order', $diagnostics[0]->constraint());
    }

    public function testAnUnknownDfcTypeIsRejected(): void
    {
        $document = self::organization();
        $document['@type'] = 'dfc-b:ImaginaryThing';

        $diagnostics = $this->failures($document);

        self::assertSame('supported-type', $diagnostics[0]->constraint());
    }

    public function testGeoJsonAndLdpNodesAreAcceptedWhenExpanded(): void
    {
        $document = [
            '@context' => self::context(),
            '@id' => 'https://platform.example/dfc/v2/organizations/farm/physical-places/gate',
            '@type' => ['dfc-b:PhysicalPlace', 'geojson:Feature', 'ldp:Container'],
            'dfc-b:hasAddress' => ['@id' => '#address'],
        ];

        self::assertTrue((new DfcTypeSchemaStage())->run($this->write($document))->isPassed());
    }

    // -- Class-level cardinalities -------------------------------------------

    public function testAnOrganizationWithoutAMainContactIsRejected(): void
    {
        // LinkML slot_usage: has_main_contact minimum_cardinality 1,
        // maximum_cardinality 1. This is the verified upstream rule, not a local
        // preference.
        $document = self::organization();
        unset($document['dfc-b:hasMainContact']);

        $diagnostics = $this->failures($document);

        self::assertSame('dfc-b:hasMainContact', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::REQUIRED, $diagnostics[0]->issue());
    }

    public function testAPhysicalPlaceWithoutAnAddressIsRejected(): void
    {
        // LinkML slot_usage: has_address 1..1 on PhysicalPlace.
        $document = [
            '@context' => self::context(),
            '@id' => 'https://platform.example/dfc/v2/organizations/farm/physical-places/gate',
            '@type' => 'dfc-b:PhysicalPlace',
        ];

        $diagnostics = $this->failures($document);

        self::assertSame('dfc-b:hasAddress', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::REQUIRED, $diagnostics[0]->issue());
    }

    // -- Document shape ------------------------------------------------------

    public function testEveryNodeInAGraphIsCheckedAndReportedAtItsIndex(): void
    {
        $document = [
            '@context' => self::context(),
            '@graph' => [
                self::organization(),
                ['@id' => 'https://platform.example/dfc/v2/persons/1', '@type' => 'dfc-b:Person'],
                ['@id' => '${placeholder}', '@type' => 'dfc-b:Person'],
            ],
        ];

        $diagnostics = $this->failures($document);

        self::assertCount(1, $diagnostics);
        self::assertSame('/@graph/2/id', $diagnostics[0]->path()->render());
    }

    public function testANonObjectNodeIsATypeMismatch(): void
    {
        $document = ['@context' => self::context(), '@graph' => ['not-a-node']];

        $diagnostics = $this->failures($document);

        self::assertSame(ValidationIssue::TYPE_MISMATCH, $diagnostics[0]->issue());
        self::assertSame('node-object', $diagnostics[0]->constraint());
    }

    public function testAnEmptyBodyIsOneEmptyNodeAndNotAVacuousPass(): void
    {
        // `{}` decodes to `[]`, which is both "a list of no nodes" and "a node with no
        // keys". Resolving it as no nodes would let an empty POST pass this stage
        // unchecked; resolving it as one node reports what is actually wrong.
        $diagnostics = $this->failures([]);

        self::assertSame('id', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::REQUIRED, $diagnostics[0]->issue());
    }

    public function testAReadIsSkippedBecauseThereIsNoDocument(): void
    {
        $context = ValidationContext::read($this->release, 'GET', $this->requestUri);

        self::assertTrue((new DfcTypeSchemaStage())->run($context)->isPassed());
    }

    // -- Helpers --------------------------------------------------------------

    /** @return list<\Civi\Dfc\V2\Controller\Error\ValidationDiagnostic> */
    private function failures(array $document): array
    {
        $result = (new DfcTypeSchemaStage())->run($this->write($document));

        self::assertTrue($result->isFailed(), 'Expected the stage to reject the document.');

        return $result->error()->diagnostics();
    }

    private function write(array $document): ValidationContext
    {
        return ValidationContext::write(
            $this->release,
            'POST',
            $this->requestUri,
            (string) json_encode($document, JSON_THROW_ON_ERROR)
        )->withGraph($document);
    }

    private static function context(): array
    {
        return ['dfc-b' => 'https://w3id.org/dfc/ontology/v2.0.0/src/DFC_BusinessOntology.owl#'];
    }

    private static function organization(): array
    {
        return [
            '@context' => self::context(),
            '@id' => 'https://platform.example/dfc/v2/organizations/farm',
            '@type' => 'dfc-b:Organization',
            'dfc-b:name' => 'Acme Foods',
            'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/rachel'],
        ];
    }

    private static function person(): array
    {
        return [
            '@context' => self::context(),
            '@id' => 'https://platform.example/dfc/v2/persons/rachel',
            '@type' => 'dfc-b:Person',
            'dfc-b:firstName' => 'Rachel',
        ];
    }
}
