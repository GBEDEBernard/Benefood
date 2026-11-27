<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\DeliveryPricingService;
use App\Support\Api;
use App\Support\GeoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        ], GeoFields::placeRules()));

        $clientLat = $data['latitude'] ?? $data['client_latitude'] ?? null;
        $clientLng = $data['longitude'] ?? $data['client_longitude'] ?? null;

        if (($clientLat === null || $clientLng === null) && isset($data['place'])) {
            $place = GeoFields::normalizePlace($data['place']);
            $point = GeoFields::resolveCoordinates([
                'place' => $place,
                'country_code' => $place['pays'],
            ]);
            $clientLat = $point['latitude'];
            $clientLng = $point['longitude'];
        }

        if ($clientLat === null || $clientLng === null) {
            return Api::error(
                'Les coordonnées du client sont requises pour calculer la livraison.',
                'checkout.coordinates_required',
                400,
            );
        }

        $vendor = Vendor::find($data['vendor_id']);

        if ($vendor === null) {
            return Api::error('Boutique introuvable.', 'vendor.not_found', 404);
        }

        $vendorPoint = GeoFields::resolveCoordinates([
            'latitude' => $vendor->latitude,
            'longitude' => $vendor->longitude,
            'coordinate_source' => 'map',
        ], $vendor);

        $clientPoint = GeoFields::resolveCoordinates([
            'latitude' => $clientLat,
            'longitude' => $clientLng,
            'coordinate_source' => 'map',
        ]);

        if ($vendorPoint === null || $clientPoint === null) {
            return Api::error(
                'Impossible de calculer la distance de livraison.',
                'checkout.distance_unavailable',
                400,
            );
        }

        /** @var DeliveryPricingService $pricing */
        $pricing = app(DeliveryPricingService::class);
        $distance = $pricing->billableDistanceKm(
            $vendorPoint['latitude'],
            $vendorPoint['longitude'],
            $clientPoint['latitude'],
            $clientPoint['longitude'],
        );

        if ($distance === null) {
            return Api::error(
                'Impossible de calculer la distance de livraison.',
                'checkout.distance_unavailable',
                400,
            );
        }

        $clientMeta = GeoFields::coordinateMeta($clientPoint);
        $vendorMeta = GeoFields::coordinateMeta($vendorPoint);

        return Api::ok([
            'vendor_id' => $vendor->id,
            'distance_km' => round($distance['distance_km'], 2),
            'distance_method' => $distance['method'],
            'distance_provider' => $distance['provider'],
            'precision_low' => $clientMeta['precision_low'] || $vendorMeta['precision_low'],
            'delivery_fee' => $pricing->feeForDistance($distance['distance_km']),
            'currency' => 'XOF',
            'formula' => 'distance_pricing_rules',
        ]);
    }
}
