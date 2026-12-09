<?php

declare(strict_types=1);

/**
 * Schema upgrades for dfc_civicrm. No LWA tables are touched.
 *
 * AutomaticUpgrader's install/uninstall reads schema/*.entityType.php. Existing
 * installations need explicit revisions because fresh-install schema scanning
 * does not alter already-installed extensions.
 */
class CRM_Dfc_Upgrader extends \CRM_Extension_Upgrader_Base
{
    /** Add extension-owned raw JSON-LD DFC + GeoJSON resource table. */
    public function upgrade_202612090001(): bool
    {
        $schema = $GLOBALS['CiviMixSchema']->getHelper('dfc_civicrm');
        if (!$schema->tableExists('civicrm_dfc_resource')) {
            $schema->createEntityTable('schema/DfcResource.entityType.php');
        }
        return TRUE;
    }
}
