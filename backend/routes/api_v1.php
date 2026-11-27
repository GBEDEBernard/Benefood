<?php

use App\Http\Controllers\Admin\AdminVendorController;
use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ComplaintController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DeliveryQuoteController;
use App\Http\Controllers\Api\DeliveryTrackingController;
use App\Http\Controllers\Api\DeliveryZoneController;
use App\Http\Controllers\Api\DriverController;
use App\Http\Controllers\Api\DriverFloatController;
use App\Http\Controllers\Api\DriverSelectionController;
use App\Http\Controllers\Api\DriverStatsController;
use App\Http\Controllers\Api\FavoriteDriverController;
use App\Http\Controllers\Api\GeoController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\LanguageController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ParcelController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\RefundController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\RouteController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\VendorProductController;
use App\Http\Controllers\Api\VendorPromotionController;
use App\Http\Controllers\Api\VendorRevenueController;
use App\Http\Controllers\Api\VendorReviewController;
use App\Http\Controllers\Api\VendorStatsController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'index'])->name('api.v1.health');

Route::get('/home', [HomeController::class, 'index'])->name('api.v1.home');

Route::get('/languages', [LanguageController::class, 'index'])->name('api.v1.languages');

Route::prefix('auth')->middleware('throttle:auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])->name('api.v1.auth.register');
    Route::post('/login', [AuthController::class, 'login'])->name('api.v1.auth.login');
    Route::post('/login/two-factor', [AuthController::class, 'verifyTwoFactor'])->name('api.v1.auth.login.two-factor');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->name('api.v1.auth.forgot-password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('api.v1.auth.reset-password');

    Route::get('/social/providers', [AuthController::class, 'socialProviders'])->name('api.v1.auth.social.providers');
    Route::post('/social/{provider}', [AuthController::class, 'socialLogin'])->name('api.v1.auth.social.login');
    Route::match(['get', 'post'], '/social/{provider}/callback', [AuthController::class, 'socialCallback'])->name('api.v1.auth.social.callback');
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])->name('api.v1.auth.refresh');
    Route::post('/auth/send-phone-code', [AuthController::class, 'sendPhoneCode'])->name('api.v1.auth.send-phone-code')->middleware('throttle:auth');
    Route::post('/auth/verify-phone', [AuthController::class, 'verifyPhone'])->name('api.v1.auth.verify-phone')->middleware('throttle:auth');
    Route::post('/auth/social/{provider}/link', [AuthController::class, 'socialLink'])->name('api.v1.auth.social.link');
    Route::delete('/auth/social/{provider}/link', [AuthController::class, 'socialUnlink'])->name('api.v1.auth.social.unlink');

    Route::get('/me', [MeController::class, 'show'])->name('api.v1.me.show');
    Route::get('/me/roles', [MeController::class, 'roles'])->name('api.v1.me.roles');
    Route::post('/me/roles', [MeController::class, 'requestRoles'])->name('api.v1.me.roles.store');
    Route::post('/me/active-role', [MeController::class, 'activeRole'])->name('api.v1.me.active-role');
    Route::patch('/me', [MeController::class, 'update'])->name('api.v1.me.update');
    Route::get('/me/devices', [MeController::class, 'devices'])->name('api.v1.me.devices.index');
    Route::post('/me/devices', [MeController::class, 'registerDevice'])->name('api.v1.me.devices.store');
    Route::delete('/me/devices', [MeController::class, 'unregisterDevice'])->name('api.v1.me.devices.destroy');
    Route::post('/me/avatar', [MeController::class, 'uploadAvatar'])->name('api.v1.me.avatar.store');
    Route::post('/me/password', [MeController::class, 'changePassword'])->name('api.v1.me.password.update');
    Route::get('/me/stats', [MeController::class, 'stats'])->name('api.v1.me.stats');
    Route::get('/me/notifications', [MeController::class, 'notifications'])->name('api.v1.me.notifications.index');
    Route::post('/me/notifications/read-all', [MeController::class, 'markAllNotificationsRead'])->name('api.v1.me.notifications.read-all');
    Route::post('/me/notifications/{notification}/read', [MeController::class, 'markNotificationRead'])->name('api.v1.me.notifications.read');
    Route::get('/me/favorites', [MeController::class, 'favorites'])->name('api.v1.me.favorites.index');
    Route::post('/me/favorites', [MeController::class, 'addFavorite'])->name('api.v1.me.favorites.store');
    Route::delete('/me/favorites/{product}', [MeController::class, 'removeFavorite'])->name('api.v1.me.favorites.destroy');
    Route::get('/me/payment-methods', [MeController::class, 'paymentMethods'])->name('api.v1.me.payment-methods.index');
    Route::post('/me/payment-methods', [MeController::class, 'storePaymentMethod'])->name('api.v1.me.payment-methods.store');
    Route::patch('/me/payment-methods/{paymentMethod}', [MeController::class, 'updatePaymentMethod'])->name('api.v1.me.payment-methods.update');
    Route::delete('/me/payment-methods/{paymentMethod}', [MeController::class, 'destroyPaymentMethod'])->name('api.v1.me.payment-methods.destroy');
    Route::get('/me/coupons', [MeController::class, 'coupons'])->name('api.v1.me.coupons.index');

    // ---------- Livreurs favoris (client / vendeur) ----------
    Route::prefix('me/favorite-drivers')->middleware('permission:client.orders.manage|vendor.orders.manage')->group(function (): void {
        Route::get('/', [FavoriteDriverController::class, 'index'])->name('api.v1.me.favorite-drivers.index');
        Route::get('/candidates', [FavoriteDriverController::class, 'candidates'])->name('api.v1.me.favorite-drivers.candidates');
        Route::post('/', [FavoriteDriverController::class, 'store'])->name('api.v1.me.favorite-drivers.store');
        Route::delete('/{driver}', [FavoriteDriverController::class, 'destroy'])->name('api.v1.me.favorite-drivers.destroy');
    });

    // ---------- Calcul d'itinéraire routier (navigation livreur / suivi) ----------
    Route::post('/routes', [RouteController::class, 'plan'])->name('api.v1.routes.plan');

    Route::prefix('vendors/me')->group(function (): void {
        Route::post('/onboarding', [VendorController::class, 'onboarding'])->name('api.v1.vendors.me.onboarding');
        Route::post('/documents', [VendorController::class, 'uploadDocument'])->name('api.v1.vendors.me.documents');
        Route::get('/documents', [VendorController::class, 'documents'])->name('api.v1.vendors.me.documents.index');
        Route::get('/status', [VendorController::class, 'status'])->name('api.v1.vendors.me.status');
        Route::get('/activity', [VendorController::class, 'activity'])->name('api.v1.vendors.me.activity');
        Route::get('/products', [VendorController::class, 'myProducts'])->name('api.v1.vendors.me.products');
        Route::post('/products', [VendorProductController::class, 'store'])->name('api.v1.vendors.me.products.store');
        Route::patch('/products/{product}', [VendorProductController::class, 'update'])->name('api.v1.vendors.me.products.update');
        Route::delete('/products/{product}', [VendorProductController::class, 'destroy'])->name('api.v1.vendors.me.products.destroy');
        Route::post('/products/{product}/images', [VendorProductController::class, 'uploadImage'])->name('api.v1.vendors.me.products.images.store');
        Route::delete('/products/{product}/images/{image}', [VendorProductController::class, 'removeImage'])->name('api.v1.vendors.me.products.images.destroy');
        Route::post('/products/{product}/video', [VendorProductController::class, 'uploadVideo'])->name('api.v1.vendors.me.products.video.store');
        Route::delete('/products/{product}/video', [VendorProductController::class, 'removeVideo'])->name('api.v1.vendors.me.products.video.destroy');

        Route::prefix('promotions')->middleware('permission:vendor.products.manage')->group(function (): void {
            Route::get('/', [VendorPromotionController::class, 'index'])->name('api.v1.vendors.me.promotions.index');
            Route::post('/bulk', [VendorPromotionController::class, 'bulk'])->name('api.v1.vendors.me.promotions.bulk');
            Route::post('/products/{product}', [VendorPromotionController::class, 'store'])->name('api.v1.vendors.me.promotions.store');
            Route::patch('/{promotion}', [VendorPromotionController::class, 'update'])->name('api.v1.vendors.me.promotions.update');
            Route::post('/{promotion}/toggle', [VendorPromotionController::class, 'toggle'])->name('api.v1.vendors.me.promotions.toggle');
            Route::delete('/{promotion}', [VendorPromotionController::class, 'destroy'])->name('api.v1.vendors.me.promotions.destroy');
        });

        Route::patch('/', [VendorController::class, 'updateProfile'])->name('api.v1.vendors.me.update');
        Route::put('/update-location', [VendorController::class, 'updateLocation'])->name('api.v1.vendors.me.update-location');
        Route::patch('/update-location', [VendorController::class, 'updateLocation'])->name('api.v1.vendors.me.update-location.patch');
        Route::get('/contacts', [VendorController::class, 'listContacts'])->name('api.v1.vendors.me.contacts.index');
        Route::post('/contacts', [VendorController::class, 'addContact'])->name('api.v1.vendors.me.contacts.store');
        Route::delete('/contacts/{contact}', [VendorController::class, 'removeContact'])->name('api.v1.vendors.me.contacts.destroy');
        Route::get('/zones', [VendorController::class, 'listZones'])->name('api.v1.vendors.me.zones.index');
        Route::post('/zones', [VendorController::class, 'syncZones'])->name('api.v1.vendors.me.zones.sync');
        Route::delete('/zones/{zone}', [VendorController::class, 'detachZone'])->name('api.v1.vendors.me.zones.detach');
        Route::get('/settings', [VendorController::class, 'settings'])->name('api.v1.vendors.me.settings.index');
        Route::patch('/settings', [VendorController::class, 'updateSettings'])->name('api.v1.vendors.me.settings.update');
        Route::post('/orders/{order}/incident', [VendorController::class, 'reportIncident'])->name('api.v1.vendors.me.orders.incident');
    });

    Route::prefix('vendors/me/reviews')->group(function (): void {
        Route::get('/', [VendorReviewController::class, 'index'])->name('api.v1.vendors.me.reviews.index');
        Route::post('/{review}/reply', [VendorReviewController::class, 'reply'])->name('api.v1.vendors.me.reviews.reply');
    });

    Route::get('vendors/me/revenues', [VendorRevenueController::class, 'index'])->name('api.v1.vendors.me.revenues.index');

    Route::get('vendors/me/stats', [VendorStatsController::class, 'index'])->name('api.v1.vendors.me.stats');

    // ---------- Wallets & retraits (cahier v1.0) ----------
    Route::get('vendors/me/wallet', [WalletController::class, 'vendorWallet'])->name('api.v1.vendors.me.wallet');
    Route::get('vendors/me/wallet/payouts', [WalletController::class, 'vendorPayouts'])->name('api.v1.vendors.me.wallet.payouts');
    Route::post('vendors/me/wallet/payouts', [WalletController::class, 'requestVendorPayout'])->name('api.v1.vendors.me.wallet.payouts.store');

    Route::prefix('client/me')->group(function (): void {
        Route::post('/onboarding', [ClientController::class, 'onboarding'])->name('api.v1.client.me.onboarding');
        Route::post('/documents', [ClientController::class, 'uploadDocument'])->name('api.v1.client.me.documents');
        Route::get('/documents', [ClientController::class, 'documents'])->name('api.v1.client.me.documents.index');
        Route::get('/status', [ClientController::class, 'status'])->name('api.v1.client.me.status');
    });

    Route::prefix('driver/me')->group(function (): void {
        Route::post('/onboarding', [DriverController::class, 'onboarding'])->name('api.v1.driver.me.onboarding');
        Route::post('/documents', [DriverController::class, 'uploadDocument'])->name('api.v1.driver.me.documents');
        Route::get('/status', [DriverController::class, 'status'])->name('api.v1.driver.me.status');
        Route::get('/stats', [DriverStatsController::class, 'index'])->name('api.v1.driver.me.stats');
        Route::get('/earnings', [DriverStatsController::class, 'earnings'])
            ->middleware('permission:driver.finance.earnings')
            ->name('api.v1.driver.me.earnings');

        // ---------- Wallet & retraits livreur (cahier v1.0) ----------
        Route::get('/wallet', [WalletController::class, 'driverWallet'])->name('api.v1.driver.me.wallet');
        Route::get('/wallet/payouts', [WalletController::class, 'driverPayouts'])->name('api.v1.driver.me.wallet.payouts.index');
        Route::post('/wallet/payouts', [WalletController::class, 'requestDriverPayout'])->name('api.v1.driver.me.wallet.payouts.store');

        // ---------- Flottant cash (cahier v1.0) ----------
        Route::prefix('float')->middleware('permission:driver.finance.earnings')->group(function (): void {
            Route::get('/', [DriverFloatController::class, 'show'])->name('api.v1.driver.me.float');
            Route::post('/topup', [DriverFloatController::class, 'topUp'])->name('api.v1.driver.me.float.topup');
        });

        Route::prefix('availability')->middleware('permission:driver.availability.manage')->group(function (): void {
            Route::post('/', [DeliveryController::class, 'setAvailability'])->name('api.v1.driver.me.availability');
            Route::patch('/location', [DeliveryController::class, 'updateLocation'])->name('api.v1.driver.me.location');
        });

        Route::prefix('deliveries')->middleware('permission:driver.deliveries.manage')->group(function (): void {
            Route::get('/', [DeliveryController::class, 'myDeliveries'])->name('api.v1.driver.me.deliveries.index');
            Route::get('/offers', [DeliveryController::class, 'availableOffers'])->name('api.v1.driver.me.deliveries.offers');
            Route::post('/{delivery}/accept', [DeliveryController::class, 'accept'])->name('api.v1.driver.me.deliveries.accept');
            Route::post('/{delivery}/decline', [DeliveryController::class, 'decline'])->name('api.v1.driver.me.deliveries.decline');
            Route::post('/{delivery}/start-pickup', [DeliveryController::class, 'startPickup'])->name('api.v1.driver.me.deliveries.start-pickup');
            Route::post('/{delivery}/pickup', [DeliveryController::class, 'pickup'])->name('api.v1.driver.me.deliveries.pickup');
            Route::post('/{delivery}/start', [DeliveryController::class, 'start'])->name('api.v1.driver.me.deliveries.start');
            Route::post('/{delivery}/deliver', [DeliveryController::class, 'deliver'])->name('api.v1.driver.me.deliveries.deliver');
            Route::post('/{delivery}/incident', [DeliveryController::class, 'incident'])->name('api.v1.driver.me.deliveries.incident');
            Route::post('/{delivery}/handover', [DeliveryController::class, 'confirmHandover'])->name('api.v1.driver.me.deliveries.handover');
        });

        Route::prefix('parcels')->middleware('permission:driver.parcels.manage')->group(function (): void {
            Route::get('/', [ParcelController::class, 'driverIndex'])->name('api.v1.driver.me.parcels.index');
            Route::get('/offers', [ParcelController::class, 'offers'])->name('api.v1.driver.me.parcels.offers');
            Route::post('/{parcel}/accept', [ParcelController::class, 'accept'])->name('api.v1.driver.me.parcels.accept');
            Route::post('/{parcel}/decline', [ParcelController::class, 'decline'])->name('api.v1.driver.me.parcels.decline');
            Route::post('/{parcel}/start-pickup', [ParcelController::class, 'startPickup'])->name('api.v1.driver.me.parcels.start-pickup');
            Route::post('/{parcel}/pickup', [ParcelController::class, 'pickup'])->name('api.v1.driver.me.parcels.pickup');
            Route::post('/{parcel}/start', [ParcelController::class, 'start'])->name('api.v1.driver.me.parcels.start');
            Route::post('/{parcel}/deliver', [ParcelController::class, 'deliver'])->name('api.v1.driver.me.parcels.deliver');
            Route::post('/{parcel}/incident', [ParcelController::class, 'incident'])->name('api.v1.driver.me.parcels.incident');
            Route::post('/{parcel}/handover', [ParcelController::class, 'confirmHandover'])->name('api.v1.driver.me.parcels.handover');
        });

        Route::prefix('favorite-clients')->middleware('permission:driver.deliveries.manage')->group(function (): void {
            Route::get('/', [FavoriteDriverController::class, 'driverIndex'])->name('api.v1.driver.me.favorite-clients.index');
            Route::post('/{favorite}/accept', [FavoriteDriverController::class, 'accept'])->name('api.v1.driver.me.favorite-clients.accept');
            Route::post('/{favorite}/decline', [FavoriteDriverController::class, 'decline'])->name('api.v1.driver.me.favorite-clients.decline');
        });
    });

    Route::prefix('addresses')->middleware('permission:client.cart.manage')->group(function (): void {
        Route::get('/', [AddressController::class, 'index'])->name('api.v1.addresses.index');
        Route::post('/', [AddressController::class, 'store'])->name('api.v1.addresses.store');
        Route::patch('/{address}', [AddressController::class, 'update'])->name('api.v1.addresses.update');
        Route::delete('/{address}', [AddressController::class, 'destroy'])->name('api.v1.addresses.destroy');
    });

    Route::prefix('cart')->middleware('permission:client.cart.manage')->group(function (): void {
        Route::get('/', [CartController::class, 'show'])->name('api.v1.cart.show');
        Route::delete('/', [CartController::class, 'clear'])->name('api.v1.cart.clear');
        Route::post('/items', [CartController::class, 'addItem'])->name('api.v1.cart.items.store');
        Route::patch('/items/{item}', [CartController::class, 'updateItem'])->name('api.v1.cart.items.update');
        Route::delete('/items/{item}', [CartController::class, 'destroyItem'])->name('api.v1.cart.items.destroy');
    });

    Route::prefix('orders')->group(function (): void {
        Route::post('/summary', [OrderController::class, 'summary'])->name('api.v1.orders.summary')->middleware('permission:client.orders.manage');
        Route::post('/checkout-drivers', [OrderController::class, 'checkoutDrivers'])->name('api.v1.orders.checkout-drivers')->middleware('permission:client.orders.manage');
        Route::post('/', [OrderController::class, 'store'])->name('api.v1.orders.store')->middleware('permission:client.orders.manage');
        Route::get('/', [OrderController::class, 'index'])->name('api.v1.orders.index')->middleware('permission:client.orders.manage');
        Route::get('/{order}/nearby-drivers', [DriverSelectionController::class, 'nearbyOrder'])->name('api.v1.orders.nearby-drivers')->middleware('permission:client.orders.manage');
        Route::post('/{order}/replacement-drivers', [OrderController::class, 'replacementDrivers'])->name('api.v1.orders.replacement-drivers')->middleware('permission:client.orders.manage');
        Route::post('/{order}/driver-request', [DriverSelectionController::class, 'requestOrder'])->name('api.v1.orders.driver-request.store')->middleware('permission:client.orders.manage');
        Route::post('/{order}/driver-request/auto', [DriverSelectionController::class, 'autoOrder'])->name('api.v1.orders.driver-request.auto')->middleware('permission:client.orders.manage');
        Route::delete('/{order}/driver-request', [DriverSelectionController::class, 'cancelOrder'])->name('api.v1.orders.driver-request.destroy')->middleware('permission:client.orders.manage');
        Route::get('/{order}', [OrderController::class, 'show'])->name('api.v1.orders.show')->middleware('permission:client.orders.manage');
        Route::post('/{order}/cancel', [OrderController::class, 'cancel'])->name('api.v1.orders.cancel')->middleware('permission:client.orders.manage');
        Route::post('/{order}/incident', [OrderController::class, 'reportIncident'])->name('api.v1.orders.incident')->middleware('permission:client.orders.manage');
        Route::post('/{order}/reassign', [OrderController::class, 'reassign'])->name('api.v1.orders.reassign')->middleware('permission:client.orders.manage');
        Route::post('/{order}/confirm-delivery', [OrderController::class, 'confirmDelivery'])->name('api.v1.orders.confirm-delivery')->middleware('permission:client.orders.manage');
        Route::post('/{order}/confirm-pickup', [OrderController::class, 'confirmPickup'])->name('api.v1.orders.confirm-pickup')->middleware('permission:client.orders.manage');
        Route::post('/{order}/dispute', [OrderController::class, 'dispute'])->name('api.v1.orders.dispute')->middleware('permission:client.orders.manage');
    });

    // Suivi haute fréquence : lecture unique, limitée à la commande ou au colis concerné.
    Route::get('orders/{order}/tracking', [DeliveryTrackingController::class, 'order'])->name('api.v1.orders.tracking');
    Route::get('parcels/{parcel}/tracking', [DeliveryTrackingController::class, 'parcel'])->name('api.v1.parcels.tracking');

    // Dépôt d'avis client (vendeur + livreur) après livraison.
    Route::post('orders/{order}/review', [ReviewController::class, 'store'])->name('api.v1.orders.review')->middleware('permission:client.orders.manage');

    // Avis direct sur un produit (sans commande).
    Route::post('products/{product}/review', [ReviewController::class, 'storeForProduct'])->name('api.v1.products.review')->middleware('permission:client.reviews.create');

    // Service colis (cahier v1.0, phase 3) : l'expéditeur est le compte
    // connecté — client ou boutique vendeuse (permis par rôle).
    Route::prefix('parcels')->group(function (): void {
        Route::post('/quote', [ParcelController::class, 'quote'])->name('api.v1.parcels.quote')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/approach-quote', [ParcelController::class, 'approachQuote'])->name('api.v1.parcels.approach-quote')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/', [ParcelController::class, 'store'])->name('api.v1.parcels.store')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::get('/', [ParcelController::class, 'index'])->name('api.v1.parcels.index')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::get('/{parcel}/nearby-drivers', [DriverSelectionController::class, 'nearbyParcel'])->name('api.v1.parcels.nearby-drivers')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/{parcel}/replacement-drivers', [DriverSelectionController::class, 'replacementParcel'])->name('api.v1.parcels.replacement-drivers')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/{parcel}/reassign', [ParcelController::class, 'reassign'])->name('api.v1.parcels.reassign')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/{parcel}/driver-request', [DriverSelectionController::class, 'requestParcel'])->name('api.v1.parcels.driver-request.store')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/{parcel}/driver-request/auto', [DriverSelectionController::class, 'autoParcel'])->name('api.v1.parcels.driver-request.auto')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::delete('/{parcel}/driver-request', [DriverSelectionController::class, 'cancelParcel'])->name('api.v1.parcels.driver-request.destroy')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::get('/{parcel}', [ParcelController::class, 'show'])->name('api.v1.parcels.show')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
        Route::post('/{parcel}/cancel', [ParcelController::class, 'cancel'])->name('api.v1.parcels.cancel')->middleware('permission:client.parcels.manage|vendor.parcels.manage');
    });

    Route::prefix('complaints')->middleware('permission:client.complaints.manage')->group(function (): void {
        Route::get('/', [ComplaintController::class, 'index'])->name('api.v1.complaints.index');
        Route::post('/', [ComplaintController::class, 'store'])->name('api.v1.complaints.store');
        Route::get('/{complaint}', [ComplaintController::class, 'show'])->name('api.v1.complaints.show');
        Route::post('/{complaint}/messages', [ComplaintController::class, 'reply'])->name('api.v1.complaints.reply');
    });

    Route::prefix('vendors/me/orders')->middleware('permission:vendor.orders.manage')->group(function (): void {
        Route::get('/', [OrderController::class, 'vendorIndex'])->name('api.v1.vendors.orders.index');
        Route::get('/{order}', [OrderController::class, 'show'])->name('api.v1.vendors.orders.show');
        Route::post('/{order}/accept', [OrderController::class, 'accept'])->name('api.v1.vendors.orders.accept')->middleware('permission:vendor.orders.accept');
        Route::post('/{order}/refuse', [OrderController::class, 'refuse'])->name('api.v1.vendors.orders.refuse')->middleware('permission:vendor.orders.accept');
        Route::post('/{order}/cancel', [OrderController::class, 'vendorCancel'])->name('api.v1.vendors.orders.cancel')->middleware('permission:vendor.orders.accept');
        Route::post('/{order}/preparing', [OrderController::class, 'markPreparing'])->name('api.v1.vendors.orders.preparing')->middleware('permission:vendor.orders.accept');
        Route::post('/{order}/ready', [OrderController::class, 'markReady'])->name('api.v1.vendors.orders.ready')->middleware('permission:vendor.orders.accept');
    });

    Route::prefix('admin')->group(function (): void {
        Route::post('/drivers', [DriverController::class, 'createInternal'])->name('api.v1.admin.drivers.create');
        Route::post('/vendors/{vendor}/approve', [AdminVendorController::class, 'approve'])->name('api.v1.admin.vendors.approve');
        Route::post('/vendors/{vendor}/suspend', [AdminVendorController::class, 'suspend'])->name('api.v1.admin.vendors.suspend');
        Route::post('/orders/{order}/cancel', [OrderController::class, 'adminCancel'])->name('api.v1.admin.orders.cancel')->middleware('permission:admin.orders.cancel');
        Route::post('/orders/{order}/dispute/resolve', [OrderController::class, 'adminResolveDispute'])->name('api.v1.admin.orders.dispute.resolve')->middleware('permission:admin.support.resolve');

        Route::prefix('complaints')->middleware('permission:admin.support.resolve')->group(function (): void {
            Route::get('/', [ComplaintController::class, 'adminIndex'])->name('api.v1.admin.complaints.index');
            Route::get('/{complaint}', [ComplaintController::class, 'show'])->name('api.v1.admin.complaints.show');
            Route::post('/{complaint}/reply', [ComplaintController::class, 'reply'])->name('api.v1.admin.complaints.reply');
            Route::post('/{complaint}/mark-in-progress', [ComplaintController::class, 'markInProgress'])->name('api.v1.admin.complaints.mark-in-progress');
            Route::post('/{complaint}/close', [ComplaintController::class, 'close'])->name('api.v1.admin.complaints.close');
        });

        Route::prefix('refunds')->middleware('permission:payments.refund')->group(function (): void {
            Route::get('/', [RefundController::class, 'index'])->name('api.v1.admin.refunds.index');
            Route::get('/{refund}', [RefundController::class, 'show'])->name('api.v1.admin.refunds.show');
            Route::post('/{refund}/execute', [RefundController::class, 'execute'])->name('api.v1.admin.refunds.execute');
        });
    });

    // Payments (client)
    Route::prefix('payments')->group(function (): void {
        Route::post('/create', [PaymentController::class, 'create'])->name('api.v1.payments.create')->middleware('permission:client.orders.manage|vendor.parcels.manage');
        Route::post('/approach', [PaymentController::class, 'createApproach'])->name('api.v1.payments.approach')->middleware('permission:client.orders.manage');
        Route::post('/verify', [PaymentController::class, 'verify'])->name('api.v1.payments.verify')->middleware('permission:client.orders.manage|vendor.parcels.manage');
        Route::post('/orders/{order}/retry', [PaymentController::class, 'retry'])->name('api.v1.payments.retry')->middleware('permission:client.orders.manage');
    });
});

