<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography\Tools;

use LeKoala\BelgianGeography\Belgium;
use LeKoala\BelgianGeography\DataLoader;
use LeKoala\BelgianGeography\FormerMunicipalities;
use LeKoala\BelgianGeography\LocalizedName;
use LeKoala\BelgianGeography\Normalizer;
use LeKoala\BelgianGeography\SqliteBelgium;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Builds the optional read-only SQLite snapshot from the same full data array
 * that Belgium consumes (generated snapshot + centers + hand-maintained
 * companions). The returned bytes are written through SnapshotWriter together
 * with the PHP segments.
 */
final class SqliteSnapshotBuilder
{
    /**
     * @param array{
     *   schema_version?: int,
     *   meta?: array<string, mixed>,
     *   municipalities?: array<string, array{string, array<string,string|null>}>,
     *   postal_places?: array<string, list<array{string, array<string,string|null>}>>,
     *   centers?: array<string, array{0:float,1:float,2:int}>,
     *   aliases?: array<string,string>,
     *   former?: array<string, list<array<string,string>>>,
     *   provinces?: array<string, array{region:string,prefixes:list<string>,names:array{nl:string,fr:string,en:string}}>,
     *   regions?: array<string, array{names:array{nl:string,fr:string,en:string}}>
     * } $snapshot
     */
    public static function build(array $snapshot): string
    {
        // Validate the snapshot and derive computed province/region centers with
        // the exact same rules as the PHP backend.
        $belgium = new Belgium($snapshot);
        $tempFile = tempnam(sys_get_temp_dir(), 'belgian-geography-sqlite-');
        if ($tempFile === false) {
            throw new RuntimeException('Could not create a temporary SQLite snapshot file.');
        }

        try {
            $pdo = new PDO('sqlite:' . $tempFile, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA journal_mode = MEMORY');
            $pdo->exec('PRAGMA synchronous = OFF');
            $pdo->exec('PRAGMA foreign_keys = ON');
            self::createSchema($pdo);
            $pdo->beginTransaction();
            self::insertSnapshot($pdo, $snapshot, $belgium);
            $pdo->commit();
            unset($pdo);

            $bytes = file_get_contents($tempFile);
            if ($bytes === false) {
                throw new RuntimeException('Could not read the generated SQLite snapshot.');
            }

            return $bytes;
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    private static function createSchema(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE snapshot (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  sqlite_schema_version INTEGER NOT NULL,
  snapshot_schema_version INTEGER NOT NULL,
  snapshot_id TEXT,
  meta_json TEXT NOT NULL
);

CREATE TABLE regions (
  iso_code TEXT PRIMARY KEY,
  name_nl TEXT NOT NULL,
  name_fr TEXT NOT NULL,
  name_en TEXT NOT NULL,
  latitude REAL,
  longitude REAL,
  position INTEGER NOT NULL
);

CREATE TABLE provinces (
  iso_code TEXT PRIMARY KEY,
  region_iso TEXT NOT NULL,
  name_nl TEXT NOT NULL,
  name_fr TEXT NOT NULL,
  name_en TEXT NOT NULL,
  latitude REAL,
  longitude REAL,
  position INTEGER NOT NULL
);

CREATE TABLE province_prefixes (
  prefix TEXT PRIMARY KEY,
  province_iso TEXT NOT NULL
);

CREATE TABLE municipalities (
  nis_code TEXT PRIMARY KEY,
  region_iso TEXT NOT NULL,
  name_nl TEXT,
  name_fr TEXT,
  name_de TEXT,
  name_locales TEXT NOT NULL,
  latitude REAL,
  longitude REAL,
  address_weight INTEGER,
  position INTEGER NOT NULL
);

CREATE TABLE municipality_former_names (
  nis_code TEXT NOT NULL,
  position INTEGER NOT NULL,
  names_json TEXT NOT NULL,
  PRIMARY KEY (nis_code, position)
);

CREATE TABLE municipality_names (
  normalized_key TEXT NOT NULL,
  nis_code TEXT NOT NULL,
  position INTEGER NOT NULL,
  PRIMARY KEY (normalized_key, nis_code)
);
CREATE INDEX idx_municipality_names_lookup ON municipality_names (normalized_key, position);

CREATE TABLE postal_places (
  id INTEGER PRIMARY KEY,
  postal_code TEXT NOT NULL,
  position INTEGER NOT NULL,
  municipality_nis_code TEXT NOT NULL,
  region_iso TEXT NOT NULL,
  name_nl TEXT,
  name_fr TEXT,
  name_de TEXT,
  name_locales TEXT NOT NULL
);
CREATE INDEX idx_postal_places_code ON postal_places (postal_code, position);
CREATE INDEX idx_postal_places_municipality ON postal_places (municipality_nis_code, postal_code);

CREATE TABLE postal_place_names (
  normalized_key TEXT NOT NULL,
  place_id INTEGER NOT NULL,
  PRIMARY KEY (normalized_key, place_id)
);
CREATE INDEX idx_postal_place_names_lookup ON postal_place_names (normalized_key, place_id);
SQL);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private static function insertSnapshot(PDO $pdo, array $snapshot, Belgium $belgium): void
    {
        $meta = is_array($snapshot['meta'] ?? null) ? $snapshot['meta'] : [];
        $snapshotId = $meta['snapshot_id'] ?? null;
        self::run(self::prepare($pdo, 'INSERT INTO snapshot (id, sqlite_schema_version, snapshot_schema_version, snapshot_id, meta_json) VALUES (1, ?, ?, ?, ?)'), [
            SqliteBelgium::SQLITE_SCHEMA_VERSION,
            is_int($snapshot['schema_version'] ?? null) ? $snapshot['schema_version'] : DataLoader::SCHEMA_VERSION,
            is_string($snapshotId) && $snapshotId !== '' ? $snapshotId : null,
            json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $insertRegion = self::prepare(
            $pdo,
            'INSERT INTO regions (iso_code, name_nl, name_fr, name_en, latitude, longitude, position) VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($belgium->regions() as $position => $region) {
            self::run($insertRegion, [
                $region->isoCode,
                $region->names['nl'],
                $region->names['fr'],
                $region->names['en'],
                $region->coordinates?->latitude,
                $region->coordinates?->longitude,
                $position,
            ]);
        }

        $insertProvince = self::prepare(
            $pdo,
            'INSERT INTO provinces (iso_code, region_iso, name_nl, name_fr, name_en, latitude, longitude, position) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($belgium->provinces() as $position => $province) {
            self::run($insertProvince, [
                $province->isoCode,
                $province->region,
                $province->names['nl'],
                $province->names['fr'],
                $province->names['en'],
                $province->coordinates?->latitude,
                $province->coordinates?->longitude,
                $position,
            ]);
        }

        $insertPrefix = self::prepare($pdo, 'INSERT INTO province_prefixes (prefix, province_iso) VALUES (?, ?)');
        $prefixOwners = [];
        $rawProvinces = $snapshot['provinces'] ?? [];
        if (is_array($rawProvinces)) {
            foreach ($rawProvinces as $isoCode => $row) {
                if (!is_array($row) || !is_array($row['prefixes'] ?? null)) {
                    continue;
                }
                foreach ($row['prefixes'] as $prefix) {
                    $prefixOwners[(string) $prefix] ??= (string) $isoCode;
                }
            }
        }
        foreach ($prefixOwners as $prefix => $isoCode) {
            self::run($insertPrefix, [$prefix, $isoCode]);
        }

        $insertMunicipality = self::prepare(
            $pdo,
            'INSERT INTO municipalities (nis_code, region_iso, name_nl, name_fr, name_de, name_locales, latitude, longitude, address_weight, position) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $insertFormer = self::prepare(
            $pdo,
            'INSERT INTO municipality_former_names (nis_code, position, names_json) VALUES (?, ?, ?)',
        );
        $centers = is_array($snapshot['centers'] ?? null) ? $snapshot['centers'] : [];
        $rawMunicipalities = is_array($snapshot['municipalities'] ?? null) ? $snapshot['municipalities'] : [];
        $municipalityPosition = 0;
        foreach (array_keys($rawMunicipalities) as $nisCode) {
            $nisCode = (string) $nisCode;
            $municipality = $belgium->municipality($nisCode);
            if ($municipality === null) {
                continue;
            }
            $names = $municipality->names->toArray();
            $center = $centers[$nisCode] ?? null;
            $weight = is_array($center) && is_int($center[2] ?? null) ? $center[2] : null;
            self::run($insertMunicipality, [
                $nisCode,
                $municipality->region,
                $names['nl'] ?? null,
                $names['fr'] ?? null,
                $names['de'] ?? null,
                implode(',', array_keys($names)),
                $municipality->coordinates?->latitude,
                $municipality->coordinates?->longitude,
                $weight,
                $municipalityPosition++,
            ]);
            foreach ($municipality->formerNames as $formerPosition => $formerName) {
                self::run($insertFormer, [
                    $nisCode,
                    $formerPosition,
                    json_encode($formerName->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
            }
        }

        $nameIndex = [];
        foreach ($rawMunicipalities as $nisCode => $row) {
            if (!is_array($row) || !is_array($row[1] ?? null)) {
                continue;
            }
            foreach ((new LocalizedName($row[1]))->aliases() as $alias) {
                $key = Normalizer::key($alias);
                if ($key !== '') {
                    $nameIndex[$key][] = (string) $nisCode;
                }
            }
        }
        $rawFormer = is_array($snapshot['former'] ?? null) ? $snapshot['former'] : [];
        foreach (FormerMunicipalities::searchKeys($rawFormer) as $key => $nisCode) {
            if (!array_key_exists($key, $nameIndex)) {
                $nameIndex[$key] = [$nisCode];
            }
        }
        $rawAliases = is_array($snapshot['aliases'] ?? null) ? $snapshot['aliases'] : [];
        foreach ($rawAliases as $alias => $nisCode) {
            if (!array_key_exists($alias, $nameIndex)) {
                $nameIndex[$alias] = [(string) $nisCode];
            }
        }
        $insertMunicipalityName = self::prepare(
            $pdo,
            'INSERT INTO municipality_names (normalized_key, nis_code, position) VALUES (?, ?, ?)',
        );
        foreach ($nameIndex as $key => $nisCodes) {
            $uniqueNisCodes = array_values(array_unique(array_map(static fn(string $code): string => $code, $nisCodes)));
            foreach ($uniqueNisCodes as $position => $code) {
                self::run($insertMunicipalityName, [(string) $key, $code, $position]);
            }
        }

        $municipalityRegions = [];
        foreach (array_keys($rawMunicipalities) as $nisCode) {
            $nisCode = (string) $nisCode;
            $municipality = $belgium->municipality($nisCode);
            if ($municipality !== null) {
                $municipalityRegions[$nisCode] = $municipality->region;
            }
        }

        $insertPlace = self::prepare(
            $pdo,
            'INSERT INTO postal_places (id, postal_code, position, municipality_nis_code, region_iso, name_nl, name_fr, name_de, name_locales) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $insertPlaceName = self::prepare(
            $pdo,
            'INSERT INTO postal_place_names (normalized_key, place_id) VALUES (?, ?)',
        );
        $placeId = 0;
        $rawPostalPlaces = is_array($snapshot['postal_places'] ?? null) ? $snapshot['postal_places'] : [];
        foreach ($rawPostalPlaces as $code => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            $code = (string) $code;
            foreach ($rows as $position => $row) {
                if (!is_array($row) || !is_array($row[1] ?? null)) {
                    continue;
                }
                $nisCode = (string) ($row[0] ?? '');
                $localized = new LocalizedName($row[1]);
                $names = $localized->toArray();
                ++$placeId;
                self::run($insertPlace, [
                    $placeId,
                    $code,
                    (int) $position,
                    $nisCode,
                    $municipalityRegions[$nisCode] ?? '',
                    $names['nl'] ?? null,
                    $names['fr'] ?? null,
                    $names['de'] ?? null,
                    implode(',', array_keys($names)),
                ]);
                $keys = [];
                foreach ($localized->aliases() as $alias) {
                    $key = Normalizer::key($alias);
                    if ($key !== '') {
                        $keys[$key] = true;
                    }
                }
                foreach (array_keys($keys) as $key) {
                    self::run($insertPlaceName, [(string) $key, $placeId]);
                }
            }
        }
    }

    private static function prepare(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Could not prepare SQLite snapshot statement.');
        }

        return $statement;
    }

    /** @param list<mixed> $params */
    private static function run(PDOStatement $statement, array $params): void
    {
        $statement->execute($params);
    }
}
