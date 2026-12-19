<?php

declare(strict_types=1);

namespace Civi\Dfc\Http\Page;

use Civi\Dfc\V2\Controller\Error\DfcApiException;
use Civi\Dfc\V2\Controller\Error\ErrorMapper;
use Civi\Dfc\V2\Controller\Error\ProtocolError;
use Civi\Dfc\V2\Controller\Serialisation\CanonicalJson;
use Civi\Dfc\V2\Policy\CiviCrmContactPipelineFactory;
use Civi\Dfc\V2\Policy\StaticAuthorizationHeader;
use Civi\Dfc\V2\Security\BearerAuthenticator;
use Civi\Dfc\V2\Security\DfcAction;
use Civi\Dfc\V2\Security\DfcSurface;
use Civi\Dfc\V2\Security\DfcVersionHeader;
use Civi\Dfc\V2\Serialization\DfcJsonLdSerializer;
use Civi\Dfc\V2\Serialization\DfcReleaseContext;
use Civi\Dfc\V2\Validation\ValidationContext;

/**
 * The framework-independent half of a protected DFC resource page.
 *
 * ============================================================================
 * WHY THIS IS NOT A BASE CLASS
 * ============================================================================
 * {@see OrganizationResource} and {@see PersonResource} differ in which node they
 * accept, which identity they persist and which relationship they render. They do
 * not differ in how a body is decoded, how a failure becomes a problem document, or
 * how the validation pipeline is wired. That shared part lives here as static
 * helpers rather than in an abstract parent so the two pages stay free to have
 * different constructor signatures and different routes without inheriting a
 * lifecycle neither of them wants.
 *
 * ============================================================================
 * WHAT IS DELIBERATELY ABSENT
 * ============================================================================
 * No `findContactId()`, no `matchExisting()`, no `merge()`. Every helper here is
 * either pure (decode/encode/read a submitted document) or a straight pass-through to
 * the validation pipeline. A page that needs to look something up asks
 * {@see \Civi\Dfc\V2\Mapping\CiviCrmContactPersistence} by semantic id and gets
 * `null` or one id — never a best guess.
 *
 * ============================================================================
 * THE ERROR PATH NEVER INTERPOLATES
 * ============================================================================
 * {@see emitError()} renders a {@see ProtocolError}, whose title, detail and
 * diagnostics are all fixed strings or closed-vocabulary values. Nothing from
 * `$error->getMessage()` reaches the response; anything that is not already a
 * protocol failure becomes a 500 with a correlation id through {@see ErrorMapper}.
 *
 * @package Civi\Dfc
 */
final class ProtectedContactResourceSupport
{
    /**
     * Decode a submitted JSON-LD body, or fail as a malformed body.
     *
     * A body that decodes to a scalar (a bare string, a number) is not a DFC
     * document: JSON-LD allows it, this surface does not.
     *
     * @return array<int|string,mixed>
     *
     * @throws \InvalidArgumentException when the body is not a JSON object/array
     * @throws \JsonException          when the body is not JSON at all
     */
    public static function decode(string $rawBody): array
    {
        $decoded = json_decode($rawBody, TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('A DFC request body must be a JSON-LD node object or @graph.');
        }

        return $decoded;
    }

