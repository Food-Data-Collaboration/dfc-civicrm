<?php

declare(strict_types=1);

/**
 * DAO for extension-owned raw JSON-LD DFC resource storage.
 *
 * @property int|string|null $id
 * @property string $semantic_id
 * @property string $dfc_type
 * @property string|null $container
 * @property int|string|null $owner_id
 * @property string $json_ld
 * @property string|null $created_date
 * @property string|null $modified_date
 */
class CRM_Dfc_DAO_DfcResource extends \CRM_Core_DAO_Base
{
}
