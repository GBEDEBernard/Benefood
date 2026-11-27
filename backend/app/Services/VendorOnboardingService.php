<?php

namespace App\Services;

use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Enums\VendorStatus;
use App\Enums\VendorType;
use App\Exceptions\DomainException;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Support\GeoFields;
use App\Support\Phone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Onboarding vendeur, soumission de documents et récupération du statut (J46).
 */
class VendorOnboardingService
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly IdentityDocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $place  Lieu structuré de la boutique
     */
    public function onboard(User $user, array $data, ?array $place = null): Vendor
    {
        if ($user->vendor()->exists()) {
            throw new DomainException('vendor.already_onboarded', 'Un profil vendeur existe déjà pour ce compte.', 409);
        }

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => $data['business_name'],
            'legal_name' => $data['legal_name'] ?? null,
            'ifu' => $data['ifu'] ?? null,
            'description' => $data['description'] ?? null,
            'type' => $data['type'] ?? VendorType::Boutique->value,
            'phone' => Phone::normalize($data['phone']),
            'email' => mb_strtolower(trim((string) ($data['email'] ?? ''))),
            'city' => $data['city'] ?? $place['commune_nom'] ?? $place['departement_nom'] ?? null,
            'area' => $data['area'] ?? $place['arrondissement_nom'] ?? $place['quartier_nom'] ?? null,
            'address' => $data['address'] ?? $place['adresse_complement'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'pickup_latitude' => $data['pickup_latitude'] ?? null,
            'pickup_longitude' => $data['pickup_longitude'] ?? null,
            'country_id' => $data['country_id'] ?? null,
            'division_id' => $data['division_id'] ?? null,
            'locality_id' => $data['locality_id'] ?? null,
            'pickup_division_id' => $data['pickup_division_id'] ?? null,
            'pickup_locality_id' => $data['pickup_locality_id'] ?? null,
            'gps_accuracy_m' => $data['gps_accuracy_m'] ?? null,
            'pickup_gps_accuracy_m' => $data['pickup_gps_accuracy_m'] ?? null,
            'location_source' => $data['location_source'] ?? null,
            'coordinate_source' => $data['coordinate_source'] ?? null,
            'precision_m' => $data['precision_m'] ?? null,
            'pickup_coordinate_source' => $data['pickup_coordinate_source'] ?? null,
            'pickup_precision_m' => $data['pickup_precision_m'] ?? null,
            'pickup_needs_review' => $data['pickup_needs_review'] ?? false,
            'category_id' => $data['category_id'] ?? null,
            'status' => VendorStatus::Registered->value,
            ...($place === null ? [] : GeoFields::placeColumns($place)),
        ]);

        $this->recordHistory($vendor, null, VendorStatus::Registered, actorType: 'user', actorId: $user->id);

        $this->auth->assignRole($user, 'vendor', isActive: false);

        return $vendor->fresh();
    }

    /**
     * Met à jour les coordonnées et le lieu structuré de la boutique depuis
     * l'écran profil.
     *
     * @param  array<string, mixed>|null  $place
     */
    public function updateProfile(User $user, ?array $place): ?Vendor
    {
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return null;
        }

        $placeColumns = $place === null ? [] : GeoFields::placeColumns($place);
        $vendor->update(array_filter([
            'phone' => $user->phone,
            'city' => $place['commune_nom'] ?? $place['departement_nom'] ?? null,
            'area' => $place['arrondissement_nom'] ?? $place['quartier_nom'] ?? null,
            'address' => $place['adresse_complement'] ?? $user->adresse_texte ?? null,
            ...$placeColumns,
        ], fn ($value) => $value !== null));

        return $vendor->fresh();
    }

    public function submitDocument(
        Vendor $vendor,
        UploadedFile $file,
        string $documentType,
        User $actor,
    ): VendorDocument {
        $docTypeEnum = VendorDocumentType::tryFrom($documentType);

        if ($docTypeEnum === null) {
            throw new DomainException('vendor.invalid_document_type', "Le type « {$documentType} » n'est pas reconnu.", 422);
        }

        $document = $this->documents->store(
            $vendor,
            $file,
            $docTypeEnum->value,
            VendorDocumentStatus::class,
            $actor,
        );

        if ($vendor->status === VendorStatus::Registered->value) {
            $vendor->update(['status' => VendorStatus::PendingVerification->value]);
            $this->recordHistory($vendor, VendorStatus::Registered, VendorStatus::PendingVerification, actorType: 'user', actorId: $actor->id);
        }

        return $document;
    }

    public function getStatus(Vendor $vendor): array
    {
        $vendor->load([
            'documents',
            'hours',
            'country',
            'division',
            'locality',
            'pickupDivision',
            'pickupLocality',
        ]);

        $documents = $this->activeDocuments($vendor);

        return [
            'vendor' => [
                'id' => $vendor->id,
                'business_name' => $vendor->business_name,
                'legal_name' => $vendor->legal_name,
                'ifu' => $vendor->ifu,
                'description' => $vendor->description,
                'phone' => $vendor->phone,
                'email' => $vendor->email,
                'city' => $vendor->city,
                'area' => $vendor->area,
                'address' => $vendor->address,
                'latitude' => $vendor->latitude,
                'longitude' => $vendor->longitude,
                'pickup_latitude' => $vendor->pickup_latitude,
                'pickup_longitude' => $vendor->pickup_longitude,
                'geo' => GeoFields::payload($vendor),
                'pickup_geo' => GeoFields::payload($vendor, 'pickup_'),
                'place' => GeoFields::placePayload($vendor),
                'category_id' => $vendor->category_id,
                'logo_url' => $this->mediaUrl($vendor->logo_url),
                'cover_url' => $this->mediaUrl($vendor->cover_url),
                'status' => $vendor->status,
                'approved_at' => $vendor->approved_at?->toIso8601String(),
                'closed_at' => $vendor->closed_at?->toIso8601String(),
                'is_open' => $vendor->isOpenNow(),
                'hours' => $vendor->hours->sortBy('day_of_week')->map(fn ($hour) => [
                    'day_of_week' => $hour->day_of_week,
                    'opens_at' => $hour->opens_at ? substr($hour->opens_at, 0, 5) : null,
                    'closes_at' => $hour->closes_at ? substr($hour->closes_at, 0, 5) : null,
                    'is_closed' => (bool) $hour->is_closed,
                ])->values(),
            ],
            'documents' => $documents
                ->sortBy('created_at')
                ->map(fn (VendorDocument $document) => $this->documentPayload($document))
                ->values(),
            'progress' => $this->progress($vendor),
        ];
    }

    /**
     * Progression du dossier (J21 §4.4) :
     * Inscription → Informations légales → Documents soumis → Vérification
     * → Dossier validé → Boutique activée.
     *
     * @return array<int, array{key: string, label: string, done: bool}>
     */
    public function progress(Vendor $vendor): array
    {
        $vendor->loadMissing('documents');

        $status = VendorStatus::tryFrom($vendor->status);
        $documents = $this->activeDocuments($vendor);
        $reviewed = $documents->contains(fn (VendorDocument $document) => $document->status !== VendorDocumentStatus::Submitted->value);
        $validated = $vendor->approved_at !== null || in_array($status, [VendorStatus::Verified, VendorStatus::Active, VendorStatus::Suspended, VendorStatus::Closed], true);

        $steps = [
            ['key' => 'registration', 'label' => 'Inscription', 'done' => true],
            ['key' => 'legal_information', 'label' => 'Informations légales', 'done' => $vendor->business_name !== null && $vendor->phone !== null],
            ['key' => 'documents_submitted', 'label' => 'Documents soumis', 'done' => $documents->isNotEmpty()],
            ['key' => 'verification', 'label' => 'Vérification', 'done' => $reviewed],
            ['key' => 'validated', 'label' => 'Dossier validé', 'done' => $validated],
            ['key' => 'shop_activated', 'label' => 'Boutique activée', 'done' => $status === VendorStatus::Active],
        ];

        return $steps;
    }

    /**
     * Détail d'un document du dossier vendeur (J21 §4) : métadonnées de
     * vérification et URL temporaire signée pour la consultation (les
     * fichiers sont stockés sur le disque privé).
     *
     * @return array<string, mixed>
     */
    public function documentPayload(VendorDocument $document): array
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
                'api.v1.vendors.me.documents.download',
                now()->addMinutes(30),
                ['document' => $document->id],
            ),
        ];
    }

    /**
     * @return Collection<int, VendorDocument>
     */
    public function activeDocuments(Vendor $vendor): Collection
    {
        return $vendor->documents
            ->reject(fn (VendorDocument $document): bool => $document->status === VendorDocumentStatus::Superseded->value)
            ->values();
    }

    /**
     * Normalise un chemin de média en URL publique (chemins relatifs legacy
     * compris, URL absolues renvoyées telles quelles).
     */
    private function mediaUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return Storage::disk('public')->url($path);
    }

    public function recordHistory(
        Vendor $vendor,
        ?VendorStatus $from,
        VendorStatus $to,
        ?string $reason = null,
        ?string $actorType = null,
        ?string $actorId = null,
    ): void {
        $vendor->statusHistory()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'reason' => $reason,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
        ]);

        if ($to === VendorStatus::Active && $vendor->approved_at === null) {
            $vendor->update(['approved_at' => now()]);
        }
        if ($to === VendorStatus::Closed && $vendor->closed_at === null) {
            $vendor->update(['closed_at' => now()]);
        }
    }
}
