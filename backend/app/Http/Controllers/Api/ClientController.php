<?php

namespace App\Http\Controllers\Api;

use App\Enums\ClientDocumentType;
use App\Http\Controllers\Controller;
use App\Models\ClientDocument;
use App\Models\ClientProfile;
use App\Services\ClientOnboardingService;
use App\Services\IdentityDocumentService;
use App\Support\Api;
use App\Support\GeoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Onboarding du compte client (J19) : coordonnées + documents.
 */
class ClientController extends Controller
{
    public function __construct(private readonly ClientOnboardingService $clientService) {}

    public function onboarding(Request $request): JsonResponse
    {
        $this->authorize('create', ClientProfile::class);

        $data = $request->validate(array_merge([
            'full_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ], array_merge(GeoFields::rules(), GeoFields::placeRules())));

        $user = $request->user();
        $place = isset($data['place'])
            ? GeoFields::normalizePlace($data['place'])
            : null;
        $geoInput = $place === null
            ? $data
            : array_merge($data, GeoFields::placeGeoInput($place));
        $geo = GeoFields::resolve($geoInput, ['current' => $user]);
        unset($data['country_code']);

        $profile = $this->clientService->onboard($user, $data, $place);

        if ($geo !== []) {
            if (in_array($geo['location_source'] ?? null, ['gps', 'map'], true)
                && array_key_exists('latitude', $data)
                && ! array_key_exists('location_recorded_at', $geo)) {
                $geo['location_recorded_at'] = now();
            }
            $user->update($geo);
        }

        return Api::created([
            'id' => $profile->id,
            'status' => $profile->status,
            'geo' => GeoFields::payload($user->fresh()->loadMissing(['country', 'division', 'locality'])),
            'place' => $place ?? GeoFields::placePayload($profile),
        ]);
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', ClientDocumentType::values())],
        ]);
        $request->validate([
            'document' => IdentityDocumentService::fileRules('client', (string) $data['type']),
        ]);

        $profile = $request->user()->clientProfile()->first();

        if ($profile === null) {
            return Api::error(
                'Veuillez d\'abord compléter votre inscription client.',
                'client.not_onboarded',
                409,
            );
        }

        $this->authorize('manageDocuments', $profile);

        $document = $this->clientService->submitDocument($profile, $request->file('document'), $data['type']);

        return Api::created([
            'id' => $document->id,
            'type' => $document->type,
            'status' => $document->status,
        ]);
    }

    public function documents(Request $request): JsonResponse
    {
        $profile = $request->user()->clientProfile()->first();

        if ($profile === null) {
            return Api::error('Aucun profil client associé à ce compte.', 'client.not_onboarded', 404);
        }

        $this->authorize('view', $profile);

        return Api::ok(
            $this->clientService->getDocuments($profile)
                ->map(fn (ClientDocument $document) => $this->clientService->documentPayload($document))
                ->values(),
        );
    }

    public function status(Request $request): JsonResponse
    {
        $profile = $request->user()->clientProfile()->with('documents')->first();

        if ($profile === null) {
            return Api::error('Aucun profil client associé à ce compte.', 'client.not_onboarded', 404);
        }

        $this->authorize('view', $profile);

        return Api::ok($this->clientService->getStatus($profile));
    }

    /**
     * Consultation d'une pièce via URL signée : le fichier reste sur le disque
     * privé et l'accès est réservé au propriétaire du dossier.
     */
    public function downloadDocument(Request $request, ClientDocument $document)
    {
        $profile = $document->clientProfile;

        if ($profile === null || $request->user()->id !== $profile->user_id) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        if (! Storage::disk('private')->exists($document->file_path)) {
            return Api::error('Document introuvable.', 'not_found', 404);
        }

        return Storage::disk('private')->response($document->file_path);
    }
}