// Pièces privées : URL signée + session, et vérification de propriété dans le
// contrôleur. Aucun fichier n'est jamais exposé sur le disque public.
Route::get('/client/me/documents/{document}/download', [ClientController::class, 'downloadDocument'])
    ->middleware(['auth:sanctum', 'signed'])
    ->name('api.v1.client.me.documents.download');

Route::get('/vendors/me/documents/{document}/download', [VendorController::class, 'downloadDocument'])
    ->middleware(['auth:sanctum', 'signed'])
    ->name('api.v1.vendors.me.documents.download');

Route::get('/driver/me/documents/{document}/download', [DriverController::class, 'downloadDocument'])
    ->middleware(['auth:sanctum', 'signed'])
    ->name('api.v1.driver.me.documents.download');

Route::get('/categories', [CatalogController::class, 'categories'])->name('api.v1.categories.index');

// Référentiel géographique centralisé : une seule source pour le mobile, les
// boutiques, les adresses et le suivi. /locations reste pour compatibilité.
Route::prefix('geo')->group(function (): void {
    Route::get('/countries', [GeoController::class, 'countries'])->name('api.v1.geo.countries.index');
    Route::get('/divisions', [GeoController::class, 'divisions'])->name('api.v1.geo.divisions.index');
    Route::get('/localities', [GeoController::class, 'localities'])->name('api.v1.geo.localities.index');
    Route::get('/search', [GeoController::class, 'search'])->name('api.v1.geo.search');
    Route::post('/geocode', [GeoController::class, 'geocode'])->name('api.v1.geo.geocode');
    Route::post('/reverse', [GeoController::class, 'reverse'])->name('api.v1.geo.reverse');
});

