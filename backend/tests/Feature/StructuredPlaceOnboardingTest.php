<?php

namespace Tests\Feature;

use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Models\GeoLocality;
use App\Models\Role;
use App\Models\User;
use App\Support\Geo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StructuredPlaceOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function actingUser(string $phone): User
    {
        $user = User::factory()->create(['phone' => $phone]);
        $user->roles()->attach(Role::where('slug', 'client')->first(), ['is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * Chaîne réelle : Atlantique -> Abomey-Calavi -> Calavi -> Agamandin.
     *
     * @return array{place: array<string, mixed>, references: array<int, mixed>}
     */
    private function seedAtlantiquePlace(): array
    {
        $country = GeoCountry::factory()->create(['code' => 'BJ']);
        $department = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'level' => 'department',
            'name' => 'Atlantique',
            'name_normalized' => Geo::normalizeName('Atlantique'),
        ]);
        $commune = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'parent_id' => $department->id,
            'level' => 'commune',
            'name' => 'Abomey-Calavi',
            'name_normalized' => Geo::normalizeName('Abomey-Calavi'),
        ]);
        $arrondissement = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'parent_id' => $commune->id,
            'level' => 'arrondissement',
            'name' => 'Calavi',
            'name_normalized' => Geo::normalizeName('Calavi'),
        ]);
        $locality = GeoLocality::factory()->create([
            'country_id' => $country->id,
            'division_id' => $arrondissement->id,
            'name' => 'Agamandin',
            'name_normalized' => Geo::normalizeName('Agamandin'),
            'kind' => 'quartier',
        ]);

        return [
            'place' => [
                'pays' => 'BJ',
                'pays_nom' => 'Bénin (saisi manuellement)',
                'departement_id' => (string) $department->id,
                'departement_nom' => 'Atlantique (saisi manuellement)',
                'commune_id' => (string) $commune->id,
                'commune_nom' => 'Abomey-Calavi (saisi manuellement)',
                'arrondissement_id' => (string) $arrondissement->id,
                'arrondissement_nom' => 'Calavi (saisi manuellement)',
                'quartier_id' => (string) $locality->id,
                'quartier_nom' => 'Agamandin (saisi manuellement)',
                'adresse_complement' => 'Agamandin, Calavi, Abomey-Calavi, Atlantique, Bénin',
            ],
            'references' => [$country, $department, $commune, $arrondissement, $locality],
        ];
    }

    public function test_driver_onboarding_stores_structured_place_and_falls_back_for_city_and_area(): void
    {
        $user = $this->actingUser('+22997000060');
        $data = $this->seedAtlantiquePlace();

        $this->postJson('/api/v1/driver/me/onboarding', [
            'vehicle' => 'Moto Bajaj',
            'place' => $data['place'],
        ])->assertCreated()
            ->assertJsonPath('data.place.pays', 'BJ')
            ->assertJsonPath('data.place.pays_nom', 'Bénin')
            ->assertJsonPath('data.place.departement_nom', 'Atlantique')
            ->assertJsonPath('data.place.commune_nom', 'Abomey-Calavi')
            ->assertJsonPath('data.place.arrondissement_nom', 'Calavi')
            ->assertJsonPath('data.place.quartier_nom', 'Agamandin')
            ->assertJsonPath('data.geo.division.id', $data['references'][3]->id)
            ->assertJsonPath('data.geo.locality.id', $data['references'][4]->id);

        $this->assertDatabaseHas('driver_profiles', [
            'user_id' => $user->id,
            'place_country_code' => 'BJ',
            'place_country_name' => 'Bénin',
            'place_department_id' => $data['references'][1]->id,
            'place_department_name' => 'Atlantique',
            'place_commune_id' => $data['references'][2]->id,
            'place_commune_name' => 'Abomey-Calavi',
            'place_arrondissement_id' => $data['references'][3]->id,
            'place_arrondissement_name' => 'Calavi',
            'place_quartier_id' => $data['references'][4]->id,
            'place_quartier_name' => 'Agamandin',
            'place_address_complement' => $data['place']['adresse_complement'],
            'city' => 'Abomey-Calavi',
            'area' => 'Calavi',
        ]);

        $this->getJson('/api/v1/driver/me/status')
            ->assertOk()
            ->assertJsonPath('data.profile.place.departement_nom', 'Atlantique')
            ->assertJsonPath('data.profile.place.quartier_nom', 'Agamandin')
            ->assertJsonPath('data.profile.city', 'Abomey-Calavi')
            ->assertJsonPath('data.profile.area', 'Calavi');
    }

    public function test_vendor_onboarding_stores_structured_place_and_falls_back_for_address(): void
    {
        $user = $this->actingUser('+22997000061');
        $data = $this->seedAtlantiquePlace();

        $this->postJson('/api/v1/vendors/me/onboarding', [
            'business_name' => 'Maquis d’Agamandin',
            'phone' => '97000062',
            'email' => 'contact@agamandin.bj',
            'place' => $data['place'],
        ])->assertCreated()
            ->assertJsonPath('data.place.pays', 'BJ')
            ->assertJsonPath('data.place.commune_nom', 'Abomey-Calavi')
            ->assertJsonPath('data.place.arrondissement_nom', 'Calavi')
            ->assertJsonPath('data.place.quartier_nom', 'Agamandin')
            ->assertJsonPath('data.address', $data['place']['adresse_complement'])
            ->assertJsonPath('data.geo.division.id', $data['references'][3]->id)
            ->assertJsonPath('data.geo.locality.id', $data['references'][4]->id);

        $this->assertDatabaseHas('vendors', [
            'user_id' => $user->id,
            'place_country_code' => 'BJ',
            'place_country_name' => 'Bénin',
            'place_department_id' => $data['references'][1]->id,
            'place_department_name' => 'Atlantique',
            'place_commune_id' => $data['references'][2]->id,
            'place_commune_name' => 'Abomey-Calavi',
            'place_arrondissement_id' => $data['references'][3]->id,
            'place_arrondissement_name' => 'Calavi',
            'place_quartier_id' => $data['references'][4]->id,
            'place_quartier_name' => 'Agamandin',
            'place_address_complement' => $data['place']['adresse_complement'],
            'city' => 'Abomey-Calavi',
            'area' => 'Calavi',
            'address' => $data['place']['adresse_complement'],
        ]);

        $this->getJson('/api/v1/vendors/me/status')
            ->assertOk()
            ->assertJsonPath('data.vendor.place.departement_nom', 'Atlantique')
            ->assertJsonPath('data.vendor.place.quartier_nom', 'Agamandin')
            ->assertJsonPath('data.vendor.address', $data['place']['adresse_complement']);
    }

    public function test_place_country_is_normalized_from_legacy_id_and_aliases(): void
    {
        $data = $this->seedAtlantiquePlace();

        foreach ([(string) $data['references'][0]->id, 'BEN', 'Bénin', 'bj'] as $index => $country) {
            $this->actingUser('+229970000'.(70 + $index));

            $this->postJson('/api/v1/driver/me/onboarding', [
                'vehicle' => 'Moto Bajaj',
                'place' => [...$data['place'], 'pays' => $country],
            ])->assertCreated()
                ->assertJsonPath('data.place.pays', 'BJ')
                ->assertJsonPath('data.place.pays_nom', 'Bénin');
        }
    }

    public function test_unknown_place_country_is_rejected_with_a_french_message(): void
    {
        $this->actingUser('+22997000080');
        $data = $this->seedAtlantiquePlace();

        $this->postJson('/api/v1/driver/me/onboarding', [
            'vehicle' => 'Moto Bajaj',
            'place' => [...$data['place'], 'pays' => 'ZZ'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.0.field', 'place.pays')
            ->assertJsonPath('errors.0.message', 'Pays inconnu ou inactif. Utilisez un code ISO à deux lettres (ex. BJ).');
    }
}
