<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Identity;

use Civi\Api4\DfcWebId;

/**
 * Read-only access to the authoritative WebID mapping (`civicrm_dfc_webid`).
 *
 * The contact custom field of the same name is a cache; this table is the
 * authority. Lookups are by exact `web_id` URI, never by a numeric CiviCRM id
 * and never by a substring/display name.
 */
final class WebIdRepository
{
    /**
     * @return array<string,mixed>|null
     */
    public function findByWebId(string $webId, bool $checkPermissions = false): ?array
    {
        $row = DfcWebId::get($checkPermissions)
            ->addWhere('web_id', '=', $webId)
            ->setLimit(1)
            ->execute()
            ->first();

        return is_array($row) ? $row : null;
    }
}
