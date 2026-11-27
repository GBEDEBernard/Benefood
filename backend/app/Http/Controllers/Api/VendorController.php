<?php

namespace App\Http\Controllers\Api;

use App\Enums\VendorDocumentType;
use App\Enums\VendorStatus;
use App\Enums\VendorType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ComplaintResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\VendorResource;
use App\Models\Order;
use App\Models\Review;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\ComplaintService;
use App\Services\IdentityDocumentService;
use App\Services\VendorActivityService;
use App\Services\VendorOnboardingService;
use App\Support\Api;
use App\Support\Geo;
use App\Support\GeoFields;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;

class VendorController extends Controller
{
    public function __construct(
        private readonly VendorOnboardingService $vendorService,
        private readonly VendorActivityService $activityService,
        private readonly ComplaintService $complaints,
    ) {}

    public function onboarding(Request $request): JsonResponse
    {
        $this->authorize('create', Vendor::class);

        $data = $request->validate(array_merge([
            'business_name' => ['required', 'string', 'max:255'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ifu' => ['sometimes', 'nullable', 'string', 'max:30'],
            'description' => ['sometimes', 'nullable', 'string'],
            'type' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', VendorType::values())],
            'phone' => ['required', 'string', 'regex:/^(?:\+?229|00229|0)?0?1?[0-9]{8}$/'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'address' => ['sometimes', 'nullable', 'string'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'pickup_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'category_id' => ['sometimes', 'nullable', 'uuid', 'exists:categories,id'],
        ], GeoFields::rules(), GeoFields::pickupRules(), GeoFields::placeRules()));

        $place = isset($data['place'])
            ? GeoFields::normalizePlace($data['place'])
            : null;
        if ($place !== null) {
            $data = array_merge($data, GeoFields::placeGeoInput($place));
            unset($data['place']);
        }

        $data = $this->withResolvedGeo($data, $request->user());
        $data['phone'] = Phone::normalize($data['phone']);
        $data['email'] = mb_strtolower(trim((string) $data['email']));
        $vendor = $this->vendorService->onboard($request->user(), $data, $place);

        return Api::created(new VendorResource($vendor));
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', VendorDocumentType::values())],
        ]);
        $request->validate([
            'document' => IdentityDocumentService::fileRules('vendor', (string) $data['type']),
        ]);

        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error(
                'Veuillez d\'abord compléter votre inscription vendeur.',
                'vendor.not_onboarded',
                409,
            );
        }

        $this->authorize('manageDocuments', $vendor);

        $document = $this->vendorService->submitDocument($vendor, $request->file('document'), $data['type'], $user);

        return Api::created([
            'id' => $document->id,
            'type' => $document->type,
            'status' => $document->status,
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor()->with('documents')->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        $this->authorize('view', $vendor);

        return Api::ok($this->vendorService->getStatus($vendor));
    }

    /**
     * Liste des documents du dossier vendeur (J21 §4.2/4.3) avec métadonnées
     * de vérification et URL signée de consultation.
     */
    public function documents(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor()->with('documents')->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        $this->authorize('view', $vendor);

        return Api::ok(
            $this->vendorService->activeDocuments($vendor)
                ->sortBy('created_at')
                ->map(fn (VendorDocument $document) => $this->vendorService->documentPayload($document))
                ->values(),
        );
    }

    /**
     * Téléchargement/consultation d'un document via URL temporaire signée.
     * Le fichier reste sur le disque privé, jamais exposé publiquement.
     */
    public function downloadDocument(Request $request, VendorDocument $document)
    {
        $vendor = $document->vendor;

        if ($vendor === null || $request->user()->id !== $vendor->user_id) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        if (! Storage::disk('private')->exists($document->file_path)) {
            return Api::error('Document introuvable.', 'not_found', 404);
        }

        return Storage::disk('private')->response($document->file_path);
    }

    /**
     * Historique des activités du vendeur (J21 §10).
     */
    public function activity(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        $this->authorize('view', $vendor);

        $limit = (int) $request->query('limit', 100);
        $limit = min(max($limit, 1), 200);

        return Api::ok($this->activityService->forVendor($vendor, $limit));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if ($user->id !== $vendor->user_id || ! $user->hasPermission('vendor.profile.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        $data = $request->validate(array_merge([
            'business_name' => ['sometimes', 'string', 'max:255'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ifu' => ['sometimes', 'nullable', 'string', 'max:30'],
            'description' => ['sometimes', 'nullable', 'string'],
            'type' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', VendorType::values())],
            'phone' => ['sometimes', 'string', 'regex:/^(?:\+?229|00229|0)?0?1?[0-9]{8}$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'address' => ['sometimes', 'nullable', 'string'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'pickup_address' => ['sometimes', 'nullable', 'string'],
            'pickup_landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pickup_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'delivery_instructions' => ['sometimes', 'nullable', 'string'],
            'category_id' => ['sometimes', 'nullable', 'uuid', 'exists:categories,id'],
            'logo_url' => ['sometimes', 'nullable', 'string'],
            'cover_url' => ['sometimes', 'nullable', 'string'],
            'logo' => ['sometimes', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'cover' => ['sometimes', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'closed_at' => ['sometimes', 'nullable', 'date'],
            'closed_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hours' => ['sometimes', 'array'],
            'hours.*.day_of_week' => ['required_with:hours', 'integer', 'between:0,6'],
            'hours.*.opens_at' => ['nullable', 'date_format:H:i'],
            'hours.*.closes_at' => ['nullable', 'date_format:H:i'],
            'hours.*.is_closed' => ['boolean'],
        ], GeoFields::rules(), GeoFields::pickupRules(), GeoFields::placeRules()));

        $place = isset($data['place'])
            ? GeoFields::normalizePlace($data['place'])
            : null;
        if ($place !== null) {
            $data = array_merge($data, GeoFields::placeColumns($place), GeoFields::placeGeoInput($place));
            unset($data['place']);
        }

        $data = $this->withResolvedGeo($data, $vendor);

        // Handle image uploads
        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->storeAs("vendor-media/{$vendor->id}", 'logo_'.uniqid().'.'.$request->file('logo')->getClientOriginalExtension(), 'public');
            $data['logo_url'] = Storage::disk('public')->url($path);
        }

        if ($request->hasFile('cover')) {
            $path = $request->file('cover')->storeAs("vendor-media/{$vendor->id}", 'cover_'.uniqid().'.'.$request->file('cover')->getClientOriginalExtension(), 'public');
            $data['cover_url'] = Storage::disk('public')->url($path);
        }

        unset($data['logo'], $data['cover']);

        if (isset($data['phone'])) {
            $data['phone'] = Phone::normalize($data['phone']);
        }

        if (isset($data['email']) && $data['email'] !== null) {
            $data['email'] = mb_strtolower(trim((string) $data['email']));
        }

        // `closed_at` peut être null (réouverture) : traité hors de
        // array_filter qui écarte les valeurs nulles ci-dessous.
        $closedAtProvided = array_key_exists('closed_at', $data);
        $closedAt = $data['closed_at'] ?? null;
        $closedReasonProvided = array_key_exists('closed_reason', $data);
        $closedReason = $data['closed_reason'] ?? null;
        // `hours` est stocké dans la table `vendor_hours` (relation), pas dans
        // une colonne de `vendors` : il ne doit pas partir dans l'UPDATE.
        $hours = $data['hours'] ?? null;
        unset($data['closed_at'], $data['closed_reason'], $data['hours']);

        $clearableGeoFields = [
            'country_id', 'division_id', 'locality_id', 'pickup_division_id',
            'pickup_locality_id', 'gps_accuracy_m', 'pickup_gps_accuracy_m', 'location_source',
            'coordinate_source', 'precision_m',
            'pickup_coordinate_source', 'pickup_precision_m', 'pickup_needs_review',
            'place_department_id', 'place_commune_id', 'place_arrondissement_id', 'place_quartier_id',
        ];
        $vendor->update(array_filter(
            $data,
            fn ($value, string $key): bool => ($value !== null && $value !== []) || in_array($key, $clearableGeoFields, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($closedAtProvided) {
            // Réouverture : le motif de fermeture n'a plus lieu d'être.
            $vendor->update([
                'closed_at' => $closedAt,
                'closed_reason' => $closedAt === null ? null : ($closedReasonProvided ? $closedReason : $vendor->closed_reason),
            ]);
        } elseif ($closedReasonProvided && $vendor->closed_at !== null) {
            $vendor->update(['closed_reason' => $closedReason]);
        }

        if (is_array($hours)) {
            // replace existing hours with provided set
            $vendor->hours()->delete();

            foreach ($hours as $entry) {
                $vendor->hours()->create([
                    'day_of_week' => $entry['day_of_week'],
                    'opens_at' => $entry['opens_at'] ?? null,
                    'closes_at' => $entry['closes_at'] ?? null,
                    'is_closed' => $entry['is_closed'] ?? false,
                ]);
            }
        }

        return Api::ok(new VendorResource($vendor->fresh()));
    }

    public function listContacts(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        $this->authorize('view', $vendor);

        return Api::ok($vendor->contacts()->orderByDesc('is_primary')->get()->map(fn ($c) => [
            'id' => $c->id,
            'name' => $c->name,
            'role' => $c->role,
            'phone' => $c->phone,
            'email' => $c->email,
            'is_primary' => (bool) $c->is_primary,
        ])->values());
    }

    public function addContact(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if (! $user->hasPermission('vendor.profile.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        if (! empty($data['is_primary'])) {
            $vendor->contacts()->update(['is_primary' => false]);
        }

        $contact = $vendor->contacts()->create($data);

        return Api::created([
            'id' => $contact->id,
            'name' => $contact->name,
        ]);
    }

    public function removeContact(Request $request, $contactId): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if (! $user->hasPermission('vendor.profile.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        $contact = $vendor->contacts()->where('id', $contactId)->first();

        if ($contact === null) {
            return Api::error('Ressource introuvable.', 'not_found', 404);
        }

        $contact->delete();

        return Api::noContent();
    }

    public function listZones(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->with('zones')->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        $this->authorize('view', $vendor);

        return Api::ok($vendor->zones()->orderBy('name')->get()->map(fn ($z) => [
            'id' => $z->id,
            'name' => $z->name,
            'city' => $z->city,
        ])->values());
    }

    public function syncZones(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if (! $user->hasPermission('vendor.profile.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        $data = $request->validate([
            'zone_ids' => ['required', 'array'],
            'zone_ids.*' => ['uuid'],
        ]);

        $vendor->zones()->sync(array_values($data['zone_ids']));

        return Api::ok($vendor->zones()->orderBy('name')->get()->map(fn ($z) => [
            'id' => $z->id,
            'name' => $z->name,
            'city' => $z->city,
        ])->values());
    }

    public function detachZone(Request $request, $zoneId): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if (! $user->hasPermission('vendor.profile.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        $vendor->zones()->detach($zoneId);

        return Api::noContent();
    }

    /**
     * Préférences de la boutique : reversement, notifications, langue (J21 §3.6).
     */
    public function settings(Request $request): JsonResponse
    {
        $vendor = $this->vendorForSettings($request);

        if ($vendor instanceof JsonResponse) {
            return $vendor;
        }

        return Api::ok($this->settingsPayload($vendor));
    }

    /**
     * Met à jour les préférences de la boutique.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $vendor = $this->vendorForSettings($request);

        if ($vendor instanceof JsonResponse) {
            return $vendor;
        }

        $data = $request->validate([
            'auto_accept' => ['sometimes', 'boolean'],
            'payout_method' => ['sometimes', 'nullable', 'string', 'in:bank,mobile_money,cash'],
            'payout_details' => ['sometimes', 'nullable', 'string', 'max:191'],
            'notify_new_orders' => ['sometimes', 'boolean'],
            'notify_cancellations' => ['sometimes', 'boolean'],
            'notify_payments' => ['sometimes', 'boolean'],
            'locale' => ['sometimes', 'string', 'in:fr,en,fon'],
        ]);

        $settings = $vendor->settings()->firstOrCreate([]);
        $settings->update($data);

        return Api::ok($this->settingsPayload($vendor->fresh('settings')));
    }

    /**
     * Le vendeur signale un problème sur une de ses commandes (J21 §3.4).
     */
    public function reportIncident(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if ($order->vendor_id !== $vendor->id) {
            return Api::error('Commande introuvable.', 'not_found', 404);
        }

        $data = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:2000'],
            'type' => ['sometimes', 'string', 'in:product,delivery,payment,other'],
        ]);

        $complaint = $this->complaints->openForVendor($user, $order, $data);

        return Api::created(new ComplaintResource($complaint));
    }

    private function vendorForSettings(Request $request): Vendor|JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if ($user->id !== $vendor->user_id || ! $user->hasPermission('vendor.profile.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        return $vendor;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(Vendor $vendor): array
    {
        $settings = $vendor->settings()->firstOrCreate([]);
        $settings->refresh();

        return [
            'auto_accept' => (bool) $settings->auto_accept,
            'payout_method' => $settings->payout_method,
            'payout_details' => $settings->payout_details,
            'notify_new_orders' => (bool) $settings->notify_new_orders,
            'notify_cancellations' => (bool) $settings->notify_cancellations,
            'notify_payments' => (bool) $settings->notify_payments,
            'locale' => $settings->locale ?? 'fr',
        ];
    }

    /**
     * Boutiques en ligne à proximité d'un point GPS (cartographie client).
     *
     * Renvoie les vendeurs actifs disposant de coordonnées GPS, triés par
     * distance croissante. Paramètre optionnel `radius` (km) pour ne garder
     * que les boutiques dans le rayon demandé.
     */
    public function nearby(Request $request): JsonResponse
    {
        $latitude = Geo::coordinate($request->query('latitude'), -90, 90);
        $longitude = Geo::coordinate($request->query('longitude'), -180, 180);
        $radius = $request->filled('radius') ? (float) $request->query('radius') : null;
        if ($radius !== null && $radius <= 0) {
            $radius = null;
        }

        $vendors = Vendor::query()
            ->where('status', VendorStatus::Active->value)
            ->whereNull('closed_at')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->with(['country', 'division', 'locality', 'pickupDivision', 'pickupLocality'])
            ->get();

        foreach ([
            'commune_id' => 'place_commune_id',
            'arrondissement_id' => 'place_arrondissement_id',
            'quartier_id' => 'place_quartier_id',
        ] as $parameter => $column) {
            if ($request->filled($parameter)) {
                $vendors = $vendors->where($column, (int) $request->query($parameter));
            }
        }

        $items = $vendors->map(function (Vendor $vendor) use ($latitude, $longitude) {
            $distance = ($latitude !== null && $longitude !== null)
                ? Geo::haversineKm($latitude, $longitude, (float) $vendor->latitude, (float) $vendor->longitude)
                : null;

            return [
                'vendor' => $vendor,
                'distance_km' => $distance,
            ];
        });

        if ($latitude !== null && $longitude !== null) {
            $items = $items->sortBy(fn (array $item) => $item['distance_km'] ?? PHP_FLOAT_MAX)->values();
        }

        if ($radius !== null && $latitude !== null && $longitude !== null) {
            $items = $items->filter(fn (array $item) => $item['distance_km'] !== null && $item['distance_km'] <= $radius)->values();
        }

        $payload = $items->map(function (array $item) {
            /** @var Vendor $vendor */
            $vendor = $item['vendor'];

            return [
                'id' => $vendor->id,
                'business_name' => $vendor->business_name,
                'description' => $vendor->description,
                'type' => $vendor->type?->value,
                'logo_url' => $this->mediaUrl($vendor->logo_url),
                'cover_url' => $this->mediaUrl($vendor->cover_url),
                'city' => $vendor->city,
                'area' => $vendor->area,
                'address' => $vendor->address,
                'adresse_texte' => $vendor->adresse_texte ?? $vendor->address_text,
                'latitude' => $vendor->latitude,
                'longitude' => $vendor->longitude,
                'geo' => GeoFields::payload($vendor),
                'pickup_geo' => GeoFields::payload($vendor, 'pickup_'),
                'is_open' => $vendor->isOpenNow(),
                'distance_km' => $item['distance_km'] !== null ? round($item['distance_km'], 2) : null,
            ];
        })->values();

        return Api::ok($payload);
    }

    /**
     * Met à jour la position GPS et l'adresse textuelle d'une boutique.
     */
    public function updateLocation(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user?->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        $data = $request->validate(array_merge([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'pickup_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'adresse_texte' => ['sometimes', 'nullable', 'string'],
            'address_text' => ['sometimes', 'nullable', 'string'],
            'address' => ['sometimes', 'nullable', 'string'],
        ], GeoFields::rules(), GeoFields::pickupRules()));

        $data = $this->withResolvedGeo($data, $vendor);

        $adresseTexte = $data['adresse_texte'] ?? $data['address_text'] ?? $data['address'] ?? null;

        $vendor->update([
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'pickup_latitude' => array_key_exists('pickup_latitude', $data) ? $data['pickup_latitude'] : $vendor->pickup_latitude,
            'pickup_longitude' => array_key_exists('pickup_longitude', $data) ? $data['pickup_longitude'] : $vendor->pickup_longitude,
            'adresse_texte' => $adresseTexte,
            'address_text' => $adresseTexte,
            'address' => $adresseTexte ?? $vendor->address,
            'country_id' => array_key_exists('country_id', $data) ? $data['country_id'] : $vendor->country_id,
            'division_id' => array_key_exists('division_id', $data) ? $data['division_id'] : $vendor->division_id,
            'locality_id' => array_key_exists('locality_id', $data) ? $data['locality_id'] : $vendor->locality_id,
            'pickup_division_id' => array_key_exists('pickup_division_id', $data) ? $data['pickup_division_id'] : $vendor->pickup_division_id,
            'pickup_locality_id' => array_key_exists('pickup_locality_id', $data) ? $data['pickup_locality_id'] : $vendor->pickup_locality_id,
            'gps_accuracy_m' => array_key_exists('gps_accuracy_m', $data) ? $data['gps_accuracy_m'] : $vendor->gps_accuracy_m,
            'pickup_gps_accuracy_m' => array_key_exists('pickup_gps_accuracy_m', $data) ? $data['pickup_gps_accuracy_m'] : $vendor->pickup_gps_accuracy_m,
            'location_source' => array_key_exists('location_source', $data) ? $data['location_source'] : $vendor->location_source,
        ]);

        return Api::ok(new VendorResource($vendor->fresh()));
    }

    public function index(Request $request): JsonResponse
    {
        // Note moyenne et nombre d'avis : les avis sont rattachés aux commandes,
        // on agrège donc via orders.vendor_id (même logique que /home).
        $vendorRatings = Review::query()
            ->join('orders', 'orders.id', '=', 'reviews.order_id')
            ->select('orders.vendor_id')
            ->selectRaw('AVG(reviews.rating) as average_rating')
            ->selectRaw('COUNT(reviews.id) as reviews_count')
            ->groupBy('orders.vendor_id');

        $query = Vendor::query()
            ->with(['settings', 'hours', 'country', 'division', 'locality', 'pickupDivision', 'pickupLocality'])
            ->leftJoinSub($vendorRatings, 'vendor_ratings', fn ($join) => $join->on('vendors.id', '=', 'vendor_ratings.vendor_id'))
            ->select('vendors.*')
            ->addSelect([
                'vendor_ratings.average_rating as average_rating',
                'vendor_ratings.reviews_count as reviews_count',
            ])
            ->where('vendors.status', VendorStatus::Active->value)
            ->whereNull('vendors.closed_at');

        // Recherche « par km » : distance orthodromique calculée en SQL à partir
        // de la position transmise (GPS ou centre du quartier choisi).
        $latitude = Geo::coordinate($request->query('latitude'), -90, 90);
        $longitude = Geo::coordinate($request->query('longitude'), -180, 180);
        $hasLocation = $latitude !== null && $longitude !== null;

        $distanceSql = null;
        $distanceBindings = [];

        if ($hasLocation) {
            [$distanceSql, $distanceBindings] = Geo::distanceKm('vendors.latitude', 'vendors.longitude', $latitude, $longitude);
            $query->selectRaw("{$distanceSql} as distance_km", $distanceBindings);
        }

        $q = trim((string) $request->query('q'));
        if ($q !== '') {
            $query->where(function ($builder) use ($q) {
                $builder->where('vendors.business_name', 'like', "%{$q}%")
                    ->orWhere('vendors.description', 'like', "%{$q}%")
                    ->orWhere('vendors.city', 'like', "%{$q}%")
                    ->orWhere('vendors.area', 'like', "%{$q}%");
            });
        }

        if ($request->filled('city')) {
            $query->where('vendors.city', $request->query('city'));
        }

        if ($request->filled('area')) {
            $query->where('vendors.area', $request->query('area'));
        }

        foreach ([
            'commune_id' => 'place_commune_id',
            'arrondissement_id' => 'place_arrondissement_id',
            'quartier_id' => 'place_quartier_id',
        ] as $parameter => $column) {
            if ($request->filled($parameter)) {
                $query->where('vendors.'.$column, (int) $request->query($parameter));
            }
        }

        if ($request->filled('type')) {
            $query->where('vendors.type', $request->query('type'));
        }

        if ($request->filled('category_id')) {
            $query->whereHas('products', fn ($products) => $products->orderable()->where('category_id', $request->query('category_id')));
        }

        if ($hasLocation && $request->filled('radius_km')) {
            $radius = (float) $request->query('radius_km');
            if ($radius > 0) {
                $query->whereRaw("{$distanceSql} <= ?", [...$distanceBindings, $radius]);
            }
        }

        $perPage = (int) $request->query('per_page', config('beninfood.pagination.per_page'));
        $perPage = $perPage > 0 && $perPage <= config('beninfood.pagination.max_per_page') ? $perPage : config('beninfood.pagination.per_page');

        if ($hasLocation && $request->query('sort') === 'distance') {
            $query->orderByRaw("{$distanceSql} asc", $distanceBindings);
        } else {
            $query->orderBy('vendors.business_name');
        }

        if ($request->boolean('open')) {
            // Ouverture calculée (horaires du jour) : filtrage applicatif puis
            // pagination manuelle, la logique dépassant une simple clause SQL.
            $vendors = $query->get()
                ->filter(fn (Vendor $vendor) => $vendor->isOpenNow())
                ->values();

            $page = max(1, (int) $request->query('page', 1));
            $paginator = new LengthAwarePaginator(
                $vendors->forPage($page, $perPage)->values(),
                $vendors->count(),
                $perPage,
                $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath()],
            );
        } else {
            $paginator = $query->paginate($perPage);
        }

        $items = collect($paginator->items())
            ->map(fn (Vendor $vendor) => $this->vendorListPayload($vendor))
            ->values();

        return Api::ok($items, [
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Élément de liste boutique (recherche, filtre par type) avec note,
     * nombre d'avis et état d'ouverture calculés.
     *
     * @return array<string, mixed>
     */
    private function vendorListPayload(Vendor $vendor): array
    {
        $distance = $vendor->getAttribute('distance_km');

        return [
            'id' => $vendor->id,
            'business_name' => $vendor->business_name,
            'description' => $vendor->description,
            'type' => $vendor->type?->value,
            'logo_url' => $this->mediaUrl($vendor->logo_url),
            'cover_url' => $this->mediaUrl($vendor->cover_url),
            'city' => $vendor->city,
            'area' => $vendor->area,
            'address' => $vendor->address,
            'latitude' => $vendor->latitude,
            'longitude' => $vendor->longitude,
            'geo' => GeoFields::payload($vendor),
            'pickup_geo' => GeoFields::payload($vendor, 'pickup_'),
            'is_open' => $vendor->isOpenNow(),
            'rating' => $vendor->average_rating !== null ? round((float) $vendor->average_rating, 1) : null,
            'reviews_count' => (int) ($vendor->reviews_count ?? 0),
            'prep_minutes' => (int) ($vendor->settings?->max_preparation_minutes ?? 30),
            'distance_km' => $distance !== null ? round((float) $distance, 1) : null,
        ];
    }

    public function show(Request $request, Vendor $vendor): JsonResponse
    {
        if ($vendor->status !== VendorStatus::Active->value || $vendor->closed_at !== null) {
            return Api::error('Boutique introuvable.', 'not_found', 404);
        }

        $vendor->load([
            'settings',
            'hours',
            'country',
            'division',
            'locality',
            'pickupDivision',
            'pickupLocality',
            'products' => fn ($products) => $products
                ->orderable()
                ->with(['images', 'activePromotion'])
                ->withAvg('reviews as reviews_avg_rating', 'rating')
                ->withCount(['reviews', 'favorites'])
                ->orderBy('name'),
        ]);

        return Api::ok($this->shopPayload($vendor));
    }

    /**
     * Fiche boutique (J78) : informations, horaires et produits commandables.
     *
     * @return array<string, mixed>
     */
    private function shopPayload(Vendor $vendor): array
    {
        // Note moyenne et nombre d'avis : les avis sont rattachés aux commandes,
        // on agrège donc via orders.vendor_id (même logique que /home).
        $stats = Review::query()
            ->join('orders', 'orders.id', '=', 'reviews.order_id')
            ->where('orders.vendor_id', $vendor->id)
            ->selectRaw('AVG(reviews.rating) as average_rating')
            ->selectRaw('COUNT(reviews.id) as reviews_count')
            ->first();

        return [
            'id' => $vendor->id,
            'business_name' => $vendor->business_name,
            'description' => $vendor->description,
            'logo_url' => $this->mediaUrl($vendor->logo_url),
            'cover_url' => $this->mediaUrl($vendor->cover_url),
            'phone' => $vendor->phone,
            'city' => $vendor->city,
            'area' => $vendor->area,
            'address' => $vendor->address,
            'latitude' => $vendor->latitude,
            'longitude' => $vendor->longitude,
            'geo' => GeoFields::payload($vendor),
            'pickup_geo' => GeoFields::payload($vendor, 'pickup_'),
            'is_open' => $vendor->isOpenNow(),
            'rating' => $stats?->average_rating !== null ? round((float) $stats->average_rating, 1) : null,
            'reviews_count' => $stats !== null ? (int) $stats->reviews_count : 0,
            'delivery_fee_share' => $vendor->settings?->delivery_fee_share,
            'max_preparation_minutes' => $vendor->settings?->max_preparation_minutes ?? 30,
            'hours' => $vendor->hours->map(fn ($hour) => [
                'day_of_week' => $hour->day_of_week,
                'opens_at' => $hour->opens_at,
                'closes_at' => $hour->closes_at,
                'is_closed' => (bool) $hour->is_closed,
            ])->values(),
            'products' => ProductResource::collection($vendor->products)->resolve(),
        ];
    }

    /**
     * Ajoute les colonnes géographiques résolues aux données validées.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withResolvedGeo(array $data, ?Model $current): array
    {
        unset($data['country_code']);

        $geo = GeoFields::resolve($data, ['current' => $current]);
        $pickup = GeoFields::resolve($data, ['prefix' => 'pickup_', 'current' => $current]);
        unset($geo['location_recorded_at'], $pickup['location_recorded_at']);

        $result = array_merge($data, $geo, $pickup);
        $mainInput = [
            'latitude' => $result['latitude'] ?? $current?->getAttribute('latitude'),
            'longitude' => $result['longitude'] ?? $current?->getAttribute('longitude'),
            'coordinate_source' => $result['coordinate_source']
                ?? $current?->getAttribute('coordinate_source')
                ?? $current?->getAttribute('location_source')
                ?? 'map',
            'gps_accuracy_m' => $result['gps_accuracy_m'] ?? $current?->getAttribute('gps_accuracy_m'),
        ];
        $pickupInput = [
            'latitude' => $result['pickup_latitude'] ?? $current?->getAttribute('pickup_latitude'),
            'longitude' => $result['pickup_longitude'] ?? $current?->getAttribute('pickup_longitude'),
            'coordinate_source' => $result['pickup_coordinate_source'] ?? 'map',
            'gps_accuracy_m' => $result['pickup_gps_accuracy_m'] ?? $current?->getAttribute('pickup_gps_accuracy_m'),
        ];

        $mainHasPlace = $current !== null
            && ($current->getAttribute('place_quartier_id') !== null
                || $current->getAttribute('place_arrondissement_id') !== null
                || $current->getAttribute('place_commune_id') !== null);

        if ($mainInput['latitude'] !== null || $mainHasPlace) {
            $meta = GeoFields::coordinateMeta(GeoFields::resolveCoordinates($mainInput, $current));
            $result = array_merge($result, [
                'coordinate_source' => $meta['coordinate_source'],
                'precision_m' => $meta['precision_m'],
            ]);
        }

        if ($pickupInput['latitude'] !== null) {
            $meta = GeoFields::coordinateMeta(GeoFields::resolveCoordinates($pickupInput, $current));
            $result = array_merge($result, [
                'pickup_coordinate_source' => $meta['coordinate_source'],
                'pickup_precision_m' => $meta['precision_m'],
                'pickup_needs_review' => $meta['needs_review'],
            ]);
        }

        return $result;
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

    public function myProducts(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();

        if ($vendor === null) {
            return Api::error('Aucun profil vendeur associé à ce compte.', 'vendor.not_onboarded', 404);
        }

        if ($user->id !== $vendor->user_id || ! $user->hasPermission('vendor.products.manage')) {
            return Api::error('Accès refusé.', 'forbidden', 403);
        }

        $products = $vendor->products()
            ->where('is_active', true)
            ->with('activePromotion')
            ->orderBy('name')
            ->withAvg('reviews as reviews_avg_rating', 'rating')
            ->withCount(['reviews', 'favorites'])
            ->get();

        return Api::ok(ProductResource::collection($products)->values());
    }
}
