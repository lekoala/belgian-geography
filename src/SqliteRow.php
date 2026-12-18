<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography;

/**
 * Hydrates public model objects from rows read from the optional SQLite
 * snapshot (resources/belgian-geography.sqlite).
 *
 * @internal
 */
final class SqliteRow
{
    /**
     * @param array<string, mixed> $row
     * @param list<LocalizedName> $formerNames
     */
    public static function municipality(array $row, array $formerNames = []): Municipality
    {
        return new Municipality(
            self::text($row, 'nis_code'),
            self::text($row, 'region_iso'),
            new LocalizedName(self::names($row)),
            self::coordinates($row),
            $formerNames,
        );
    }

    /** @param array<string, mixed> $row */
    public static function postalPlace(array $row): PostalPlace
    {
        return new PostalPlace(
            self::text($row, 'postal_code'),
            self::text($row, 'municipality_nis_code'),
            self::text($row, 'region_iso'),
            new LocalizedName(self::names($row)),
        );
    }

    /** @param array<string, mixed> $row */
    public static function province(array $row): Province
    {
        return new Province(
            self::text($row, 'iso_code'),
            self::text($row, 'region_iso'),
            [
                'nl' => self::text($row, 'name_nl'),
                'fr' => self::text($row, 'name_fr'),
                'en' => self::text($row, 'name_en'),
            ],
            self::coordinates($row),
        );
    }

    /** @param array<string, mixed> $row */
    public static function region(array $row): Region
    {
        return new Region(
            self::text($row, 'iso_code'),
            [
                'nl' => self::text($row, 'name_nl'),
                'fr' => self::text($row, 'name_fr'),
                'en' => self::text($row, 'name_en'),
            ],
            self::coordinates($row),
        );
    }

    public static function localizedNameFromJson(string $json): LocalizedName
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return new LocalizedName([]);
        }
        $names = [];
        foreach ($decoded as $locale => $name) {
            if (is_string($name) || $name === null) {
                $names[(string) $locale] = $name;
            }
        }

        return new LocalizedName($names);
    }

    /** @param array<string, mixed> $row */
    public static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    /** @param array<string, mixed> $row */
    public static function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string|null>
     */
    private static function names(array $row): array
    {
        $order = self::text($row, 'name_locales');
        $locales = $order === '' ? ['nl', 'fr', 'de'] : explode(',', $order);
        $names = [];
        foreach ($locales as $locale) {
            if ($locale === '' || array_key_exists($locale, $names)) {
                continue;
            }
            $value = self::nullableText($row, 'name_' . $locale);
            if ($value !== null) {
                $names[$locale] = $value;
            }
        }

        return $names;
    }

    /** @param array<string, mixed> $row */
    private static function coordinates(array $row): ?Coordinates
    {
        $latitude = self::nullableFloat($row, 'latitude');
        $longitude = self::nullableFloat($row, 'longitude');

        return $latitude !== null && $longitude !== null ? new Coordinates($latitude, $longitude) : null;
    }

    /** @param array<string, mixed> $row */
    private static function nullableText(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $row */
    private static function nullableFloat(array $row, string $column): ?float
    {
        $value = $row[$column] ?? null;
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }
}
