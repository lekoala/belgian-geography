<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography;

use JsonException;
use LeKoala\BelgianGeography\Exception\DataNotGenerated;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Optional read-only SQLite backend implementing BelgiumLookup. It queries the
 * packaged SQLite snapshot directly, so no PHP corpus is loaded into memory and
 * no extension beyond pdo_sqlite is required.
 */
final class SqliteBelgium implements BelgiumLookup
{
    public const int SQLITE_SCHEMA_VERSION = 1;

    /** @param array<string, mixed> $metadata */
    private function __construct(
        private PDO $pdo,
        private array $metadata,
    ) {}

    public static function load(?string $file = null): self
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException('The SQLite snapshot requires the pdo_sqlite extension.');
        }
        $file ??= dirname(__DIR__) . '/resources/belgian-geography.sqlite';
        if (!is_file($file)) {
            throw new DataNotGenerated(sprintf(
                'Belgian geography SQLite snapshot not found at %s. Regenerate it from a source checkout with "php tools/update-data.php".',
                $file,
            ));
        }

        try {
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ];
            $options += self::sqliteOpenFlags();
            $pdo = new PDO('sqlite:' . $file, null, null, $options);
            $pdo->exec('PRAGMA query_only = ON');
            $row = self::fetchSnapshotRow($pdo);
        } catch (PDOException $exception) {
            throw new DataNotGenerated(sprintf(
                'Belgian geography SQLite snapshot at %s is invalid: %s',
                $file,
                $exception->getMessage(),
            ));
        }

        if (
            $row === null
            || SqliteRow::int($row, 'sqlite_schema_version') !== self::SQLITE_SCHEMA_VERSION
            || SqliteRow::int($row, 'snapshot_schema_version') !== DataLoader::SCHEMA_VERSION
        ) {
            throw new DataNotGenerated(sprintf(
                'Belgian geography SQLite snapshot at %s is invalid or uses an unsupported schema version.',
                $file,
            ));
        }

        try {
            $rawMeta = json_decode(SqliteRow::text($row, 'meta_json'), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new DataNotGenerated(
                sprintf('Belgian geography SQLite snapshot at %s has invalid metadata.', $file),
                0,
                $exception,
            );
        }
        if (!is_array($rawMeta)) {
            throw new DataNotGenerated(sprintf('Belgian geography SQLite snapshot at %s has invalid metadata.', $file));
        }
        $metadata = [];
        foreach ($rawMeta as $key => $value) {
            $metadata[(string) $key] = $value;
        }

        return new self($pdo, $metadata);
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    public function municipality(string $nisCode): ?Municipality
    {
        $row = $this->fetchOne('SELECT * FROM municipalities WHERE nis_code = ?', [$nisCode]);

        return $row === null ? null : SqliteRow::municipality($row, $this->formerNamesFor($nisCode));
    }

    /** @return list<Municipality> */
    public function municipalities(): array
    {
        return $this->municipalitiesFromRows($this->fetchAll('SELECT * FROM municipalities ORDER BY position'));
    }

    /** @return list<Municipality> */
    public function municipalitiesForRegion(string $region): array
    {
        return $this->municipalitiesFromRows($this->fetchAll('SELECT * FROM municipalities WHERE region_iso = ? ORDER BY position', [
            $region,
        ]));
    }

    public function municipalityByName(string $name): ?Municipality
    {
        $matches = $this->municipalitiesByName($name);

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** @return list<Municipality> */
    public function municipalitiesByName(string $name): array
    {
        $matches = [];
        foreach ($this->municipalityNisCodesByName($name) as $nisCode) {
            $municipality = $this->municipality($nisCode);
            if ($municipality !== null) {
                $matches[] = $municipality;
            }
        }

        return $matches;
    }

    public function postalCode(string|int $code): ?PostalCode
    {
        $code = trim((string) $code);
        if (preg_match('/^\d{4}$/', $code) !== 1) {
            return null;
        }
        $rows = $this->fetchAll('SELECT * FROM postal_places WHERE postal_code = ? ORDER BY position', [$code]);
        if ($rows === []) {
            return null;
        }

        return new PostalCode($code, array_map(SqliteRow::postalPlace(...), $rows));
    }

    /** @return list<PostalCode> */
    public function postalCodes(): array
    {
        $rows = $this->fetchAll('SELECT * FROM postal_places ORDER BY postal_code, position');
        /** @var array<string, list<PostalPlace>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[SqliteRow::text($row, 'postal_code')][] = SqliteRow::postalPlace($row);
        }
        ksort($grouped, SORT_STRING);
        $codes = [];
        foreach ($grouped as $code => $places) {
            $codes[] = new PostalCode((string) $code, $places);
        }

        return $codes;
    }

    /** @return list<PostalPlace> */
    public function postalPlacesByName(string $name): array
    {
        $rows = $this->fetchAll('SELECT p.* FROM postal_place_names n
             JOIN postal_places p ON p.id = n.place_id
             WHERE n.normalized_key = ?
             ORDER BY p.id', [Normalizer::key($name)]);

        return array_map(SqliteRow::postalPlace(...), $rows);
    }

    public function placeLabel(PostalPlace $place, string $locale, string ...$fallbacks): ?string
    {
        $resolved = null;
        foreach ([$locale, ...$fallbacks] as $candidate) {
            if ($place->names->get($candidate) !== null) {
                $resolved = $candidate;
                break;
            }
        }
        if ($resolved === null) {
            return null;
        }

        return PlaceLabel::label($place, $resolved, $this->municipality($place->municipalityNisCode));
    }

    public function centerForPostalCode(string|int $code, string ...$preferredNames): ?Coordinates
    {
        $postalCode = $this->postalCode($code);
        if ($postalCode === null) {
            return null;
        }

        return PostalCodeCenter::pick(
            $postalCode,
            $this->municipalitiesForPostalCode($postalCode->code),
            $this->municipalityNisCodesByName(...),
            array_values($preferredNames),
        );
    }

    /** @return list<Municipality> */
    public function municipalitiesForPostalCode(string|int $code, ?string $region = null): array
    {
        $code = trim((string) $code);
        if (preg_match('/^\d{4}$/', $code) !== 1) {
            return [];
        }
        $rows = $this->fetchAll('SELECT m.* FROM postal_places p
             JOIN municipalities m ON m.nis_code = p.municipality_nis_code
             WHERE p.postal_code = ?
             GROUP BY m.nis_code
             ORDER BY MIN(p.position)', [$code]);
        $municipalities = $this->municipalitiesFromRows($rows);
        if ($region === null) {
            return $municipalities;
        }

        return array_values(array_filter(
            $municipalities,
            static fn(Municipality $municipality): bool => $municipality->region === $region,
        ));
    }

    /** @return list<PostalCode> */
    public function postalCodesForMunicipality(string $nisCode): array
    {
        $codes = [];
        foreach ($this->postalCodeValuesForMunicipality($nisCode) as $code) {
            $postalCode = $this->postalCode($code);
            if ($postalCode !== null) {
                $codes[] = $postalCode;
            }
        }

        return $codes;
    }

    public function province(string $isoCode): ?Province
    {
        $row = $this->fetchOne('SELECT * FROM provinces WHERE iso_code = ?', [strtoupper($isoCode)]);

        return $row === null ? null : SqliteRow::province($row);
    }

    /** @return list<Province> */
    public function provinces(): array
    {
        return array_map(SqliteRow::province(...), $this->fetchAll('SELECT * FROM provinces ORDER BY position'));
    }

    public function provinceForMunicipality(string $nisCode): ?Province
    {
        $row = $this->fetchOne('SELECT p.* FROM municipalities m
             JOIN province_prefixes pp ON pp.prefix = substr(m.nis_code, 1, 2)
             JOIN provinces p ON p.iso_code = pp.province_iso
             WHERE m.nis_code = ?', [$nisCode]);

        return $row === null ? null : SqliteRow::province($row);
    }

    /** @return list<Municipality> */
    public function municipalitiesForProvince(string $isoCode): array
    {
        $province = $this->province($isoCode);
        if ($province === null) {
            return [];
        }

        return $this->municipalitiesFromRows($this->fetchAll('SELECT m.* FROM municipalities m
             JOIN province_prefixes pp ON pp.prefix = substr(m.nis_code, 1, 2)
             WHERE pp.province_iso = ?
             ORDER BY m.position', [$province->isoCode]));
    }

    /** @return list<PostalCode> */
    public function postalCodesForProvince(string $isoCode): array
    {
        $province = $this->province($isoCode);
        if ($province === null) {
            return [];
        }
        $rows = $this->fetchAll('SELECT DISTINCT p.postal_code FROM postal_places p
             JOIN municipalities m ON m.nis_code = p.municipality_nis_code
             JOIN province_prefixes pp ON pp.prefix = substr(m.nis_code, 1, 2)
             WHERE pp.province_iso = ?
             ORDER BY p.postal_code', [$province->isoCode]);

        return $this->postalCodesForValues($rows);
    }

    public function region(string $isoCode): ?Region
    {
        $row = $this->fetchOne('SELECT * FROM regions WHERE iso_code = ?', [strtoupper($isoCode)]);

        return $row === null ? null : SqliteRow::region($row);
    }

    /** @return list<Region> */
    public function regions(): array
    {
        return array_map(SqliteRow::region(...), $this->fetchAll('SELECT * FROM regions ORDER BY position'));
    }

    public function regionForMunicipality(string $nisCode): ?Region
    {
        $row = $this->fetchOne('SELECT r.* FROM municipalities m
             JOIN regions r ON r.iso_code = m.region_iso
             WHERE m.nis_code = ?', [$nisCode]);

        return $row === null ? null : SqliteRow::region($row);
    }

    /** @return list<PostalCode> */
    public function postalCodesForRegion(string $region): array
    {
        $rows = $this->fetchAll('SELECT DISTINCT p.postal_code FROM postal_places p
             JOIN municipalities m ON m.nis_code = p.municipality_nis_code
             WHERE m.region_iso = ?
             ORDER BY p.postal_code', [$region]);

        return $this->postalCodesForValues($rows);
    }

    /**
     * Driver-specific PDO constants moved to Pdo\Sqlite in PHP 8.4 and the
     * PDO::SQLITE_* aliases are deprecated in PHP 8.5. Use the version-
     * appropriate names through constant() so PHP 8.3 remains supported.
     *
     * @return array<int, int>
     */
    private static function sqliteOpenFlags(): array
    {
        $attributeName = PHP_VERSION_ID >= 80_400 ? 'Pdo\\Sqlite::ATTR_OPEN_FLAGS' : 'PDO::SQLITE_ATTR_OPEN_FLAGS';
        $readonlyName = PHP_VERSION_ID >= 80_400 ? 'Pdo\\Sqlite::OPEN_READONLY' : 'PDO::SQLITE_OPEN_READONLY';
        if (!defined($attributeName) || !defined($readonlyName)) {
            return [];
        }
        $attribute = self::constantValue($attributeName);
        $readonly = self::constantValue($readonlyName);
        if (!is_int($attribute) || !is_int($readonly)) {
            return [];
        }

        return [$attribute => $readonly];
    }

    private static function constantValue(string $name): mixed
    {
        return constant($name);
    }

    /** @return array<string, mixed>|null */
    private static function fetchSnapshotRow(PDO $pdo): ?array
    {
        $statement = $pdo->query(
            'SELECT sqlite_schema_version, snapshot_schema_version, meta_json FROM snapshot WHERE id = 1',
        );
        if ($statement === false) {
            return null;
        }
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }

        return self::stringKeyed($row);
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->execute($sql, $params)->fetch();
        if (!is_array($row)) {
            return null;
        }

        return self::stringKeyed($row);
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $params = []): array
    {
        $rows = [];
        foreach ($this->execute($sql, $params)->fetchAll() as $row) {
            if (is_array($row)) {
                $rows[] = self::stringKeyed($row);
            }
        }

        return $rows;
    }

    /** @param array<int|string, mixed> $params */
    private function execute(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Could not prepare SQLite snapshot query.');
        }
        $statement->execute($params);

        return $statement;
    }

    /**
     * @param array<mixed, mixed> $row
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            $clean[(string) $key] = $value;
        }

        return $clean;
    }

    /** @return list<string> */
    private function municipalityNisCodesByName(string $name): array
    {
        $rows = $this->fetchAll('SELECT nis_code FROM municipality_names WHERE normalized_key = ? ORDER BY position', [Normalizer::key(
            $name,
        )]);

        return array_map(static fn(array $row): string => SqliteRow::text($row, 'nis_code'), $rows);
    }

    /** @return list<string> */
    private function postalCodeValuesForMunicipality(string $nisCode): array
    {
        $rows = $this->fetchAll('SELECT DISTINCT postal_code FROM postal_places WHERE municipality_nis_code = ? ORDER BY postal_code', [
            $nisCode,
        ]);

        return array_map(static fn(array $row): string => SqliteRow::text($row, 'postal_code'), $rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<PostalCode>
     */
    private function postalCodesForValues(array $rows): array
    {
        $codes = [];
        foreach ($rows as $row) {
            $postalCode = $this->postalCode(SqliteRow::text($row, 'postal_code'));
            if ($postalCode !== null) {
                $codes[] = $postalCode;
            }
        }

        return $codes;
    }

    /** @return list<LocalizedName> */
    private function formerNamesFor(string $nisCode): array
    {
        $formerNames = [];
        $rows = $this->fetchAll('SELECT names_json FROM municipality_former_names WHERE nis_code = ? ORDER BY position', [
            $nisCode,
        ]);
        foreach ($rows as $row) {
            $formerNames[] = SqliteRow::localizedNameFromJson(SqliteRow::text($row, 'names_json'));
        }

        return $formerNames;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<Municipality>
     */
    private function municipalitiesFromRows(array $rows): array
    {
        /** @var array<string, list<LocalizedName>> $formerNames */
        $formerNames = [];
        $formerRows = $this->fetchAll(
            'SELECT nis_code, names_json FROM municipality_former_names ORDER BY nis_code, position',
        );
        foreach ($formerRows as $row) {
            $formerNames[SqliteRow::text($row, 'nis_code')][] = SqliteRow::localizedNameFromJson(SqliteRow::text(
                $row,
                'names_json',
            ));
        }

        $municipalities = [];
        foreach ($rows as $row) {
            $nisCode = SqliteRow::text($row, 'nis_code');
            $municipalities[] = SqliteRow::municipality($row, $formerNames[$nisCode] ?? []);
        }

        return $municipalities;
    }
}
