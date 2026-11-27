<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Category;
use App\Models\DeliveryRate;
use App\Models\DeliveryZone;
use App\Models\DriverProfile;
use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Models\GeoLocality;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryPricingService;
use App\Services\OrderService;
use App\Support\Geo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TogoudoMinontinPricingTest extends TestCase
{
    use RefreshDatabase;

    private const TOGOUDO_LATITUDE = 6.4014291;

    private const TOGOUDO_LONGITUDE = 2.3413266;

    private const MENONTIN_LATITUDE = 6.3912952;

    private const MENONTIN_LONGITUDE = 2.369749;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();

        config()->set('beninfood.delivery_pricing.road_distance_enabled', false);
        config()->set('beninfood.delivery_pricing.fallback_distance_coefficient', 1.0);
        config()->set('beninfood.driver_selection.radius_km', 3);
        config()->set('beninfood.driver_selection.max_radius_km', 15);
        config()->set('beninfood.driver_selection.max_active_missions', 2);
        config()->set('beninfood.driver_selection.location_max_age_s', 300);
        config()->set('beninfood.routing.google_key', null);
        config()->set('beninfood.routing.ors_key', null);
        config()->set('beninfood.routing.allow_public_osrm', false);
    }

    private function actingUser(string $roleSlug): User
    {
        $user = User::factory()->create(['phone' => fake()->unique()->numerify('+22997######')]);
        $user->roles()->attach(Role::where('slug', $roleSlug)->firstOrFail(), ['is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function actAs(User $user): void
    {
        Sanctum::actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function division(array $attributes, float $latitude, float $longitude): GeoDivision
    {
        $span = 0.02;

        return GeoDivision::factory()->create(array_merge([
            'center_latitude' => $latitude,
            'center_longitude' => $longitude,
            'bbox_min_latitude' => $latitude - $span,
            'bbox_max_latitude' => $latitude + $span,
            'bbox_min_longitude' => $longitude - $span,
            'bbox_max_longitude' => $longitude + $span,
            'geometry_json' => json_encode([
                'type' => 'Polygon',
                'coordinates' => [[
                    [$longitude - $span, $latitude - $span],
                    [$longitude + $span, $latitude - $span],
                    [$longitude + $span, $latitude + $span],
                    [$longitude - $span, $latitude + $span],
                    [$longitude - $span, $latitude - $span],
                ]],
            ], JSON_THROW_ON_ERROR),
        ], $attributes));
    }

    /**
     * Hiérarchie IGN factice : Godomey-Togoudo (Abomey-Calavi) et Mènontin
     * (Cotonou 9) avec leurs identifiants administratifs et leurs points IGN.
     *
     * @return array{country: GeoCountry, togoudo: array<string, mixed>, menontin: array<string, mixed>}
     */
    private function referenceTree(): array
    {
        $country = GeoCountry::factory()->create(['code' => 'BJ', 'name' => 'Bénin']);

        $atlantique = $this->division([
            'country_id' => $country->id,
            'level' => 'department',
            'name' => 'Atlantique',
            'name_normalized' => Geo::normalizeName('Atlantique'),
            'source_key' => 'department-atlantique',
        ], self::TOGOUDO_LATITUDE, self::TOGOUDO_LONGITUDE);
        $abomey = $this->division([
            'country_id' => $country->id,
            'parent_id' => $atlantique->id,
            'level' => 'commune',
            'name' => 'Abomey-Calavi',
            'name_normalized' => Geo::normalizeName('Abomey-Calavi'),
            'source_key' => 'commune-abomey-calavi',
        ], self::TOGOUDO_LATITUDE, self::TOGOUDO_LONGITUDE);
        $godomey = $this->division([
            'country_id' => $country->id,
            'parent_id' => $abomey->id,
            'level' => 'arrondissement',
            'name' => 'Godomey',
            'name_normalized' => Geo::normalizeName('Godomey'),
            'source_key' => 'arrondissement-godomey',
        ], self::TOGOUDO_LATITUDE, self::TOGOUDO_LONGITUDE);
        $togoudo = GeoLocality::factory()->create([
            'country_id' => $country->id,
            'division_id' => $godomey->id,
            'source_key' => 'locality-godomey-togoudo',
            'name' => 'Godomey-Togoudo',
            'name_normalized' => Geo::normalizeName('Godomey-Togoudo'),
            'latitude' => self::TOGOUDO_LATITUDE,
            'longitude' => self::TOGOUDO_LONGITUDE,
        ]);

        $littoral = $this->division([
            'country_id' => $country->id,
            'level' => 'department',
            'name' => 'Littoral',
            'name_normalized' => Geo::normalizeName('Littoral'),
            'source_key' => 'department-littoral',
        ], self::MENONTIN_LATITUDE, self::MENONTIN_LONGITUDE);
        $cotonou = $this->division([
            'country_id' => $country->id,
            'parent_id' => $littoral->id,
            'level' => 'commune',
            'name' => 'Cotonou',
            'name_normalized' => Geo::normalizeName('Cotonou'),
            'source_key' => 'commune-cotonou',
        ], self::MENONTIN_LATITUDE, self::MENONTIN_LONGITUDE);
        $cotonou9 = $this->division([
            'country_id' => $country->id,
            'parent_id' => $cotonou->id,
            'level' => 'arrondissement',
            'name' => 'Cotonou 9',
            'name_normalized' => Geo::normalizeName('Cotonou 9'),
            'source_key' => 'arrondissement-cotonou-9',
        ], self::MENONTIN_LATITUDE, self::MENONTIN_LONGITUDE);
        $menontin = GeoLocality::factory()->create([
            'country_id' => $country->id,
            'division_id' => $cotonou9->id,
            'source_key' => 'locality-menontin',
            'name' => 'Mènontin',
            'name_normalized' => Geo::normalizeName('Mènontin'),
            'latitude' => self::MENONTIN_LATITUDE,
            'longitude' => self::MENONTIN_LONGITUDE,
        ]);

        return [
            'country' => $country,
            'togoudo' => [
                'department' => $atlantique,
                'commune' => $abomey,
                'arrondissement' => $godomey,
                'locality' => $togoudo,
            ],
            'menontin' => [
                'department' => $littoral,
                'commune' => $cotonou,
                'arrondissement' => $cotonou9,
                'locality' => $menontin,
            ],
        ];
    }

    /** @param array<string, mixed> $references */
    private function placePayload(array $references): array
    {
        return [
            'pays' => 'BJ',
            'pays_nom' => 'Bénin',
            'departement_id' => $references['department']->id,
            'departement_nom' => $references['department']->name,
            'commune_id' => $references['commune']->id,
            'commune_nom' => $references['commune']->name,
            'arrondissement_id' => $references['arrondissement']->id,
            'arrondissement_nom' => $references['arrondissement']->name,
            'quartier_id' => $references['locality']->id,
            'quartier_nom' => $references['locality']->name,
            'adresse_complement' => 'Repère IGN',
        ];
    }

    /**
     * @param  array<string, mixed>  $references
     * @return array<string, mixed>
     */
    private function placeColumns(array $references): array
    {
        return [
            'place_country_code' => 'BJ',
            'place_country_name' => 'Bénin',
            'place_department_id' => $references['department']->id,
            'place_department_name' => $references['department']->name,
            'place_commune_id' => $references['commune']->id,
            'place_commune_name' => $references['commune']->name,
            'place_arrondissement_id' => $references['arrondissement']->id,
            'place_arrondissement_name' => $references['arrondissement']->name,
            'place_quartier_id' => $references['locality']->id,
            'place_quartier_name' => $references['locality']->name,
        ];
    }

    /**
     * @param  array{country: GeoCountry, togoudo: array<string, mixed>, menontin: array<string, mixed>}  $tree
     */
    private function vendorAtTogoudo(array $tree, User $owner): Vendor
    {
        return Vendor::factory()->create(array_merge([
            'user_id' => $owner->id,
            'status' => 'active',
            'business_name' => 'Boutique Togoudo',
            'city' => 'Abomey-Calavi',
            'latitude' => self::TOGOUDO_LATITUDE,
            'longitude' => self::TOGOUDO_LONGITUDE,
            'pickup_latitude' => self::TOGOUDO_LATITUDE,
            'pickup_longitude' => self::TOGOUDO_LONGITUDE,
            'coordinate_source' => 'gps',
            'precision_m' => 20,
        ], $this->placeColumns($tree['togoudo'])));
    }

    /**
     * @param  array<string, mixed>  $tree
     */
    private function addressAtMenontin(array $tree, User $client): Address
    {
        $response = $this->postJson('/api/v1/addresses', [
            'label' => 'Minontin',
            'full_address' => 'Mènontin, Cotonou 9',
            'city' => 'Cotonou',
            'place' => $this->placePayload($tree['menontin']),
            'latitude' => self::MENONTIN_LATITUDE,
            'longitude' => self::MENONTIN_LONGITUDE,
            'coordinate_source' => 'gps',
            'gps_accuracy_m' => 20,
        ])->assertCreated();

        return Address::findOrFail($response->json('data.id'));
    }

    private function deliveryZone(): DeliveryZone
    {
        $zone = DeliveryZone::factory()->create(['name' => 'Cotonou Centre', 'city' => 'Cotonou']);
        DeliveryRate::factory()->create(['zone_id' => $zone->id, 'price' => 1500]);

        return $zone;
    }

    private function addProduct(User $client, Vendor $vendor): Product
    {
        $this->actAs($client);

        $product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'category_id' => Category::factory()->create()->id,
            'price' => 500,
            'stock_qty' => 10,
            'is_active' => true,
            'is_available' => true,
        ]);

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 2])->assertOk();

        return $product;
    }

    public function test_togoudo_vers_minontin_garde_memes_coordonnees_ids_et_frais(): void
    {
        $client = $this->actingUser('client');
        $vendorUser = $this->actingUser('vendor');
        $tree = $this->referenceTree();
        $vendor = $this->vendorAtTogoudo($tree, $vendorUser);
        $this->deliveryZone();

        $this->actAs($client);
        $address = $this->addressAtMenontin($tree, $client);
        $this->addProduct($client, $vendor);

        $quote = $this->postJson(route('api.v1.delivery.quote'), [
            'vendor_id' => $vendor->id,
            'address' => array_merge([
                'city' => 'Cotonou',
                'latitude' => self::MENONTIN_LATITUDE,
                'longitude' => self::MENONTIN_LONGITUDE,
            ], ['place' => $this->placePayload($tree['menontin'])]),
        ])->assertOk();

        $pricing = app(DeliveryPricingService::class);
        $expectedDistance = $pricing->billableDistanceKm(
            self::TOGOUDO_LATITUDE,
            self::TOGOUDO_LONGITUDE,
            self::MENONTIN_LATITUDE,
            self::MENONTIN_LONGITUDE,
        );
        $this->assertNotNull($expectedDistance);
        $expectedFee = $pricing->feeForDistance($expectedDistance['distance_km']);

        $quote->assertJsonPath('data.delivery_fee', $expectedFee)
            ->assertJsonPath('data.distance_km', round($expectedDistance['distance_km'], 2))
            ->assertJsonPath('data.distance_method', $expectedDistance['method'])
            ->assertJsonPath('data.place.quartier_id', $tree['menontin']['locality']->id)
            ->assertJsonPath('data.place.commune_id', $tree['menontin']['commune']->id)
            ->assertJsonPath('data.coordinates.latitude', self::MENONTIN_LATITUDE)
            ->assertJsonPath('data.coordinates.longitude', self::MENONTIN_LONGITUDE);

        $summary = $this->postJson('/api/v1/orders/summary', ['address_id' => $address->id])
            ->assertOk();

        $summary->assertJsonPath('data.delivery_fee', $quote->json('data.delivery_fee'))
            ->assertJsonPath('data.delivery_distance_km', $quote->json('data.distance_km'))
            ->assertJsonPath('data.delivery_distance_method', $quote->json('data.distance_method'))
            ->assertJsonPath('data.precision_low', false)
            ->assertJsonPath('data.pickup_place.quartier_id', $tree['togoudo']['locality']->id)
            ->assertJsonPath('data.delivery_place.quartier_id', $tree['menontin']['locality']->id)
            ->assertJsonPath('data.delivery_place.commune_id', $tree['menontin']['commune']->id);

        $created = $this->postJson('/api/v1/orders', ['address_id' => $address->id])
            ->assertCreated();

        $order = Order::where('reference', $created->json('data.reference'))->firstOrFail();

        $this->assertSame($quote->json('data.delivery_fee'), $order->delivery_fee);
        $this->assertSame($summary->json('data.total'), $order->total);
        $this->assertSame(self::MENONTIN_LATITUDE, (float) $order->address_snapshot['latitude']);
        $this->assertSame(self::MENONTIN_LONGITUDE, (float) $order->address_snapshot['longitude']);
        $this->assertSame($tree['menontin']['locality']->id, $order->address_snapshot['place_quartier_id']);
        $this->assertSame($tree['menontin']['commune']->id, $order->address_snapshot['place_commune_id']);
        $this->assertSame($quote->json('data.delivery_fee'), $order->delivery_rate_snapshot['delivery_fee']);
        $this->assertSame($quote->json('data.distance_method'), $order->delivery_rate_snapshot['distance_method']);
        $this->assertSame($tree['menontin']['locality']->id, $order->delivery_rate_snapshot['place']['quartier_id']);
        $this->assertSame($tree['togoudo']['locality']->id, $order->delivery_rate_snapshot['vendor_place']['quartier_id']);

        app(OrderService::class)->confirmPayment($order->fresh(), (int) $order->total);

        $this->actAs($vendorUser);
        $this->postJson("/api/v1/vendors/me/orders/{$order->id}/accept")->assertOk();
        $this->postJson("/api/v1/vendors/me/orders/{$order->id}/preparing")->assertOk();
        $this->postJson("/api/v1/vendors/me/orders/{$order->id}/ready")->assertOk();

        $this->actAs($client);
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.delivery.pickup.coordinate_source', 'gps')
            ->assertJsonPath('data.delivery.dropoff.coordinate_source', 'gps')
            ->assertJsonPath('data.delivery.dropoff.precision_low', false)
            ->assertJsonPath('data.delivery.dropoff.place.quartier_id', $tree['menontin']['locality']->id)
            ->assertJsonPath('data.delivery.dropoff.place.commune_id', $tree['menontin']['commune']->id);
    }

    public function test_gps_perime_avec_couverture_commune_est_apparie_au_tarif_bille(): void
    {
        $client = $this->actingUser('client');
        $vendorUser = $this->actingUser('vendor');
        $tree = $this->referenceTree();
        $vendor = $this->vendorAtTogoudo($tree, $vendorUser);
        $this->deliveryZone();

        $this->actAs($client);
        $address = $this->addressAtMenontin($tree, $client);
        $this->addProduct($client, $vendor);

        $coveredUser = User::factory()->create(['phone' => fake()->unique()->numerify('+22996######')]);
        $coveredUser->roles()->attach(Role::where('slug', 'driver-independent')->firstOrFail(), ['is_active' => true]);
        $covered = DriverProfile::factory()->active()->create([
            'user_id' => $coveredUser->id,
            'last_latitude' => 6.80,
            'last_longitude' => 2.80,
            'last_location_at' => now()->subSeconds(301),
            'place_commune_id' => $tree['togoudo']['commune']->id,
        ]);

        $uncoveredUser = User::factory()->create(['phone' => fake()->unique()->numerify('+22996######')]);
        $uncoveredUser->roles()->attach(Role::where('slug', 'driver-independent')->firstOrFail(), ['is_active' => true]);
        $uncovered = DriverProfile::factory()->active()->create([
            'user_id' => $uncoveredUser->id,
            'last_latitude' => 6.80,
            'last_longitude' => 2.80,
            'last_location_at' => now()->subSeconds(301),
            'place_commune_id' => $tree['menontin']['commune']->id,
        ]);

        $response = $this->postJson('/api/v1/orders/checkout-drivers', [
            'address_id' => $address->id,
            'radius_km' => 3,
        ])->assertOk();

        $ids = collect($response->json('data.drivers'))->pluck('id')->all();
        $this->assertContains($covered->id, $ids);
        $this->assertNotContains($uncovered->id, $ids);

        $expected = app(DeliveryPricingService::class)->approachQuote($covered->fresh(), $vendor->fresh());
        $matched = collect($response->json('data.drivers'))->firstWhere('id', $covered->id);

        $this->assertEqualsWithDelta($expected['distance_km'], $matched['approach_distance_km'], 0.001);
        $this->assertSame($expected['fee'], $matched['approach_fee']);
    }
}
