<?php

namespace App\Services;

use App\Enums\ClientDocumentStatus;
use App\Enums\ClientDocumentType;
use App\Enums\ClientStatus;
use App\Exceptions\DomainException;
use App\Models\ClientDocument;
use App\Models\ClientProfile;
use App\Models\User;
use App\Support\GeoFields;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * Onboarding du compte client (J19) : coordonnées + pièces justificatives
 * (carte CIP/biométrique, justificatif de domicile) avant la première commande.
 */
class ClientOnboardingService
{
    /**
     * Types de documents exigés pour activer le compte client.
     *
     * @var array<int, string>
     */
    public const REQUIRED_DOCUMENTS = [
        ClientDocumentType::IdCard->value,
        ClientDocumentType::ProofOfAddress->value,
    ];

    public function __construct(private readonly IdentityDocumentService $documents) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $place  Lieu structuré déjà normalisé
     */
    public function onboard(User $user, array $data, ?array $place = null): ClientProfile
    {
        $profile = $user->clientProfile()->first();
        $placeColumns = $place === null ? [] : GeoFields::placeColumns($place);

        if ($profile === null) {
            $profile = ClientProfile::create([
                'user_id' => $user->id,
                'status' => ClientStatus::Pending->value,
                'full_name' => $data['full_name'] ?? $user->name,
                'phone' => $data['phone'] ?? $user->phone,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'area' => $data['area'] ?? null,
                ...$placeColumns,
            ]);
        } else {
            $profile->update(array_filter([
                'full_name' => $data['full_name'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'area' => $data['area'] ?? null,
                ...$placeColumns,
            ], fn ($value) => $value !== null));
        }

        return $this->syncActivation($profile->fresh());
    }

    /**
     * Met à jour les coordonnées et le lieu structurés depuis l'écran profil.
     * Le profil n'est créé que par l'onboarding : ici on ne touche qu'un
     * dossier existant.
     *
     * @param  array<string, mixed>|null  $place
     */
    public function updateProfile(User $user, ?array $place): ?ClientProfile
    {
        $profile = $user->clientProfile()->first();

        if ($profile === null) {
            return null;
        }

        $placeColumns = $place === null ? [] : GeoFields::placeColumns($place);
        $profile->update(array_filter([
            'full_name' => $user->name,
            'phone' => $user->phone,
            'address' => $user->adresse_texte,
            'city' => $place['commune_nom'] ?? $place['departement_nom'] ?? null,
            'area' => $place['arrondissement_nom'] ?? $place['quartier_nom'] ?? null,
            ...$placeColumns,
        ], fn ($value) => $value !== null));

        return $profile->fresh();
    }

    public function submitDocument(ClientProfile $profile, UploadedFile $file, string $documentType): ClientDocument
    {
        $docType = ClientDocumentType::tryFrom($documentType);

        if ($docType === null) {
            throw new DomainException('client.invalid_document_type', "Le type « {$documentType} » n'est pas reconnu.", 422);
        }

        $document = $this->documents->store(
            $profile,
            $file,
            $docType->value,
            ClientDocumentStatus::class,
            $profile->user,
        );

        $this->syncActivation($profile->fresh());

        return $document;
    }

    /**
     * Active le compte client dès que tous les documents requis sont transmis.
     * Les pièces historisées ne comptent pas : un renvoi remet le dossier en
     * attente tant que la nouvelle pièce n'est pas vérifiée.
     */
    private function syncActivation(ClientProfile $profile): ClientProfile
    {
        $submitted = $this->activeDocuments($profile)->pluck('type')->all();
        $complete = empty(array_diff(self::REQUIRED_DOCUMENTS, $submitted));

        if ($complete && $profile->status === ClientStatus::Pending->value) {
            $profile->update(['status' => ClientStatus::Active->value]);
            $profile = $profile->fresh();
        }

        return $profile;
    }

    public function getStatus(ClientProfile $profile): array
    {
        $profile->load(['documents', 'user.country', 'user.division', 'user.locality']);

        $documents = $this->activeDocuments($profile);

        return [
            'profile' => [
                'id' => $profile->id,
                'user_id' => $profile->user_id,
                'status' => $profile->status,
                'full_name' => $profile->full_name,
                'phone' => $profile->phone,
                'address' => $profile->address,
                'city' => $profile->city,
                'area' => $profile->area,
                'geo' => $profile->user === null ? null : GeoFields::payload($profile->user),
                'place' => GeoFields::placePayload($profile),
                'created_at' => $profile->created_at?->toIso8601String(),
            ],
            'documents' => $documents->map(fn (ClientDocument $document) => $this->documentPayload($document))->values(),
            'required' => self::REQUIRED_DOCUMENTS,
            'completed' => empty(array_diff(self::REQUIRED_DOCUMENTS, $documents->pluck('type')->all())),
        ];
    }

    /**
     * @return Collection<int, ClientDocument>
     */
    public function getDocuments(ClientProfile $profile): Collection
    {
        $profile->loadMissing('documents');

        return $this->activeDocuments($profile)
            ->sortBy('created_at')
            ->values();
    }

    /**
     * Détail d'une pièce client, avec URL signée de consultation.
     *
     * @return array<string, mixed>
     */
    public function documentPayload(ClientDocument $document): array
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
                'api.v1.client.me.documents.download',
                now()->addMinutes(30),
                ['document' => $document->id],
            ),
        ];
    }

    /**
     * Les pièces remplacées restent en base pour l'historique mais ne sont
     * plus affichées ni comptées comme actives.
     *
     * @return Collection<int, ClientDocument>
     */
    private function activeDocuments(ClientProfile $profile): Collection
    {
        return $profile->documents
            ->reject(fn (ClientDocument $document): bool => $document->status === ClientDocumentStatus::Superseded->value)
            ->values();
    }
}
