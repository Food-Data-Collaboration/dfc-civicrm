<?php

declare(strict_types=1);

namespace Civi\Api4;

/**
 * APIv4 access to extension-owned raw JSON-LD DFC resources.
 *
 * No automatic match/merge/update/conflict resolution. Product/order is not
 * implicitly accepted by higher-level mappers; this low-level API does not
 * inspect JSON-LD type. Apply permissions explicitly at callers.
 */
class DfcResource extends Generic\DAOEntity
{
}
