<?php

namespace Tests\Feature;

use App\Enums\VendorStatus;
use App\Models\DeliveryRate;
use App\Models\DeliveryZone;
use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Models\GeoLocality;
use App\Models\Vendor;
use App\Services\DeliveryPricingService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DeliveryQuoteApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
        config()->set('beninfood.delivery_pricing.road_distance_enabled', false);
        config()->set('beninfood.delivery_pricing.fallback_distance_coefficient', 1.0);
    }

    private function activeVendor(): Vendor
    {
        return Vendor::factory()->create(['status' => VendorStatus::Active->value]);
    }

    private function vendorWithPin(float $latitude, float $longitude): Vendor
    {
        $vendor = $this->activeVendor();
        $vendor->update([
            'pickup_latitude' => $latitude,
            'pickup_longitude' => $longitude,
        ]);

        return $vendor;
    }

    private function quote(array $address, ?Vendor $vendor = null): TestResponse
    {
        return $this->postJson(route('api.v1.delivery.quote', [
            'vendor_id' => ($vendor ?? $this->activeVendor())->id,
            'address' => $address,
        ]));
    }

    private function shortDistanceFee(): int
    {
        $pricing = app(DeliveryPricingService::class);

        return $pricing->feeForDistance((float) $pricing->distanceKm(6.36, 2.40, 6.37, 2.41));
    }

    public function test_quote_keeps_zone_context_but_prices_by_distance(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['city' => 'Cotonou', 'latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone.id', $zone->id)
            ->assertJsonPath('data.zone.identification_mode', 'zone')
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee())
            ->assertJsonPath('data.currency', 'XOF')
            ->assertJsonPath('data.rate.is_vendor_specific', false);
    }

    public function test_quote_keeps_quarter_zone_as_context_only(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->quarter()->create(['city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 2000]);

        $this->quote([
            'address_text' => 'rue 145 Akpakpa',
            'latitude' => 6.37,
            'longitude' => 2.41,
        ], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone.id', $zone->id)
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee());
    }

    public function test_quote_vendor_specific_zone_rate_never_replaces_the_distance_fee(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);
        DeliveryRate::factory()->vendorSpecific($vendor->id)->create(['zone_id' => $zone->id, 'price' => 2500]);

        $this->quote(['city' => 'Cotonou', 'latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee())
            ->assertJsonPath('data.rate.is_vendor_specific', true);
    }

    public function test_quote_ignores_inactive_zone_rates_for_the_distance_fee(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->expired()->create(['zone_id' => $zone->id, 'price' => 500]);
        DeliveryRate::factory()->future()->create(['zone_id' => $zone->id, 'price' => 500]);
        DeliveryRate::factory()->inactive()->create(['zone_id' => $zone->id, 'price' => 500]);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1800]);

        $this->quote(['city' => 'Cotonou', 'latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee());
    }

    public function test_quote_ignores_an_inactive_zone_but_still_prices_by_distance(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->distance(radiusKm: 10)->inactive()->create();
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone', null)
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee());
    }

    public function test_quote_distance_match_within_radius(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->distance(radiusKm: 10)->create();
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone.id', $zone->id)
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee());
    }

    public function test_quote_distance_miss_outside_radius_still_uses_distance(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->distance(radiusKm: 1)->create();
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['latitude' => 6.50, 'longitude' => 2.50], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone', null)
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.delivery_fee', fn (int $fee) => $fee > $this->shortDistanceFee());
    }

    public function test_quote_distance_zone_without_client_coordinates_requires_a_position(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $named = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $named->id, 'price' => 1500]);
        DeliveryZone::factory()->distance(radiusKm: 10)->create();

        $this->quote(['city' => 'Cotonou'], $vendor)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'delivery.position_required')
            ->assertJsonPath('errors.0.message', 'Position manquante : placez un repère sur la carte pour obtenir un tarif.');
    }

    public function test_quote_returns_matched_by_and_distance_km_for_distance_match(): void
    {
        $vendor = $this->vendorWithPin(6.3700, 2.3900);
        $zone = DeliveryZone::factory()->distance(radiusKm: 10)->create();
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['latitude' => 6.3702932, 'longitude' => 2.3912362], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone.id', $zone->id)
            ->assertJsonPath('data.matched_by', 'distance')
            ->assertJsonPath('data.distance_km', 0.14);
    }

    public function test_quote_returns_matched_by_for_name_match(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['city' => 'Cotonou', 'latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.matched_by', 'name')
            ->assertJsonPath('data.distance_km', fn (?float $km) => $km !== null);
    }

    public function test_quote_unknown_zone_returns_422_domain_code(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        DeliveryZone::factory()->create(['city' => 'Cotonou']);

        $this->quote(['city' => 'Parakou'], $vendor)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'delivery.position_required')
            ->assertJsonPath('errors.0.message', 'Position manquante : placez un repère sur la carte pour obtenir un tarif.');
    }

    public function test_quote_zone_without_rate_uses_the_distance_fee(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);

        $this->quote(['city' => 'Cotonou', 'latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.delivery_fee', $this->shortDistanceFee())
            ->assertJsonPath('data.rate.id', null);
    }

    public function test_quote_rejects_suspended_vendor(): void
    {
        $vendor = Vendor::factory()->create(['status' => VendorStatus::Suspended->value]);
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id]);

        $this->quote(['city' => 'Cotonou'], $vendor)
            ->assertStatus(404)
            ->assertJsonPath('errors.0.code', 'vendor.not_found');
    }

    public function test_quote_validates_address_fields(): void
    {
        $this->postJson(route('api.v1.delivery.quote', [
            'vendor_id' => $this->activeVendor()->id,
            'address' => ['latitude' => 95],
        ]))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => [['code', 'message', 'field']]]);
    }

    public function test_quote_uses_distance_when_no_zone_matches_both_points(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);

        $this->quote(['latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertOk()
            ->assertJsonPath('data.zone', null)
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.needs_pickup_pin', false)
            ->assertJsonPath('data.distance_km', fn ($km) => $km > 1 && $km < 2);
    }

    public function test_quote_without_client_position_has_a_dedicated_error(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);

        $this->quote(['city' => 'Parakou'], $vendor)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'delivery.position_required')
            ->assertJsonPath('errors.0.message', 'Position manquante : placez un repère sur la carte pour obtenir un tarif.');
    }

    public function test_quote_without_vendor_pin_has_a_dedicated_error(): void
    {
        $vendor = $this->activeVendor();

        $this->quote(['latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'delivery.vendor_position_required')
            ->assertJsonPath('errors.0.message', "Le commerce n'a pas encore placé son point de retrait : livraison indisponible pour cette boutique.");
    }

    public function test_quote_rejects_distance_beyond_configured_maximum(): void
    {
        config()->set('beninfood.delivery_pricing.max_delivery_km', 1);
        $vendor = $this->vendorWithPin(6.36, 2.40);

        $this->quote(['latitude' => 6.38, 'longitude' => 2.42], $vendor)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'delivery.distance_too_far')
            ->assertJsonPath('errors.0.message', 'Livraison impossible : la distance dépasse 1 km.');
    }

    public function test_quote_old_needs_review_address_uses_official_center_and_is_estimated(): void
    {
        $vendor = $this->vendorWithPin(6.36, 2.40);
        $country = GeoCountry::factory()->create(['code' => 'BJ', 'name' => 'Bénin']);
        $division = GeoDivision::factory()->create([
            'country_id' => $country->id,
            'level' => 'commune',
        ]);
        $locality = GeoLocality::factory()->create([
            'country_id' => $country->id,
            'division_id' => $division->id,
            'latitude' => 6.37,
            'longitude' => 2.41,
        ]);

        $this->quote([
            'needs_review' => true,
            'latitude' => 51.5,
            'longitude' => -0.12,
            'place' => [
                'pays' => 'BJ',
                'quartier_id' => $locality->id,
            ],
        ], $vendor)
            ->assertOk()
            ->assertJsonPath('data.price_basis', 'distance')
            ->assertJsonPath('data.precision_low', true)
            ->assertJsonPath('data.coordinates.latitude', 6.37)
            ->assertJsonPath('data.coordinates.longitude', 2.41);
    }

    public function test_quote_without_vendor_pin_or_place_never_falls_back_to_a_zone_price(): void
    {
        $vendor = $this->activeVendor();
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        $this->quote(['city' => 'Cotonou', 'latitude' => 6.37, 'longitude' => 2.41], $vendor)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'delivery.vendor_position_required')
            ->assertJsonPath('errors.0.message', "Le commerce n'a pas encore placé son point de retrait : livraison indisponible pour cette boutique.");
    }
}
