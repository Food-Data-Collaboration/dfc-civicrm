<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Validation;

use Civi\Dfc\V2\Controller\Error\DfcPath;
use Civi\Dfc\V2\Controller\Error\ValidationIssue;
use Civi\Dfc\V2\Identity\DfcReleaseConfig;
use Civi\Dfc\V2\Validation\IdentityResolutionStage;
use Civi\Dfc\V2\Validation\ValidationContext;
use Civi\Dfc\V2\Validation\ValidationStage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The IDENTITY_RESOLUTION stage: declared ids, embedded nodes, external refs, cycles.
 *
 * ============================================================================
 * THE DISTINCTION THIS SUITE EXISTS TO PIN
 * ============================================================================
 * `{"@id": "..."}` is a REFERENCE; `{"@id": "...", "@type": ...}` is an EMBEDDED NODE.
 * Treating the second as the first fails a valid inline Address (its id is not also at
 * the top level) and skips the Address's OWN references. Both directions are asserted
 * here: {@see testAnEmbeddedNodeDoesNotNeedATopLevelDeclaration()} and
 * {@see testAReferenceInsideAnEmbeddedNodeIsChecked()}.
 *
 * ============================================================================
 * EXTERNAL REFERENCES FAIL CLOSED
 * ============================================================================
 * With no resolver configured — the default — every reference that is not declared in
 * the document is refused. That is deliberate: this layer cannot know whether a
 * platform resource exists, and it never dereferences a URL. A deployment that can
 * answer supplies {@see \Civi\Dfc\V2\Mapping\CiviCrmContactPersistence::findContactIdBySemanticId}
 * through the pipeline factory.
 */
