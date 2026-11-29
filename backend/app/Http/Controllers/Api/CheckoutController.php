<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\DeliveryPricingService;
use App\Support\Api;
use App\Support\GeoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    public function calculateDelivery(Request $request): JsonResponse
    {
        $data = $request->validate(array_merge([
            'vendor_id' => ['required', 'uuid', 'exists:vendors,id'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'client_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'client_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'needs_review' => ['sometimes', 'boolean'],
        ], GeoFields::placeRules()));

        $clientLat = $data['latitude'] ?? $data['client_latitude'] ?? null;
        $clientLng = $data['longitude'] ?? $data['client_longitude'] ?? null;
        $place = isset($data['place']) ? GeoFields::normalizePlace($data['place']) : null;

        if ($clientLat === null || $clientLng === null) {
            $point = null;

            if ($place !== null) {
                try {
                    $point = GeoFields::resolveCoordinates([
                        'place' => $place,
                        'country_code' => $place['pays'],
                    ]);
                } catch (ValidationException) {
                    $point = null;
                }
            }

            $clientLat = $point['latitude'] ?? null;
            $clientLng = $point['longitude'] ?? null;
        }

        $vendor = Vendor::find($data['vendor_id']);

        if ($vendor === null) {
            return Api::error('Boutique introuvable.', 'vendor.not_found', 404);
        }

        $address = GeoFields::forPricing([
            'city' => $data['city'] ?? null,
            'area' => $data['area'] ?? null,
            'address_text' => $data['address_text'] ?? null,
            'latitude' => $clientLat,
            'longitude' => $clientLng,
            'place' => $place,
            'country_code' => $place['pays'] ?? null,
            'coordinate_source' => 'map',
            'needs_review' => (bool) ($data['needs_review'] ?? false),
        ]);

        /** @var DeliveryPricingService $pricing */
        $pricing = app(DeliveryPricingService::class);

        try {
            $quote = $pricing->quoteForVendor($vendor, $address);
        } catch (DomainException $exception) {
            return Api::error($exception->getMessage(), $exception->errorCode, $exception->status);
        }

        try {
            $clientPoint = GeoFields::resolveCoordinates($address);
        } catch (ValidationException) {
            $clientPoint = null;
        }
        $clientMeta = GeoFields::coordinateMeta($clientPoint ?? ['source' => 'manual', 'precision_m' => 0]);

        return Api::ok([
            'vendor_id' => $vendor->id,
            'zone_id' => $quote['zone']?->id,
            'distance_km' => $quote['distance_km'] !== null ? round($quote['distance_km'], 2) : null,
            'distance_method' => $quote['distance_method'],
            'distance_provider' => $quote['distance_provider'],
            'precision_low' => $clientMeta['precision_low'] || $quote['needs_pickup_pin'],
            'needs_pickup_pin' => $quote['needs_pickup_pin'],
            'delivery_fee' => $quote['delivery_fee'],
            'price_basis' => $quote['price_basis'],
            'currency' => 'XOF',
            'formula' => $quote['price_basis'] === 'distance' ? 'distance_pricing_rules' : 'zone_rate',
        ]);
    }
}
