<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography;

use LeKoala\BelgianGeography\Exception\DataNotGenerated;

/**
 * Reads and validates the generated snapshot together with the hand-maintained
 * layers (resources/aliases.php, resources/former.php, resources/places.php,
 * resources/provinces.php and resources/regions.php).
 *
 * The packaged snapshot is segmented: resources/municipalities.php holds the
 * municipalities and their companions, while the sibling
 * resources/postal_places.php holds the postal places. Both segments can also
 * be combined in a single custom snapshot file (resources/data.php); load()
 * keeps supporting that legacy layout. Supplementary places are merged into
 * postal_places here, so Belgium indexes them as ordinary PostalPlace objects.
 *
 * Snapshot records are tuples: a municipality is [region, names] and a
 * locality is [municipality NIS code, names]; locale keys inside names stay
 * explicit. This is an internal storage format, not a public contract.
 */
final class DataLoader
{
    public const int SCHEMA_VERSION = 1;

    /**
     * Loads a legacy combined snapshot containing both municipalities and
     * postal_places.
     *
     * @return array{
     *   meta: array<string, mixed>,
     *   municipalities: array<string, array{string, array<string,string|null>}>,
     *   postal_places: array<string, list<array{string, array<string,string|null>}>>,
     *   centers: array<string, array{0:float,1:float,2:int}>,
     *   aliases: array<string,string>,
     *   former: array<string, list<array<string,string>>>,
     *   provinces: array<string, array{region:string,prefixes:list<string>,names:array{nl:string,fr:string,en:string}}>,
     *   regions: array<string, array{names:array{nl:string,fr:string,en:string}}>
     * }
     */
    public static function load(string $file, bool $usePackagedReferences = true): array
    {
        $data = self::read($file);
        $meta = $data['meta'] ?? [];
        $municipalities = $data['municipalities'] ?? null;
        $postalPlaces = $data['postal_places'] ?? null;
        if (!is_array($meta) || !is_array($municipalities) || $municipalities === [] || !is_array($postalPlaces)) {
            throw new DataNotGenerated(self::invalid($file));
        }

        $cleanMunicipalities = self::cleanMunicipalities($municipalities, $file);
        $snapshotId = self::snapshotId($meta, $file);

        return [
            'meta' => self::cleanMeta($meta),
            'municipalities' => $cleanMunicipalities,
            'postal_places' => SupplementaryPlaces::merge(
                self::cleanPostalPlaces($postalPlaces, $file, $cleanMunicipalities),
                ReferenceData::places($file, $usePackagedReferences),
            ),
            'centers' => ReferenceData::centers($file, $snapshotId),
            'aliases' => ReferenceData::aliases($file, $usePackagedReferences),
            'former' => ReferenceData::former($file, $usePackagedReferences),
            'provinces' => ReferenceData::provinces($file, $usePackagedReferences),
            'regions' => ReferenceData::regions($file, $usePackagedReferences),
        ];
    }

    /**
     * Loads only the municipality segment and its companions. Used by
     * Belgium::load() so a municipality lookup never reads the postal places.
     *
     * @return array{
     *   meta: array<string, mixed>,
     *   municipalities: array<string, array{string, array<string,string|null>}>,
     *   centers: array<string, array{0:float,1:float,2:int}>,
     *   aliases: array<string,string>,
     *   former: array<string, list<array<string,string>>>,
     *   provinces: array<string, array{region:string,prefixes:list<string>,names:array{nl:string,fr:string,en:string}}>,
     *   regions: array<string, array{names:array{nl:string,fr:string,en:string}}>
     * }
     */
    public static function loadMunicipalities(string $file, bool $usePackagedReferences = true): array
    {
        $data = self::read($file);
        $meta = $data['meta'] ?? [];
        $municipalities = $data['municipalities'] ?? null;
        if (!is_array($meta) || !is_array($municipalities) || $municipalities === []) {
            throw new DataNotGenerated(self::invalid($file));
        }

        return [
            'meta' => self::cleanMeta($meta),
            'municipalities' => self::cleanMunicipalities($municipalities, $file),
            'centers' => ReferenceData::centers($file, self::snapshotId($meta, $file)),
            'aliases' => ReferenceData::aliases($file, $usePackagedReferences),
            'former' => ReferenceData::former($file, $usePackagedReferences),
            'provinces' => ReferenceData::provinces($file, $usePackagedReferences),
            'regions' => ReferenceData::regions($file, $usePackagedReferences),
        ];
    }

