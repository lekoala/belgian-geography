<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography\Tests;

use LeKoala\BelgianGeography\Tools\Exporter;
use LeKoala\BelgianGeography\Tools\Generator;
use PHPUnit\Framework\TestCase;

final class ExporterTest extends TestCase
{
    public function test_export_round_trips_through_a_php_file(): void
    {
        $data = $this->generatedData();

        $exported = Exporter::export($data);
        $this->assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n\nreturn [", $exported);
        $this->assertStringNotContainsString('array (', $exported);
        $this->assertStringContainsString("'schema_version' => 1,", $exported);
        $this->assertStringContainsString("  5100 => [['92094', ['fr' => 'JAMBES']]],", $exported);

        $this->assertEquals($data, $this->loadExported($exported));
    }

    public function test_segmented_exports_round_trip_with_only_their_section(): void
    {
        $data = $this->generatedData();

        $municipalitiesExport = Exporter::exportMunicipalities($data);
        $this->assertStringContainsString("'municipalities' => [", $municipalitiesExport);
        $this->assertStringNotContainsString("'postal_places' => [", $municipalitiesExport);
        $restoredMunicipalities = $this->loadExported($municipalitiesExport);
        $this->assertSame($data['municipalities'], $restoredMunicipalities['municipalities']);
        $this->assertArrayNotHasKey('postal_places', $restoredMunicipalities);

        $postalExport = Exporter::exportPostalPlaces($data);
        $this->assertStringContainsString("'postal_places' => [", $postalExport);
        $this->assertStringNotContainsString("'municipalities' => [", $postalExport);
        $restoredPostal = $this->loadExported($postalExport);
        $this->assertSame($data['postal_places'], $restoredPostal['postal_places']);
        $this->assertArrayNotHasKey('municipalities', $restoredPostal);
    }

    /** @return array<string, mixed> */
    private function generatedData(): array
    {
        $generator = new Generator();
        foreach ([
            __DIR__ . '/Fixtures/Flanders_addresses.csv',
            __DIR__ . '/Fixtures/Brussels_addresses.csv',
            __DIR__ . '/Fixtures/Wallonia_addresses.csv',
        ] as $file) {
            $stream = fopen($file, 'rb');
            $this->assertIsResource($stream);
            $region = 'BE-WAL';
            if (str_contains($file, 'Flanders')) {
                $region = 'BE-VLG';
            } elseif (str_contains($file, 'Brussels')) {
                $region = 'BE-BRU';
            }
            $generator->ingestAddressCsv($stream, $region);
            fclose($stream);
        }

        return $generator->build(['BE-VLG' => ['url' => 'https://example.test/vlg.zip', 'sha256' => 'abc']]);
    }

    /** @return array<mixed, mixed> */
    private function loadExported(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'belgian-geography');
        $this->assertIsString($path);
        try {
            file_put_contents($path, $contents);
            $restored = require $path;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->assertIsArray($restored);

        return $restored;
    }
}
