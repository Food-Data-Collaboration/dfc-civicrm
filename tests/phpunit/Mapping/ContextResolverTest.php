<?php

declare(strict_types=1);

namespace Civi\Dfc\Test\Mapping;

use Civi\Dfc\V2\Mapping\ContextResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContextResolver::class)]
final class ContextResolverTest extends TestCase
{
    public function testOrganizationUsesOrganisationData(): void
    {
        $context = (new ContextResolver())->contactContext(['contact_type' => 'Organization']);
        self::assertSame(ContextResolver::ORGANIZATION, $context);
        self::assertSame('Organisation_Data.Region', (new ContextResolver())->regionTarget($context));
    }

    public function testIndividualWithoutFarmOrRelatedOrganizationUsesIndividualData(): void
    {
        $context = (new ContextResolver())->contactContext(['contact_type' => 'Person']);
        self::assertSame(ContextResolver::INDIVIDUAL, $context);
        self::assertSame('Individual_Data.Region', (new ContextResolver())->regionTarget($context));
    }

    public function testIndividualRepresentingFarmUsesFarmGroup(): void
    {
        $context = (new ContextResolver())->contactContext([
            'contact_type' => 'Person',
            'Farm_or_Project_Data_Individual_membership_.Individual_representing_farm_project_' => '1',
        ]);
        self::assertSame(ContextResolver::FARM_INDIVIDUAL, $context);
        self::assertSame('Farm_or_Project_Data_Individual_membership_.Region', (new ContextResolver())->regionTarget($context));
    }

    public function testRelatedOrganizationUsesOrganisationData(): void
    {
        $context = (new ContextResolver())->contactContext(['contact_type' => 'Person'], true);
        self::assertSame(ContextResolver::ORGANIZATION, $context);
    }

    public function testBothFarmAndRelatedOrganizationRequiresReview(): void
    {
        $context = (new ContextResolver())->contactContext([
            'contact_type' => 'Person',
            'Farm_or_Project_Data_Individual_membership_.Farm_Project_Name' => 'New Hill Farm',
        ], true);
        self::assertSame(ContextResolver::NEEDS_REVIEW, $context);
        self::assertNull((new ContextResolver())->regionTarget($context));
    }

    public function testEnterpriseAlias(): void
    {
        $context = (new ContextResolver())->contactContext(['@type' => 'dfc-b:Enterprise']);
        self::assertSame(ContextResolver::ORGANIZATION, $context);
    }
}
