<?php

namespace App\Models;

use App\Enums\VendorStatus;
use App\Enums\VendorType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Vendor extends Model
{
    use HasFactory;
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'closed_at' => 'datetime',
            'type' => VendorType::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'pickup_latitude' => 'float',
            'pickup_longitude' => 'float',
            'gps_accuracy_m' => 'float',
            'pickup_gps_accuracy_m' => 'float',
            'precision_m' => 'integer',
            'pickup_precision_m' => 'integer',
            'pickup_needs_review' => 'boolean',
        ];
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(GeoCountry::class, 'country_id');
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'division_id');
    }

    public function locality(): BelongsTo
    {
        return $this->belongsTo(GeoLocality::class, 'locality_id');
    }

    public function pickupDivision(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'pickup_division_id');
    }

    public function pickupLocality(): BelongsTo
    {
        return $this->belongsTo(GeoLocality::class, 'pickup_locality_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VendorDocument::class);
    }

    public function hours(): HasMany
    {
        return $this->hasMany(VendorHour::class);
    }

    public function settings(): HasOne
    {
        return $this->hasOne(VendorSetting::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(VendorStatusHistory::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function promotions(): HasMany
    {
        return $this->hasMany(ProductPromotion::class)->orderByDesc('starts_at');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(VendorContact::class);
    }

    public function zones(): BelongsToMany
    {
        return $this->belongsToMany(DeliveryZone::class, 'vendor_zones', 'vendor_id', 'zone_id')->using(VendorZone::class);
    }

    /**
     * La boutique accepte-t-elle des commandes à l'instant donné ?
     * Un vendeur sans horaire défini pour le jour est considéré ouvert.
     */
    public function isOpenNow(?\DateTimeInterface $at = null): bool
    {
        $at ??= now();

        if ($this->status !== VendorStatus::Active->value || $this->closed_at !== null) {
            return false;
        }

        $day = (new Carbon($at))->dayOfWeek; // 0 = dimanche
        $hour = $this->hours()->where('day_of_week', $day)->first();

        if ($hour === null) {
            return true;
        }

        if ($hour->is_closed) {
            return false;
        }

        $time = $at->format('H:i:s');

        $opensAt = $hour->opens_at?->format('H:i:s');
        $closesAt = $hour->closes_at?->format('H:i:s');

        if ($opensAt !== null && $closesAt !== null && $closesAt < $opensAt) {
            // Plage qui traverse minuit (ex. 20:00 → 01:00) : encore ouverte
            // après l'ouverture, ou déjà ouverte avant la fermeture.
            return $time >= $opensAt || $time <= $closesAt;
        }

        return ($opensAt === null || $time >= $opensAt)
            && ($closesAt === null || $time <= $closesAt);
    }
}
