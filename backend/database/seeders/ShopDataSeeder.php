<?php

namespace Database\Seeders;

use App\Enums\DriverStatus;
use App\Enums\DriverType;
use App\Enums\OrderStatus;
use App\Enums\UserStatus;
use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Enums\VendorStatus;
use App\Models\Address;
use App\Models\Category;
use App\Models\DeliveryRate;
use App\Models\DeliveryZone;
use App\Models\Favorite;
use App\Models\GeoCountry;
use App\Models\Order;
use App\Models\Review;
use App\Models\ReviewItem;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CartService;
use App\Services\OrderService;
use App\Support\GeoFields;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Données de démonstration marketplace (dev uniquement) :
 * vendeurs avec boutique + produits, clients, livreurs, et commandes
 * créées via le vrai flux métier (CartService + OrderService).
 *
 * Les identifiants de connexion sont affichés en fin d'exécution.
 */
class ShopDataSeeder extends Seeder
{
    protected const DOMAIN = 'shop.demo';

    private const VENDOR_ACCOUNTS = [
        [
            'name' => 'Edna Dossou',
            'email' => 'edna@shop.demo',
            'phone' => '+22961000011',
            'business_name' => 'Délices d’Edna',
            'type' => 'restaurant',
            'description' => 'Traiteur, plats locaux et ménus livrés à domicile.',
            'city' => 'Cotonou',
            'address' => 'Cotonou, rue du stade de l’Amitié',
            'latitude' => 6.3603,
            'longitude' => 2.3943,
            // Centre officiel IGN du lieu, utilisé comme point de retrait.
            'place' => [
                'pays' => 'BJ',
                'pays_nom' => 'Bénin',
                'departement_id' => 9,
                'departement_nom' => 'Littoral',
                'commune_id' => 88,
                'commune_nom' => 'Cotonou',
                'arrondissement_id' => 612,
                'arrondissement_nom' => 'Cotonou 12',
                'quartier_id' => 3533,
                'quartier_nom' => 'Cadjèhoun-Agonga',
            ],
            'pickup_latitude' => 6.3585968,
            'pickup_longitude' => 2.3957762,
        ],
        [
            'name' => 'Koffi Mensah',
            'email' => 'koffi@shop.demo',
            'phone' => '+22962000011',
            'business_name' => 'Primeur du Golfe',
            'type' => 'boutique',
            'description' => 'Fruits et légumes frais, fruits de saison et paniers du marché.',
            'city' => 'Cotonou',
            'address' => 'Cotonou, carrefour Akpakpa',
            'latitude' => 6.3779,
            'longitude' => 2.4389,
            'place' => [
                'pays' => 'BJ',
                'pays_nom' => 'Bénin',
                'departement_id' => 9,
                'departement_nom' => 'Littoral',
                'commune_id' => 88,
                'commune_nom' => 'Cotonou',
                'arrondissement_id' => 600,
                'arrondissement_nom' => 'Cotonou 3',
                'quartier_id' => 1901,
                'quartier_nom' => 'Kpankpan',
            ],
            'pickup_latitude' => 6.3771748,
            'pickup_longitude' => 2.439282,
        ],
        [
            'name' => 'Rachida Alabi',
            'email' => 'rachida@shop.demo',
            'phone' => '+22963000011',
            'business_name' => 'La Boulangerie du Centre',
            'type' => 'boutique',
            'description' => 'Pains, viennoiseries et pâtisseries fraîches chaque matin.',
            'city' => 'Cotonou',
            'address' => 'Cotonou, avenue Clozel',
            'latitude' => 6.3668,
            'longitude' => 2.4251,
            'place' => [
                'pays' => 'BJ',
                'pays_nom' => 'Bénin',
                'departement_id' => 9,
                'departement_nom' => 'Littoral',
                'commune_id' => 88,
                'commune_nom' => 'Cotonou',
                'arrondissement_id' => 607,
                'arrondissement_nom' => 'Cotonou 7',
                'quartier_id' => 1619,
                'quartier_nom' => 'Gbènan',
            ],
            'pickup_latitude' => 6.3663796,
            'pickup_longitude' => 2.4232107,
        ],
        [
            'name' => 'Alain Houngbédji',
            'email' => 'alain@shop.demo',
            'phone' => '+22964000011',
            'business_name' => 'Maquis de la Côte',
            'type' => 'maquis',
            'description' => 'Grillades, poisson braisé et boissons fraîches en bord de mer.',
            'city' => 'Cotonou',
            'address' => 'Cotonou, boulevard de la Marina',
            'latitude' => 6.3488,
            'longitude' => 2.4231,
            'place' => [
                'pays' => 'BJ',
                'pays_nom' => 'Bénin',
                'departement_id' => 9,
                'departement_nom' => 'Littoral',
                'commune_id' => 88,
                'commune_nom' => 'Cotonou',
                'arrondissement_id' => 611,
                'arrondissement_nom' => 'Cotonou 5',
                'quartier_id' => 2448,
                'quartier_nom' => 'Zongo-Ehuzu',
            ],
            'pickup_latitude' => 6.3526035,
            'pickup_longitude' => 2.4240367,
        ],
    ];

