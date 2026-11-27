<?php

namespace App\Http\Controllers\Api;

use App\Enums\DriverDocumentType;
use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\User;
use App\Services\DriverOnboardingService;
use App\Services\IdentityDocumentService;
use App\Support\Api;
use App\Support\GeoFields;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DriverController extends Controller
{
    public function __construct(private readonly DriverOnboardingService $driverService) {}

    public function onboarding(Request $request): JsonResponse
    {
        $this->authorize('create', DriverProfile::class);

        $data = $request->validate(array_merge([
            'vehicle' => ['sometimes', 'nullable', 'string', 'max:255'],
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

        $profile = $this->driverService->candidacy($user, $data, $place);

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
            'type' => $profile->type,
            'status' => $profile->status,
            'geo' => GeoFields::payload($user->fresh()->loadMissing(['country', 'division', 'locality'])),
            'place' => $place ?? GeoFields::placePayload($profile),
        ]);
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', DriverDocumentType::values())],
        ]);
        $request->validate([
            'document' => IdentityDocumentService::fileRules('driver', (string) $data['type']),
        ]);

        $user = $request->user();
        $profile = $user->driverProfile()->first();

        if ($profile === null) {
            return Api::error(
                'Veuillez d\'abord compléter votre inscription livreur.',
                'driver.not_onboarded',
                409,
            );
        }

        $this->authorize('manageDocuments', $profile);

        $document = $this->driverService->submitDocument($profile, $request->file('document'), $data['type'], $user);

        return Api::created([
            'id' => $document->id,
            'type' => $document->type,
            'status' => $document->status,
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $profile = $request->user()->driverProfile()->with('documents')->first();

        if ($profile === null) {
            return Api::error('Aucun profil livreur associé à ce compte.', 'driver.not_onboarded', 404);
        }

        $this->authorize('view', $profile);

        return Api::ok($this->driverService->getStatus($profile));
    }

    /**
     * Consultation d'une pièce via URL signée : fichier privé et propriétaire
     * du dossier uniquement.
     */
    public function downloadDocument(Request $request, DriverDocument $document)
    {
        $profile = $document->driverProfile;

        if ($profile === null || $request->user()->id !== $profile->user_id) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        if (! Storage::disk('private')->exists($document->file_path)) {
            return Api::error('Document introuvable.', 'not_found', 404);
        }

        return Storage::disk('private')->response($document->file_path);
    }

    /**
     * POST /admin/drivers — création de compte livreur interne Béninfood (J48).
     * Réservé aux profils porteuse / admin-technique (AdminPolicy).
     */
    public function createInternal(Request $request): JsonResponse
    {
        $this->authorize('manage', User::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^(?:\+?229|00229|0)?0?1?[0-9]{8}$/'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['sometimes', 'nullable', 'string', 'min:8'],
            'vehicle' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $data['phone'] = Phone::normalize($data['phone']);
        $data['email'] = mb_strtolower(trim((string) $data['email']));
        $result = $this->driverService->createInternal($request->user(), $data);

        return Api::created([
            'profile' => [
                'id' => $result['profile']->id,
                'type' => $result['profile']->type,
                'status' => $result['profile']->status,
                'user_id' => $result['profile']->user_id,
            ],
            'initial_password' => $result['initial_password'],
        ]);
    }
}
