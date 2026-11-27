<?php

namespace Tests\Feature;

use App\Models\ClientDocument;
use App\Models\ClientProfile;
use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Models\GeoLocality;
use App\Models\Role;
use App\Models\User;
use App\Support\Geo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('private');
    }

    private function actingAsClient(): User
    {
        $user = User::factory()->create(['phone' => '+22997000050']);
        $user->roles()->attach(Role::where('slug', 'client')->first(), ['is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @return array<string, mixed> Données `place` et références créées
     */
    private function seedPlace(): array
    {
        $country = GeoCountry::factory()->create([
            'code' => 'BJ',
            'name' => 'Bénin',
            'levels' => [
                ['slug' => 'department', 'label' => 'Département', 'plural' => 'Départements'],
                ['slug' => 'commune', 'label' => 'Commune', 'plural' => 'Communes'],
                ['slug' => 'arrondissement', 'label' => 'Arrondissement', 'plural' => 'Arrondissements'],
            ],
        ]);
        $department = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'level' => 'department',
            'name' => 'Littoral',
            'name_normalized' => 'littoral',
        ]);
        $commune = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'parent_id' => $department->id,
            'level' => 'commune',
            'name' => 'Cotonou',
            'name_normalized' => 'cotonou',
        ]);
        $arrondissement = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'parent_id' => $commune->id,
            'level' => 'arrondissement',
            'name' => 'Fidjrossè',
            'name_normalized' => Geo::normalizeName('Fidjrossè'),
        ]);
        $locality = GeoLocality::factory()->create([
            'country_id' => $country->id,
            'division_id' => $arrondissement->id,
            'name' => 'Cadjèhoun-Gare',
            'name_normalized' => Geo::normalizeName('Cadjèhoun-Gare'),
            'kind' => 'quartier',
        ]);

        return [
            'pays' => 'BJ',
            'pays_nom' => 'Bénin',
            'departement_id' => (string) $department->id,
            'departement_nom' => 'Littoral',
            'commune_id' => (string) $commune->id,
            'commune_nom' => 'Cotonou',
            'arrondissement_id' => (string) $arrondissement->id,
            'arrondissement_nom' => 'Fidjrossè',
            'quartier_id' => (string) $locality->id,
            'quartier_nom' => 'Cadjèhoun-Gare',
            'adresse_complement' => 'Cadjèhoun-Gare, Fidjrossè, Cotonou, Littoral, Bénin',
            'references' => [$country, $department, $commune, $arrondissement, $locality],
        ];
    }

    public function test_onboarding_stores_structured_place_and_geo_references(): void
    {
        $user = $this->actingAsClient();
        $place = $this->seedPlace();
        $payload = $place;
        unset($payload['references']);
        // Les noms sont remplacés par ceux du référentiel officiel.
        $payload['quartier_nom'] = 'Nom inventé par le client';

        $response = $this->postJson('/api/v1/client/me/onboarding', [
            'full_name' => 'Awa Sossou',
            'phone' => '+22997000050',
            'address' => $payload['adresse_complement'],
            'city' => 'Cadjèhoun-Gare, Fidjrossè, Cotonou',
            'place' => $payload,
        ])->assertCreated()
            ->assertJsonPath('data.place.pays', 'BJ')
            ->assertJsonPath('data.place.quartier_nom', 'Cadjèhoun-Gare')
            ->assertJsonPath('data.place.departement_nom', 'Littoral')
            ->assertJsonPath('data.geo.division.id', $place['references'][3]->id)
            ->assertJsonPath('data.geo.locality.id', $place['references'][4]->id);

        $this->assertDatabaseHas('client_profiles', [
            'user_id' => $user->id,
            'place_country_code' => 'BJ',
            'place_department_id' => $place['references'][1]->id,
            'place_commune_id' => $place['references'][2]->id,
            'place_arrondissement_id' => $place['references'][3]->id,
            'place_quartier_id' => $place['references'][4]->id,
            'place_address_complement' => $payload['adresse_complement'],
        ]);
        $this->assertSame(
            'Cadjèhoun-Gare',
            $this->getJson('/api/v1/client/me/status')->json('data.profile.place.quartier_nom'),
        );
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'country_id' => $place['references'][0]->id,
            'division_id' => $place['references'][3]->id,
            'locality_id' => $place['references'][4]->id,
            'location_source' => 'manual',
        ]);
    }

    public function test_place_payload_uses_official_names_even_for_legacy_rows(): void
    {
        $user = $this->actingAsClient();
        $place = $this->seedPlace();
        $payload = $place;
        unset($payload['references']);

        $this->postJson('/api/v1/client/me/onboarding', ['place' => $payload])
            ->assertCreated();

        ClientProfile::query()->where('user_id', $user->id)->update([
            'place_department_name' => 'Atlantique',
            'place_commune_name' => 'Abomey-Calavi',
            'place_quartier_name' => 'Calavi-Centre',
        ]);

        $this->getJson('/api/v1/client/me/status')
            ->assertOk()
            ->assertJsonPath('data.profile.place.departement_nom', 'Littoral')
            ->assertJsonPath('data.profile.place.commune_nom', 'Cotonou')
            ->assertJsonPath('data.profile.place.quartier_nom', 'Cadjèhoun-Gare');
    }

    public function test_onboarding_rejects_place_with_inconsistent_parent(): void
    {
        $this->actingAsClient();
        $place = $this->seedPlace();
        $payload = $place;
        unset($payload['references']);

        $otherDepartment = GeoDivision::factory()->create([
            'country_id' => $place['references'][0]->id,
            'level' => 'department',
            'name' => 'Zou',
            'name_normalized' => 'zou',
        ]);
        $payload['departement_id'] = (string) $otherDepartment->id;

        $this->postJson('/api/v1/client/me/onboarding', ['place' => $payload])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.field', 'place.commune_id');
    }

    public function test_onboarding_creates_pending_profile(): void
    {
        $user = $this->actingAsClient();

        $this->postJson('/api/v1/client/me/onboarding', [
            'full_name' => 'Awa Sossou',
            'phone' => '+22997000050',
            'address' => 'Rue 12, Cotonou',
            'city' => 'Cotonou',
            'area' => 'Fidjrossè',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('client_profiles', [
            'user_id' => $user->id,
            'status' => 'pending',
            'address' => 'Rue 12, Cotonou',
            'area' => 'Fidjrossè',
        ]);
    }

    public function test_onboarding_updates_existing_profile(): void
    {
        $this->actingAsClient();

        $this->postJson('/api/v1/client/me/onboarding', ['city' => 'Cotonou'])->assertCreated();
        $this->postJson('/api/v1/client/me/onboarding', ['city' => 'Porto-Novo'])->assertCreated();

        $this->assertDatabaseCount('client_profiles', 1);
        $this->assertDatabaseHas('client_profiles', ['city' => 'Porto-Novo']);
    }

    public function test_document_upload_requires_onboarding_first(): void
    {
        $this->actingAsClient();

        $this->postJson('/api/v1/client/me/documents', [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cip.pdf', 100),
        ])->assertConflict()
            ->assertJsonPath('errors.0.code', 'client.not_onboarded');
    }

    public function test_required_documents_activate_client_account(): void
    {
        $this->actingAsClient();

        $this->postJson('/api/v1/client/me/onboarding')->assertCreated();

        $this->postJson('/api/v1/client/me/documents', [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cip.pdf', 100),
        ])->assertCreated();

        $this->assertDatabaseHas('client_profiles', ['status' => 'pending']);

        $this->postJson('/api/v1/client/me/documents', [
            'type' => 'proof_of_address',
            'document' => UploadedFile::fake()->create('domicile.pdf', 100),
        ])->assertCreated();

        $this->assertDatabaseHas('client_profiles', ['status' => 'active']);
        Storage::disk('private')->assertExists(ClientDocument::first()->file_path);
    }

    public function test_status_returns_profile_documents_and_completion(): void
    {
        $this->actingAsClient();

        $this->postJson('/api/v1/client/me/onboarding')->assertCreated();
        $this->postJson('/api/v1/client/me/documents', [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cip.pdf', 100),
        ])->assertCreated();

        $this->getJson('/api/v1/client/me/status')
            ->assertOk()
            ->assertJsonPath('data.profile.status', 'pending')
            ->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.completed', false)
            ->assertJsonCount(2, 'data.required');
    }

    public function test_status_rejects_unknown_document_type(): void
    {
        $this->actingAsClient();

        $this->postJson('/api/v1/client/me/onboarding')->assertCreated();

        $this->postJson('/api/v1/client/me/documents', [
            'type' => 'passeport',
            'document' => UploadedFile::fake()->create('x.pdf', 100),
        ])->assertStatus(422);
    }

    public function test_client_onboarding_requires_authentication(): void
    {
        $this->postJson('/api/v1/client/me/onboarding')->assertStatus(401);
        $this->getJson('/api/v1/client/me/status')->assertStatus(401);
    }
}