    private const CLIENT_ACCOUNTS = [
        ['name' => 'Marion Hounsa', 'email' => 'marion@shop.demo', 'phone' => '+22961000012'],
        ['name' => 'Jean Agbodjan', 'email' => 'jean@shop.demo', 'phone' => '+22961000013'],
        ['name' => 'Fatou Soumanou', 'email' => 'fatou@shop.demo', 'phone' => '+22961000014'],
    ];

    private const DRIVER_ACCOUNTS = [
        ['name' => 'Rachid Orou', 'email' => 'rachid@shop.demo', 'phone' => '+22963000012', 'vehicle' => 'Moto Bajaj 150'],
        ['name' => 'Sylvain Kpoviessi', 'email' => 'sylvain@shop.demo', 'phone' => '+22963000013', 'vehicle' => 'Moto Djakarta'],
    ];

    /** Adresse des clients de démonstration : centre officiel de Gbènan. */
    private const CLIENT_PLACE = [
        'pays' => 'BJ',
        'pays_nom' => 'Bénin',
        'departement_id' => 9,
        'departement_nom' => 'Littoral',
        'commune_id' => 88,
        'commune_nom' => 'Cotonou',
        'arrondissement_id' => 607,
        'arrondissement_nom' => 'Cotonou 7',
        'quartier_id' => 1619,
        'quartier_nom' => 'Gbènan',
    ];

    private const PASSWORD = 'password';

    public function run(): void
    {
        $this->resetShopDemo();

        $zones = $this->ensureZonesAndRates();

        $roleClient = Role::where('slug', 'client')->firstOrFail();
        $roleVendor = Role::where('slug', 'vendor')->firstOrFail();
        $roleDriver = Role::where('slug', 'driver-independent')->firstOrFail();

        // ---- Vendeurs (boutiques) ----
        $vendors = [];
        foreach (self::VENDOR_ACCOUNTS as $i => $account) {
            $user = $this->makeUser($account, $roleVendor);
            $zone = $zones[$i % count($zones)];
            $vendors[] = $this->makeVendor($user, $account, $zone);
        }

        // ---- Clients ----
        $clients = [];
        $cotonouCentre = DeliveryZone::where('name', 'Cotonou Centre')->firstOrFail();
        foreach (self::CLIENT_ACCOUNTS as $account) {
            $user = $this->makeUser($account, $roleClient);
            $address = $this->makeAddress($user, $cotonouCentre);
            $clients[] = ['user' => $user, 'address' => $address];
        }

        // ---- Livreurs ----
        $drivers = [];
        foreach (self::DRIVER_ACCOUNTS as $account) {
            $drivers[] = $this->makeDriver($account, $roleDriver);
        }

        $this->seedOrders($clients, $vendors, $drivers);

        // Avis des clients sur les commandes livrées + favoris des produits :
        // alimentent les notes/statistiques des produits et des boutiques.
        $this->seedReviewsAndFavorites($clients, $vendors);

        $this->printCredentials();
    }