Route::get('/locations', [LocationController::class, 'index'])->name('api.v1.locations.index');
Route::get('/products', [CatalogController::class, 'index'])->name('api.v1.products.index');
Route::get('/products/{product}', [CatalogController::class, 'show'])->name('api.v1.products.show');
Route::get('/vendors', [VendorController::class, 'index'])->name('api.v1.vendors.index');
Route::get('/shops/nearby', [VendorController::class, 'nearby'])->name('api.v1.shops.nearby');
Route::get('/vendors/nearby', [VendorController::class, 'nearby'])->name('api.v1.vendors.nearby');
Route::post('/checkout/calculate-delivery', [CheckoutController::class, 'calculateDelivery'])->name('api.v1.checkout.calculate-delivery');
Route::get('/delivery/zones', [DeliveryZoneController::class, 'index'])->name('api.v1.delivery.zones.index');
Route::get('/vendors/{vendor}', [VendorController::class, 'show'])->name('api.v1.vendors.show');
Route::get('/vendors/{vendor}/products', [VendorProductController::class, 'index'])->name('api.v1.vendors.products.index');

Route::post('/delivery/quote', [DeliveryQuoteController::class, 'quote'])->name('api.v1.delivery.quote');

// Alias public pour la compatibilité avec l'ancienne spec (/api/shops...).
Route::put('/vendor/update-location', [VendorController::class, 'updateLocation'])->middleware('auth:sanctum')->name('api.v1.vendor.update-location');
Route::patch('/vendor/update-location', [VendorController::class, 'updateLocation'])->middleware('auth:sanctum')->name('api.v1.vendor.update-location.patch');

// Public webhook for payment providers
Route::post('/payments/webhook', [PaymentController::class, 'webhook'])->name('api.v1.payments.webhook');
Route::get('/payments/callback', [PaymentController::class, 'callback'])->name('api.v1.payments.callback');
