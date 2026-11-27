<?php

namespace App\Http\Resources;

use App\Support\GeoFields;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class VendorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $geo = GeoFields::payload($this->resource);
        $pickupGeo = GeoFields::payload($this->resource, 'pickup_');

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'business_name' => $this->business_name,
            'legal_name' => $this->legal_name,
            'ifu' => $this->ifu,
            'description' => $this->description,
            'type' => $this->type?->value,
            'phone' => $this->phone,
            'email' => $this->email,
            'city' => $this->city,
            'area' => $this->area,
            'address' => $this->address,
            'place' => GeoFields::placePayload($this->resource),
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'pickup_address' => $this->pickup_address,
            'pickup_landmark' => $this->pickup_landmark,
            'pickup_latitude' => $this->pickup_latitude,
            'pickup_longitude' => $this->pickup_longitude,
            'geo' => $geo,
            'pickup_geo' => $pickupGeo,
            'geographic_path' => $geo['geographic_path'],
            'pickup_geographic_path' => $pickupGeo['geographic_path'],
            'delivery_instructions' => $this->delivery_instructions,
            'category_id' => $this->category_id,
            'logo_url' => $this->mediaUrl($this->logo_url),
            'cover_url' => $this->mediaUrl($this->cover_url),
            'status' => $this->status,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'closed_reason' => $this->closed_reason,
            'hours' => $this->hours->map(fn ($hour) => [
                'day_of_week' => $hour->day_of_week,
                'opens_at' => $hour->opens_at,
                'closes_at' => $hour->closes_at,
                'is_closed' => (bool) $hour->is_closed,
            ])->values(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Normalise un chemin de média en URL publique : les chemins relatifs
     * stockés par d'anciennes versions sont convertis, les URL absolues
     * sont renvoyées telles quelles.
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
}
