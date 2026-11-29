<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Support\Geo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DriverCoverageMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_coverage_labels_are_rattached_without_deleting_profiles(): void
    {
        $country = GeoCountry::factory()->create(['code' => 'BJ', 'name' => 'Bénin']);
        $cadjehoun = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'level' => 'commune',
            'name' => 'Cotonou Cadjehoun',
            'name_normalized' => Geo::normalizeName('Cotonou Cadjehoun'),
        ]);
        $portoNovo = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'level' => 'commune',
            'name' => 'Porto-Novo Centre',
            'name_normalized' => Geo::normalizeName('Porto-Novo Centre'),
        ]);

        $mockZone = DriverProfile::factory()->create(['city' => 'z1']);
        $legacyName = DriverProfile::factory()->create(['city' => 'Porto-Novo']);
        $orphan = DriverProfile::factory()->create(['city' => 'Lieu inconnu']);

        $migration = require database_path('migrations/2026_11_29_120348_backfill_driver_coverage_places.php');
        $migration->up();

        $this->assertSame(3, DriverProfile::count());
        $this->assertSame($cadjehoun->id, $mockZone->fresh()->place_commune_id);
        $this->assertSame('BJ', $mockZone->fresh()->place_country_code);
        $this->assertSame($portoNovo->id, $legacyName->fresh()->place_commune_id);
        $this->assertSame('Lieu inconnu', $orphan->fresh()->city);
        $this->assertNull($orphan->fresh()->place_commune_id);

        // La migration est idempotente : un second passage ne change rien.
        $migration->up();
        $this->assertSame($cadjehoun->id, $mockZone->fresh()->place_commune_id);
    }
}
