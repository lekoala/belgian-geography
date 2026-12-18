<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography;

/**
 * Common lookup contract implemented by both backends: Belgium (PHP snapshot)
 * and SqliteBelgium (optional read-only SQLite snapshot). Both return the same
 * model objects and follow the same lookup rules.
 */
interface BelgiumLookup
{
    /** @return array<string, mixed> */
    public function metadata(): array;

    public function municipality(string $nisCode): ?Municipality;

    /** @return list<Municipality> */
    public function municipalities(): array;

    /** @return list<Municipality> */
    public function municipalitiesForRegion(string $region): array;

    /**
     * Resolve an exact current municipality name in any available language.
     * Returns null when there is no match or when the normalized name is ambiguous.
     */
    public function municipalityByName(string $name): ?Municipality;

    /** @return list<Municipality> */
    public function municipalitiesByName(string $name): array;

    public function postalCode(string|int $code): ?PostalCode;

    /** @return list<PostalCode> */
    public function postalCodes(): array;

    /** @return list<PostalPlace> */
    public function postalPlacesByName(string $name): array;

    /**
     * Display label for a locality, reusing municipality/former municipality
     * spelling where appropriate and falling back only to the given locales.
     */
    public function placeLabel(PostalPlace $place, string $locale, string ...$fallbacks): ?string;

    /**
     * Approximate center of a postal code, using preferred names to pick the
     * right municipality when the code is shared.
     */
    public function centerForPostalCode(string|int $code, string ...$preferredNames): ?Coordinates;

    /** @return list<Municipality> */
    public function municipalitiesForPostalCode(string|int $code, ?string $region = null): array;

    /** @return list<PostalCode> */
    public function postalCodesForMunicipality(string $nisCode): array;

    public function province(string $isoCode): ?Province;

    /** @return list<Province> */
    public function provinces(): array;

    public function provinceForMunicipality(string $nisCode): ?Province;

    /** @return list<Municipality> */
    public function municipalitiesForProvince(string $isoCode): array;

    /** @return list<PostalCode> */
    public function postalCodesForProvince(string $isoCode): array;

    public function region(string $isoCode): ?Region;

    /** @return list<Region> */
    public function regions(): array;

    public function regionForMunicipality(string $nisCode): ?Region;

    /** @return list<PostalCode> */
    public function postalCodesForRegion(string $region): array;
}