    /**
     * Loads only the postal_places section and merges the supplementary places.
     * When the municipality segment carries a snapshot_id, the postal segment
     * must declare the same id: segments from different generations are rejected.
     *
     * @param array<string, mixed> $municipalities known municipalities keyed by NIS code
     * @return array<string, list<array{string, array<string,string|null>}>>
     */
    public static function loadPostalPlaces(
        string $file,
        array $municipalities,
        ?string $expectedSnapshotId = null,
        bool $usePackagedReferences = true,
    ): array {
        $data = self::read($file);
        $meta = $data['meta'] ?? [];
        $postalPlaces = $data['postal_places'] ?? null;
        if (!is_array($meta) || !is_array($postalPlaces)) {
            throw new DataNotGenerated(self::invalid($file));
        }
        $snapshotId = self::snapshotId($meta, $file);
        if ($snapshotId !== $expectedSnapshotId) {
            throw new DataNotGenerated(sprintf(
                'Belgian geography snapshot segment at %s belongs to snapshot %s instead of %s.',
                $file,
                self::describeSnapshotId($snapshotId),
                self::describeSnapshotId($expectedSnapshotId),
            ));
        }

        return SupplementaryPlaces::merge(
            self::cleanPostalPlaces($postalPlaces, $file, $municipalities),
            ReferenceData::places($file, $usePackagedReferences),
        );
    }

    /** @return array<mixed, mixed> */
    private static function read(string $file): array
    {
        if (!is_file($file)) {
            throw new DataNotGenerated(sprintf(
                'Belgian geography data not found at %s. The package ships a generated snapshot; maintainers regenerate it from a source checkout with "php tools/update-data.php".',
                $file,
            ));
        }

        $data = require $file;
        if (!is_array($data)) {
            throw new DataNotGenerated(self::invalid($file));
        }

        $schemaVersion = $data['schema_version'] ?? null;
        if ($schemaVersion !== self::SCHEMA_VERSION) {
            throw new DataNotGenerated(sprintf(
                'Belgian geography data at %s uses an unsupported schema version (expected %d).',
                $file,
                self::SCHEMA_VERSION,
            ));
        }

        return $data;
    }

    private static function invalid(string $file): string
    {
        return sprintf('Belgian geography data at %s is empty or invalid.', $file);
    }

    /** @param array<mixed, mixed> $meta */
    private static function snapshotId(array $meta, string $file): ?string
    {
        $snapshotId = $meta['snapshot_id'] ?? null;
        if ($snapshotId === null) {
            return null;
        }
        if (!is_string($snapshotId) || $snapshotId === '') {
            throw new DataNotGenerated(sprintf('Belgian geography data at %s has an invalid snapshot_id.', $file));
        }

        return $snapshotId;
    }

    private static function describeSnapshotId(?string $snapshotId): string
    {
        return $snapshotId === null ? 'none' : '"' . $snapshotId . '"';
    }

    /**
     * @param array<mixed, mixed> $meta
     * @return array<string, mixed>
     */
    private static function cleanMeta(array $meta): array
    {
        $cleanMeta = [];
        foreach ($meta as $key => $value) {
            $cleanMeta[(string) $key] = $value;
        }

        return $cleanMeta;
    }

    /**
     * @param array<mixed> $municipalities
     * @return array<string, array{string, array<string,string|null>}>
     */
    private static function cleanMunicipalities(array $municipalities, string $file): array
    {
        $invalid = self::invalid($file);
        $clean = [];
        foreach ($municipalities as $nisCode => $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 2) {
                throw new DataNotGenerated($invalid);
            }
            [$region, $names] = $row;
            if (!is_string($region) || !is_array($names)) {
                throw new DataNotGenerated($invalid);
            }
            $clean[(string) $nisCode] = [$region, self::cleanNames($names, $file)];
        }

        return $clean;
    }

    /**
     * A locality carries no region of its own: the region is a property of its
     * municipality. The loader only validates the reference here; Belgium derives
     * the region when building its indexes.
     *
     * @param array<mixed> $postalPlaces
     * @param array<string, mixed> $municipalities
     * @return array<string, list<array{string, array<string,string|null>}>>
     */
    private static function cleanPostalPlaces(array $postalPlaces, string $file, array $municipalities): array
    {
        $invalid = self::invalid($file);
        $clean = [];
        foreach ($postalPlaces as $code => $rows) {
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new DataNotGenerated($invalid);
            }
            $places = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !array_is_list($row) || count($row) !== 2) {
                    throw new DataNotGenerated($invalid);
                }
                [$municipality, $names] = $row;
                if (!is_string($municipality) || !is_array($names)) {
                    throw new DataNotGenerated($invalid);
                }
                if (!array_key_exists($municipality, $municipalities)) {
                    throw new DataNotGenerated(sprintf(
                        'Belgian geography data at %s references unknown municipality "%s".',
                        $file,
                        $municipality,
                    ));
                }
                $places[] = [$municipality, self::cleanNames($names, $file)];
            }
            $clean[(string) $code] = $places;
        }

        return $clean;
    }

    /**
     * @param array<mixed> $names
     * @return array<string,string|null>
     */
    private static function cleanNames(array $names, string $file): array
    {
        $clean = [];
        foreach ($names as $locale => $name) {
            if (!is_string($name) && $name !== null) {
                throw new DataNotGenerated(self::invalid($file));
            }
            $clean[(string) $locale] = $name;
        }

        return $clean;
    }
}
