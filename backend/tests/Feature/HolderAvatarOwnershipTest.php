<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HolderAvatarOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('private');
        Storage::fake('public');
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
    private function assertHolderPhotoFeedsAvatar(
        string $onboardingEndpoint,
        array $onboardingPayload,
        string $documentsEndpoint,
        string $holderType,
        string $phone,
    ): void {
        $user = $this->actingUser($phone);

        $this->postJson($onboardingEndpoint, $onboardingPayload)->assertCreated();

        $this->postJson($documentsEndpoint, [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cni.pdf', 100),
        ])->assertCreated();

        $this->assertNull($user->fresh()->avatar_path);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.avatar_url', null);

        $this->postJson($documentsEndpoint, [
            'type' => $holderType,
            'document' => UploadedFile::fake()->image('portrait.jpg', 120, 120),
        ])->assertCreated();

        $avatarPath = $user->fresh()->avatar_path;
        $this->assertNotNull($avatarPath);
        Storage::disk('public')->assertExists($avatarPath);
        $this->assertCount(1, Storage::disk('public')->allFiles('avatars'));

        // La pièce est traitée par le service avec une autre instance du User :
        // on rafraîchit la session Sanctum comme le ferait une vraie requête.
        Sanctum::actingAs($user->fresh());

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', Storage::disk('public')->url($avatarPath))
            ->assertJsonPath('data.avatar_is_custom', false);

        $this->postJson($documentsEndpoint, [
            'type' => 'id_card',
            'document' => UploadedFile::fake()->create('cni-suite.pdf', 100),
        ])->assertCreated();

        $this->assertSame($avatarPath, $user->fresh()->avatar_path);
        Storage::disk('public')->assertExists($avatarPath);
    }

    public function test_client_selfie_feeds_avatar_but_id_card_does_not(): void
    {
        $this->assertHolderPhotoFeedsAvatar(
            '/api/v1/client/me/onboarding',
            ['full_name' => 'Awa Sossou'],
            '/api/v1/client/me/documents',
            'selfie',
            '+22997000070',
        );
    }

    public function test_driver_holder_photo_feeds_avatar_but_id_card_does_not(): void
    {
        $this->assertHolderPhotoFeedsAvatar(
            '/api/v1/driver/me/onboarding',
            ['vehicle' => 'Moto Bajaj'],
            '/api/v1/driver/me/documents',
            'photo',
            '+22997000071',
        );
    }

    public function test_vendor_holder_photo_feeds_avatar_but_id_card_does_not(): void
    {
        $this->assertHolderPhotoFeedsAvatar(
            '/api/v1/vendors/me/onboarding',
            [
                'business_name' => 'Resto Chez Awa',
                'phone' => '97000072',
                'email' => 'avatar@chezawa.bj',
            ],
            '/api/v1/vendors/me/documents',
            'holder_photo',
            '+22997000072',
        );
    }

    public function test_manual_avatar_is_not_replaced_by_a_new_holder_photo(): void
    {
        $user = $this->actingUser('+22997000073');

        $this->postJson('/api/v1/client/me/onboarding')->assertCreated();

        $this->postJson('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar-choisi.jpg', 120, 120),
        ])->assertOk()
            ->assertJsonPath('data.avatar_is_custom', true);

        $customPath = $user->fresh()->avatar_path;
        $this->assertNotNull($customPath);
        Storage::disk('public')->assertExists($customPath);

        $this->postJson('/api/v1/client/me/documents', [
            'type' => 'selfie',
            'document' => UploadedFile::fake()->image('selfie.jpg', 120, 120),
        ])->assertCreated();

        $this->assertSame($customPath, $user->fresh()->avatar_path);
        $this->assertTrue((bool) $user->fresh()->avatar_is_custom);
        $this->assertCount(1, Storage::disk('public')->allFiles('avatars'));

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', Storage::disk('public')->url($customPath))
            ->assertJsonPath('data.avatar_is_custom', true);
    }
}
