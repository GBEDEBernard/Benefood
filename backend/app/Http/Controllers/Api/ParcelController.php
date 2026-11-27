<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ParcelResource;
use App\Models\DriverProfile;
use App\Models\Parcel;
use App\Services\DeliveryPricingService;
use App\Services\DriverSelectionService;
use App\Services\ParcelReassignmentService;
use App\Services\ParcelService;
use App\Support\Api;
use App\Support\GeoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Service colis — client (envoi) et livreur (course) — cahier v1.0, phase 3.
 */
class ParcelController extends Controller
{
    public function __construct(
        private readonly ParcelService $parcels,
        private readonly DriverSelectionService $driverSelection,
        private readonly DeliveryPricingService $pricing,
        private readonly ParcelReassignmentService $reassignments,
    ) {}

    // ------------------------------------------------------------------- Client

    public function quote(Request $request): JsonResponse
    {
        $data = $this->validateAddresses($request);

        return Api::ok($this->parcels->quote($data['pickup'], $data['dropoff']));
    }

    public function approachQuote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver_profile_id' => ['required', 'uuid', 'exists:driver_profiles,id'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $driver = DriverProfile::findOrFail($data['driver_profile_id']);

        return Api::ok($this->pricing->approachQuoteForPoint(
            $driver,
            (float) $data['latitude'],
            (float) $data['longitude'],
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateAddresses($request);

        $data = array_merge($data, $request->validate([
            'favorite_driver_id' => ['sometimes', 'nullable', 'uuid', 'exists:driver_profiles,id'],
            'payment_method' => ['sometimes', 'nullable', 'in:online,cash'],
        ]));

        $parcel = $this->parcels->create(
            $request->user(),
            $data['pickup'],
            $data['dropoff'],
            $data['description'] ?? null,
            $data['favorite_driver_id'] ?? null,
            $data['payment_method'] ?? 'online',
        );

        return Api::created(new ParcelResource($parcel->load(['payment', 'approachPayment'])));
    }

    public function index(Request $request): JsonResponse
    {
        $this->driverSelection->expireStale();

        $parcels = $request->user()->parcels()
            ->with(['driverProfile.user', 'statusHistory', 'driverAssignmentRequest.driverProfile.user', 'approachPayment', 'payment'])
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', config('beninfood.pagination.per_page')));

        return Api::ok(ParcelResource::collection($parcels->items())->resolve(), [
            'pagination' => [
                'total' => $parcels->total(),
                'per_page' => $parcels->perPage(),
                'current_page' => $parcels->currentPage(),
                'last_page' => $parcels->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, Parcel $parcel): JsonResponse
    {
        if ($parcel->user_id !== $request->user()->id && ! $this->isOwnParcelDriver($request, $parcel)) {
            return Api::error('Ressource introuvable.', 'not_found', 404);
        }

        $this->driverSelection->expireStale($parcel);

        return Api::ok(new ParcelResource($parcel->load([
            'user',
            'payment',
            'approachPayment',
            'driverProfile.user',
            'statusHistory',
            'driverAssignmentRequest.driverProfile.user',
            'incidents',
            'assignments',
        ])));
    }

    public function cancel(Request $request, Parcel $parcel): JsonResponse
    {
        if ($parcel->user_id !== $request->user()->id) {
            return Api::error('Ressource introuvable.', 'not_found', 404);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $parcel = $this->parcels->cancel($parcel, 'client', $request->user()->id, $data['reason']);

        return Api::ok(new ParcelResource($parcel));
    }

    // ------------------------------------------------------------------ Livreur

    public function offers(Request $request): JsonResponse
    {
        $driver = $this->driverProfile($request);

        return Api::ok(ParcelResource::collection(
            $this->parcels->availableOffers($driver)->load(['user', 'payment'])
        )->resolve());
    }

    public function driverIndex(Request $request): JsonResponse
    {
        $driver = $this->driverProfile($request);

        return Api::ok(ParcelResource::collection(
            $this->parcels->driverParcels($driver)->load(['user', 'driverProfile.user', 'assignments', 'payment'])
        )->resolve());
    }

    public function accept(Request $request, Parcel $parcel): JsonResponse
    {
        $parcel = $this->parcels->acceptOffer($parcel, $this->driverProfile($request));

        return Api::ok(new ParcelResource($parcel));
    }

    public function decline(Request $request, Parcel $parcel): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $parcel = $this->parcels->declineOffer(
            $parcel,
            $this->driverProfile($request),
            $data['reason'] ?? null,
        );

        return Api::ok(new ParcelResource($parcel));
    }

    public function startPickup(Request $request, Parcel $parcel): JsonResponse
    {
        $this->assertOwned($request, $parcel);

        return Api::ok(new ParcelResource($this->parcels->markEnRoutePickup($parcel, $this->driverProfile($request)->user_id)));
    }

    public function pickup(Request $request, Parcel $parcel): JsonResponse
    {
        $this->assertOwned($request, $parcel);

        return Api::ok(new ParcelResource($this->parcels->markPickedUp($parcel, $this->driverProfile($request)->user_id)));
    }

    public function start(Request $request, Parcel $parcel): JsonResponse
    {
        $this->assertOwned($request, $parcel);

        return Api::ok(new ParcelResource($this->parcels->markInDelivery($parcel, $this->driverProfile($request)->user_id)));
    }

    public function deliver(Request $request, Parcel $parcel): JsonResponse
    {
        $this->assertOwned($request, $parcel);

        $data = $request->validate([
            'proof_code' => ['required', 'string', 'max:10'],
        ]);

        $driver = $this->driverProfile($request);

        return Api::ok(new ParcelResource(
            $this->parcels->markDelivered($parcel, $data['proof_code'], $driver->user_id),
        ));
    }

    public function incident(Request $request, Parcel $parcel): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'type' => ['sometimes', 'string', 'max:40'],
        ]);

        $parcel = $this->reassignments->reportIncident(
            $parcel,
            $this->driverProfile($request),
            $data['message'],
            $data['type'] ?? 'other',
        );

        return Api::ok(new ParcelResource($parcel->load(['incidents', 'assignments'])));
    }

    public function confirmHandover(Request $request, Parcel $parcel): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:12'],
        ]);

        $assignment = $this->reassignments->confirmHandover(
            $parcel,
            $this->driverProfile($request),
            $data['code'],
        );

        return Api::ok([
            'id' => $assignment->id,
            'sequence' => $assignment->sequence,
            'status' => $assignment->status,
            'handover_confirmed_at' => $assignment->handover_confirmed_at?->toIso8601String(),
        ]);
    }

    public function reassign(Request $request, Parcel $parcel): JsonResponse
    {
        if ($parcel->user_id !== $request->user()->id) {
            return Api::error('Ressource introuvable.', 'not_found', 404);
        }

        $data = $request->validate([
            'driver_profile_id' => ['required', 'uuid', 'exists:driver_profiles,id'],
            'reason' => ['required', 'string', 'max:500'],
            'latitude' => ['sometimes', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'numeric', 'between:-180,180'],
        ]);

        $driver = DriverProfile::findOrFail($data['driver_profile_id']);

        $result = $this->reassignments->reassign(
            $parcel,
            $request->user(),
            $driver,
            $data['reason'],
            isset($data['latitude']) ? (float) $data['latitude'] : null,
            isset($data['longitude']) ? (float) $data['longitude'] : null,
        );

        return Api::ok([
            'handover_code' => $result['handover_code'],
            'assignment' => [
                'id' => $result['assignment']->id,
                'sequence' => $result['assignment']->sequence,
                'status' => $result['assignment']->status,
                'base_fee' => $result['assignment']->base_fee,
                'approach_fee' => $result['assignment']->approach_fee,
                'partner_amount' => $result['assignment']->partner_amount,
            ],
            'reassignment' => [
                'id' => $result['reassignment']->id,
                'status' => $result['reassignment']->status,
                'old_driver_profile_id' => $result['reassignment']->old_driver_profile_id,
                'new_driver_profile_id' => $result['reassignment']->new_driver_profile_id,
                'reason' => $result['reassignment']->reason,
                'handover_code' => $result['reassignment']->handover_code,
            ],
        ]);
    }

    // ------------------------------------------------------------------ Helpers

    /**
     * @return array{pickup: array<string, mixed>, dropoff: array<string, mixed>, description?: ?string}
     */
    private function validateAddresses(Request $request): array
    {
        $rules = [
            'pickup' => ['required', 'array'],
            'pickup.label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'pickup.address_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pickup.landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pickup.area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'pickup.city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'pickup.latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'pickup.longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'pickup.contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'pickup.contact_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'dropoff' => ['required', 'array'],
            'dropoff.label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'dropoff.address_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dropoff.landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dropoff.area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'dropoff.city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'dropoff.latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'dropoff.longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'dropoff.contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'dropoff.contact_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];

        foreach (GeoFields::rules() as $field => $fieldRules) {
            $rules['pickup.'.$field] = $fieldRules;
            $rules['dropoff.'.$field] = $fieldRules;
        }

        foreach (GeoFields::placeRules() as $field => $fieldRules) {
            $rules['pickup.'.$field] = $fieldRules;
            $rules['dropoff.'.$field] = $fieldRules;
        }

        $validated = $request->validate($rules);

        foreach (['pickup', 'dropoff'] as $addressKey) {
            $place = isset($validated[$addressKey]['place'])
                ? GeoFields::normalizePlace($validated[$addressKey]['place'])
                : null;
            $validated[$addressKey] = array_merge(
                $validated[$addressKey],
                GeoFields::resolve($validated[$addressKey]),
            );

            $coordinateInput = array_merge($validated[$addressKey], $place === null
                ? []
                : ['place' => $place, 'country_code' => $place['pays']]);
            $point = ($coordinateInput['latitude'] ?? null) !== null || $place !== null
                ? GeoFields::resolveCoordinates($coordinateInput)
                : null;

            $validated[$addressKey] = array_merge(
                $validated[$addressKey],
                $place === null ? [] : ['place' => $place, ...GeoFields::placeColumns($place)],
                $point === null ? [] : [
                    'latitude' => $point['latitude'],
                    'longitude' => $point['longitude'],
                ],
                $point === null ? [] : GeoFields::coordinateMeta($point),
            );
        }

        return $validated;
    }

    private function driverProfile(Request $request): DriverProfile
    {
        $profile = $request->user()->driverProfile()->first();

        if ($profile === null) {
            abort(404, 'Aucun profil livreur associé à ce compte.');
        }

        return $profile;
    }

    private function assertOwned(Request $request, Parcel $parcel): void
    {
        if ($parcel->driver_profile_id !== $this->driverProfile($request)->id) {
            abort(404, 'Ce colis ne vous appartient pas.');
        }
    }

    private function isOwnParcelDriver(Request $request, Parcel $parcel): bool
    {
        $profile = $request->user()->driverProfile()->first();

        return $profile !== null && $parcel->driver_profile_id === $profile->id;
    }
}
