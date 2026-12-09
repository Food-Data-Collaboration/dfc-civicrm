<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Mapping;

/** Conservative scalar/value normalisation. No unknown value is guessed. */
final class ValueNormaliser
{
    public static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            if (isset($value['@value'])) {
                return self::text($value['@value']);
            }
            if (isset($value['@id'])) {
                return self::text($value['@id']);
            }
            if (isset($value[0])) {
                return self::text($value[0]);
            }
            return null;
        }
        if (!is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    /** @return list<mixed> */
    public static function list(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }
        return [$value];
    }

    /** Reject generated onboarding placeholders, not ordinary strings containing "placeholder". */
    public static function realValue(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }
        if (str_contains($text, 'PLACEHOLDER-') || str_starts_with($text, '${')) {
            return null;
        }
        return $text;
    }

    public static function email(mixed $value): ?string
    {
        $email = self::realValue($value);
        if ($email === null || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $email;
    }

    public static function website(mixed $value): ?string
    {
        return self::realValue($value); // Do not invent scheme, hostname or slash.
    }

    public static function phone(mixed $value): ?string
    {
        return self::realValue($value); // CiviCRM receives the supplied number; don't invent country code.
    }

    public static function region(mixed $value): ?string
    {
        return self::realValue($value); // No silent Cymru/England/county remapping without a chosen authority.
    }

    public static function countryReference(mixed $value): ?string
    {
        return self::realValue($value); // Resolve ISO code/name/ID in a CiviCRM adapter; don't guess.
    }

    public static function float(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        return (float) $value;
    }

    public static function isPlaceholder(mixed $value): bool
    {
        $text = self::text($value);
        return $text !== null && (str_contains($text, 'PLACEHOLDER-') || str_starts_with($text, '${'));
    }
}
