<?php

namespace App\Services;

use App\Enums\DriverDocumentStatus;
use App\Enums\DriverDocumentType;
use App\Enums\DriverStatus;
use App\Enums\DriverType;
use App\Enums\UserStatus;
use App\Exceptions\DomainException;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\User;
use App\Support\GeoFields;
use App\Support\Phone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Onboarding livreur indépendant (J47), compte interne (J48) et récupération de statut.
 */
class DriverOnboardingService
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly IdentityDocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $place  Zone de couverture structurée
     */
    public function candidacy(User $user, array $data, ?array $place = null): DriverProfile
    {
        if ($user->driverProfile()->exists()) {
            throw new DomainException('driver.already_onboarded', 'Un profil livreur existe déjà pour ce compte.', 409);
        }

        $profile = DriverProfile::create([
            'user_id' => $user->id,
            'type' => DriverType::Independent->value,
            'status' => DriverStatus::Candidate->value,
            'vehicle' => $data['vehicle'] ?? null,
            'city' => $data['city'] ?? $place['commune_nom'] ?? $place['departement_nom'] ?? null,
            'area' => $data['area'] ?? $place['arrondissement_nom'] ?? $place['quartier_nom'] ?? null,
            ...($place === null ? [] : GeoFields::placeColumns($place)),
        ]);

        $this->recordHistory($profile, null, DriverStatus::Candidate, actorType: 'user', actorId: $user->id);

        $this->auth->assignRole($user, 'driver-independent', isActive: false);

        return $profile->fresh();
    }

    /**
     * Met à jour la zone de couverture depuis l'écran profil.
     *
     * @param  array<string, mixed>|null  $place
     */
    public function updateProfile(User $user, ?array $place): ?DriverProfile
    {
        $profile = $user->driverProfile()->first();

        if ($profile === null || $place === null) {
            return $profile;
        }

        $profile->update(array_filter([
            'city' => $place['commune_nom'] ?? $place['departement_nom'] ?? null,
            'area' => $place['arrondissement_nom'] ?? $place['quartier_nom'] ?? null,
            ...GeoFields::placeColumns($place),
        ], fn ($value) => $value !== null));

        return $profile->fresh();
    }

    public function submitDocument(DriverProfile $profile, UploadedFile $file, string $documentType, User $actor): DriverDocument
    {
        $docTypeEnum = DriverDocumentType::tryFrom($documentType);

        if ($docTypeEnum === null) {
            throw new DomainException('driver.invalid_document_type', "Le type « {$documentType} » n'est pas reconnu.", 422);
        }

        $document = $this->documents->store(
            $profile,
            $file,
            $docTypeEnum->value,
            DriverDocumentStatus::class,
            $actor,
        );

        if ($profile->status === DriverStatus::Candidate->value) {
            $profile->update(['status' => DriverStatus::PendingValidation->value]);
            $this->recordHistory($profile, DriverStatus::Candidate, DriverStatus::PendingValidation, actorType: 'user', actorId: $actor->id);
        }

        return $document;
    }

    public function createInternal(User $creator, array $data): array
    {
        $phone = Phone::normalize($data['phone']);
        $email = mb_strtolower(trim((string) $data['email']));

        if (User::where('phone', $phone)->exists()) {
            throw new DomainException('driver.phone_taken', 'Ce numéro de téléphone est déjà utilisé.', 409);
        }

        if (User::where('email', $email)->exists()) {
            throw new DomainException('driver.email_taken', 'Cet email est déjà utilisé.', 409);
        }

        $password = $data['password'] ?? Str::random(12);

        $user = User::create([
            'name' => $data['name'],
            'phone' => $phone,
            'email' => $email,
            'password' => $password,
            'status' => UserStatus::Active->value,
        ]);

        $profile = DriverProfile::create([
            'user_id' => $user->id,
            'type' => DriverType::Beninfood->value,
            'status' => DriverStatus::Validated->value,
            'vehicle' => $data['vehicle'] ?? null,
        ]);

        $this->recordHistory($profile, null, DriverStatus::Validated, actorType: 'internal', actorId: $creator->id);

        $this->auth->assignRole($user, 'driver-beninfood', isActive: false);

        return [
            'profile' => $profile->fresh(),
            'initial_password' => $password,
        ];
    }

    public function getStatus(DriverProfile $profile): array
    {
        $profile->load(['documents', 'user.country', 'user.division', 'user.locality']);

        return [
            'profile' => [
                'id' => $profile->id,
                'user_id' => $profile->user_id,
                'type' => $profile->type,
                'status' => $profile->status,
                'vehicle' => $profile->vehicle,
                'city' => $profile->city,
                'area' => $profile->area,
                'available' => $profile->available,
                'rating' => $profile->rating,
                'geo' => $profile->user === null ? null : GeoFields::payload($profile->user),
                'place' => GeoFields::placePayload($profile),
                'created_at' => $profile->created_at?->toIso8601String(),
            ],
            'documents' => $this->activeDocuments($profile)
                ->sortBy('created_at')
                ->map(fn (DriverDocument $document) => $this->documentPayload($document))
                ->values(),
        ];
    }

    /**
     * Métadonnées de vérification et lien temporaire pour consulter le fichier privé.
     *
     * @return array<string, mixed>
     */
    public function documentPayload(DriverDocument $document): array
    {
        return [
            'id' => $document->id,
            'type' => $document->type,
            'status' => $document->status,
            'reason' => $document->reason,
            'replaces_document_id' => $document->replaces_document_id,
            'file_name' => basename($document->file_path),
            'created_at' => $document->created_at?->toIso8601String(),
            'reviewed_at' => $document->reviewed_at?->toIso8601String(),
            'url' => URL::temporarySignedRoute(
                'api.v1.driver.me.documents.download',
                now()->addMinutes(30),
                ['document' => $document->id],
            ),
        ];
    }

    /**
     * @return Collection<int, DriverDocument>
     */
    private function activeDocuments(DriverProfile $profile): Collection
    {
        return $profile->documents
            ->reject(fn (DriverDocument $document): bool => $document->status === DriverDocumentStatus::Superseded->value)
            ->values();
    }

    public function recordHistory(
        DriverProfile $profile,
        ?DriverStatus $from,
        DriverStatus $to,
        ?string $reason = null,
        ?string $actorType = null,
        ?string $actorId = null,
    ): void {
        $profile->statusHistory()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'reason' => $reason,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
        ]);

        if ($to === DriverStatus::Active && $profile->available === false) {
            $profile->update(['available' => false]);
        }
    }
}
