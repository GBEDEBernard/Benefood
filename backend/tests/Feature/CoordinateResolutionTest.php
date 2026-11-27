<?php

namespace Tests\Feature;

use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Models\GeoLocality;
use App\Models\Role;
use App\Models\User;
use App\Support\Geo;
use App\Support\GeoFields;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CoordinateResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
    }

    private function actingClient(): User
    {
        $user = User::factory()->create(['phone' => fake()->unique()->numerify('+22997######')]);
        $user->roles()->attach(Role::where('slug', 'client')->firstOrFail(), ['is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * Division IGN factice avec un polygone contenant son centre.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function division(array $attributes, float $latitude, float $longitude): GeoDivision
    {
        $span = 0.02;

        return GeoDivision::factory()->create(array_merge([
            'center_latitude' => $latitude,
            'center_longitude' => $longitude,
            'bbox_min_latitude' => $latitude - $span,
            'bbox_max_latitude' => $latitude + $span,
            'bbox_min_longitude' => $longitude - $span,
            'bbox_max_longitude' => $longitude + $span,
            'geometry_json' => json_encode([
                'type' => 'Polygon',
                'coordinates' => [[
                    [$longitude - $span, $latitude - $span],
                    [$longitude + $span, $latitude - $span],
                    [$longitude + $span, $latitude + $span],
                    [$longitude - $span, $latitude + $span],
                    [$longitude - $span, $latitude - $span],
                ]],
            ], JSON_THROW_ON_ERROR),
        ], $attributes));
    }

    /**
     * @return array{country: GeoCountry, department: GeoDivision, commune: GeoDivision, arrondissement: GeoDivision, locality: GeoLocality}
     */
    private function hierarchy(): array
    {
        $country = GeoCountry::factory()->create(['code' => 'BJ', 'name' => 'Bénin']);
        $department = $this->division([
            'country_id' => $country->id,
            'level' => 'department',
            'name' => 'Atlantique',
            'name_normalized' => Geo::normalizeName('Atlantique'),
            'source_key' => 'department-atlantique',
        ], 6.40, 2.34);
        $commune = $this->division([
            'country_id' => $country->id,
            'parent_id' => $department->id,
            'level' => 'commune',
            'name' => 'Abomey-Calavi',
            'name_normalized' => Geo::normalizeName('Abomey-Calavi'),
            'source_key' => 'commune-abomey-calavi',
        ], 6.40, 2.34);
        $arrondissement = $this->division([
            'country_id' => $country->id,
            'parent_id' => $commune->id,
            'level' => 'arrondissement',
            'name' => 'Godomey',
            'name_normalized' => Geo::normalizeName('Godomey'),
            'source_key' => 'arrondissement-godomey',
        ], 6.401, 2.341);
        $locality = GeoLocality::factory()->create([
            'country_id' => $country->id,
            'division_id' => $arrondissement->id,
            'name' => 'Godomey-Togoudo',
            'name_normalized' => Geo::normalizeName('Godomey-Togoudo'),
            'source_key' => 'locality-togoudo',
            'latitude' => 6.4014291,
            'longitude' => 2.3413266,
        ]);

        return compact('country', 'department', 'commune', 'arrondissement', 'locality');
    }

    /** @return array<string, mixed> */
    private function place(array $hierarchy): array
    {
        return [
            'pays' => 'BJ',
            'pays_nom' => 'Bénin',
            'departement_id' => $hierarchy['department']->id,
            'commune_id' => $hierarchy['commune']->id,
            'arrondissement_id' => $hierarchy['arrondissement']->id,
            'quartier_id' => $hierarchy['locality']->id,
            'adresse_complement' => 'Togoudo',
        ];
    }

    public function test_pin_gps_est_prioritaire_sur_quartier_arrondissement_et_commune(): void
    {
        $references = $this->hierarchy();
        $place = $this->place($references);
        $pin = ['latitude' => 6.4014291, 'longitude' => 2.3413266];

        $gps = GeoFields::resolveCoordinates(array_merge($pin, [
            'place' => $place,
            'country_code' => 'BJ',
            'coordinate_source' => 'gps',
            'gps_accuracy_m' => 25,
        ]));

        $this->assertSame(6.4014291, $gps['latitude']);
        $this->assertSame(2.3413266, $gps['longitude']);
        $this->assertSame('gps', $gps['source']);
        $this->assertSame(25, $gps['precision_m']);
        $this->assertNull($gps['resolved_from']);
        $this->assertFalse($gps['needs_review']);

        $quartier = GeoFields::resolveCoordinates(['place' => $place]);
        $this->assertSame(6.4014291, $quartier['latitude']);
        $this->assertSame('quartier', $quartier['resolved_from']);

        unset($place['quartier_id']);
        $arrondissement = GeoFields::resolveCoordinates(['place' => $place]);
        $this->assertSame(6.401, $arrondissement['latitude']);
        $this->assertSame('arrondissement', $arrondissement['resolved_from']);

        unset($place['arrondissement_id']);
        $commune = GeoFields::resolveCoordinates(['place' => $place]);
        $this->assertSame(6.40, $commune['latitude']);
        $this->assertSame('commune', $commune['resolved_from']);
        $this->assertTrue(GeoFields::coordinateMeta($commune)['precision_low']);
    }

    public function test_positions_hors_du_benin_et_en_mer_sont_rejetees(): void
    {
        $this->actingClient();
        $references = $this->hierarchy();
        $place = $this->place($references);

        $this->postJson('/api/v1/addresses', [
            'label' => 'Londres',
            'full_address' => '10 Downing Street',
            'place' => $place,
            'latitude' => 51.5033,
            'longitude' => -0.1196,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/addresses', [
            'label' => 'Large',
            'full_address' => 'Golfe de Guinée',
            'country_code' => 'BJ',
            'latitude' => 6.25,
            'longitude' => 2.20,
        ])->assertUnprocessable();
    }

    public function test_incoherence_entre_pin_et_commune_est_rejetee(): void
    {
        $this->actingClient();
        $references = $this->hierarchy();
        $otherCommune = $this->division([
            'country_id' => $references['country']->id,
            'parent_id' => $references['department']->id,
            'level' => 'commune',
            'name' => 'Cotonou',
            'name_normalized' => Geo::normalizeName('Cotonou'),
            'source_key' => 'commune-cotonou',
            'center_latitude' => 6.3912952,
            'center_longitude' => 2.369749,
        ], 6.3912952, 2.369749);
        $otherLocality = GeoLocality::factory()->create([
            'country_id' => $references['country']->id,
            'division_id' => $otherCommune->id,
            'name' => 'Mènontin',
            'name_normalized' => Geo::normalizeName('Mènontin'),
            'source_key' => 'locality-menontin',
            'latitude' => 6.3912952,
            'longitude' => 2.369749,
        ]);

        $mismatched = $this->place($references);
        $mismatched['latitude'] = $otherLocality->latitude;
        $mismatched['longitude'] = $otherLocality->longitude;

        $this->postJson('/api/v1/addresses', [
            'label' => 'Incohérente',
            'full_address' => 'Pin à Mènontin, quartier Togoudo',
            'place' => $mismatched,
            'coordinate_source' => 'gps',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.0.field', 'place.latitude');
    }

    public function test_quartier_non_concordant_est_conserve_avec_revision(): void
    {
        $this->actingClient();
        $references = $this->hierarchy();
        $nearby = GeoLocality::factory()->create([
            'country_id' => $references['country']->id,
            'division_id' => $references['arrondissement']->id,
            'name' => 'Godomey-Calavi',
            'name_normalized' => Geo::normalizeName('Godomey-Calavi'),
            'source_key' => 'locality-godomey-calavi',
            'latitude' => 6.4015,
            'longitude' => 2.3415,
        ]);

        $place = $this->place($references);
        $place['latitude'] = $nearby->latitude;
        $place['longitude'] = $nearby->longitude;

        $this->postJson('/api/v1/addresses', [
            'label' => 'Quartier à revoir',
            'full_address' => 'Pin sur Godomey-Calavi, quartier déclaré Togoudo',
            'place' => $place,
            'coordinate_source' => 'gps',
        ])->assertCreated()
            ->assertJsonPath('data.needs_review', true)
            ->assertJsonPath('data.precision_low', true)
            ->assertJsonPath('data.place.quartier_nom', 'Godomey-Togoudo');

        $resolved = GeoFields::resolveCoordinates([
            'latitude' => $nearby->latitude,
            'longitude' => $nearby->longitude,
            'country_code' => 'BJ',
            'place' => $this->place($references),
            'coordinate_source' => 'gps',
        ]);

        $this->assertTrue($resolved['needs_review']);
        $this->assertTrue(GeoFields::coordinateMeta($resolved)['precision_low']);
    }

    public function test_noms_officiels_sont_imposes_et_precision_gps_faible_est_signalee(): void
    {
        $this->actingClient();
        $references = $this->hierarchy();
        $place = $this->place($references);
        $place['commune_nom'] = 'Commune inventée';
        $place['quartier_nom'] = 'Quartier inventé';

        $response = $this->postJson('/api/v1/addresses', [
            'label' => 'Maison',
            'full_address' => 'Godomey-Togoudo',
            'place' => $place,
            'latitude' => 6.4014291,
            'longitude' => 2.3413266,
            'coordinate_source' => 'gps',
            'gps_accuracy_m' => 450,
        ])->assertCreated();

        $response->assertJsonPath('data.place.commune_nom', 'Abomey-Calavi')
            ->assertJsonPath('data.place.quartier_nom', 'Godomey-Togoudo')
            ->assertJsonPath('data.coordinate_source', 'gps')
            ->assertJsonPath('data.precision_m', 450)
            ->assertJsonPath('data.precision_low', true);

        $this->assertDatabaseHas('addresses', [
            'id' => $response->json('data.id'),
            'place_commune_id' => $references['commune']->id,
            'place_commune_name' => 'Abomey-Calavi',
            'place_quartier_id' => $references['locality']->id,
            'place_quartier_name' => 'Godomey-Togoudo',
            'coordinate_source' => 'gps',
            'precision_m' => 450,
        ]);
    }
}
