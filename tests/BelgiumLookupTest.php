<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography\Tests;

use LeKoala\BelgianGeography\Belgium;
use LeKoala\BelgianGeography\BelgiumLookup;
use LeKoala\BelgianGeography\SqliteBelgium;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class BelgiumLookupTest extends TestCase
{
    public function test_both_backends_implement_the_shared_contract(): void
    {
        $this->assertTrue((new ReflectionClass(Belgium::class))->implementsInterface(BelgiumLookup::class));
        $this->assertTrue((new ReflectionClass(SqliteBelgium::class))->implementsInterface(BelgiumLookup::class));

        $this->assertSame('62063', $this->municipalityNis(Belgium::load()));
        if (extension_loaded('pdo_sqlite')) {
            $this->assertSame('62063', $this->municipalityNis(SqliteBelgium::load()));
        }
    }

    private function municipalityNis(BelgiumLookup $lookup): ?string
    {
        return $lookup->municipalityByName('Liège')?->nisCode;
    }
}
