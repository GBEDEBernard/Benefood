<?php

namespace App\Http\Controllers\Api;

use App\Enums\VendorStatus;
use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\DeliveryPricingService;
use App\Support\Api;
use App\Support\GeoFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * M5 — Devis de livraison avant validation de commande (J73).
 */
class DeliveryQuoteController extends Controller
{
    public function __construct(private readonly DeliveryPricingService $pricing) {}

    public function quote(Request $request): JsonResponse
    {
        $addressRules = [
            'city' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            'address_text' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'needs_review' => ['sometimes', 'boolean'],
        ];

        foreach (GeoFields::placeRules() as $key => $rules) {
            $addressRules['place'.substr($key, 5)] = array_map(
                static fn (string $rule): string => str_replace('required_with:place', 'required_with:address.place', $rule),
                $rules,
            );
        }

        $rules = ['vendor_id' => ['required', 'uuid', 'exists:vendors,id'], 'address' => ['required', 'array']];

        foreach ($addressRules as $key => $value) {
            $rules['address.'.$key] = $value;
        }

        $data = $request->validate($rules);

        $vendor = Vendor::find($data['vendor_id']);

        if ($vendor === null || $vendor->status !== VendorStatus::Active->value) {
            return Api::error('Boutique introuvable.', 'vendor.not_found', 404);
        }

        $address = GeoFields::forPricing($data['address']);
        $place = isset($address['place']) ? GeoFields::normalizePlace($address['place']) : null;
        $coordinateInput = array_merge($address, $place === null
            ? []
            : ['place' => $place, 'country_code' => $place['pays']]);
        // Un devis par nom de zone ou par quartier reste valable sans pin :
        // la résolution GPS n'est appelée que lorsqu'il y a quelque chose à
        // résoudre.
        try {
            $point = ($coordinateInput['latitude'] ?? null) !== null || $place !== null
                ? GeoFields::resolveCoordinates($coordinateInput)
                : null;
        } catch (ValidationException $exception) {
            $message = $exception->errors()['latitude'][0] ?? 'placez un repère sur la carte pour obtenir un tarif.';

            return Api::error(
                str_starts_with($message, 'Position manquante') ? $message : 'Position manquante : '.$message,
                'delivery.position_required',
                422,
            );
        }

        if ($point !== null) {
            $address['latitude'] = $point['latitude'];
            $address['longitude'] = $point['longitude'];
        }

        $quote = $this->pricing->quoteForVendor($vendor, $address);
        $details = $this->pricing->matchDetails($address);
        $meta = GeoFields::coordinateMeta($point ?? ['source' => 'manual', 'precision_m' => 0]);

        return Api::ok([
            'zone' => $quote['zone'] === null ? null : [
                'id' => $quote['zone']->id,
                'name' => $quote['zone']->name,
                'city' => $quote['zone']->city,
                'identification_mode' => $quote['zone']->identification_mode->value,
            ],
            'rate' => [
                'id' => $quote['rate']?->id,
                'price' => $quote['rate']?->price ?? $quote['delivery_fee'],
                'is_vendor_specific' => $quote['rate']?->vendor_id !== null,
            ],
            'delivery_fee' => $quote['delivery_fee'],
            'currency' => 'XOF',
            'matched_by' => $details['matched_by'] ?? null,
            'distance_km' => $quote['distance_km'] !== null ? round($quote['distance_km'], 2) : null,
            'distance_method' => $quote['distance_method'] ?? null,
            'price_basis' => $quote['price_basis'],
            'needs_pickup_pin' => $quote['needs_pickup_pin'],
            'precision_low' => $meta['precision_low'] || $quote['needs_pickup_pin'],
            'place' => $place,
            'coordinates' => [
                'latitude' => $point['latitude'] ?? null,
                'longitude' => $point['longitude'] ?? null,
            ],
        ]);
    }
}