    /**
     * The absolute request URI, rebuilt from the server variables the CMS provides.
     *
     * The query string is dropped: a validation path is derived from the document, and
     * `DfcReleaseConfig` refuses a request URI with a query component. The host is
     * reduced to characters that cannot split the URI, so a hostile `Host` header
     * cannot inject a path or a fragment.
     */
    public static function requestUri(): string
    {
        $host = $_SERVER['HTTP_HOST'] ?? 'platform.example';
        $path = $_SERVER['REQUEST_URI'] ?? '/civicrm/dfc/v2';

        $queryAt = strpos($path, '?');
        if ($queryAt !== FALSE) {
            $path = substr($path, 0, $queryAt);
        }

        $path = $path === '' ? '/' : $path;

        return 'https://' . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) $host) . $path;
    }

    /**
     * Wrap a bare DFC node in the release context, as an expandable document.
     *
     * `@context` is prepended rather than appended so it appears first in the
     * serialised output, which is how the contract examples read.
     *
     * @param array<string,mixed> $document
     *
     * @return array<string,mixed>
     */
    public static function output(array $document, string $contextUrl): array
    {
        // One node, or nothing. A LIST here is a graph, and `+` would silently give it
        // numeric keys — a JSON object that is neither a node nor a graph document.
        // Graph output has its own composer; refusing here means the wrong shape cannot
        // be produced by a future caller that has not read this far.
        if ($document !== [] && array_is_list($document)) {
            throw new \InvalidArgumentException(
                'A single node document is expected here. Serialize several nodes with '
                . 'DfcJsonLdSerializer::graph(), which emits "@graph".'
            );
        }

        // The serializer, not a second inline `+`, so every DFC document this extension
        // emits is composed by one rule — including the context-URL check.
        return (new DfcJsonLdSerializer())->document($document, $contextUrl);
    }

    /**
     * Emit a JSON-LD document.
     *
     * `CanonicalJson` is used rather than `json_encode` so the same bytes are
     * produced for the same graph: that is what makes a re-read comparable, and
     * what a signature or an `ETag` would eventually be computed over.
     *
     * @param array<int|string,mixed> $document
     */
    public static function emit(array $document, int $status = 200): void
    {
        if (function_exists('header') && !headers_sent()) {
            header('Content-Type: application/ld+json; charset=UTF-8');
            self::echoVersion();
        }
        if (function_exists('http_response_code')) {
            http_response_code($status);
        }

        echo CanonicalJson::encode($document);

        if (class_exists(\CRM_Utils_System::class) && method_exists(\CRM_Utils_System::class, 'civiExit')) {
            \CRM_Utils_System::civiExit();
        }
    }

    /**
     * Require `x-dfc-version` to name the release this deployment serves.
     *
     * API coverage manifest, `surfaces.dfc_version_header`: the header is required on
     * EVERY operation and validated against the configured release. It is checked at
     * the page boundary, before the pipeline, because the header names the wire
     * contract: a request that names a different DFC release cannot be interpreted
     * reliably by anything downstream. The refusal is a 422 whose diagnostic carries
     * the configured value, so a client learns what to send.
     *
     * Nothing secret is disclosed by answering first: this deployment's DFC version is
     * already public in every `@context` URL it emits.
     *
     * @throws DfcApiException 422 when the header is absent, malformed or mismatched
     */
    public static function assertRequestVersion(): void
    {
        $raw = $_SERVER['HTTP_X_DFC_VERSION'] ?? NULL;

        DfcVersionHeader::validate(is_string($raw) ? $raw : NULL, DfcReleaseContext::config());
    }

    /**
     * Turn any failure into a problem document, and end the request.
     *
     * Three cases, in order:
     *
     *  - a {@see DfcApiException} already carries the protocol error, emitted verbatim;
     *  - a JSON/syntax failure is the client's malformed body, so 400;
     *  - anything else goes through {@see ErrorMapper}, which cannot leak the throwable
     *    and answers 500 with a correlation id.
     */
    public static function emitError(\Throwable $error): void
    {
        if ($error instanceof DfcApiException) {
            $protocolError = $error->error();
        } elseif ($error instanceof \InvalidArgumentException || $error instanceof \JsonException) {
            $protocolError = ProtocolError::malformedJsonLd();
        } else {
            $protocolError = (new ErrorMapper())->fromThrowable($error);
        }

        if (function_exists('header') && !headers_sent()) {
            header('Content-Type: application/problem+json; charset=UTF-8');
            foreach ($protocolError->headers() as $name => $value) {
                header($name . ': ' . $value);
            }
            self::echoVersion();
        }
        if (function_exists('http_response_code')) {
            http_response_code($protocolError->status());
        }

        echo $protocolError->toJson();

        if (class_exists(\CRM_Utils_System::class) && method_exists(\CRM_Utils_System::class, 'civiExit')) {
            \CRM_Utils_System::civiExit();
        }
    }

    /**
     * Echo the release version on the response, as the contract requires.
     *
     * Separate from {@see assertRequestVersion()} because the echo has to happen on
     * both the success and the failure path — a client that got the version wrong still
     * needs to be told the one this deployment serves.
     */
    private static function echoVersion(): void
    {
        try {
            header(DfcVersionHeader::NAME . ': ' . DfcReleaseContext::config()->dfcVersion());
        } catch (\Throwable $unavailable) {
            // A response without the echoed version is still a valid response; a fatal
            // error while building one is not.
        }
    }

    /**
     * The nodes of a submitted document, in document order.
     *
     * Three accepted shapes, and no fourth: an `@graph` wrapper, a bare list of
     * nodes, or a single node object. Anything else is a single node and will be
     * rejected by the type/schema stage rather than guessed at here.
     *
     * `[]` is ambiguous — an empty list of nodes, or one node with no keys — and is
     * resolved as ONE node so that an empty body reaches the type/schema stage as a
     * node missing `@type`, instead of vanishing into a vacuous pass.
     *
     * @param array<int|string,mixed> $document
     *
     * @return list<mixed>
     */
    public static function nodes(array $document): array
    {
        if (isset($document['@graph']) && is_array($document['@graph'])) {
            return array_values($document['@graph']);
        }

        if ($document !== [] && array_is_list($document)) {
            return $document;
        }

        return [$document];
    }

    /**
     * The first node whose `@type` names one of the given short types.
     *
     * `dfc-b:` and `dfc-t:` are stripped before comparing, so `dfc-b:Organization`,
     * `Enterprise` and `Organization` are the same request to this method. The type
     * itself has already been checked against the supported set by
     * {@see \Civi\Dfc\V2\Validation\DfcTypeSchemaStage}; this only locates the node.
     *
     * A list `@type` matches if ANY member matches, which is how a node declared as
     * `["dfc-b:Organization", "dfc-b:Enterprise"]` is found.
     *
     * @param array<int|string,mixed> $document
     * @param list<string>            $shortTypes in preference order
     *
     * @return array<string,mixed>|null
     */
    public static function firstNodeOfType(array $document, string ...$shortTypes): ?array
    {
        $nodes = self::nodes($document);

        foreach ($shortTypes as $shortType) {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }

                $types = $node['@type'] ?? $node['type'] ?? [];
                if (!is_array($types)) {
                    $types = [$types];
                }

                foreach ($types as $type) {
                    if (is_string($type) && self::shortType($type) === $shortType) {
                        /** @var array<string,mixed> $node */
                        return $node;
                    }
                }
            }
        }

        return NULL;
    }

    /** `dfc-b:Organization` -> `Organization`; an unqualified name is returned unchanged. */
    public static function shortType(string $type): string
    {
        return preg_replace('/^dfc-[bt]:/', '', $type) ?? $type;
    }

    /**
     * The node's own identifier, or '' when it has none.
     *
     * Both the JSON-LD `@id` and a bare `id` are accepted because the onboarding
     * documents use the keyword and some generators use the property.
     *
     * Only a STRING counts. `true` is scalar, and casting it would produce the
     * identifier `"1"` — a resource whose identity is a boolean typo. An integer is
     * refused for the same reason: every identifier this surface persists is a URI,
     * and `DfcTypeSchemaStage` holds the top-level `@id` to an absolute `http(s)` IRI.
     *
     * @param array<string,mixed> $node
     */
    public static function nodeId(array $node): string
    {
        $id = $node['@id'] ?? $node['id'] ?? NULL;

        return is_string($id) ? trim($id) : '';
    }

    /**
     * The identifier named by a single-valued object property, or NULL.
     *
     * Accepts the shapes a DFC slot actually arrives in — a reference node, a
     * one-element list, a bare string, and an EMBEDDED node that carries its own
     * identity — and returns NULL for everything else rather than picking the first
     * thing it finds.
     *
     * An embedded node is accepted because its `@id` names the same resource: a
     * Client may inline a Person it already knows. Whether that resource exists here
     * is the caller's next check, not this method's guess.
     *
     * A list of two is NOT "the first one". `hasMainContact` is `1..1` upstream, and
     * choosing between two submitted values would persist a relationship the request
     * never asserted.
     */
    public static function referenceId(mixed $reference): ?string
    {
        if (is_array($reference)) {
            if (!array_is_list($reference)) {
                $id = self::nodeId($reference);

                return $id === '' ? NULL : $id;
            }

            if (count($reference) !== 1) {
                return NULL;
            }

            return self::referenceId($reference[0]);
        }

        return is_string($reference) && trim($reference) !== '' ? trim($reference) : NULL;
    }

    /**
     * Run the full pre-mutation pipeline against a submitted document.
     *
     * Returns only when every stage passed AND {@see ValidationContext::assertMayMutate()}
     * agreed. There is no path from this method to a mutation that skipped a stage:
     * the context it returns is the one the pipeline marked validated.
     *
     * @param array<int|string,mixed> $document
     * @param array<string,mixed>     $options             `permissions`, `shacl_directory`,
     *                                                     `external_reference_resolver`
     *
     * @throws DfcApiException when a stage rejects the request
     */
    public static function runMutationPipeline(
        BearerAuthenticator $authenticator,
        string $authorizationHeader,
        DfcSurface $surface,
        array $document,
        string $requestUri,
        array $options,
        callable $defaultReferenceResolver
    ): ValidationContext {
        $headerSource = trim($authorizationHeader) === ''
            ? StaticAuthorizationHeader::absent()
            : StaticAuthorizationHeader::of($authorizationHeader);

        $pipeline = CiviCrmContactPipelineFactory::pipeline(
            $authenticator,
            $surface,
            DfcAction::WRITE,
            $options['permissions'] ?? NULL,
            $options['shacl_directory'] ?? NULL,
            $options['external_reference_resolver'] ?? $defaultReferenceResolver,
            $headerSource
        );

        $rawBody = json_encode(
            $document,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $run = $pipeline->run(ValidationContext::write(DfcReleaseContext::config(), 'POST', $requestUri, $rawBody));

        if ($run->isRejected()) {
            throw DfcApiException::of($run->error());
        }

        // Hard gate: this is the only line that says "the pipeline is finished and
        // nothing has been written yet". It throws rather than returning a boolean so
        // it cannot be ignored by a caller that forgets to check.
        $run->context()->assertMayMutate();

        return $run->context();
    }
}