    // ------------------------------------------------------------------ création

    private function makeUser(array $account, Role $lowestActiveRole): User
    {
        $user = User::create([
            'name' => $account['name'],
            'phone' => $account['phone'],
            'email' => $account['email'],
            'password' => Hash::make(self::PASSWORD),
            'status' => UserStatus::Active->value,
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
        ]);
        $user->roles()->attach($lowestActiveRole->id, ['is_active' => true]);

        return $user;
    }

    private function makeVendor(User $user, array $account, DeliveryZone $zone): Vendor
    {
        $place = isset($account['place'])
            ? GeoFields::normalizePlace($account['place'])
            : null;

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => $account['business_name'],
            'legal_name' => $account['business_name'].' SARL',
            'ifu' => '12024'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'description' => $account['description'],
            'type' => $account['type'] ?? 'boutique',
            'phone' => $account['phone'],
            'email' => $account['email'],
            'city' => $account['city'] ?? 'Cotonou',
            'address' => $account['address'] ?? null,
            'latitude' => $account['latitude'] ?? null,
            'longitude' => $account['longitude'] ?? null,
            'country_id' => GeoCountry::query()->where('code', 'BJ')->value('id'),
            'division_id' => $place['arrondissement_id'] ?? null,
            'locality_id' => $place['quartier_id'] ?? null,
            'pickup_latitude' => $account['pickup_latitude'] ?? null,
            'pickup_longitude' => $account['pickup_longitude'] ?? null,
            'pickup_coordinate_source' => isset($account['pickup_latitude']) ? 'map' : null,
            'pickup_precision_m' => isset($account['pickup_latitude']) ? 50 : null,
            'status' => VendorStatus::Active->value,
            'approved_at' => now()->subDays(10),
        ] + ($place !== null ? GeoFields::placeColumns($place) : []));

        $vendor->settings()->create([
            'commission_exception_rate' => 8,
            'delivery_fee_share' => 70,
            'max_preparation_minutes' => 25,
            'auto_accept' => true,
        ]);

        foreach (range(0, 6) as $day) {
            $vendor->hours()->create([
                'day_of_week' => $day,
                'opens_at' => '00:00:01',
                'closes_at' => '23:59:59',
                'is_closed' => false,
            ]);
        }

        $vendor->contacts()->create([
            'name' => $user->name,
            'role' => 'Responsable',
            'phone' => $account['phone'],
            'email' => $account['email'],
            'is_primary' => true,
        ]);

        $this->makeVendorDocument($vendor, VendorDocumentType::Ifu, 'ifu.pdf', 'Extrait IFU');
        $this->makeVendorDocument($vendor, VendorDocumentType::IdCard, 'id.pdf', 'Carte nationale d’identité');

        $vendor->zones()->sync([$zone->id]);

        DeliveryRate::updateOrCreate(
            ['zone_id' => $zone->id, 'vendor_id' => $vendor->id],
            ['price' => [1000, 1200, 1500][random_int(0, 2)], 'is_active' => true],
        );

        $this->seedProducts($vendor);

        return $vendor;
    }

    private function makeVendorDocument(Vendor $vendor, VendorDocumentType $type, string $filename, string $label): void
    {
        $path = "vendor-documents/{$vendor->id}/{$filename}";
        Storage::disk('private')->put($path, "Document de démonstration — {$label} ({$type->value}).");

        $vendor->documents()->create([
            'type' => $type->value,
            'file_path' => $path,
            'status' => VendorDocumentStatus::Valid->value,
            'submitted_by' => $vendor->user_id,
            'reviewed_by' => User::where('email', 'admin@local')->value('id'),
            'reviewed_at' => now()->subDays(9),
        ]);
    }

    private function seedProducts(Vendor $vendor): void
    {
        $categories = Category::pluck('id', 'slug');

        $catalog = [
            'epicerie' => [
                ['name' => 'Huile végétale 1L', 'price' => 1200, 'unit' => 'bouteille', 'stock_qty' => 60],
                ['name' => 'Sucre en poudre 1kg', 'price' => 900, 'unit' => 'sac', 'stock_qty' => 80],
                ['name' => 'Riz parfumé 5kg', 'price' => 3500, 'unit' => 'sac', 'stock_qty' => 40],
                ['name' => 'Tomate concentrée 400g', 'price' => 700, 'unit' => 'boîte', 'stock_qty' => 100],
                ['name' => 'Sel iodé 500g', 'price' => 250, 'unit' => 'paquet', 'stock_qty' => 120],
                ['name' => 'Sardines à l’huile (boîte)', 'price' => 600, 'unit' => 'boîte', 'stock_qty' => 90],
                ['name' => 'Farine de blé 1kg', 'price' => 800, 'unit' => 'sac', 'stock_qty' => 65],
                ['name' => 'Pâtes alimentaires 500g', 'price' => 450, 'unit' => 'paquet', 'stock_qty' => 85],
            ],
            'snacks-et-restauration' => [
                ['name' => 'Poulet braisé + riz', 'price' => 2500, 'unit' => 'plat', 'stock_qty' => 30],
                ['name' => 'Riz au gras avec légumes', 'price' => 1800, 'unit' => 'plat', 'stock_qty' => 30],
                ['name' => 'Pâtes sauce tomate au poisson', 'price' => 2000, 'unit' => 'plat', 'stock_qty' => 25],
                ['name' => 'Akassa sauce arachide', 'price' => 1200, 'unit' => 'portion', 'stock_qty' => 35],
                ['name' => 'Sauce graine + poisson', 'price' => 2200, 'unit' => 'plat', 'stock_qty' => 20],
                ['name' => 'Brochettes de bœuf (5)', 'price' => 1500, 'unit' => 'brochette', 'stock_qty' => 45],
                ['name' => 'Aloko (banane plantain frite)', 'price' => 800, 'unit' => 'portion', 'stock_qty' => 50],
                ['name' => 'Jus de bissap 1L', 'price' => 1200, 'unit' => 'bouteille', 'stock_qty' => 40],
            ],
            'fruits-et-legumes' => [
                ['name' => 'Banane plantain (régime)', 'price' => 1500, 'unit' => 'régime', 'stock_qty' => 30],
                ['name' => 'Tomates fraîches 1kg', 'price' => 800, 'unit' => 'kg', 'stock_qty' => 50],
                ['name' => 'Oignons rouges 1kg', 'price' => 600, 'unit' => 'kg', 'stock_qty' => 45],
                ['name' => 'Mangues (barquette)', 'price' => 1000, 'unit' => 'barquette', 'stock_qty' => 35],
                ['name' => 'Ananas (pièce)', 'price' => 700, 'unit' => 'pièce', 'stock_qty' => 40],
                ['name' => 'Gombo frais 500g', 'price' => 400, 'unit' => 'sac', 'stock_qty' => 60],
                ['name' => 'Avocats (pièce)', 'price' => 400, 'unit' => 'pièce', 'stock_qty' => 55],
                ['name' => 'Laitue (pièce)', 'price' => 350, 'unit' => 'pièce', 'stock_qty' => 30],
            ],
            'boulangerie' => [
                ['name' => 'Pain baguette', 'price' => 250, 'unit' => 'pièce', 'stock_qty' => 100],
                ['name' => 'Croissant', 'price' => 400, 'unit' => 'pièce', 'stock_qty' => 60],
                ['name' => 'Pain au chocolat', 'price' => 450, 'unit' => 'pièce', 'stock_qty' => 55],
                ['name' => 'Baguette garnie', 'price' => 750, 'unit' => 'pièce', 'stock_qty' => 40],
                ['name' => 'Pain de mie (tranches)', 'price' => 1300, 'unit' => 'paquet', 'stock_qty' => 35],
                ['name' => 'Chausson aux légumes', 'price' => 500, 'unit' => 'pièce', 'stock_qty' => 45],
                ['name' => 'Tarte à la banane', 'price' => 1200, 'unit' => 'part', 'stock_qty' => 20],
                ['name' => 'Beignets (sachet de 5)', 'price' => 500, 'unit' => 'sachet', 'stock_qty' => 70],
            ],
        ];

        // Catalogue principal du vendeur + compléments des autres rayons.
        $business = $vendor->business_name;
        $mainCat = match (true) {
            str_contains($business, 'Primeur') => 'fruits-et-legumes',
            str_contains($business, 'Boulangerie') => 'boulangerie',
            default => 'snacks-et-restauration',
        };

        $chosen = $catalog[$mainCat];
        $others = array_values(array_filter($catalog, fn ($key) => $key !== $mainCat, ARRAY_FILTER_USE_KEY));

        $slots = [];

        foreach ($chosen as $product) {
            $slots[] = ['slug' => $mainCat, 'data' => $product];
        }

        foreach ($others as $list) {
            foreach ($list as $product) {
                $slots[] = ['slug' => null, 'data' => $product];
            }
        }

        // Déduplication par nom, puis création (10 produits minimum par boutique).
        $unique = [];
        foreach ($slots as $slot) {
            $unique[$slot['data']['name']] = $slot;
        }

        $created = 0;

        foreach ($unique as $slot) {
            if ($created >= 10) {
                break;
            }

            $slug = $slot['slug'] ?? $mainCat;

            $vendor->products()->create([
                'category_id' => $categories->get($slug) ?? Category::where('slug', 'snacks-et-restauration')->value('id'),
                'name' => $slot['data']['name'],
                'price' => $slot['data']['price'],
                'unit' => $slot['data']['unit'],
                'stock_qty' => $slot['data']['stock_qty'],
                'is_active' => true,
                'is_available' => true,
                'status' => 'active',
            ]);

            $created++;
        }
    }

    private function makeAddress(User $user, DeliveryZone $zone): Address
    {
        $place = GeoFields::normalizePlace(self::CLIENT_PLACE);

        return Address::create([
            'user_id' => $user->id,
            'label' => 'Domicile',
            'zone_id' => $zone->id,
            'is_default' => true,
            'full_address' => 'Cotonou, quartier Gbènan, rue des Fleurs',
            'area' => 'Cotonou Centre',
            'city' => 'Cotonou',
            'latitude' => 6.3668,
            'longitude' => 2.4251,
            'country_id' => GeoCountry::query()->where('code', 'BJ')->value('id'),
            'division_id' => $place['arrondissement_id'],
            'locality_id' => $place['quartier_id'],
            'coordinate_source' => 'map',
            'precision_m' => 50,
        ] + GeoFields::placeColumns($place));
    }

    private function makeDriver(array $account, Role $roleDriver): User
    {
        $user = $this->makeUser($account, $roleDriver);

        $profile = $user->driverProfile()->create([
            'type' => DriverType::Independent->value,
            'status' => DriverStatus::Active->value,
            'vehicle' => $account['vehicle'],
            'available' => true,
            'rating' => 4.5,
        ]);

        $profile->statusHistory()->create([
            'from_status' => null,
            'to_status' => DriverStatus::Active->value,
            'actor_type' => 'admin',
            'actor_id' => User::where('email', 'admin@local')->value('id'),
            'reason' => 'Création via seeder de démonstration.',
        ]);

        return $user;
    }

    // ------------------------------------------------------------------ commandes

    private function seedOrders(array $clients, array $vendors, array $drivers): void
    {
        $cartService = app(CartService::class);
        $orderService = app(OrderService::class);

        // Références de scénarios : le même client peut commander chez
        // plusieurs boutiques. La boutique d'Edna (index 0) concentre des
        // commandes des trois clients — dont plusieurs livrées (avis possibles).
        $scenarios = [
            // client, vendeur, étapes
            [0, 0, ['delivered']],           // 1. marion → Délices d'Edna : livrée
            [0, 0, ['delivered']],           // 2. marion → Edna : livrée (réassort)
            [0, 0, ['in_delivery']],         // 3. marion → Edna : en cours de livraison
            [0, 0, ['preparing']],           // 4. marion → Edna : en préparation
            [0, 0, ['awaiting_payment']],    // 5. marion → Edna : en attente de paiement
            [1, 0, ['delivered']],           // 6. jean → Edna : livrée
            [1, 0, ['ready']],               // 7. jean → Edna : prête, course assignée
            [2, 0, ['delivered']],           // 8. fatou → Edna : livrée
            [2, 0, ['paid']],                // 9. fatou → Edna : payée
            [0, 1, ['in_delivery']],         // 10. marion → Primeur : en cours de livraison
            [1, 1, ['preparing']],           // 11. jean → Primeur : en préparation
            [2, 2, ['ready']],               // 12. fatou → Boulangerie : prête
            [1, 2, ['paid']],                // 13. jean → Boulangerie : payée
            [2, 1, ['delivered']],           // 14. fatou → Primeur : livrée
            [0, 2, ['cancelled']],           // 15. marion → Boulangerie : annulée
        ];

        $driverProfiles = collect($drivers)->map->driverProfile->values();

        foreach ($scenarios as $index => [$clientIndex, $vendorIndex, $steps]) {
            $client = $clients[$clientIndex];
            $vendor = $vendors[$vendorIndex];
            $address = $client['address'];

            $cart = $cartService->getOrCreateOpenCart($client['user'], $vendor);

            // Fenêtre tournante de 3 produits pour varier les commandes.
            $catalogIds = $vendor->products()->orderable()->orderBy('id')->pluck('id')->values();
            $count = max($catalogIds->count(), 1);
            $offset = $index % $count;
            $pickedIds = collect()
                ->times(3, fn (int $n) => $catalogIds[($offset + $n - 1) % $count])
                ->unique();
            $products = $vendor->products()->whereIn('id', $pickedIds)->orderBy('id')->get();

            foreach ($products as $product) {
                $cartService->addItem($cart, $product, random_int(1, 2));
            }

            $order = $orderService->createFromCart($cart, $address, 'Merci de livrer avant 20h.');

            foreach ($steps as $step) {
                match ($step) {
                    'awaiting_payment' => null,
                    'paid' => $orderService->confirmPayment($order, $order->total),
                    'preparing' => $this->progressToPreparing($orderService, $order),
                    'ready' => $this->progressToReady($orderService, $order, $driverProfiles),
                    'in_delivery' => $this->progressToInDelivery($orderService, $order, $driverProfiles),
                    'delivered' => $this->progressToDelivered($orderService, $order, $driverProfiles),
                    'cancelled' => $this->cancelByClient($orderService, $order),
                    default => null,
                };
            }

            $this->command->info("Commande #{$order->reference} → {$order->status->value} ({$vendor->business_name})");
        }
    }

    private function progressToPreparing(OrderService $orderService, Order $order): void
    {
        $orderService->confirmPayment($order, $order->total);
        $orderService->acceptVendorOrder($order);
        $orderService->markPreparing($order);
    }

    private function progressToReady(OrderService $orderService, Order $order, $driverProfiles): void
    {
        $this->progressToPreparing($orderService, $order);
        $orderService->markReady($order);
        $orderService->assignDriver($order, $driverProfiles->first()->id);
    }

    private function progressToInDelivery(OrderService $orderService, Order $order, $driverProfiles): void
    {
        $this->progressToReady($orderService, $order, $driverProfiles);
        $orderService->markPickedUp($order);
        $orderService->markInDelivery($order);
    }

    private function progressToDelivered(OrderService $orderService, Order $order, $driverProfiles): void
    {
        $this->progressToInDelivery($orderService, $order, $driverProfiles);
        $orderService->markDelivered($order, (string) $order->confirmation_code);
    }

    private function cancelByClient(OrderService $orderService, Order $order): void
    {
        $orderService->confirmPayment($order, $order->total);
        $orderService->cancelClientOrder($order, $order->user_id, 'Commande annulée par le client (démonstration).');
    }

    // ------------------------------------------------------------------ avis

    /**
     * Avis (note + commentaire) des clients sur chaque commande livrée, avec
     * liaison aux produits commandés, puis favoris des produits d'Edna.
     */
    private function seedReviewsAndFavorites(array $clients, array $vendors): void
    {
        $vendorIds = collect($vendors)->pluck('id');
        $clientIds = collect($clients)->pluck('user')->pluck('id');

        $templates = [
            ['rating' => 5, 'comment' => 'Excellente qualité, plats bien préparés et livraison rapide. Je recommande !'],
            ['rating' => 4, 'comment' => 'Très bon repas dans l’ensemble. Service fiable, je repasserai sans hésiter.'],
            ['rating' => 5, 'comment' => 'Repas délicieux et livré à l’heure. Le poulet braisé est un régal.'],
            ['rating' => 4, 'comment' => 'Bon rapport qualité/prix, portions généreuses. Mention spéciale pour la sauce arachide !'],
        ];

        $delivered = Order::query()
            ->whereIn('vendor_id', $vendorIds)
            ->whereIn('user_id', $clientIds)
            ->where('status', OrderStatus::Delivered->value)
            ->with(['items'])
            ->orderBy('created_at')
            ->get();

        foreach ($delivered as $i => $order) {
            $template = $templates[$i % count($templates)];

            $review = Review::create([
                'order_id' => $order->id,
                'user_id' => $order->user_id,
                'rating' => $template['rating'],
                'comment' => $template['comment'],
                'status' => 'approved',
            ]);

            foreach ($order->items as $item) {
                if ($item->product_id === null) {
                    continue;
                }

                ReviewItem::create([
                    'review_id' => $review->id,
                    'product_id' => $item->product_id,
                ]);
            }

            $this->command->info(
                "Avis {$review->rating}/5 de {$order->user?->name} sur #{$order->reference}"
                    ." ({$order->vendor?->business_name})",
            );
        }

        $this->seedFavorites($vendors[0] ?? null, $clients);
    }

    /**
     * Favoris (« j'aime ») sur les produits de la boutique d'Edna
     * (statistique `likes_count` de chaque produit).
     */
    private function seedFavorites(?Vendor $vendor, array $clients): void
    {
        if ($vendor === null) {
            return;
        }

        $products = $vendor->products()->orderable()->orderBy('id')->get();

        if ($products->isEmpty()) {
            return;
        }

        $sets = [
            0 => [0, 2, 4], // marion
            1 => [1, 3, 5], // jean
            2 => [0, 1, 6], // fatou
        ];

        foreach ($clients as $index => $client) {
            foreach ($sets[$index] ?? [] as $offset) {
                $product = $products->get($offset);
                if ($product === null) {
                    continue;
                }

                Favorite::firstOrCreate([
                    'user_id' => $client['user']->id,
                    'product_id' => $product->id,
                ]);
            }
        }

        $this->command->info('Favoris des produits d’Edna générés.');
    }

    // ------------------------------------------------------------------ purges

    private function resetShopDemo(): void
    {
        $userIds = User::where('email', 'like', '%@'.self::DOMAIN)->pluck('id');
        $vendorIds = Vendor::whereIn('user_id', $userIds)->pluck('id');
        $productIds = DB::table('products')->whereIn('vendor_id', $vendorIds)->pluck('id');
        $cartIds = DB::table('carts')->whereIn('user_id', $userIds)->pluck('id');
        $orderIds = DB::table('orders')
            ->whereIn('user_id', $userIds)
            ->orWhereIn('vendor_id', $vendorIds)
            ->pluck('id');
        $paymentIds = DB::table('payments')->whereIn('order_id', $orderIds)->pluck('id');
        $deliveryIds = DB::table('deliveries')->whereIn('order_id', $orderIds)->pluck('id');
        $driverProfileIds = DB::table('driver_profiles')->whereIn('user_id', $userIds)->pluck('id');
        $complaintIds = DB::table('complaints')->whereIn('order_id', $orderIds)->pluck('id');

        DB::table('delivery_status_history')->whereIn('delivery_id', $deliveryIds)->delete();
        DB::table('deliveries')->whereIn('id', $deliveryIds)->delete();
        DB::table('order_status_history')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_financials')->whereIn('order_id', $orderIds)->delete();
        DB::table('refunds')->whereIn('order_id', $orderIds)->delete();
        DB::table('refunds')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('financial_transactions')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('financial_transactions')->whereIn('order_id', $orderIds)->delete();
        DB::table('complaint_messages')->whereIn('complaint_id', $complaintIds)->delete();
        DB::table('complaints')->whereIn('id', $complaintIds)->delete();
        DB::table('payments')->whereIn('id', $paymentIds)->delete();
        DB::table('notifications')->whereIn('user_id', $userIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();

        // Avis et favoris liés aux produits/vendeurs de la démo.
        DB::table('review_items')->whereIn('product_id', $productIds)->delete();
        DB::table('reviews')->whereIn('user_id', $userIds)->delete();
        DB::table('favorites')->whereIn('user_id', $userIds)->orWhereIn('product_id', $productIds)->delete();

        DB::table('cart_items')->whereIn('cart_id', $cartIds)->delete();
        DB::table('carts')->whereIn('id', $cartIds)->delete();
        DB::table('addresses')->whereIn('user_id', $userIds)->delete();

        DB::table('product_price_history')->whereIn('product_id', $productIds)->delete();
        DB::table('stock_logs')->whereIn('product_id', $productIds)->delete();
        DB::table('product_images')->whereIn('product_id', $productIds)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();

        DB::table('vendor_zones')->whereIn('vendor_id', $vendorIds)->delete();
        DB::table('vendor_settings')->whereIn('vendor_id', $vendorIds)->delete();
        DB::table('vendor_hours')->whereIn('vendor_id', $vendorIds)->delete();
        DB::table('vendor_contacts')->whereIn('vendor_id', $vendorIds)->delete();
        DB::table('vendor_documents')->whereIn('vendor_id', $vendorIds)->delete();
        DB::table('vendor_status_history')->whereIn('vendor_id', $vendorIds)->delete();
        DB::table('vendors')->whereIn('id', $vendorIds)->delete();

        DB::table('driver_availability_logs')->whereIn('driver_profile_id', $driverProfileIds)->delete();
        DB::table('driver_status_history')->whereIn('driver_profile_id', $driverProfileIds)->delete();
        DB::table('driver_documents')->whereIn('driver_profile_id', $driverProfileIds)->delete();
        DB::table('deliveries')->whereIn('driver_profile_id', $driverProfileIds)->delete();
        DB::table('driver_profiles')->whereIn('id', $driverProfileIds)->delete();

        DB::table('user_roles')->whereIn('user_id', $userIds)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();

        // Tarifs par défaut couvrant chaque zone (évite le 422 zone_not_found/rate_not_configured).
        foreach (DeliveryZone::all() as $zone) {
            DeliveryRate::updateOrCreate(
                ['zone_id' => $zone->id, 'vendor_id' => null],
                ['price' => 1000, 'is_active' => true],
            );
        }
    }

    private function ensureZonesAndRates(): array
    {
        return DeliveryZone::active()->orderBy('sort_order')->get()->values()->all();
    }

    // ------------------------------------------------------------------ affichage

    private function printCredentials(): void
    {
        $rows = [];

        foreach (self::VENDOR_ACCOUNTS as $account) {
            $rows[] = [$account['email'], self::PASSWORD, 'vendeur', $account['business_name']];
        }

        foreach (self::CLIENT_ACCOUNTS as $account) {
            $rows[] = [$account['email'], self::PASSWORD, 'client', '—'];
        }

        foreach (self::DRIVER_ACCOUNTS as $account) {
            $rows[] = [$account['email'], self::PASSWORD, 'livreur', '—'];
        }

        $rows[] = ['admin@local', 'password', 'admin', 'Dashboard'];

        $this->command->newLine();
        $this->command->info('======= Identifiants de connexion (BeneFood) =======');
        $this->command->table(['Email', 'Mot de passe', 'Rôle', 'Boutique'], $rows);
        $this->command->info('Connexion via l’API : POST /api/v1/auth/login  { login: <email>, password }');
        $this->command->newLine();
    }
}
