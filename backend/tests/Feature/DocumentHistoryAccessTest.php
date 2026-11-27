<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DocumentHistoryAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('private');
    }

    private function actingUser(string $phone): User
    {
        $user = User::factory()->create(['phone' => $phone]);
        $user->roles()->attach(Role::where('slug', 'client')->first(), ['is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $onboardingPayload
     */
    private function assertValidDocumentReplacementIsHistory(
        string $onboardingEndpoint,
        array $onboardingPayload,
        string $documentsEndpoint,
        string $statusEndpoint,
        string $table,
        string $phone,
        ?string $documentsIndexEndpoint = null,
    ): void {
        $this->actingUser($phone);

        $this->postJson($onboardingEndpoint, $onboardingPayload)->assertCreated();

        $first = $this->postJson($documentsEndpoint, [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cni.pdf', 100),
        ])->assertCreated();

        $oldId = $first->json('data.id');
        DB::table($table)->where('id', $oldId)->update(['status' => 'valid']);

        $second = $this->postJson($documentsEndpoint, [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cni-remplace.pdf', 100),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'submitted');

        $newId = $second->json('data.id');

        $this->assertDatabaseHas($table, [
            'id' => $oldId,
            'status' => 'superseded',
            'replaces_document_id' => $newId,
        ]);
        $this->assertDatabaseHas($table, [
            'id' => $newId,
            'type' => 'id_card',
            'status' => 'submitted',
        ]);

        $status = $this->getJson($statusEndpoint)
            ->assertOk()
            ->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.documents.0.id', $newId)
            ->assertJsonPath('data.documents.0.status', 'submitted');

        $this->assertNull($status->json('data.documents.0.replaces_document_id'));

        if ($documentsIndexEndpoint !== null) {
            $this->getJson($documentsIndexEndpoint)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $newId);
        }
    }

    /**
     * @param  array<string, mixed>  $onboardingPayload
     */
    private function assertSignedDocumentIsOwnerOnly(
        string $onboardingEndpoint,
        array $onboardingPayload,
        string $documentsEndpoint,
        string $statusEndpoint,
        string $downloadPathPrefix,
        string $phone,
    ): void {
        $owner = $this->actingUser($phone);

        $this->postJson($onboardingEndpoint, $onboardingPayload)->assertCreated();

        $this->postJson($documentsEndpoint, [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cni.pdf', 100),
        ])->assertCreated();

        $status = $this->getJson($statusEndpoint)
            ->assertOk()
            ->assertJsonCount(1, 'data.documents');

        $documentId = $status->json('data.documents.0.id');
        $url = $status->json('data.documents.0.url');
        $this->assertIsString($url);

        $this->get($url)->assertOk();
        $this->get($downloadPathPrefix.$documentId.'/download')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['phone' => '+22997000099']));
        $this->get($url)->assertForbidden();

        Sanctum::actingAs($owner);
        $this->get($url)->assertOk();
    }

    public function test_replacing_validated_client_document_historizes_the_old_one(): void
    {
        $this->assertValidDocumentReplacementIsHistory(
            '/api/v1/client/me/onboarding',
            ['full_name' => 'Awa Sossou'],
            '/api/v1/client/me/documents',
            '/api/v1/client/me/status',
            'client_documents',
            '+22997000080',
            '/api/v1/client/me/documents',
        );
    }

    public function test_replacing_validated_driver_document_historizes_the_old_one(): void
    {
        $this->assertValidDocumentReplacementIsHistory(
            '/api/v1/driver/me/onboarding',
            ['vehicle' => 'Moto Bajaj'],
            '/api/v1/driver/me/documents',
            '/api/v1/driver/me/status',
            'driver_documents',
            '+22997000081',
        );
    }

    public function test_replacing_validated_vendor_document_historizes_the_old_one(): void
    {
        $this->assertValidDocumentReplacementIsHistory(
            '/api/v1/vendors/me/onboarding',
            [
                'business_name' => 'Resto Chez Awa',
                'phone' => '97000082',
                'email' => 'documents@chezawa.bj',
            ],
            '/api/v1/vendors/me/documents',
            '/api/v1/vendors/me/status',
            'vendor_documents',
            '+22997000082',
            '/api/v1/vendors/me/documents',
        );
    }

    public function test_client_signed_document_url_is_private_to_its_owner(): void
    {
        $this->assertSignedDocumentIsOwnerOnly(
            '/api/v1/client/me/onboarding',
            ['full_name' => 'Awa Sossou'],
            '/api/v1/client/me/documents',
            '/api/v1/client/me/status',
            '/api/v1/client/me/documents/',
            '+22997000083',
        );
    }

    public function test_driver_signed_document_url_is_private_to_its_owner(): void
    {
        $this->assertSignedDocumentIsOwnerOnly(
            '/api/v1/driver/me/onboarding',
            ['vehicle' => 'Moto Bajaj'],
            '/api/v1/driver/me/documents',
            '/api/v1/driver/me/status',
            '/api/v1/driver/me/documents/',
            '+22997000084',
        );
    }

    public function test_vendor_signed_document_url_is_private_to_its_owner(): void
    {
        $this->assertSignedDocumentIsOwnerOnly(
            '/api/v1/vendors/me/onboarding',
            [
                'business_name' => 'Resto Chez Awa',
                'phone' => '97000085',
                'email' => 'signed@chezawa.bj',
            ],
            '/api/v1/vendors/me/documents',
            '/api/v1/vendors/me/status',
            '/api/v1/vendors/me/documents/',
            '+22997000085',
        );
    }
}