#[CoversClass(IdentityResolutionStage::class)]
#[CoversClass(DfcPath::class)]
final class IdentityResolutionStageTest extends TestCase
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

    // -- What resolves --------------------------------------------------------

    public function testAReferenceToADeclaredNodeResolves(): void
    {
        $document = $this->graph([
            self::organization('https://platform.example/dfc/v2/persons/rachel'),
            self::person('https://platform.example/dfc/v2/persons/rachel'),
        ]);

        $result = (new IdentityResolutionStage())->run($this->write($document));

        self::assertTrue($result->isPassed());
        self::assertSame(ValidationStage::IDENTITY_RESOLUTION, $result->stage());
    }

    public function testAReferenceListResolves(): void
    {
        $document = $this->graph([
            self::organization('https://platform.example/dfc/v2/persons/rachel'),
            self::person('https://platform.example/dfc/v2/persons/rachel'),
            [
                '@id' => 'https://platform.example/dfc/v2/organizations/farm',
                '@type' => 'dfc-b:Organization',
                'dfc-b:hasPhoneNumber' => [
                    ['@id' => 'https://platform.example/dfc/v2/phone-numbers/1'],
                    ['@id' => 'https://platform.example/dfc/v2/phone-numbers/2'],
                ],
            ],
            ['@id' => 'https://platform.example/dfc/v2/phone-numbers/1', '@type' => 'dfc-b:PhoneNumber'],
            ['@id' => 'https://platform.example/dfc/v2/phone-numbers/2', '@type' => 'dfc-b:PhoneNumber'],
        ]);

        self::assertTrue((new IdentityResolutionStage())->run($this->write($document))->isPassed());
    }

    public function testAnEmbeddedNodeDoesNotNeedATopLevelDeclaration(): void
    {
        // The inline Address declares `#address`. It is not a reference, so it must
        // not be looked up in the document's top-level id set.
        $document = self::organization();
        $document['dfc-b:hasAddress'] = [
            '@id' => '#address',
            '@type' => 'dfc-b:Address',
            'dfc-b:city' => 'Bristol',
        ];

        self::assertTrue((new IdentityResolutionStage())->run($this->write($document))->isPassed());
    }

    public function testAnExternalReferenceResolvesThroughTheInjectedResolver(): void
    {
        $seen = [];
        $stage = new IdentityResolutionStage(static function (string $id) use (&$seen): bool {
            $seen[] = $id;

            return $id === 'https://platform.example/dfc/v2/persons/rachel';
        });

        self::assertTrue($stage->run($this->write(self::organization('https://platform.example/dfc/v2/persons/rachel')))->isPassed());
        self::assertSame(['https://platform.example/dfc/v2/persons/rachel'], $seen);
    }

    // -- What does not resolve -----------------------------------------------

    public function testAnExternalReferenceFailsClosedWithNoResolver(): void
    {
        $result = (new IdentityResolutionStage())->run(
            $this->write(self::organization('https://platform.example/dfc/v2/persons/unknown'))
        );

        self::assertTrue($result->isFailed());
        self::assertSame(422, $result->error()->status());

        $diagnostics = $result->error()->diagnostics();
        self::assertCount(1, $diagnostics);
        self::assertSame('dfc-b:hasMainContact', $diagnostics[0]->predicate());
        self::assertSame(ValidationIssue::MALFORMED, $diagnostics[0]->issue());
    }

    public function testAResolverThatReturnsFalseDoesNotResolve(): void
    {
        $stage = new IdentityResolutionStage(static fn (string $id): bool => false);

        self::assertTrue($stage->run($this->write(self::organization('https://platform.example/dfc/v2/persons/x')))->isFailed());
    }

    public function testAResolverThatThrowsIsTreatedAsUnresolvedRatherThanAsSuccess(): void
    {
        $stage = new IdentityResolutionStage(static function (string $id): bool {
            throw new \RuntimeException('resolver unavailable');
        });

        self::assertTrue($stage->run($this->write(self::organization('https://platform.example/dfc/v2/persons/x')))->isFailed());
    }

    public function testAPlaceholderReferenceIsRejected(): void
    {
        $document = self::organization('${organization}');

        $result = (new IdentityResolutionStage())->run($this->write($document));

        self::assertTrue($result->isFailed());
        self::assertSame(ValidationIssue::MALFORMED, $result->error()->diagnostics()[0]->issue());
    }

    public function testAPlaceholderDeclarationDoesNotResolveAReferenceToIt(): void
    {
        // A placeholder is not an identity, so "declaring" one must not satisfy a
        // reference to it.
        $document = $this->graph([
            self::organization('${organization}'),
            ['@id' => '${organization}', '@type' => 'dfc-b:Organization'],
        ]);

        self::assertTrue((new IdentityResolutionStage())->run($this->write($document))->isFailed());
    }

    // -- Embedded nodes -------------------------------------------------------

    public function testAReferenceInsideAnEmbeddedNodeIsChecked(): void
    {
        // The old implementation stopped at any array carrying `@id`, so this
        // unresolvable reference inside an inline Address was invisible.
        $document = self::organization();
        $document['dfc-b:hasAddress'] = [
            '@id' => '#address',
            '@type' => 'dfc-b:Address',
            'dfc-b:hasCountry' => ['@id' => 'https://platform.example/dfc/v2/countries/unknown'],
        ];

        $result = (new IdentityResolutionStage())->run($this->write($document));

        self::assertTrue($result->isFailed());
        self::assertSame('dfc-b:hasCountry', $result->error()->diagnostics()[0]->predicate());
    }

    public function testAnEmbeddedNodesIdentifierIsADeclarationNotAReference(): void
    {
        // A reference elsewhere in the document to `#address` resolves because the
        // inline Address declared it.
        $document = $this->graph([
            self::organization('https://platform.example/dfc/v2/persons/rachel'),
            self::person('https://platform.example/dfc/v2/persons/rachel'),
            [
                '@id' => 'https://platform.example/dfc/v2/organizations/farm',
                '@type' => 'dfc-b:Organization',
                'dfc-b:hasAddress' => ['@id' => '#address'],
                'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/rachel'],
                'dfc-b:deliversTo' => [
                    '@id' => '#place',
                    '@type' => 'dfc-b:PhysicalPlace',
                    'dfc-b:hasAddress' => ['@id' => '#address'],
                ],
            ],
            [
                '@id' => '#place',
                '@type' => 'dfc-b:PhysicalPlace',
                'dfc-b:hasAddress' => [
                    '@id' => '#address',
                    '@type' => 'dfc-b:Address',
                    'dfc-b:city' => 'Bristol',
                ],
            ],
        ]);

        self::assertTrue((new IdentityResolutionStage())->run($this->write($document))->isPassed());
    }

    // -- Cycles ---------------------------------------------------------------

    public function testATwoNodeCycleIsReportedOnce(): void
    {
        $document = $this->graph([
            [
                '@id' => 'https://platform.example/dfc/v2/organizations/a',
                '@type' => 'dfc-b:Organization',
                'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/a'],
                'dfc-b:deliversTo' => ['@id' => 'https://platform.example/dfc/v2/organizations/b'],
            ],
            [
                '@id' => 'https://platform.example/dfc/v2/persons/a',
                '@type' => 'dfc-b:Person',
                'dfc-b:mainContactOf' => ['@id' => 'https://platform.example/dfc/v2/organizations/b'],
            ],
            [
                '@id' => 'https://platform.example/dfc/v2/organizations/b',
                '@type' => 'dfc-b:Organization',
                'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/a'],
                'dfc-b:deliversTo' => ['@id' => 'https://platform.example/dfc/v2/organizations/a'],
            ],
        ]);

        $result = (new IdentityResolutionStage())->run($this->write($document));

        self::assertTrue($result->isFailed());
        $diagnostics = $result->error()->diagnostics();
        self::assertCount(1, $diagnostics);
        self::assertSame(ValidationIssue::CIRCULAR_REFERENCE, $diagnostics[0]->issue());
    }

    public function testASelfReferenceIsACycle(): void
    {
        $document = self::organization();
        $document['dfc-b:deliversTo'] = ['@id' => 'https://platform.example/dfc/v2/organizations/farm'];

        $result = (new IdentityResolutionStage())->run($this->write($document));

        self::assertTrue($result->isFailed());
        self::assertSame(ValidationIssue::CIRCULAR_REFERENCE, $result->error()->diagnostics()[0]->issue());
    }

    public function testADiamondIsNotACycle(): void
    {
        $document = $this->graph([
            self::organization('https://platform.example/dfc/v2/persons/a'),
            [
                '@id' => 'https://platform.example/dfc/v2/persons/a',
                '@type' => 'dfc-b:Person',
                'dfc-b:mainContactOf' => ['@id' => 'https://platform.example/dfc/v2/organizations/b'],
            ],
            [
                '@id' => 'https://platform.example/dfc/v2/organizations/b',
                '@type' => 'dfc-b:Organization',
                'dfc-b:hasMainContact' => ['@id' => 'https://platform.example/dfc/v2/persons/c'],
            ],
            ['@id' => 'https://platform.example/dfc/v2/persons/c', '@type' => 'dfc-b:Person'],
        ]);

        self::assertTrue((new IdentityResolutionStage())->run($this->write($document))->isPassed());
    }

    // -- Reporting safety -----------------------------------------------------

    public function testAHostilePredicateNameIsNotEchoedIntoTheDiagnostic(): void
    {
        $document = self::organization('https://platform.example/dfc/v2/persons/unknown');
        $document["dfc-b:hasMainContact\n/../etc/passwd"] = $document['dfc-b:hasMainContact'];
        unset($document['dfc-b:hasMainContact']);

        $result = (new IdentityResolutionStage())->run($this->write($document));

        self::assertTrue($result->isFailed());
        self::assertSame('reference', $result->error()->diagnostics()[0]->predicate());
    }

    public function testAReadIsSkippedBecauseThereIsNoDocument(): void
    {
        $context = ValidationContext::read($this->release, 'GET', $this->requestUri);

        self::assertTrue((new IdentityResolutionStage())->run($context)->isPassed());
    }

    // -- Helpers --------------------------------------------------------------

    private function write(array $document): ValidationContext
    {
        return ValidationContext::write(
            $this->release,
            'POST',
            $this->requestUri,
            (string) json_encode($document, JSON_THROW_ON_ERROR)
        )->withGraph($document);
    }

    private function graph(array $nodes): array
    {
        return [
            '@context' => ['dfc-b' => 'https://w3id.org/dfc/ontology/v2.0.0/src/DFC_BusinessOntology.owl#'],
            '@graph' => $nodes,
        ];
    }

    private static function organization(string $mainContact = ''): array
    {
        $organization = [
            '@id' => 'https://platform.example/dfc/v2/organizations/farm',
            '@type' => 'dfc-b:Organization',
            'dfc-b:name' => 'Acme Foods',
        ];

        if ($mainContact !== '') {
            $organization['dfc-b:hasMainContact'] = ['@id' => $mainContact];
        }

        return $organization;
    }

    private static function person(string $id): array
    {
        return ['@id' => $id, '@type' => 'dfc-b:Person', 'dfc-b:firstName' => 'Rachel'];
    }
}
