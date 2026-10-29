<?php

declare(strict_types=1);

/**
 * DAO for the DFC v2 semantic-identity table (civicrm_dfc_identity).
 *
 * WHY THIS CLASS IS EMPTY
 *   The table, its columns, indices and the entity metadata are declared once,
 *   in schema/DfcIdentity.entityType.php. Since CiviCRM 5.74 a DAO for a
 *   schema-declared entity is a stub extending CRM_Core_DAO_Base, which resolves
 *   every field, the table name, the label field, the log flag and the indices
 *   at runtime through Civi::entity('DfcIdentity'). Repeating any of that here
 *   would be a second source of truth that drifts.
 *
 *   This is the same reasoning that makes Civi\Api4\DfcIdentity empty - see that
 *   class for the longer note. The two layers are separate for a reason: this one
 *   is the CRM_/DAO layer that CRM_Core_DAO_AllCoreTables instantiates for writes,
 *   and Civi\Api4\DfcIdentity is the APIv4 layer that CoreUtil::getApiClass()
 *   resolves as 'Civi\Api4\\' . $entityName.
 *
 * WHY THE FILE STILL HAS TO EXIST
 *   The 'class' key in schema/DfcIdentity.entityType.php names this class, and
 *   info.xml's <psr0 prefix="CRM_Dfc_" path="CRM/Dfc"/> is what makes it
 *   loadable from this path. CRM_Core_DAO_Base::getEntityProvider() resolves the
 *   entity by looking the class up in CRM_Core_DAO_AllCoreTables, so a missing
 *   file is not a graceful degradation: enabling the extension fails outright
 *   with "Class "CRM_Dfc_DAO_DfcIdentity" not found". That is precisely what
 *   happened on the first live install attempt, and it is why this file exists
 *   rather than being left to a later lane.
 *
 * @see schema/DfcIdentity.entityType.php - the authoritative schema
 * @see \CRM_Core_DAO_Base
 * @see \Civi\Api4\DfcIdentity
 *
 * @since 0.1
 * @package CRM
 */

/**
 * @property int|string|null $id
 * @property string $semantic_id
 * @property string $entity_table
 * @property int|string $entity_id
 * @property string $dfc_type
 * @property string $created_date
 * @property string $modified_date
 */
class CRM_Dfc_DAO_DfcIdentity extends CRM_Core_DAO_Base {
}
