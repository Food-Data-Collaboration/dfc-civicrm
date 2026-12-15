<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Policy;

use Civi\Dfc\V2\Security\BearerAuthenticator;
use Civi\Dfc\V2\Security\DfcAction;
use Civi\Dfc\V2\Security\DfcSurface;
use Civi\Dfc\V2\Validation\DfcTypeSchemaStage;
use Civi\Dfc\V2\Validation\FileShaclShapeRepository;
use Civi\Dfc\V2\Validation\IdentityResolutionStage;
use Civi\Dfc\V2\Validation\JsonLdParseStage;
use Civi\Dfc\V2\Validation\JsonSyntaxParser;
use Civi\Dfc\V2\Validation\LocalShaclValidator;
use Civi\Dfc\V2\Validation\ShaclValidationStage;
use Civi\Dfc\V2\Validation\UnconfiguredShaclShapeRepository;
use Civi\Dfc\V2\Validation\ValidationPipeline;
use Civi\Dfc\V2\Validation\ValidationStage;

/**
 * Builds the CP-3 protected contact pipeline, in the PRD's fixed order.
 *
 * ============================================================================
 * THE ORDER IS THE CONTRACT
 * ============================================================================
 * authentication -> JSON-LD parse -> DFC type/schema -> SHACL -> identity/reference
 * resolution -> authorisation, then the caller mutates. {@see ValidationPipeline}
 * sorts by {@see ValidationStage} regardless of registration order, so the literal
 * order here is documentation rather than mechanism. It is still written in order so
 * a reader does not have to hold two files in their head.
 *
 * ============================================================================
 * WHY THE SHACL REPOSITORY IS CHOSEN EAGERLY BUT ITS FAILURE IS NOT
 * ============================================================================
 * The directory is resolved when the pipeline is built, because that is when the
 * configuration is known. If it is empty the pipeline gets
 * {@see UnconfiguredShaclShapeRepository}: construction succeeds, and the request fails
 * at the SHACL stage — AFTER authentication. That ordering is what makes a missing
 * shape directory a 500 for a caller who authenticated and a 401 for one who did not,
 * rather than a 500 that leaks deployment state to anyone who asks.
 *
 * ============================================================================
 * EXTERNAL REFERENCES ARE A CALLER SUPPLIED LOOKUP
 * ============================================================================
 * `$externalReferenceResolver` answers "does this id exist here". With none, every
 * external reference fails closed. It is never an HTTP client: this layer does not
 * dereference URLs, so no request can make it fetch an attacker-chosen host.
 *
 * @package Civi\Dfc
 */
final class CiviCrmContactPipelineFactory
{
    public static function pipeline(
        BearerAuthenticator $authenticator,
        DfcSurface $surface,
        DfcAction $action = DfcAction::WRITE,
        ?CiviCrmPermissionCheckerInterface $permissions = null,
        ?string $shaclDirectory = null,
        ?callable $externalReferenceResolver = null,
        ?AuthorizationHeaderSource $authorizationHeaderSource = null
    ): ValidationPipeline {
        $directory = $shaclDirectory ?? self::configuredShaclDirectory();

        $shaclStage = $directory === ''
            ? new ShaclValidationStage(new UnconfiguredShaclShapeRepository(), new LocalShaclValidator())
            : new ShaclValidationStage(new FileShaclShapeRepository($directory), new LocalShaclValidator());

        return new ValidationPipeline([
            new AuthenticateStage(
                $authenticator,
                $authorizationHeaderSource ?? ServerAuthorizationHeaderSource::fromGlobals()
            ),
            new JsonLdParseStage(new JsonSyntaxParser()),
            new DfcTypeSchemaStage(),
            $shaclStage,
            new IdentityResolutionStage($externalReferenceResolver),
            new AuthorizationStage($surface, $action, $permissions),
        ], ValidationStage::preMutationStages());
    }

    /**
     * The configured shape directory, or '' when none is configured.
     *
     * Environment first so a container can be configured without a database write;
     * the CiviCRM setting second so an administrator can configure it in the UI. An
     * unreadable setting is treated as absent — the stage fails closed either way.
     */
    public static function configuredShaclDirectory(): string
    {
        $environment = getenv('DFC_SHACL_DIRECTORY');
        if (is_string($environment) && trim($environment) !== '') {
            return trim($environment);
        }

        if (!class_exists(\Civi::class)) {
            return '';
        }

        try {
            $setting = \Civi::settings()->get('dfc_shacl_directory');
        } catch (\Throwable $unavailable) {
            return '';
        }

        return is_string($setting) ? trim($setting) : '';
    }
}
