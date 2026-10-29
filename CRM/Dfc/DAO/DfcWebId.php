<?php

declare(strict_types=1);

/**
 * DAO for the DFC v2 WebID table (civicrm_dfc_webid).
 *
 * WHY THIS CLASS IS EMPTY
 *   The table, its columns, indices and the entity metadata are declared once,
 *   in schema/DfcWebId.entityType.php. Since CiviCRM 5.74 a DAO for a
 *   schema-declared entity is a stub extending CRM_Core_DAO_Base, which resolves
 *   every field, the table name, the label field, the log flag and the indices
 *   at runtime through Civi::entity('DfcWebId'). Repeating any of that here would
 *   be a second source of truth that drifts.
 *
 * WHY THE FILE STILL HAS TO EXIST
 *   The 'class' key in schema/DfcWebId.entityType.php names this class, and
 *   info.xml's <psr0 prefix="CRM_Dfc_" path="CRM/Dfc"/> is what makes it
 *   loadable from this path. A missing file is not a graceful degradation:
 *   enabling the extension fails outright with "Class
 *   "CRM_Dfc_DAO_DfcWebId" not found".
 *
 *   DfcWebId's schema is wider than DfcIdentity's on purpose - the OIDC claim
 *   columns and the three DFC discovery URLs are nullable, because a WebID can
 *   exist as a pure identifier before it has been verified against an issuer.
 *   That nullability is expressed only in schema/DfcWebId.entityType.php.
 *
 * @see schema/DfcWebId.entityType.php - the authoritative schema
 * @see \CRM_Core_DAO_Base
 * @see \Civi\Api4\DfcWebId
 *
 * @since 0.1
 * @package CRM
 */

/**
 * @property int|string|null $id
 * @property string $web_id
 * @property string $subject_uri
 * @property int|string|null $contact_id
 * @property string $kind
 * @property string|null $oidc_issuer
 * @property string|null $oidc_subject
 * @property string $profile_url
 * @property string $private_preferences_url
 * @property string $private_type_index_url
 * @property string $verification_status
 * @property string $created_date
 * @property string $modified_date
 */
class CRM_Dfc_DAO_DfcWebId extends CRM_Core_DAO_Base {
}
