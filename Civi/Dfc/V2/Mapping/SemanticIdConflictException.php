<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/**
 * A DFC semantic id is already claimed by a contact in this deployment.
 *
 * ============================================================================
 * WHY THIS IS AN EXCEPTION AND NOT A RETURN VALUE
 * ============================================================================
 * The alternative shapes were all worse:
 *
 *  - **Return the existing contact id.** That is matching, and matching is exactly
 *    what this extension must not do implicitly. A caller that meant to create
 *    Acme-Bristol-2024 and instead receives Acme-Bristol-2023 has been silently
 *    given the wrong resource; the mistake surfaces later, in the data.
 *  - **Return `null`.** A caller that ignores it continues into a create that the
 *    unique index on `civicrm_dfc_identity.semantic_id` will refuse anyway, so the
 *    failure is still an exception — only further from the cause.
 *  - **Let the database error surface.** `UI_semantic_id` raises a duplicate-key
 *    error, which {@see \Civi\Dfc\V2\Controller\Error\ErrorMapper} renders as a 500.
 *    "Your identifier is already used" is a client-resolvable conflict, not a server
 *    fault, and answering 500 teaches the client to retry the same request forever.
 *
 * ============================================================================
 * THE MESSAGE CARRIES NO IDENTIFIER
 * ============================================================================
 * The semantic id is client-supplied and the message of an exception is the one
 * string most likely to end up in a log line or a stack trace. Nothing here is
 * interpolated, so this exception cannot become a place where a submitted identifier
 * escapes into an unexpected destination. The caller already knows which id it sent.
 *
 * @package Civi\Dfc
 */
final class SemanticIdConflictException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('That DFC semantic identifier is already claimed by another contact.');
    }
}
