<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography\Tests;

use LeKoala\BelgianGeography\Belgium;
use LeKoala\BelgianGeography\Exception\DataNotGenerated;
use LeKoala\BelgianGeography\SqliteBelgium;
use LeKoala\BelgianGeography\Tools\Generator;
use LeKoala\BelgianGeography\Tools\SqliteSnapshotBuilder;
use PHPUnit\Framework\TestCase;

final class SqliteBelgiumTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is not available.');
        }
    }

    public function test_the_packaged_sqlite_snapshot_matches_the_php_snapshot(): void
    {
        $php = Belgium::load();
        $sqlite = SqliteBelgium::load();

        $this->assertSame($php->metadata(), $sqlite->metadata());
        $this->assertSame($this->municipalitiesForComparison($php), $this->municipalitiesForComparison($sqlite));
        $this->assertSame(
            array_map(static fn($postalCode): array => $postalCode->toArray(), $php->postalCodes()),
            array_map(static fn($postalCode): array => $postalCode->toArray(), $sqlite->postalCodes()),
        );
        $this->assertSame(
            array_map(static fn($province): array => $province->toArray(), $php->provinces()),
            array_map(static fn($province): array => $province->toArray(), $sqlite->provinces()),
        );
        $this->assertSame(
            array_map(static fn($region): array => $region->toArray(), $php->regions()),
            array_map(static fn($region): array => $region->toArray(), $sqlite->regions()),
        );
    }

    public function test_the_sqlite_backend_exposes_the_same_lookups(): void
    {
        $php = Belgium::load();
        $sqlite = SqliteBelgium::load();

        foreach (['Liège', 'Luik', 'Tongres', 'Borgloon', 'Saint-Nicolas', 'Aerschot', 'Nowhere'] as $name) {
            $this->assertSame(
                array_map(
                    static fn($municipality): string => $municipality->nisCode,
                    $php->municipalitiesByName($name),
                ),
                array_map(
                    static fn($municipality): string => $municipality->nisCode,
                    $sqlite->municipalitiesByName($name),
                ),
                $name,
            );
            $this->assertSame(
                $php->municipalityByName($name)?->nisCode,
                $sqlite->municipalityByName($name)?->nisCode,
                $name,
            );
        }

        foreach (['Jambes', 'Bütgenbach', 'Laeken', 'Koolkerke', 'Haren'] as $name) {
            $this->assertSame(
                array_map(static fn($place): array => $place->toArray(), $php->postalPlacesByName($name)),
                array_map(static fn($place): array => $place->toArray(), $sqlite->postalPlacesByName($name)),
                $name,
            );
        }

        foreach (['1050', '1040', '8670', '0000'] as $code) {
            $this->assertSame(
                $php->centerForPostalCode($code, 'Ixelles')?->toArray(),
                $sqlite->centerForPostalCode($code, 'Ixelles')?->toArray(),
                $code,
            );
            $this->assertSame(
                array_map(static fn($m): string => $m->nisCode, $php->municipalitiesForPostalCode($code, 'BE-BRU')),
                array_map(static fn($m): string => $m->nisCode, $sqlite->municipalitiesForPostalCode($code, 'BE-BRU')),
                $code,
            );
        }

        $this->assertSame(
            array_map(static fn($c): string => $c->code, $php->postalCodesForRegion('BE-BRU')),
            array_map(static fn($c): string => $c->code, $sqlite->postalCodesForRegion('BE-BRU')),
        );
        $this->assertSame(
            array_map(static fn($c): string => $c->code, $php->postalCodesForProvince('BE-VWV')),
            array_map(static fn($c): string => $c->code, $sqlite->postalCodesForProvince('BE-VWV')),
        );
        $this->assertSame(
            array_map(static fn($m): string => $m->nisCode, $php->municipalitiesForProvince('BE-VLI')),
            array_map(static fn($m): string => $m->nisCode, $sqlite->municipalitiesForProvince('BE-VLI')),
        );
        $this->assertSame(
            array_map(static fn($c): string => $c->code, $php->postalCodesForMunicipality('21004')),
            array_map(static fn($c): string => $c->code, $sqlite->postalCodesForMunicipality('21004')),
        );
        $this->assertSame(
            $php->provinceForMunicipality('62063')?->toArray(),
            $sqlite->provinceForMunicipality('62063')?->toArray(),
        );
        $this->assertSame(
            $php->regionForMunicipality('21004')?->toArray(),
            $sqlite->regionForMunicipality('21004')?->toArray(),
        );

        $phpPlace = $php->postalPlacesByName('Halle')[0];
        $sqlitePlace = $sqlite->postalPlacesByName('Halle')[0];
        $this->assertSame($php->placeLabel($phpPlace, 'nl'), $sqlite->placeLabel($sqlitePlace, 'nl'));
    }

    public function test_the_builder_produces_a_deterministic_queryable_snapshot(): void
    {
        $generator = new Generator();
        foreach ([
            'BE-VLG' => __DIR__ . '/Fixtures/Flanders_addresses.csv',
            'BE-BRU' => __DIR__ . '/Fixtures/Brussels_addresses.csv',
            'BE-WAL' => __DIR__ . '/Fixtures/Wallonia_addresses.csv',
        ] as $region => $file) {
            $stream = fopen($file, 'rb');
            $this->assertIsResource($stream);
            $generator->ingestAddressCsv($stream, $region);
            fclose($stream);
        }
        $data = $generator->build([
            'BE-VLG' => ['url' => 'https://example.test/vlg.zip', 'sha256' => 'abc'],
        ]);
        $snapshot = [
            'schema_version' => $data['schema_version'],
            'meta' => ['source' => 'test', 'snapshot_id' => 'fixture-snapshot'],
            'municipalities' => $data['municipalities'],
            'postal_places' => $data['postal_places'],
            'centers' => $generator->buildCenters()['municipalities'],
            'aliases' => [],
            'former' => [],
            'provinces' => require dirname(__DIR__) . '/resources/provinces.php',
            'regions' => require dirname(__DIR__) . '/resources/regions.php',
        ];

        $bytes = SqliteSnapshotBuilder::build($snapshot);
        $this->assertStringStartsWith("SQLite format 3\0", $bytes);
        $this->assertSame($bytes, SqliteSnapshotBuilder::build($snapshot));

        $path = tempnam(sys_get_temp_dir(), 'belgian-geography-sqlite-test-');
        $this->assertIsString($path);
        $sqlite = null;
        try {
            file_put_contents($path, $bytes);
            $php = new Belgium($snapshot);
            $sqlite = SqliteBelgium::load($path);
            $this->assertSame('fixture-snapshot', $sqlite->metadata()['snapshot_id']);
            $this->assertSame($this->municipalitiesForComparison($php), $this->municipalitiesForComparison($sqlite));
            $this->assertSame(
                array_map(static fn($postalCode): array => $postalCode->toArray(), $php->postalCodes()),
                array_map(static fn($postalCode): array => $postalCode->toArray(), $sqlite->postalCodes()),
            );
        } finally {
            $sqlite = null;
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_a_missing_snapshot_is_rejected(): void
    {
        $this->expectException(DataNotGenerated::class);
        SqliteBelgium::load(sys_get_temp_dir() . '/belgian-geography-missing.sqlite');
    }

    public function test_an_invalid_snapshot_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'belgian-geography-sqlite-invalid-');
        $this->assertIsString($path);
        try {
            file_put_contents($path, 'not a sqlite database');
            $this->expectException(DataNotGenerated::class);
            SqliteBelgium::load($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: list<array<string, string>>}>
     */
    private function municipalitiesForComparison(Belgium|SqliteBelgium $belgium): array
    {
        return array_map(static fn($municipality): array => [
            $municipality->toArray(),
            array_map(static fn($former): array => $former->toArray(), $municipality->formerNames),
        ], $belgium->municipalities());
    }
}
