<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/** Invalid GeoJSON feature input. Never persist placeholder/invented geometry. */
final class InvalidGeoJsonException extends \InvalidArgumentException
{
}
